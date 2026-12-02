<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProjectLegacyMboq extends Command
{
    protected $signature = 'legacy:project-mboq {--source-sha256= : Source snapshot hash; defaults to MIGRATION_SOURCE_SHA256} {--organization= : Organization scope; defaults to DEFAULT_ORGANIZATION_ID}';

    protected $description = 'Build the explicit, idempotent MBOQ read projection from preserved legacy rows';

    private string $source;

    private string $organization;

    private array $counts = [];

    public function handle(): int
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            $this->error('Projection is supported on MySQL, MariaDB, or SQLite fixtures.');

            return self::FAILURE;
        }

        if (! DB::getSchemaBuilder()->hasTable('legacy_import_rows')) {
            $this->error('Run the legacy import storage migration first.');

            return self::FAILURE;
        }

        $this->source = strtoupper((string) ($this->option('source-sha256') ?: config('hub.migration_source_sha256')));
        $this->organization = (string) ($this->option('organization') ?: config('hub.organization_id'));

        if (! preg_match('/^[A-F0-9]{64}$/', $this->source) || $this->organization === '') {
            $this->error('A valid source SHA-256 and organization scope are required.');

            return self::FAILURE;
        }

        $names = ['categories', 'item_content', 'specifications', 'items', 'rate_events', 'quotations', 'quotation_lines', 'record_numbers', 'purchase_orders', 'clients', 'suppliers', 'history', 'issues', 'mkt_audit', 'quotation_tracking', 'quotation_line_approvals'];
        $grouped = [];

        foreach (DB::table('legacy_import_rows')
            ->where('source_sha256', $this->source)
            ->whereIn('legacy_table_name', $names)
            ->orderBy('id')
            ->get(['legacy_table_name', 'payload']) as $row) {
            $payload = is_array($row->payload) ? $row->payload : json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($payload)) {
                throw new RuntimeException('A preserved legacy payload is not a JSON object.');
            }

            $grouped[$row->legacy_table_name][] = $payload;
        }

        $categories = [];
        foreach ($grouped['categories'] ?? [] as $row) {
            $categories[$row['id'] ?? ''] = $row['name'] ?? null;
        }

        $content = [];
        foreach ($grouped['item_content'] ?? [] as $row) {
            $content[$row['item_id'] ?? ''] = $row;
        }

        $specifications = [];
        foreach ($grouped['specifications'] ?? [] as $row) {
            $specifications[$row['id'] ?? ''] = $row;
        }

        $items = [];
        foreach ($grouped['items'] ?? [] as $item) {
            $text = $content[$item['id'] ?? ''] ?? [];
            $spec = $specifications[$item['spec_id'] ?? ''] ?? [];
            $updated = $this->timestamp($text['updated'] ?? null);
            $items[] = [
                'id' => $item['id'],
                'organization_id' => $this->organization,
                'category_id' => $item['category_id'] ?? null,
                'category_name' => $categories[$item['category_id'] ?? ''] ?? null,
                'spec_id' => $item['spec_id'] ?? null,
                'title' => $text['title'] ?? $spec['description'] ?? $item['id'],
                'description' => $text['description'] ?? $spec['details'] ?? null,
                'unit' => $item['unit'] ?? '',
                'current_rate' => $item['rate'] ?? null,
                'historical_max' => $item['historical_max'] ?? null,
                'manual_lock' => $item['manual_lock'] ?? 0,
                'status' => $item['status'] ?? 'Review',
                'condition_source' => $item['condition_source'] ?? null,
                'source_sha256' => $this->source,
                'created_at' => $updated,
                'updated_at' => $updated,
            ];
        }
        $this->insert('mboq_catalog_items', $items);

        $events = [];
        foreach ($grouped['rate_events'] ?? [] as $event) {
            $events[] = [
                'legacy_event_id' => (string) $event['id'],
                'item_id' => $event['item_id'],
                'previous_rate' => $event['previous_rate'] ?? null,
                'new_rate' => $event['new_rate'] ?? null,
                'action' => $event['action'] ?? 'Rate event',
                'legacy_actor' => $event['actor'] ?? null,
                'reason' => $event['reason'] ?? null,
                'created_at' => $this->timestamp($event['created'] ?? null) ?? now()->toDateTimeString(),
                'source_sha256' => $this->source,
            ];
        }
        $this->insert('mboq_catalog_rate_events', $events);

        $numbering = [];
        foreach ($grouped['record_numbers'] ?? [] as $row) {
            if (($row['kind'] ?? null) === 'quote') {
                $numbering[$row['entity_id'] ?? ''] = $row['label'] ?? null;
            }
        }

        $quotes = [];
        foreach ($grouped['quotations'] ?? [] as $quote) {
            $quotes[] = [
                'id' => $quote['id'],
                'organization_id' => $this->organization,
                'client_name' => $quote['client'] ?? null,
                'project_name' => $quote['project'] ?? null,
                'revision' => $quote['revision'] ?? 0,
                'parent_id' => $quote['parent_id'] ?? null,
                'number_label' => $numbering[$quote['id']] ?? null,
                'status' => $quote['status'] ?? 'Draft',
                'tax' => $quote['tax'] ?? null,
                'terms' => $quote['terms'] ?? null,
                'location' => $quote['location'] ?? null,
                'reference_text' => $quote['reference'] ?? null,
                'custom_data' => $quote['custom_data'] ?? null,
                'created_at' => $this->timestamp($quote['created'] ?? null),
                'source_sha256' => $this->source,
            ];
        }
        $this->insert('mboq_quotations', $quotes);

        $lines = [];
        foreach ($grouped['quotation_lines'] ?? [] as $line) {
            $lines[] = [
                'id' => $line['id'],
                'quotation_id' => $line['quote_id'],
                'item_id' => $line['item_id'] ?? null,
                'ordinal' => $line['ordinal'] ?? 0,
                'description' => $line['description'] ?? null,
                'specification' => $line['specification'] ?? null,
                'unit' => $line['unit'] ?? null,
                'quantity' => $line['quantity'] ?? null,
                'rate' => $line['rate'] ?? null,
                'conditions' => $line['conditions'] ?? null,
                'source_sha256' => $this->source,
            ];
        }
        $this->insert('mboq_quotation_lines', $lines);

        $purchaseOrders = [];
        foreach ($grouped['purchase_orders'] ?? [] as $order) {
            $purchaseOrders[] = [
                'id' => $order['id'],
                'organization_id' => $this->organization,
                'quotation_id' => $order['quote_id'] ?? null,
                'po_number' => $order['po_number'] ?? '',
                'quote_number' => $order['quote_number'] ?? null,
                'client_name' => $order['client'] ?? null,
                'project_name' => $order['project'] ?? null,
                'status' => $order['status'] ?? 'issued',
                'snapshot' => $order['snapshot'] ?? null,
                'created_at' => $this->timestamp($order['created'] ?? null),
                'source_sha256' => $this->source,
            ];
        }
        $this->insert('mboq_purchase_orders', $purchaseOrders);

        $clients = [];
        foreach ($grouped['clients'] ?? [] as $client) {
            $clients[] = [
                'id' => $client['id'],
                'organization_id' => $this->organization,
                'name' => $client['name'] ?? '',
                'name_key' => $client['name_key'] ?? null,
                'created_at' => $this->timestamp($client['created'] ?? null),
                'source_sha256' => $this->source,
            ];
        }
        $this->insert('mboq_clients', $clients);

        $suppliers = [];
        foreach ($grouped['suppliers'] ?? [] as $supplier) {
            $suppliers[] = [
                'id' => $supplier['id'],
                'organization_id' => $this->organization,
                'name' => $supplier['name'] ?? '',
                'email' => $supplier['email'] ?? null,
                'phone' => $supplier['phone'] ?? null,
                'status' => $supplier['status'] ?? 'active',
                'created_at' => $this->timestamp($supplier['created'] ?? null),
                'source_sha256' => $this->source,
            ];
        }
        $this->insert('mboq_suppliers', $suppliers);

        $audit = [];
        foreach ($grouped['history'] ?? [] as $event) {
            $audit[] = $this->audit('history:'.$event['id'], 'historical_rate', $event['item_id'] ?? null, 'legacy_history', null, $event['data'] ?? $event, null);
        }
        foreach ($grouped['issues'] ?? [] as $event) {
            $audit[] = $this->audit('issue:'.$event['id'], 'data_issue', $event['source_id'] ?? null, $event['kind'] ?? 'issue', null, $event['data'] ?? ['resolution' => $event['resolution'] ?? null, 'status' => $event['status'] ?? null], null);
        }
        foreach ($grouped['mkt_audit'] ?? [] as $event) {
            $audit[] = $this->audit('mkt_audit:'.$event['id'], 'integration_audit', $event['entity'] ?? null, $event['action'] ?? 'integration_event', $event['actor'] ?? null, $event['data'] ?? $event, $event['created'] ?? null);
        }
        foreach ($grouped['rate_events'] ?? [] as $event) {
            $audit[] = $this->audit('rate_event:'.$event['id'], 'historical_rate', $event['item_id'] ?? null, $event['action'] ?? 'rate_event', $event['actor'] ?? null, ['reason' => $event['reason'] ?? null, 'previousRate' => $event['previous_rate'] ?? null, 'newRate' => $event['new_rate'] ?? null], $event['created'] ?? null);
        }
        foreach ($grouped['quotation_tracking'] ?? [] as $event) {
            $audit[] = $this->audit('quotation_tracking:'.$event['quote_id'], 'quotation_status', $event['quote_id'] ?? null, $event['status'] ?? 'status_change', null, $event, $event['updated'] ?? null);
        }
        foreach ($grouped['quotation_line_approvals'] ?? [] as $event) {
            $audit[] = $this->audit('line_approval:'.$event['line_id'], 'quotation_line', $event['line_id'] ?? null, $event['status'] ?? 'approval', null, $event, $event['recorded'] ?? null);
        }
        $this->insert('mboq_audit_events', $audit);

        $this->info(json_encode([
            'ok' => true,
            'sourceSha256' => $this->source,
            'organization' => $this->organization,
            'projectedRowsAttempted' => $this->counts,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function insert(string $table, array $records): void
    {
        if ($records === []) {
            $this->counts[$table] = 0;

            return;
        }

        $inserted = 0;
        foreach (array_chunk($records, 250) as $batch) {
            $inserted += DB::table($table)->insertOrIgnore($batch);
        }
        $this->counts[$table] = $inserted;
    }

    private function audit(string $id, string $type, ?string $entityId, string $action, ?string $actor, mixed $summary, ?string $occurredAt): array
    {
        return [
            'id' => $id,
            'organization_id' => $this->organization,
            'event_type' => $type,
            'entity_id' => $entityId,
            'action' => $action,
            'actor' => $actor,
            'summary' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'occurred_at' => $this->timestamp($occurredAt),
            'source_sha256' => $this->source,
        ];
    }

    private function timestamp(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return str_replace('T', ' ', preg_replace('/Z$/', '', $value) ?? $value);
    }
}
