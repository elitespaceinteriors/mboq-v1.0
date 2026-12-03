<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class LegacyDeduplicationService
{
    private const BATCH_SIZE = 12;

    public function apply(string $runId, int $offset, string $actor): array
    {
        $legacy = DB::connection('legacy');
        $analysis = $this->analysis();
        if ($runId !== $analysis['run_id'] || $offset < 0 || $offset > count($analysis['groups'])) {
            throw new InvalidArgumentException('Unknown approved merge plan.');
        }

        $results = [];
        foreach (array_slice($analysis['groups'], $offset, self::BATCH_SIZE) as $group) {
            try {
                $results[] = $legacy->transaction(fn (): array => $this->applyGroup($legacy, $group, $analysis['run_id'], $actor));
            } catch (Throwable $exception) {
                if (preg_match('/unique|duplicate|constraint/i', $exception->getMessage()) === 1) {
                    $results[] = ['id' => $group['id'], 'status' => 'Skipped: concurrent source change'];

                    continue;
                }

                throw $exception;
            }
        }

        $nextOffset = $offset + self::BATCH_SIZE < count($analysis['groups'])
            ? $offset + self::BATCH_SIZE
            : null;

        return ['ok' => true, 'results' => $results, 'next_offset' => $nextOffset];
    }

    private function applyGroup($legacy, array $group, string $runId, string $actor): array
    {
        $mergeId = $runId.'-'.$group['id'];
        if ($legacy->table('merge_groups')->where('id', $mergeId)->exists()) {
            return ['id' => $group['id'], 'status' => 'Already merged'];
        }

        $memberIds = array_column($group['members'], 'id');
        if ($legacy->table('item_merges')->whereIn('duplicate_id', $memberIds)->exists()) {
            return ['id' => $group['id'], 'status' => 'Skipped: already linked elsewhere'];
        }

        $recipes = $legacy->table('recipes')->whereIn('item_id', $memberIds)->pluck('item_id')->all();
        if (count($recipes) > 1) {
            return ['id' => $group['id'], 'status' => 'Skipped: multiple cost recipes'];
        }

        $items = $legacy->table('items as i')
            ->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->leftJoin('sources as so', 'so.id', '=', 'i.condition_source')
            ->whereIn('i.id', $memberIds)
            ->lockForUpdate()
            ->select([
                'i.*',
                's.description as source_description',
                's.details as source_specification',
                'ic.provenance as content_provenance',
                'so.data as source_data',
            ])
            ->selectRaw('COALESCE(ic.title, s.description) AS description')
            ->selectRaw('COALESCE(ic.description, s.details) AS specification')
            ->get()->keyBy('id');

        if ($items->count() !== count($memberIds)) {
            return ['id' => $group['id'], 'status' => 'Skipped: missing source'];
        }

        if ($legacy->table('merge_groups')->where('id', $mergeId)->exists()) {
            return ['id' => $group['id'], 'status' => 'Already merged'];
        }
        if ($legacy->table('item_merges')->whereIn('duplicate_id', $memberIds)->exists()) {
            return ['id' => $group['id'], 'status' => 'Skipped: already linked elsewhere'];
        }

        foreach ($group['members'] as $member) {
            $item = $items->get($member['id']);
            if (! hash_equals($member['fingerprint'], $this->fingerprint($item))) {
                return ['id' => $group['id'], 'status' => 'Skipped: source changed since analysis'];
            }
        }

        $canonical = $items->get($group['canonical']);
        if (! $canonical) {
            throw new RuntimeException('Canonical item missing.');
        }

        $unit = $canonical->unit;
        foreach ($items as $item) {
            if ($item->unit !== $unit) {
                return ['id' => $group['id'], 'status' => 'Skipped: technical safeguards'];
            }
        }

        $created = now()->toISOString();
        $legacy->table('merge_groups')->insert([
            'id' => $mergeId,
            'canonical_id' => $canonical->id,
            'data' => json_encode([
                'run' => $runId,
                'similarity' => $group['minimum_similarity'],
                'rule' => 'Greater than 70% normalized word similarity; technical, material, scope and unit gates; complete linkage',
                'canonical_before' => (array) $canonical,
                'selected_rate' => $group['rate'],
                'historical_max' => $group['historical_max'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created' => $created,
        ]);

        foreach ($items as $item) {
            $legacy->table('merge_members')->insert([
                'group_id' => $mergeId,
                'item_id' => $item->id,
                'snapshot' => json_encode((array) $item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            if ($item->id !== $canonical->id) {
                $legacy->table('item_merges')->insert([
                    'duplicate_id' => $item->id,
                    'canonical_id' => $canonical->id,
                    'group_id' => $mergeId,
                    'created' => $created,
                ]);
            }
        }

        $legacy->table('items')->where('id', $canonical->id)->update([
            'rate' => $group['rate'],
            'historical_max' => $group['historical_max'],
            'manual_lock' => $group['manual_lock'],
            'status' => $group['status'],
        ]);
        $legacy->table('rate_events')->insert([
            'item_id' => $canonical->id,
            'previous_rate' => $canonical->rate,
            'new_rate' => $group['rate'],
            'action' => 'Equivalent specifications merged',
            'actor' => $actor,
            'reason' => 'Merged '.(count($items) - 1).' duplicate items; original IDs and rate histories retained. Highest historical selling rate selected; reviewed rates protected.',
            'created' => $created,
        ]);

        if (is_array($group['rate_spread'] ?? null)) {
            $legacy->table('issues')->insert([
                'source_id' => $canonical->condition_source,
                'kind' => 'Merged historical rate spread >25%',
                'data' => json_encode([
                    'source' => $canonical->condition_source,
                    'sheet' => 'Merged historical register',
                    'row' => null,
                    'type' => 'Merged historical rate spread >25%',
                    'details' => $canonical->id.': rates '.implode(', ', $group['rate_spread']['rates']).' INR/'.$unit.'; sources '.implode('; ', $group['rate_spread']['source_refs']),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => 'Open',
            ]);
        }

        if (count($recipes) === 1 && $recipes[0] !== $canonical->id) {
            $recipe = $legacy->table('recipes')->where('item_id', $recipes[0])->value('data');
            $legacy->table('recipes')->insertOrIgnore(['item_id' => $canonical->id, 'data' => $recipe]);
        }

        return ['id' => $group['id'], 'status' => 'Merged', 'duplicates' => count($items) - 1];
    }

    private function fingerprint(object $item): string
    {
        $payload = json_encode([
            $item->description,
            $item->specification,
            $item->unit,
            $item->rate === null ? null : (float) $item->rate,
            $item->historical_max === null ? null : (float) $item->historical_max,
            (int) $item->manual_lock,
            $item->status,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $payload);
    }

    private function analysis(): array
    {
        return json_decode(
            (string) file_get_contents(resource_path('legacy/dedup-analysis.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
