<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class MboqWorkflowService
{
    public function getQuotation(string $id): ?array
    {
        try {
            return $this->quotation($id);
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'quotation_not_found') {
                return null;
            }
            throw $error;
        }
    }

    public function createQuotation(array $input): array
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($input, $id): void {
            DB::table('mboq_quotations')->insert([
                'id' => $id, 'organization_id' => $this->org(), 'client_name' => $this->nullableText($input['clientName'] ?? null),
                'project_name' => $this->nullableText($input['projectName'] ?? null), 'revision' => 0,
                'number_label' => 'DRAFT-'.strtoupper(substr($id, 0, 8)), 'status' => 'Draft',
                'tax' => is_numeric($input['tax'] ?? null) ? (float) $input['tax'] : 0,
                'terms' => (string) ($input['terms'] ?? ''), 'created_at' => now(), 'source_sha256' => $this->source(),
            ]);
            $this->replaceLines($id, $input['lines'] ?? []);
        }, 3);

        return $this->quotation($id);
    }

    public function updateQuotation(string $id, array $input): array
    {
        DB::transaction(function () use ($id, $input): void {
            $quote = $this->lockedQuote($id);
            if (! $quote) {
                throw new RuntimeException('quotation_not_found');
            }
            if ($quote->status !== 'Draft') {
                throw new RuntimeException('quotation_not_editable');
            }
            DB::table('mboq_quotations')->where('id', $id)->update([
                'client_name' => $this->nullableText($input['clientName'] ?? null),
                'project_name' => $this->nullableText($input['projectName'] ?? null),
                'tax' => is_numeric($input['tax'] ?? null) ? (float) $input['tax'] : 0,
                'terms' => (string) ($input['terms'] ?? ''),
            ]);
            $this->replaceLines($id, $input['lines'] ?? []);
        }, 3);

        return $this->quotation($id);
    }

    public function submitQuotation(string $id): array
    {
        $changed = DB::table('mboq_quotations')->where('id', $id)->where('organization_id', $this->org())
            ->where('source_sha256', $this->source())->where('status', 'Draft')->update(['status' => 'Awaiting approval']);
        if (! $changed) {
            throw new RuntimeException('quotation_not_submittable');
        }

        return $this->quotation($id);
    }

    public function approveQuotation(string $id, array $identity): array
    {
        DB::transaction(function () use ($id, $identity): void {
            $quote = $this->lockedQuote($id);
            if (! $quote) {
                throw new RuntimeException('quotation_not_found');
            }
            if ($quote->status !== 'Awaiting approval') {
                throw new RuntimeException('quotation_not_approvable');
            }
            DB::table('mboq_quotations')->where('id', $id)->update(['status' => 'Approved']);
            DB::table('mboq_audit_events')->insert([
                'id' => 'quotation_action:'.$id.':'.Str::uuid(), 'organization_id' => $this->org(),
                'event_type' => 'quotation_status', 'entity_id' => $id, 'action' => 'approved',
                'actor' => $identity['name'] ?: $identity['id'], 'summary' => json_encode(['actorSubject' => $identity['id']], JSON_THROW_ON_ERROR),
                'occurred_at' => now(), 'source_sha256' => $this->source(),
            ]);
        }, 3);

        return $this->quotation($id);
    }

    public function createRevision(string $id): array
    {
        return DB::transaction(function () use ($id): array {
            $original = $this->quotation($id);
            if (! $original) {
                throw new RuntimeException('quotation_not_found');
            }
            if ($original['status'] !== 'Approved') {
                throw new RuntimeException('quotation_not_revisable');
            }
            $revisionId = (string) Str::uuid();
            DB::table('mboq_quotations')->insert([
                'id' => $revisionId, 'organization_id' => $this->org(), 'client_name' => $original['clientName'],
                'project_name' => $original['projectName'], 'revision' => (int) $original['revision'] + 1,
                'parent_id' => $id, 'number_label' => ($original['numberLabel'] ?: $id).'-R'.((int) $original['revision'] + 1),
                'status' => 'Draft', 'tax' => $original['tax'], 'terms' => $original['terms'], 'created_at' => now(), 'source_sha256' => $this->source(),
            ]);
            $this->replaceLines($revisionId, $original['lines']);

            return $this->quotation($revisionId);
        }, 3);
    }

    public function createPurchaseOrder(string $quotationId): array
    {
        return DB::transaction(function () use ($quotationId): array {
            $quote = $this->quotation($quotationId);
            if (! $quote) {
                throw new RuntimeException('quotation_not_found');
            }
            if ($quote['status'] !== 'Approved') {
                throw new RuntimeException('quotation_not_approved');
            }
            $id = (string) Str::uuid();
            $snapshot = ['quotationId' => $quote['id'], 'numberLabel' => $quote['numberLabel'], 'revision' => $quote['revision'], 'clientName' => $quote['clientName'], 'projectName' => $quote['projectName'], 'lines' => $quote['lines']];
            DB::table('mboq_purchase_orders')->insert([
                'id' => $id, 'organization_id' => $this->org(), 'quotation_id' => $quote['id'],
                'po_number' => 'PO-'.strtoupper(substr($id, 0, 8)), 'quote_number' => $quote['numberLabel'],
                'client_name' => $quote['clientName'], 'project_name' => $quote['projectName'], 'status' => 'draft',
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now(), 'source_sha256' => $this->source(),
            ]);

            return ['id' => $id, 'quotationId' => $quote['id'], 'poNumber' => 'PO-'.strtoupper(substr($id, 0, 8)), 'quoteNumber' => $quote['numberLabel'], 'clientName' => $quote['clientName'], 'projectName' => $quote['projectName'], 'status' => 'draft', 'snapshot' => $snapshot, 'actions' => []];
        }, 3);
    }

    public function approvePurchaseOrder(string $id, array $identity, ?string $reason): array
    {
        return DB::transaction(function () use ($id, $identity, $reason): array {
            $order = DB::table('mboq_purchase_orders')->where('id', $id)->where('organization_id', $this->org())->where('source_sha256', $this->source())->lockForUpdate()->first();
            if (! $order) {
                throw new RuntimeException('purchase_order_not_found');
            }
            if ($order->status === 'approved') {
                throw new RuntimeException('purchase_order_already_approved');
            }
            $actionId = (string) Str::uuid();
            DB::table('mboq_purchase_orders')->where('id', $id)->update(['status' => 'approved']);
            DB::table('mboq_purchase_order_actions')->insert([
                'id' => $actionId, 'purchase_order_id' => $id, 'action' => 'approved', 'actor_subject' => $identity['id'],
                'actor_name' => $identity['name'], 'reason' => $reason, 'created_at' => now(), 'source_sha256' => $this->source(),
            ]);

            return ['id' => $id, 'status' => 'approved', 'actionId' => $actionId];
        }, 3);
    }

    public function proposeAmendment(string $id, array $identity, string $reason, array $payload): array
    {
        $exists = DB::table('mboq_purchase_orders')->where('id', $id)->where('organization_id', $this->org())->where('source_sha256', $this->source())->exists();
        if (! $exists) {
            throw new RuntimeException('purchase_order_not_found');
        }
        $actionId = (string) Str::uuid();
        DB::table('mboq_purchase_order_actions')->insert([
            'id' => $actionId, 'purchase_order_id' => $id, 'action' => 'amendment_proposed', 'actor_subject' => $identity['id'],
            'actor_name' => $identity['name'], 'reason' => $reason, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'source_sha256' => $this->source(),
        ]);

        return ['id' => $actionId, 'purchaseOrderId' => $id, 'action' => 'amendment_proposed', 'status' => 'proposed'];
    }

    public function proposeRate(array $input, array $identity): array
    {
        $itemExists = DB::table('mboq_catalog_items')->where('id', $input['itemId'])->where('organization_id', $this->org())->where('source_sha256', $this->source())->exists();
        if (! $itemExists) {
            throw new RuntimeException('item_not_found');
        }
        $id = (string) Str::uuid();
        DB::table('mboq_rate_proposals')->insert([
            'id' => $id, 'organization_id' => $this->org(), 'item_id' => $input['itemId'], 'proposed_rate' => $input['proposedRate'],
            'status' => 'proposed', 'reason' => $input['reason'], 'requested_by_subject' => $identity['id'],
            'requested_by_name' => $identity['name'], 'source_sha256' => $this->source(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'itemId' => $input['itemId'], 'proposedRate' => (float) $input['proposedRate'], 'status' => 'proposed', 'reason' => $input['reason']];
    }

    public function updateRate(string $id, array $input, array $identity): array
    {
        $query = DB::table('mboq_rate_proposals')->where('id', $id)->where('organization_id', $this->org())->where('source_sha256', $this->source())->where('status', 'proposed')->where('requested_by_subject', $identity['id']);
        $values = ['updated_at' => now()];
        if (array_key_exists('proposedRate', $input)) {
            $values['proposed_rate'] = $input['proposedRate'];
        }
        if (array_key_exists('reason', $input)) {
            $values['reason'] = $input['reason'];
        }
        if (! $query->update($values)) {
            throw new RuntimeException('proposal_not_editable');
        }
        $row = DB::table('mboq_rate_proposals')->where('id', $id)->first(['id', 'item_id as itemId', 'proposed_rate as proposedRate', 'status', 'reason']);
        $result = (array) $row;
        $result['proposedRate'] = (float) $result['proposedRate'];

        return $result;
    }

    public function approveRate(string $id, array $identity): array
    {
        return DB::transaction(function () use ($id, $identity): array {
            $proposal = DB::table('mboq_rate_proposals')->where('id', $id)->where('organization_id', $this->org())->where('source_sha256', $this->source())->lockForUpdate()->first();
            if (! $proposal || $proposal->status !== 'proposed') {
                throw new RuntimeException('proposal_not_approvable');
            }
            $item = DB::table('mboq_catalog_items')->where('id', $proposal->item_id)->where('organization_id', $this->org())->where('source_sha256', $this->source())->lockForUpdate()->first(['current_rate']);
            if (! $item) {
                throw new RuntimeException('item_not_found');
            }
            DB::table('mboq_catalog_items')->where('id', $proposal->item_id)->update(['current_rate' => $proposal->proposed_rate, 'updated_at' => now()]);
            DB::table('mboq_catalog_rate_events')->insert([
                'legacy_event_id' => 'proposal:'.$proposal->id, 'item_id' => $proposal->item_id, 'previous_rate' => $item->current_rate,
                'new_rate' => $proposal->proposed_rate, 'action' => 'Rate approved', 'legacy_actor' => $identity['name'],
                'reason' => $proposal->reason, 'created_at' => now(), 'source_sha256' => $this->source(),
            ]);
            DB::table('mboq_rate_proposals')->where('id', $id)->update([
                'status' => 'approved', 'reviewed_by_subject' => $identity['id'], 'reviewed_by_name' => $identity['name'],
                'reviewed_at' => now(), 'updated_at' => now(),
            ]);

            return ['id' => $id, 'itemId' => $proposal->item_id, 'proposedRate' => (float) $proposal->proposed_rate, 'status' => 'approved'];
        }, 3);
    }

    private function lockedQuote(string $id): ?object
    {
        return DB::table('mboq_quotations')->where('id', $id)->where('organization_id', $this->org())
            ->where('source_sha256', $this->source())->lockForUpdate()->first(['id', 'status']);
    }

    private function quotation(string $id): array
    {
        $row = DB::table('mboq_quotations')->where('id', $id)->where('organization_id', $this->org())->where('source_sha256', $this->source())
            ->first(['id', 'client_name as clientName', 'project_name as projectName', 'revision', 'parent_id as parentId', 'number_label as numberLabel', 'status', 'tax', 'terms', 'location', 'reference_text as referenceText', 'custom_data as customData', 'created_at as createdAt']);
        if (! $row) {
            throw new RuntimeException('quotation_not_found');
        }
        $lines = DB::table('mboq_quotation_lines')->where('quotation_id', $id)->where('source_sha256', $this->source())->orderBy('ordinal')->orderBy('id')
            ->get(['id', 'item_id as itemId', 'ordinal', 'description', 'specification', 'unit', 'quantity', 'rate', 'conditions'])
            ->map(fn ($line): array => [...(array) $line, 'quantity' => $line->quantity === null ? null : (float) $line->quantity, 'rate' => $line->rate === null ? null : (float) $line->rate])->all();
        $result = (array) $row;
        $result['tax'] = $result['tax'] === null ? null : (float) $result['tax'];
        $result['customData'] = $this->decodeJson($result['customData']);
        $result['lines'] = $lines;

        return $result;
    }

    private function replaceLines(string $id, mixed $lines): void
    {
        DB::table('mboq_quotation_lines')->where('quotation_id', $id)->where('source_sha256', $this->source())->delete();
        foreach (array_slice(is_array($lines) ? $lines : [], 0, 200) as $index => $line) {
            $line = is_array($line) ? $line : [];
            DB::table('mboq_quotation_lines')->insert([
                'id' => $id.':line:'.($index + 1), 'quotation_id' => $id, 'item_id' => $line['itemId'] ?? null, 'ordinal' => $index,
                'description' => $line['description'] ?? null, 'specification' => $line['specification'] ?? null, 'unit' => $line['unit'] ?? null,
                'quantity' => is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : 1,
                'rate' => is_numeric($line['rate'] ?? null) ? (float) $line['rate'] : null,
                'conditions' => $line['conditions'] ?? null, 'source_sha256' => $this->source(),
            ]);
        }
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    private function decodeJson(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    private function org(): string
    {
        return (string) config('hub.organization_id');
    }

    private function source(): string
    {
        return (string) config('hub.migration_source_sha256');
    }
}
