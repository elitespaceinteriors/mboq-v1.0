<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Persists the shipped quotation save and optimistic autosave workflows. */
final class LegacyQuotationSaveService
{
    public function __construct(
        private readonly LegacyQuotationApprovalService $approval,
        private readonly LegacyNumberingService $numbering,
    ) {}

    public function save(array $input, string $actor, string $updated): array
    {
        $legacy = DB::connection('legacy');

        return $legacy->transaction(function () use ($legacy, $input, $actor, $updated): array {
            $client = $input['client'] ?? '';
            $project = $input['project'] ?? '';
            $lines = $input['lines'] ?? null;
            if (! is_string($client) || trim($client) === '' || ! is_string($project) || trim($project) === ''
                || ! is_array($lines) || $lines === [] || count($lines) > 200) {
                throw new InvalidArgumentException('Provide client, subject and 1–200 items');
            }

            $tax = $this->numberValue($input['tax'] ?? null);
            if ($tax === null || ! is_finite($tax) || $tax < 0 || $tax > 100) {
                throw new InvalidArgumentException('Enter tax percent');
            }

            $parentId = $this->nullableIdentifier($input['parentId'] ?? null);
            $quoteId = $this->nullableIdentifier($input['quoteId'] ?? null);
            $parent = $parentId === null ? null : $legacy->table('quotations')->where('id', $parentId)->first();
            if ($parentId !== null && ! $parent) {
                throw new InvalidArgumentException('Parent quotation missing');
            }
            $current = $quoteId === null ? null : $legacy->table('quotations')->where('id', $quoteId)->lockForUpdate()->first();
            if ($quoteId !== null && ! $current) {
                throw new InvalidArgumentException('Saved quotation missing');
            }

            $forked = $current ? $this->needsFork($legacy, $current) : false;
            if ($forked) {
                $parent = $current;
                $current = null;
            }
            $amendmentPoId = $this->amendmentPurchaseOrderId($legacy, $current, $parent);
            $id = (string) ($current->id ?? ('ESI-Q-'.strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 8))));
            [$customData, $normalizedLines] = $this->customData($legacy, $input['customColumns'] ?? [], $lines);
            $customDataJson = json_encode($customData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $location = (string) (($input['location'] ?? '') ?: '');
            $reference = (string) (($input['reference'] ?? '') ?: '');
            if (mb_strlen($location, 'UTF-8') > 500 || mb_strlen($reference, 'UTF-8') > 500) {
                throw new InvalidArgumentException('Location and reference must be 500 characters or fewer');
            }

            $revision = $current ? (int) $current->revision : 0;
            if ($parent && ! $current) {
                $root = $this->rootQuotation($legacy, (string) $parent->id);
                if (! $root) {
                    throw new InvalidArgumentException('Parent quotation missing');
                }
                $scope = 'quotation-revisions:'.$root->id;
                $legacy->table('number_counters')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
                $legacy->table('number_counters')->where('scope', $scope)->increment('value');
                $revision = (int) $legacy->table('number_counters')->where('scope', $scope)->value('value');
            }

            if ($current) {
                $legacy->table('quotation_line_approvals')->whereIn('line_id', static fn ($query) => $query->select('id')->from('quotation_lines')->where('quote_id', $id))->delete();
                $legacy->table('quotation_lines')->where('quote_id', $id)->delete();
                $legacy->table('quotations')->where('id', $id)->update([
                    'client' => $client, 'project' => $project, 'status' => 'Approved', 'tax' => $tax,
                    'terms' => (string) (($input['terms'] ?? '') ?: ''), 'location' => $location,
                    'reference' => $reference, 'custom_data' => $customDataJson,
                ]);
            } else {
                $legacy->table('quotations')->insert([
                    'id' => $id, 'client' => $client, 'project' => $project, 'revision' => $revision,
                    'parent_id' => $parent?->id, 'status' => 'Approved', 'tax' => $tax,
                    'terms' => (string) (($input['terms'] ?? '') ?: ''), 'created' => $updated,
                    'location' => $location, 'reference' => $reference, 'custom_data' => $customDataJson,
                    'amendment_po_id' => null,
                ]);
            }
            if ($amendmentPoId !== null) {
                $legacy->table('quotations')->where('id', $id)->update(['amendment_po_id' => $amendmentPoId]);
            }

            $saved = [];
            $itemIds = [];
            foreach ($normalizedLines as $ordinal => $line) {
                $lineObject = (object) [...$line, 'item_id' => (string) ($line['id'] ?? '')];
                $item = $this->approval->resolveLineItem($legacy, $lineObject, $id, $ordinal, $actor);
                $pricing = $this->approval->pricing($item, $lineObject);
                $lineId = (string) Str::uuid();
                $sourceData = json_decode((string) ($item->source_data ?? '{}'), true);
                $legacy->table('quotation_lines')->insert([
                    'id' => $lineId, 'quote_id' => $id, 'item_id' => $item->id, 'ordinal' => $ordinal,
                    'description' => $item->description, 'specification' => $item->specification,
                    'unit' => $pricing['unit'], 'quantity' => $pricing['quantity'], 'rate' => $pricing['rate'],
                    'conditions' => is_array($sourceData) && is_string($sourceData['conditions'] ?? null) ? $sourceData['conditions'] : '',
                ]);
                $legacy->table('quotation_line_approvals')->insert([
                    'line_id' => $lineId, 'status' => 'Approved', 'recorded' => $updated,
                ]);
                $saved[] = ['item' => $item, 'pricing' => $pricing];
                $itemIds[] = (string) $item->id;
            }

            $this->approval->applyApprovedRates($legacy, $saved, $id, $actor);
            $number = $this->numbering->ensureQuotationNumber($id);
            $itemNumbers = $this->numbering->ensureItemNumbers($itemIds);
            $parentNumberId = $parent?->id ?? $current?->parent_id;

            return [
                'ok' => true,
                'id' => $id,
                'revision' => (int) $legacy->table('quotations')->where('id', $id)->value('revision'),
                'approved_items' => count(array_unique($itemIds)),
                'item_ids' => $itemIds,
                'number' => $number,
                'forked' => $forked,
                'amendment_po_id' => $amendmentPoId,
                'parent_id' => $parentNumberId,
                'item_numbers' => array_map(static fn (string $itemId): string => $itemNumbers[$itemId] ?? $itemId, $itemIds),
            ];
        }, 3);
    }

    public function autosave(array $input, string $actor, string $updated): array
    {
        $legacy = DB::connection('legacy');
        $draftId = $input['draftId'] ?? null;
        $expectedVersion = $input['expectedVersion'] ?? null;
        $lines = $input['lines'] ?? null;
        if (! is_string($draftId) || preg_match('/^ESI-D-[a-zA-Z0-9-]{16,64}$/', $draftId) !== 1
            || ! is_int($expectedVersion) || $expectedVersion < 0) {
            throw new InvalidArgumentException('Invalid draft save version');
        }
        if (! is_array($lines) || count($lines) > 200) {
            throw new InvalidArgumentException('Use up to 200 items');
        }
        [$customData, $normalizedLines] = $this->customData($legacy, $input['customColumns'] ?? [], $lines);
        $columns = $customData['columns'];
        $data = [
            'client' => (string) (($input['client'] ?? '') ?: ''), 'location' => (string) (($input['location'] ?? '') ?: ''),
            'reference' => (string) (($input['reference'] ?? '') ?: ''), 'customColumns' => $columns,
            'project' => (string) (($input['project'] ?? '') ?: ''), 'tax' => $input['tax'] ?? null,
            'terms' => (string) (($input['terms'] ?? '') ?: ''), 'parentId' => $input['parentId'] ?? null,
            'lines' => $normalizedLines,
        ];
        $serialized = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (intdiv(strlen(mb_convert_encoding($serialized, 'UTF-16LE', 'UTF-8')), 2) > 1_500_000) {
            throw new InvalidArgumentException('Draft is too large');
        }

        return $legacy->transaction(function () use ($legacy, $input, $actor, $updated, $draftId, $expectedVersion, $serialized, $data): array {
            $draft = $legacy->table('quotation_drafts')->where('id', $draftId)->lockForUpdate()->first();
            $linkedQuote = $draft?->quote_id ? $legacy->table('quotations')->where('id', $draft->quote_id)->first() : null;
            $parentId = $this->parentForAutosave($legacy, $input, $draft, $linkedQuote);
            if ($draft && (bool) $draft->deleted) {
                return ['error' => 'This draft was deleted. Start a new quotation.', 'conflict' => true, '_status' => 409];
            }
            if ((int) ($draft->version ?? 0) !== $expectedVersion) {
                if ($draft && $draft->data === $serialized) {
                    $ready = $linkedQuote?->status === 'Approved';

                    return [
                        'ok' => true, 'version' => (int) $draft->version, 'id' => $draft->quote_id,
                        'ready' => $ready, 'issue' => $ready ? '' : ((string) ($draft->validation_issue ?: 'Complete the required quotation fields and rates')),
                        'updated' => $draft->updated,
                    ];
                }

                return ['error' => 'This draft changed in another tab. Reload before editing again.', 'conflict' => true, '_status' => 409];
            }

            $version = $expectedVersion + 1;
            $legacy->table('quotation_drafts')->insertOrIgnore([
                'id' => $draftId, 'data' => $serialized, 'quote_id' => null, 'version' => 0,
                'updated' => $updated, 'actor' => $actor, 'parent_id' => $parentId,
                'deleted' => 0, 'validation_issue' => '',
            ]);
            $legacy->table('quotation_autosave_versions')->insertOrIgnore([
                'draft_id' => $draftId, 'version' => $version, 'updated' => $updated,
            ]);

            $saveInput = [...$data, 'quoteId' => $linkedQuote?->id, 'parentId' => $parentId];
            try {
                $saved = $this->save($saveInput, $actor, $updated);
                $draftQuoteId = $saved['id'];
                $legacy->table('quotation_drafts')->where('id', $draftId)->update([
                    'data' => $serialized, 'quote_id' => $draftQuoteId, 'version' => $version,
                    'updated' => $updated, 'actor' => $actor, 'validation_issue' => '', 'parent_id' => $parentId,
                ]);
                $saved['draft_number'] = $this->numbering->ensureDraftNumber($draftId);
                $saved['version'] = $version;
                $saved['ready'] = true;
                $saved['updated'] = $updated;

                return $saved;
            } catch (Throwable $exception) {
                $message = $exception->getMessage();
                if (str_contains($message, 'UNIQUE') || str_contains($message, 'constraint')) {
                    return ['error' => 'This draft changed in another tab. Reload before editing again.', 'conflict' => true, '_status' => 409];
                }
                if (! preg_match('/Provide client|Enter tax|quotation item|Quotation item|title|specification|work category|quantity|billing unit|selling rate|different rates|measured takeoff|Converted rate|Unsupported|Uploaded quotation image|Location and reference|Parent quotation|Saved quotation/', $message)) {
                    throw $exception;
                }
                if ($linkedQuote && ! $this->needsFork($legacy, $linkedQuote)) {
                    $legacy->table('quotations')->where('id', $linkedQuote->id)->update(['status' => 'Draft']);
                }
                $fallbackQuoteId = $linkedQuote && ! $this->needsFork($legacy, $linkedQuote) ? $linkedQuote->id : null;
                $legacy->table('quotation_drafts')->where('id', $draftId)->update([
                    'data' => $serialized, 'quote_id' => $fallbackQuoteId, 'version' => $version,
                    'updated' => $updated, 'actor' => $actor, 'validation_issue' => $message, 'parent_id' => $parentId,
                ]);

                return [
                    'ok' => true, 'draft_number' => $this->numbering->ensureDraftNumber($draftId),
                    'version' => $version, 'id' => $fallbackQuoteId, 'ready' => false,
                    'issue' => $message, 'updated' => $updated,
                ];
            }
        }, 3);
    }

    private function customData($legacy, mixed $columnInput, array $lines): array
    {
        if (! is_array($columnInput) || count($columnInput) > 10) {
            throw new InvalidArgumentException('Use up to 10 extra columns');
        }
        $seen = [];
        $columns = [];
        foreach ($columnInput as $column) {
            if (! is_array($column)) {
                throw new InvalidArgumentException('Each extra column needs a unique ID and title');
            }
            $id = (string) ($column['id'] ?? '');
            $title = trim((string) ($column['title'] ?? ''));
            $type = (string) ($column['type'] ?? 'text-image');
            if (preg_match('/^[a-zA-Z0-9-]{1,80}$/', $id) !== 1 || isset($seen[$id]) || $title === '' || mb_strlen($title, 'UTF-8') > 80) {
                throw new InvalidArgumentException('Each extra column needs a unique ID and title');
            }
            if (! in_array($type, ['text', 'image', 'text-image'], true)) {
                throw new InvalidArgumentException('Select Text, Image or Text & Image for the column type');
            }
            $seen[$id] = true;
            $columns[] = ['id' => $id, 'title' => $title, 'type' => $type];
        }

        $rows = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException('Each quotation line must be an object');
            }
            $row = [];
            foreach ($columns as $column) {
                $value = is_array($line['extra'][$column['id']] ?? null) ? $line['extra'][$column['id']] : [];
                $text = $column['type'] === 'image' ? '' : $this->stringValue($value['text'] ?? '');
                $imageId = $column['type'] === 'text' ? '' : $this->stringValue($value['imageId'] ?? '');
                if (mb_strlen($text, 'UTF-8') > 5000 || ($imageId !== '' && preg_match('/^[a-zA-Z0-9-]{1,80}$/', $imageId) !== 1)) {
                    throw new InvalidArgumentException('Invalid extra column content');
                }
                if ($imageId !== '' && ! $legacy->table('quotation_images')->where('id', $imageId)->exists()) {
                    throw new InvalidArgumentException('Uploaded quotation image not found');
                }
                $row[$column['id']] = ['text' => $text, 'imageId' => $imageId];
            }
            $rows[] = $row;
        }

        return [['columns' => $columns, 'rows' => $rows], array_map(static function (array $line, int $index) use ($rows): array {
            $line['extra'] = $rows[$index] ?? [];

            return $line;
        }, $lines, array_keys($lines))];
    }

    private function parentForAutosave($legacy, array $input, ?object $draft, ?object $linkedQuote): ?string
    {
        $parentId = $this->nullableIdentifier($input['parentId'] ?? null);
        if ($linkedQuote) {
            if ($this->needsFork($legacy, $linkedQuote)) {
                return (string) $linkedQuote->id;
            }
            if ($linkedQuote->amendment_po_id) {
                return $linkedQuote->parent_id === null ? null : (string) $linkedQuote->parent_id;
            }
        } elseif ($draft && $draft->parent_id && $parentId === null) {
            return (string) $draft->parent_id;
        }

        return $parentId;
    }

    private function needsFork($legacy, object $quote): bool
    {
        if ($quote->amendment_po_id) {
            return $legacy->table('purchase_orders')->where('quote_id', $quote->id)->exists();
        }
        $root = $this->rootQuotation($legacy, (string) $quote->id);
        if (! $root) {
            return false;
        }
        $family = [(string) $root->id];
        for ($index = 0; $index < count($family); $index++) {
            if ($index >= 1000) {
                throw new RuntimeException('Quotation revision family is too large.');
            }
            $children = $legacy->table('quotations')->where('parent_id', $family[$index])->pluck('id')->map(static fn ($id): string => (string) $id)->all();
            foreach ($children as $child) {
                if (! in_array($child, $family, true)) {
                    $family[] = $child;
                }
            }
        }

        return $legacy->table('purchase_orders')->whereIn('quote_id', $family)->exists();
    }

    private function rootQuotation($legacy, string $id): ?object
    {
        $current = $legacy->table('quotations')->where('id', $id)->first();
        $seen = [];
        while ($current && $current->parent_id) {
            if (isset($seen[$current->id])) {
                throw new RuntimeException('Quotation revision family is invalid.');
            }
            $seen[$current->id] = true;
            $current = $legacy->table('quotations')->where('id', $current->parent_id)->first();
        }

        return $current;
    }

    private function amendmentPurchaseOrderId($legacy, ?object $current, ?object $parent): ?string
    {
        if ($current?->amendment_po_id || $parent?->amendment_po_id) {
            return (string) ($current->amendment_po_id ?? $parent->amendment_po_id);
        }
        if (! $parent) {
            return null;
        }
        $root = $this->rootQuotation($legacy, (string) $parent->id);
        if (! $root) {
            return null;
        }
        $family = [(string) $root->id];
        for ($index = 0; $index < count($family); $index++) {
            if ($index >= 1000) {
                throw new RuntimeException('Quotation revision family is too large.');
            }
            $children = $legacy->table('quotations')->where('parent_id', $family[$index])->pluck('id')->map(static fn ($id): string => (string) $id)->all();
            foreach ($children as $child) {
                if (! in_array($child, $family, true)) {
                    $family[] = $child;
                }
            }
        }
        $po = $legacy->table('purchase_orders')->whereIn('quote_id', $family)->orderByDesc('created')->orderBy('id')->first();

        return $po ? (string) $po->id : null;
    }

    private function numberValue(mixed $value): ?float
    {
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }
        if (is_string($value) && trim($value) === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function nullableIdentifier(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException('Invalid quotation identifier');
        }

        return $value;
    }

    private function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return $value === null ? '' : 'Array';
    }
}
