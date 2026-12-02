<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

final class LegacySeedService
{
    private const DATA_SHA256 = '5852bfd21d2ee53a1069bbeab186a8e0dc1a3a1dd79f16d92a654c06237efd73';

    private const ROW_COUNTS = [
        'categories' => 9,
        'sources' => 119,
        'specs' => 2099,
        'items' => 2099,
        'history' => 2577,
        'resources' => 352,
        'issues' => 894,
        'questions' => 2099,
    ];

    private static ?array $payload = null;

    /** @throws JsonException */
    public function seedBatch(string $stage, int $offset): array
    {
        $counts = $this->rowCounts();
        if (! array_key_exists($stage, $counts) || $offset < 0) {
            throw new RuntimeException('Invalid seed stage or offset');
        }

        $rows = $this->stageRows($stage);
        $batch = array_slice($rows, $offset, 80);
        if ($batch !== []) {
            $legacy = DB::connection('legacy');
            $records = [];
            foreach ($batch as $index => $row) {
                $records[] = $this->record($stage, $row, $offset + $index);
            }

            $legacy->transaction(function () use ($legacy, $stage, $records): void {
                $table = match ($stage) {
                    'categories' => 'categories',
                    'sources' => 'sources',
                    'specs' => 'specifications',
                    'items' => 'items',
                    'history' => 'history',
                    'resources' => 'resources',
                    'issues' => 'issues',
                    'questions' => 'questions',
                };
                $legacy->table($table)->insertOrIgnore($records);
            });
        }

        return ['next' => $offset + count($batch), 'total' => $counts[$stage]];
    }

    /** @throws JsonException */
    public function seedComplete($legacy): bool
    {
        foreach (['items' => 'items', 'sources' => 'sources', 'history' => 'history', 'resources' => 'resources'] as $stage => $table) {
            if (! $legacy->getSchemaBuilder()->hasTable($table)
                || $legacy->table($table)->count() < $this->rowCounts()[$stage]) {
                return false;
            }
        }

        $payload = $this->payload();
        $legacy->table('imports')->insertOrIgnore([
            'id' => 'initial-complete',
            'created' => now()->toISOString(),
            'details' => json_encode($payload['stats'], JSON_THROW_ON_ERROR),
        ]);

        return true;
    }

    /** @throws JsonException */
    public function rowCounts(): array
    {
        return self::ROW_COUNTS;
    }

    private function stageRows(string $stage): array
    {
        $payload = $this->payload();

        return in_array($stage, ['specs', 'items', 'questions'], true) ? $payload['items'] : $payload[$stage];
    }

    private function record(string $stage, array $row, int $index): array
    {
        return match ($stage) {
            'categories' => ['id' => $row['id'], 'name' => $row['name']],
            'sources' => [
                'id' => $row['id'], 'name' => $row['name'],
                'data' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            'specs' => ['id' => $row['spec_id'], 'description' => $row['description'], 'details' => $row['specification']],
            'items' => [
                'id' => $row['id'], 'category_id' => $row['category_id'], 'spec_id' => $row['spec_id'],
                'unit' => $row['unit'], 'rate' => $row['rate'], 'historical_max' => $row['historical_max'],
                'manual_lock' => 0, 'status' => 'Review', 'condition_source' => $row['condition_source'],
            ],
            'history' => [
                'id' => $row['id'], 'item_id' => $row['item_id'], 'source_id' => $row['source'], 'rate' => $row['rate'],
                'data' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            'resources' => [
                'id' => $row['id'], 'kind' => 'Material', 'description' => $row['name'], 'unit' => $row['unit'],
                'rate' => $row['rate'], 'status' => 'Historical',
                'data' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            'issues' => [
                'id' => $index + 1, 'source_id' => $row['source'], 'kind' => $row['type'],
                'data' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'status' => 'Open',
            ],
            'questions' => [
                'id' => 'Q-'.$row['id'], 'item_id' => $row['id'],
                'question' => ! empty($row['unit'])
                    ? ($row['rate'] === null
                        ? 'Provide missing selling rate and specification'
                        : 'Provide specification-based material / labour / hardware quantities and approved cost rates')
                    : 'Confirm billing unit',
                'answer' => null, 'status' => 'Open',
            ],
        };
    }

    /** @throws JsonException */
    private function payload(): array
    {
        if (self::$payload !== null) {
            return self::$payload;
        }

        $path = resource_path('legacy/seed-data.json');
        $json = file_get_contents($path);
        if ($json === false || ! hash_equals(self::DATA_SHA256, hash('sha256', $json))) {
            throw new RuntimeException('Seed data is unavailable or has been modified');
        }

        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ! is_array($payload['stats'] ?? null)) {
            throw new RuntimeException('Seed data is invalid');
        }
        foreach (['categories' => 9, 'sources' => 119, 'items' => 2099, 'history' => 2577, 'resources' => 352, 'issues' => 894] as $stage => $count) {
            if (! is_array($payload[$stage] ?? null) || ! array_is_list($payload[$stage]) || count($payload[$stage]) !== $count) {
                throw new RuntimeException('Seed data is invalid');
            }
        }

        return self::$payload = $payload;
    }
}
