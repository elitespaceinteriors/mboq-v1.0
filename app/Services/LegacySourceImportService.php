<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;

final class LegacySourceImportService
{
    private const CATEGORY_PREFIXES = [
        'CAT-1' => 'CW', 'CAT-2' => 'E', 'CAT-3' => 'FS', 'CAT-4' => 'F', 'CAT-5' => 'MF',
        'CAT-6' => 'O', 'CAT-7' => 'P', 'CAT-8' => 'PC', 'CAT-9' => 'PS',
    ];

    private const UNITS = ['SFT', 'SQM', 'RFT', 'RMT', 'CFT', 'CUM', 'KG', 'No.', 'Point', 'Set', 'Lumsum'];

    /** @var array<string,array> */
    private array $sourceFiles = [];

    public function __construct(
        private readonly LegacySourceImportPlanService $plans,
        private readonly LegacyTechnicalCompatibilityService $technical,
    ) {}

    /** @return array<string,mixed> */
    public function progress(): array
    {
        $plan = $this->plans->load();
        $legacy = $this->connection();
        $this->assertSchema();

        return $this->mainProgress($legacy, $plan['sourcePlan']) + [
            'supplement' => $this->supplementProgress($legacy, $plan['supplementPlan']),
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function advance(array $input, string $actor): array
    {
        $plan = $this->plans->load();
        $sourcePlan = $plan['sourcePlan'];
        $supplementPlan = $plan['supplementPlan'];
        if (($input['batch_id'] ?? null) !== $sourcePlan['batch_id']
            || ($input['plan_sha256'] ?? null) !== $sourcePlan['plan_sha256']) {
            throw new LegacySourceImportException('The staged import version changed. Reload the source review page.', 409);
        }

        $legacy = $this->connection();
        $this->assertSchema();
        $action = $input['action'] ?? null;
        if (! is_string($action)) {
            throw new LegacySourceImportException('Invalid import operation.', 400);
        }
        if ($action === 'start') {
            return $this->start($legacy, $sourcePlan, $input, $actor);
        }

        $start = $this->checkpoint($legacy, $sourcePlan['batch_id'].':start');
        if (! $start || ($start['plan_sha256'] ?? null) !== $sourcePlan['plan_sha256']) {
            throw new LegacySourceImportException('A matching backup checkpoint is required before import.', 409);
        }

        if ($action === 'supplement-evidence') {
            return ['ok' => true] + $this->recordSupplementEvidence($legacy, $supplementPlan, $sourcePlan, $actor);
        }
        if ($action === 'supplement') {
            if (! is_int($input['index'] ?? null)) {
                throw new LegacySourceImportException('Unknown supplementary source row.', 400);
            }
            $this->requireMainImportComplete($legacy, $sourcePlan);
            $result = $this->applyGroup($legacy, $sourcePlan, $supplementPlan, $input['index'], $actor);

            return ['ok' => true, 'result' => $result];
        }
        if ($action === 'source') {
            if (! is_int($input['index'] ?? null)) {
                throw new LegacySourceImportException('Invalid source index.', 400);
            }
            $result = $this->registerSource($legacy, $sourcePlan, $input['index'], $actor);

            return ['ok' => true, 'result' => $result];
        }
        if ($action === 'group') {
            if (! is_int($input['index'] ?? null)) {
                throw new LegacySourceImportException('Invalid import step.', 400);
            }
            $result = $this->applyGroup($legacy, $sourcePlan, $sourcePlan, $input['index'], $actor);

            return ['ok' => true, 'result' => $result];
        }
        if (! in_array($action, ['sources', 'groups'], true)) {
            throw new LegacySourceImportException('Unknown import operation.', 400);
        }

        $rows = $action === 'sources' ? $sourcePlan['sources'] : $sourcePlan['groups'];
        $index = $input['index'] ?? null;
        $count = $input['count'] ?? null;
        if (! is_int($index) || $index < 0 || ! is_int($count) || $count < 1 || $index + $count > count($rows)) {
            throw new LegacySourceImportException('Import chunk exceeds the approved plan.', 400);
        }

        if ($count > (int) config('hub.source_import.max_chunk_size', 25)) {
            if ($this->chunkAlreadyApplied($legacy, $sourcePlan, $rows, $action, $index, $count)) {
                return ['ok' => true, 'status' => 'already applied', 'results' => [], 'next_index' => $index + $count];
            }
            throw new LegacySourceImportException('Use a bounded import chunk of 1–25 steps; larger retries require all steps already applied.', 400);
        }

        $results = [];
        for ($step = $index; $step < $index + $count; $step++) {
            $results[] = $action === 'sources'
                ? $this->registerSource($legacy, $sourcePlan, $step, $actor)
                : $this->applyGroup($legacy, $sourcePlan, $sourcePlan, $step, $actor);
        }

        return ['ok' => true, 'results' => $results, 'next_index' => $index + $count];
    }

    /** @param array<string,mixed> $sourcePlan @param array<string,mixed> $input @return array<string,mixed> */
    private function start(Connection $legacy, array $sourcePlan, array $input, string $actor): array
    {
        $existing = $this->checkpoint($legacy, $sourcePlan['batch_id'].':start');
        if ($existing && ($existing['plan_sha256'] ?? null) === $sourcePlan['plan_sha256']) {
            return ['ok' => true, 'status' => 'already checkpointed'];
        }

        $backupHash = $input['backup_sha256'] ?? null;
        $backupBytes = $input['backup_bytes'] ?? null;
        $backupTime = $input['backup_exported_at'] ?? null;
        $backupValidation = $input['backup_validation'] ?? null;
        $timestamp = is_string($backupTime) ? strtotime($backupTime) : false;
        $age = is_int($timestamp) ? time() - $timestamp : PHP_INT_MAX;
        if (! is_string($backupHash) || preg_match('/^[a-f0-9]{64}$/iD', $backupHash) !== 1
            || ! is_numeric($backupBytes) || (float) $backupBytes < 1_000_000
            || ! is_int($timestamp) || $age < -60 || $age > (int) config('hub.source_import.max_backup_age_seconds', 1800)
            || ! in_array($backupValidation, ['disposable-restore-verified', 'downloaded-complete-export'], true)) {
            throw new LegacySourceImportException('Download and validate a current complete backup before starting this import.', 400);
        }

        $legacy->transaction(function () use ($legacy, $sourcePlan, $actor, $backupHash, $backupBytes, $backupTime, $backupValidation): void {
            $existing = $this->checkpoint($legacy, $sourcePlan['batch_id'].':start', true);
            if ($existing) {
                if (($existing['plan_sha256'] ?? null) !== $sourcePlan['plan_sha256']) {
                    throw new LegacySourceImportException('A different import plan already uses this checkpoint.', 409);
                }

                return;
            }

            $this->writeCheckpoint($legacy, $sourcePlan['batch_id'].':start', [
                'plan_sha256' => $sourcePlan['plan_sha256'], 'actor' => $actor,
                'backup_sha256' => strtolower($backupHash), 'backup_bytes' => (int) $backupBytes,
                'backup_exported_at' => $backupTime, 'backup_validation' => $backupValidation,
                'source_files' => count($sourcePlan['sources']), 'original_groups' => 1934,
                'application_groups' => count($sourcePlan['groups']), 'original_review_groups' => count($sourcePlan['held']),
                'mode' => 'All source groups; preserve technical warnings and leave unresolved rates blank',
                'raw_evidence' => ['library_id' => 'libfile_1ab816761c508191943faf7f75a99dfc', 'name' => 'Elite-MBOQ-Import-Staging.zip'],
                'resources' => 0, 'recipes' => 0,
            ]);
        });

        return ['ok' => true];
    }

    /** @param array<string,mixed> $sourcePlan @return array<string,mixed> */
    private function registerSource(Connection $legacy, array $sourcePlan, int $index, string $actor): array
    {
        $source = $sourcePlan['sources'][$index] ?? null;
        if (! is_array($source) || ! is_string($source['id'] ?? null) || ! is_array($source['data'] ?? null)) {
            throw new LegacySourceImportException('Unknown source index.', 400);
        }

        return $legacy->transaction(function () use ($legacy, $sourcePlan, $source, $actor): array {
            $checkpointId = $sourcePlan['batch_id'].':source:'.$source['id'];
            $prior = $this->checkpoint($legacy, $checkpointId, true);
            if ($prior) {
                if (($prior['plan_sha256'] ?? null) !== $sourcePlan['plan_sha256']) {
                    throw new LegacySourceImportException('Source checkpoint conflicts with the staged plan.', 409);
                }

                return ['status' => 'already applied', 'source_id' => $source['id']];
            }

            $expectedHash = $source['data']['sha256'] ?? null;
            if (! is_string($expectedHash) || preg_match('/^[a-f0-9]{64}$/iD', $expectedHash) !== 1) {
                throw new LegacySourceImportException('Staged source identity is invalid.', 409);
            }

            $existingById = $legacy->table('sources')->where('id', $source['id'])->lockForUpdate()->first();
            $existingSameHash = null;
            foreach ($legacy->table('sources')->select(['id', 'data'])->orderBy('id')->lockForUpdate()->get() as $record) {
                $data = $this->decodeObject((string) $record->data);
                if (isset($data['sha256']) && hash_equals(strtolower($expectedHash), strtolower((string) $data['sha256']))) {
                    $existingSameHash = $record;
                    break;
                }
            }

            if ($existingById) {
                $existingData = $this->decodeObject((string) $existingById->data);
                if (! isset($existingData['sha256']) || ! hash_equals(strtolower($expectedHash), strtolower((string) $existingData['sha256']))) {
                    throw new LegacySourceImportException('Source file changed since staging: '.$source['name'], 409);
                }
            }

            $sourceData = $source['data'];
            $sourceData['duplicate_file_of'] = $sourceData['duplicate_file_of'] ?? ($existingSameHash && $existingSameHash->id !== $source['id'] ? (string) $existingSameHash->id : null);
            $now = now()->toISOString();
            if (! $existingById) {
                $legacy->table('sources')->insert([
                    'id' => $source['id'], 'name' => (string) $source['name'],
                    'data' => $this->encode($sourceData),
                ]);
            }
            $this->writeCheckpoint($legacy, $checkpointId, [
                'batch_id' => $sourcePlan['batch_id'], 'plan_sha256' => $sourcePlan['plan_sha256'],
                'actor' => $actor, 'kind' => 'source', 'source_id' => $source['id'],
                'created_source' => ! $existingById, 'sha256' => $expectedHash,
                'duplicate_of' => $sourceData['duplicate_file_of'], 'created_at' => $now,
            ], $now);

            return ['status' => $existingById ? 'already registered' : 'registered', 'source_id' => $source['id']];
        }, 3);
    }

    /** @param array<string,mixed> $sourcePlan @param array<string,mixed> $groupPlan @return array<string,mixed> */
    private function applyGroup(Connection $legacy, array $sourcePlan, array $groupPlan, int $index, string $actor): array
    {
        $group = $groupPlan['groups'][$index] ?? null;
        if (! is_array($group) || ! is_string($group['id'] ?? null)) {
            throw new LegacySourceImportException('Unknown source group.', 400);
        }

        return $legacy->transaction(function () use ($legacy, $sourcePlan, $groupPlan, $group, $actor): array {
            $checkpointId = $groupPlan['batch_id'].':group:'.$group['id'];
            $prior = $this->checkpoint($legacy, $checkpointId, true);
            if ($prior) {
                if (($prior['plan_sha256'] ?? null) !== $groupPlan['plan_sha256']) {
                    throw new LegacySourceImportException('Group checkpoint conflicts with the staged plan.', 409);
                }

                return ['status' => 'already applied'] + $prior;
            }

            $this->assertGroupShape($group);
            $categoryId = isset(self::CATEGORY_PREFIXES[$group['category_id'] ?? '']) ? $group['category_id'] : 'CAT-6';
            if (! $legacy->table('categories')->where('id', $categoryId)->exists()) {
                throw new LegacySourceImportException('The legacy category table is incomplete.', 503);
            }
            $rateIssue = $this->hasRateIssue($group)
                || ! in_array($group['unit'], self::UNITS, true)
                || ! $this->allRatesPositive($group['observations']);
            $title = (string) $group['title'];
            $description = (string) $group['description'];
            if ($title === '' || mb_strlen($title, 'UTF-8') > 120 || preg_match('/[\r\n]/', $title) === 1 || $description === '') {
                throw new LegacySourceImportException('The cleaned source item is invalid.', 409);
            }

            [$sources, $profiles] = $this->sourceProfiles($legacy, $sourcePlan, $group['observations']);
            for ($left = 0; $left < count($profiles); $left++) {
                for ($right = $left + 1; $right < count($profiles); $right++) {
                    if (! $this->technical->compatibility($profiles[$left], $profiles[$right])['compatible']) {
                        throw new LegacySourceImportException('Incoming group contains technically different specifications.', 409);
                    }
                }
            }

            $reviewRequired = (bool) ($group['review_required'] ?? false);
            $expectedItemId = $group['existing_item_id'] ?? null;
            $matching = $this->matchingItems($legacy, $categoryId, (string) $group['unit'], $profiles, $sources);
            if ($reviewRequired && ! is_string($expectedItemId)) {
                $matching = [];
            }
            if (is_string($expectedItemId)) {
                $matching = array_values(array_filter($matching, static fn (array $candidate): bool => $candidate['item']->id === $expectedItemId));
                if ($matching === []) {
                    throw new LegacySourceImportException('Staged canonical item changed or no longer matches; group held.', 409);
                }
            }
            if (count($matching) > 1 && ! is_string($expectedItemId)) {
                $reviewRequired = true;
                $group['review_flags'][] = 'Multiple possible canonical equivalents; retained as a separate technical review entry';
                $matching = [];
            }

            $existing = $matching[0]['item'] ?? null;
            if ($existing && is_array($group['expected_item'] ?? null)) {
                $this->assertExpectedItem($existing, $group['expected_item']);
            }

            $storageToken = (string) ($group['storage_token'] ?? '');
            if (preg_match('/^[A-Za-z0-9_-]{6,80}$/D', $storageToken) !== 1) {
                throw new LegacySourceImportException('The staged item identifier is invalid.', 409);
            }
            $itemId = (string) ($existing->id ?? 'ESI-'.$storageToken);
            $specId = (string) ($existing->spec_id ?? 'SP-'.$storageToken);
            if (! $existing && ($legacy->table('items')->where('id', $itemId)->exists()
                || $legacy->table('specifications')->where('id', $specId)->exists())) {
                throw new LegacySourceImportException('A reserved stable source-import identifier already exists.', 409);
            }

            $canonicalId = $existing ? $this->canonicalId($legacy, (string) $existing->id) : null;
            $historicRates = $legacy->table('history')->where('item_id', $canonicalId ?? $itemId)->where('rate', '>', 0)->pluck('rate')->map(static fn ($rate): float => (float) $rate)->all();
            $observationRates = array_values(array_filter(array_map(static fn (array $observation): ?float => is_numeric($observation['rate'] ?? null) ? (float) $observation['rate'] : null, $group['observations']), static fn (?float $rate): bool => $rate !== null));
            $historicalMax = $rateIssue
                ? ($existing?->historical_max === null ? null : (float) $existing->historical_max)
                : max([...$observationRates, ...$historicRates, (float) ($existing->historical_max ?? 0), (float) ($existing->rate ?? 0), 0.0]);
            $protected = $existing && ((bool) $existing->manual_lock || $existing->status === 'Approved');
            $protectedConflict = (bool) ($protected && collect($observationRates)->contains(static fn (float $rate): bool => $existing->rate === null || (float) $existing->rate !== $rate));
            $before = $existing ? (array) $existing : null;
            $after = $existing
                ? array_merge($before, [
                    'rate' => $protected || $rateIssue ? $existing->rate : $historicalMax,
                    'historical_max' => $historicalMax,
                ])
                : [
                    'id' => $itemId, 'category_id' => $categoryId, 'spec_id' => $specId,
                    'unit' => (string) ($group['unit'] ?: ''), 'rate' => $historicalMax,
                    'historical_max' => $historicalMax, 'manual_lock' => 0, 'status' => 'Review',
                    'condition_source' => (string) $group['observations'][0]['source_id'],
                ];

            $now = now()->toISOString();
            if ($existing) {
                $legacy->table('items')->where('id', $itemId)->update([
                    'rate' => $after['rate'], 'historical_max' => $after['historical_max'],
                ]);
            } else {
                $legacy->table('specifications')->insert([
                    'id' => $specId, 'description' => $title, 'details' => $description,
                ]);
                $legacy->table('items')->insert([
                    'id' => $itemId, 'category_id' => $categoryId, 'spec_id' => $specId,
                    'unit' => $after['unit'], 'rate' => $after['rate'], 'historical_max' => $after['historical_max'],
                    'manual_lock' => 0, 'status' => 'Review', 'condition_source' => $after['condition_source'],
                ]);
                $provenance = [
                    'source_id' => $after['condition_source'], 'sheet' => $group['observations'][0]['data']['sheet'] ?? '',
                    'rows' => array_values(array_map(static fn (array $observation): int => (int) ($observation['data']['row'] ?? 0), $group['observations'])),
                    'import_batch_id' => $groupPlan['batch_id'], 'review' => false,
                    'category_evidence' => $group['category_evidence'] ?? null,
                    'source_review_flags' => $group['review_flags'] ?? [], 'rate_issue' => $rateIssue,
                    'technical_issue' => $this->hasTechnicalIssue($group),
                ];
                $legacy->table('item_content')->insert([
                    'item_id' => $itemId, 'title' => $title, 'description' => $description,
                    'provenance' => $this->encode($provenance), 'version' => 'Source 2 import', 'updated' => $now,
                ]);
                $this->number($legacy, 'item', $itemId, self::CATEGORY_PREFIXES[$categoryId].'-');
                $this->number($legacy, 'spec', $specId, 'SP');
            }

            $historyIds = [];
            $sourceIds = [];
            foreach ($group['observations'] as $observation) {
                $observationData = $observation['data'];
                $sourceId = (string) $observation['source_id'];
                $source = $sources[$sourceId] ?? null;
                if (! is_array($source)) {
                    throw new LegacySourceImportException('Register source files before importing items.', 409);
                }
                $historyId = (string) $observation['id'];
                if ($legacy->table('history')->where('id', $historyId)->exists()) {
                    throw new LegacySourceImportException('A staged history record already exists outside this import checkpoint.', 409);
                }
                $historyData = array_merge($observationData, [
                    'id' => $historyId, 'item_id' => $itemId, 'source' => $sourceId,
                    'rate' => $observation['rate'] ?? null, 'cleaned_title' => $observation['title'],
                    'cleaned_specification' => $observation['description'],
                    'original_numeric_values' => [
                        'quantity' => $observationData['quantity'] ?? null,
                        'rate' => $observation['rate'] ?? null,
                        'amount' => $observationData['amount'] ?? null,
                    ],
                    'source_sha256' => $source['data']['sha256'], 'import_batch_id' => $groupPlan['batch_id'],
                    'source_number' => 2, 'rate_usable' => ! $rateIssue,
                    'source_review_flags' => $group['review_flags'] ?? [],
                ]);
                $legacy->table('history')->insert([
                    'id' => $historyId, 'item_id' => $itemId, 'source_id' => $sourceId,
                    'rate' => $rateIssue ? null : ($observation['rate'] ?? null), 'data' => $this->encode($historyData),
                ]);
                $historyIds[] = $historyId;
                $sourceIds[$sourceId] = true;
            }

            $sourceIdList = array_keys($sourceIds);
            $now = now()->toISOString();
            $checkpoint = [
                'batch_id' => $groupPlan['batch_id'], 'plan_sha256' => $groupPlan['plan_sha256'],
                'group_id' => $group['id'], 'kind' => $existing ? 'existing' : 'new',
                'item_id' => $itemId, 'spec_id' => $specId, 'actor' => $actor, 'protected' => (bool) $protected,
                'protected_conflict' => $protectedConflict,
                'before' => $before, 'after' => $after, 'history_ids' => $historyIds,
                'source_ids' => $sourceIdList, 'review_flags' => $group['review_flags'] ?? [],
                'rate_issue' => $rateIssue, 'created' => $now,
            ];
            $legacy->table('rate_events')->insert([
                'item_id' => $itemId, 'previous_rate' => $existing?->rate, 'new_rate' => $after['rate'],
                'action' => 'Source 2 historical import', 'actor' => $actor,
                'reason' => $this->encode(['batch_id' => $groupPlan['batch_id'], 'group_id' => $group['id'], 'protected' => (bool) $protected]),
                'created' => $now,
            ]);
            $this->writeCheckpoint($legacy, $checkpointId, $checkpoint, $now);

            return ['status' => 'applied'] + $checkpoint;
        }, 3);
    }

    private function assertSchema(): void
    {
        foreach (['imports', 'categories', 'sources', 'items', 'specifications', 'item_content', 'item_merges', 'history', 'rate_events', 'record_numbers', 'number_counters'] as $table) {
            if (! Schema::connection('legacy')->hasTable($table)) {
                throw new LegacySourceImportException('The configured legacy database does not contain the source-import schema.', 503);
            }
        }
    }

    /** @return array<string,mixed> */
    private function mainProgress(Connection $legacy, array $plan): array
    {
        $prefix = $plan['batch_id'].':';
        $records = $legacy->table('imports')->where('id', 'like', $prefix.'%')->get(['id', 'details']);
        $groupRecords = [];
        $sourceCount = 0;
        $sourceIds = array_fill_keys(array_column($plan['sources'], 'id'), true);
        $groupIds = array_fill_keys(array_column($plan['groups'], 'id'), true);
        foreach ($records as $record) {
            if (str_starts_with((string) $record->id, $prefix.'group:')) {
                $groupId = substr((string) $record->id, strlen($prefix.'group:'));
                $details = $this->decodeObject((string) $record->details);
                if (isset($groupIds[$groupId]) && ($details['plan_sha256'] ?? null) === $plan['plan_sha256']) {
                    $groupRecords[] = $details;
                }
            } elseif (str_starts_with((string) $record->id, $prefix.'source:')) {
                $sourceId = substr((string) $record->id, strlen($prefix.'source:'));
                $details = $this->decodeObject((string) $record->details);
                if (isset($sourceIds[$sourceId]) && ($details['plan_sha256'] ?? null) === $plan['plan_sha256']) {
                    $sourceCount++;
                }
            }
        }

        return [
            'batch_id' => $plan['batch_id'], 'plan_sha256' => $plan['plan_sha256'],
            'sources_registered' => $sourceCount, 'source_total' => count($plan['sources']),
            'groups_applied' => count($groupRecords), 'group_total' => count($plan['groups']),
            'new_items' => count(array_filter($groupRecords, static fn (array $group): bool => ($group['kind'] ?? null) === 'new')),
            'existing_matches' => count(array_filter($groupRecords, static fn (array $group): bool => ($group['kind'] ?? null) === 'existing')),
            'history_observations' => array_sum(array_map(static fn (array $group): int => count($group['history_ids'] ?? []), $groupRecords)),
            'rate_updates' => count(array_filter($groupRecords, static fn (array $group): bool => isset($group['before']) && ($group['before']['rate'] ?? null) !== ($group['after']['rate'] ?? null))),
            'protected_rates' => count(array_filter($groupRecords, static fn (array $group): bool => (bool) ($group['protected'] ?? false))),
            'held_groups' => count($plan['held']),
            'complete' => count($groupRecords) === count($plan['groups']) && $sourceCount === count($plan['sources']),
            'groups' => $groupRecords,
        ];
    }

    /** @return array<string,mixed> */
    private function supplementProgress(Connection $legacy, array $plan): array
    {
        $prefix = $plan['batch_id'].':';
        $records = $legacy->table('imports')->where('id', 'like', $prefix.'%')->get(['id', 'details']);
        $groups = [];
        $evidenceRecorded = false;
        foreach ($records as $record) {
            if ((string) $record->id === $prefix.'evidence') {
                $evidenceRecorded = ($this->decodeObject((string) $record->details)['plan_sha256'] ?? null) === $plan['plan_sha256'];
            } elseif (str_starts_with((string) $record->id, $prefix.'group:')) {
                $groupId = substr((string) $record->id, strlen($prefix.'group:'));
                $details = $this->decodeObject((string) $record->details);
                if (in_array($groupId, array_column($plan['groups'], 'id'), true)
                    && ($details['plan_sha256'] ?? null) === $plan['plan_sha256']) {
                    $groups[] = $details;
                }
            }
        }

        return [
            'batch_id' => $plan['batch_id'], 'plan_sha256' => $plan['plan_sha256'],
            'groups_applied' => count($groups), 'group_total' => count($plan['groups']),
            'evidence_recorded' => $evidenceRecorded,
            'complete' => count($groups) === count($plan['groups']) && $evidenceRecorded,
            'groups' => $groups,
        ];
    }

    /** @param array<string,mixed> $sourcePlan @param array<string,mixed> $input @return array<string,mixed> */
    private function recordSupplementEvidence(Connection $legacy, array $supplementPlan, array $sourcePlan, string $actor): array
    {
        $this->requireMainImportComplete($legacy, $sourcePlan);
        $id = $supplementPlan['batch_id'].':evidence';

        return $legacy->transaction(function () use ($legacy, $supplementPlan, $actor, $id): array {
            if ($this->checkpoint($legacy, $id, true)) {
                return ['status' => 'already applied'];
            }
            $sourceIds = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['source_id'], $supplementPlan['evidence'])));
            $sources = $legacy->table('sources')->whereIn('id', $sourceIds)->get(['id', 'data'])->keyBy('id');
            foreach ($supplementPlan['evidence'] as $evidence) {
                $source = $sources->get($evidence['source_id']);
                $sourceData = $source ? $this->decodeObject((string) $source->data) : [];
                if (($sourceData['sha256'] ?? null) !== ($evidence['source_sha256'] ?? null)) {
                    throw new LegacySourceImportException('Supplement source identity or hash changed.', 409);
                }
            }

            $details = [
                'parent_batch_id' => $supplementPlan['parent_batch_id'], 'plan_sha256' => $supplementPlan['plan_sha256'],
                'actor' => $actor, 'evidence' => $supplementPlan['evidence'],
                'cost_analysis_candidates' => $supplementPlan['cost_analysis_candidates'],
                'source_notes' => 'Raw measurement, approved-make, summary and headerless worksheet evidence retained; no consumption or cost model invented.',
            ];
            $this->writeCheckpoint($legacy, $id, $details);

            return ['status' => 'recorded'];
        }, 3);
    }

    private function requireMainImportComplete(Connection $legacy, array $sourcePlan): void
    {
        if (! $this->mainProgress($legacy, $sourcePlan)['complete']) {
            throw new LegacySourceImportException('Complete the parent Source 2 import first.', 409);
        }
    }

    /** @param array<string,mixed> $sourcePlan @param array<string,mixed> $group @return array{0:array,1:array} */
    private function sourceProfiles(Connection $legacy, array $sourcePlan, array $observations): array
    {
        $planSources = [];
        foreach ($sourcePlan['sources'] as $source) {
            $planSources[$source['id']] = $source;
        }
        $ids = array_values(array_unique(array_map(static fn (array $observation): string => (string) $observation['source_id'], $observations)));
        $registered = $legacy->table('sources')->whereIn('id', $ids)->lockForUpdate()->get(['id', 'data'])->keyBy('id');
        $sourceData = [];
        foreach ($ids as $id) {
            $planSource = $planSources[$id] ?? null;
            $record = $registered->get($id);
            if (! is_array($planSource) || ! $record) {
                throw new LegacySourceImportException('Register source files before importing items.', 409);
            }
            $data = $this->decodeObject((string) $record->data);
            $expectedHash = (string) ($planSource['data']['sha256'] ?? '');
            if ($expectedHash === '' || ! isset($data['sha256']) || ! hash_equals(strtolower($expectedHash), strtolower((string) $data['sha256']))) {
                throw new LegacySourceImportException('Source metadata changed after registration.', 409);
            }
            $sourceData[$id] = ['id' => $id, 'data' => $data];
        }

        $profiles = [];
        foreach ($observations as $observation) {
            $id = (string) $observation['source_id'];
            $source = $planSources[$id] ?? null;
            $sheet = (string) ($observation['data']['sheet'] ?? '');
            $conditions = $source ? $this->sourceConditions($source, $sheet) : '';
            $profiles[] = $this->technical->analyze((string) $observation['title'], (string) $observation['description'], $conditions);
        }

        return [$sourceData, $profiles];
    }

    private function sourceConditions(array $source, string $sheet): string
    {
        $data = $source['data'] ?? [];
        if (is_string($data['conditions'] ?? null)) {
            return $data['conditions'];
        }
        $key = (string) $source['id'].'|'.$sheet;
        $rows = $data['conditions_by_sheet'][$key] ?? [];
        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            foreach (is_array($row['cells'] ?? null) ? $row['cells'] : [] as $cell) {
                if (is_string($cell)) {
                    $lines[] = $cell;
                }
            }
        }

        return implode("\n", $lines);
    }

    /** @param list<array<string,mixed>> $profiles @return list<array{item:object,profile:array}> */
    private function matchingItems(Connection $legacy, string $categoryId, string $unit, array $profiles, array $sources): array
    {
        if ($profiles === []) {
            return [];
        }
        $items = $legacy->table('items as i')
            ->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->leftJoin('sources as so', 'so.id', '=', 'i.condition_source')
            ->where('i.category_id', $categoryId)->where('i.unit', $unit)
            ->where('i.status', '<>', 'Deleted')
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('item_merges as m')->whereColumn('m.duplicate_id', 'i.id'))
            ->select([
                'i.*', 's.description as source_description', 's.details as source_specification',
                'ic.provenance as content_provenance', 'so.data as source_data',
            ])
            ->selectRaw('COALESCE(ic.title,s.description) AS description')
            ->selectRaw('COALESCE(ic.description,s.details) AS specification')
            ->orderBy('i.id')->lockForUpdate()->get();
        $merges = $legacy->table('item_merges')->get(['duplicate_id', 'canonical_id'])->mapWithKeys(static fn (object $row): array => [(string) $row->duplicate_id => (string) $row->canonical_id])->all();
        $matches = [];
        foreach ($items as $item) {
            $conditions = $this->itemConditions($item, $sources);
            $candidateProfile = $this->technical->analyze((string) $item->description, (string) $item->specification, $conditions);
            if (! $this->allProfilesMatch($profiles, $candidateProfile)) {
                continue;
            }
            $canonical = $this->canonicalFromMap((string) $item->id, $merges);
            foreach ($legacy->table('items as i')
                ->join('specifications as s', 's.id', '=', 'i.spec_id')
                ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
                ->leftJoin('sources as so', 'so.id', '=', 'i.condition_source')
                ->where('i.id', $canonical)
                ->select(['i.*', 's.description as source_description', 's.details as source_specification', 'ic.provenance as content_provenance', 'so.data as source_data'])
                ->selectRaw('COALESCE(ic.title,s.description) AS description')
                ->selectRaw('COALESCE(ic.description,s.details) AS specification')
                ->lockForUpdate()->get() as $canonicalItem) {
                $familyCompatible = true;
                foreach ($merges as $duplicate => $canonicalId) {
                    if ($this->canonicalFromMap($duplicate, $merges) !== $canonical) {
                        continue;
                    }
                    $member = $legacy->table('items as i')
                        ->join('specifications as s', 's.id', '=', 'i.spec_id')
                        ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
                        ->leftJoin('sources as so', 'so.id', '=', 'i.condition_source')
                        ->where('i.id', $duplicate)->where('i.unit', $unit)
                        ->select(['i.*', 's.description as source_description', 's.details as source_specification', 'ic.provenance as content_provenance', 'so.data as source_data'])
                        ->selectRaw('COALESCE(ic.title,s.description) AS description')
                        ->selectRaw('COALESCE(ic.description,s.details) AS specification')->first();
                    if (! $member || ! $this->allProfilesMatch($profiles, $this->technical->analyze((string) $member->description, (string) $member->specification, $this->itemConditions($member, $sources)))) {
                        $familyCompatible = false;
                        break;
                    }
                }
                if ($familyCompatible) {
                    $matches[$canonical] = ['item' => $canonicalItem, 'profile' => $candidateProfile];
                }
            }
        }

        return array_values($matches);
    }

    private function itemConditions(object $item, array $sources): string
    {
        $sourceId = (string) ($item->condition_source ?? '');
        $source = $sources[$sourceId] ?? null;
        if (! $source) {
            $data = $this->decodeObject((string) ($item->source_data ?? '{}'));
            if (is_string($data['conditions'] ?? null)) {
                return $data['conditions'];
            }

            return '';
        }
        $provenance = $this->decodeObject((string) ($item->content_provenance ?? '{}'));

        return $this->sourceConditions($source, (string) ($provenance['sheet'] ?? ''));
    }

    private function allProfilesMatch(array $profiles, array $candidate): bool
    {
        foreach ($profiles as $profile) {
            if (! $this->technical->compatibility($profile, $candidate)['compatible']) {
                return false;
            }
        }

        return true;
    }

    private function canonicalId(Connection $legacy, string $id): string
    {
        $seen = [];
        for ($index = 0; $index < 8; $index++) {
            if (isset($seen[$id])) {
                throw new LegacySourceImportException('A cyclic item merge prevents source matching.', 409);
            }
            $seen[$id] = true;
            $canonical = $legacy->table('item_merges')->where('duplicate_id', $id)->value('canonical_id');
            if (! is_string($canonical) || $canonical === '') {
                return $id;
            }
            $id = $canonical;
        }

        throw new LegacySourceImportException('The item merge chain exceeds the supported depth.', 409);
    }

    private function canonicalFromMap(string $id, array $merges): string
    {
        $seen = [];
        for ($index = 0; $index < 8 && isset($merges[$id]); $index++) {
            if (isset($seen[$id])) {
                throw new LegacySourceImportException('A cyclic item merge prevents source matching.', 409);
            }
            $seen[$id] = true;
            $id = $merges[$id];
        }
        if (isset($merges[$id])) {
            throw new LegacySourceImportException('The item merge chain exceeds the supported depth.', 409);
        }

        return $id;
    }

    private function assertExpectedItem(object $item, array $expected): void
    {
        foreach (['category_id', 'spec_id', 'unit', 'status', 'condition_source'] as $field) {
            if (($item->{$field} ?? null) !== ($expected[$field] ?? null)) {
                throw new LegacySourceImportException('Existing manual/category decision changed since staging; group held.', 409);
            }
        }
        if ((bool) $item->manual_lock !== (bool) ($expected['manual_lock'] ?? false)
            || ($item->rate === null) !== (($expected['rate'] ?? null) === null)
            || ($item->rate !== null && (float) $item->rate !== (float) $expected['rate'])
            || ($item->historical_max === null) !== (($expected['historical_max'] ?? null) === null)
            || ($item->historical_max !== null && (float) $item->historical_max !== (float) $expected['historical_max'])) {
            throw new LegacySourceImportException('Existing rate changed since staging; group held.', 409);
        }
    }

    private function number(Connection $legacy, string $kind, string $id, string $prefix): string
    {
        $existing = $legacy->table('record_numbers')->where('kind', $kind)->where('entity_id', $id)->value('label');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }
        $legacy->table('number_counters')->insertOrIgnore(['scope' => $prefix, 'value' => 0]);
        $counter = $legacy->table('number_counters')->where('scope', $prefix)->lockForUpdate()->first();
        if (! $counter) {
            throw new LegacySourceImportException('The legacy numbering counter is unavailable.', 503);
        }
        $sequence = (int) $counter->value + 1;
        $legacy->table('number_counters')->where('scope', $prefix)->update(['value' => $sequence]);
        $label = $prefix.$sequence;
        $legacy->table('record_numbers')->insert([
            'kind' => $kind, 'entity_id' => $id, 'scope' => $prefix,
            'sequence' => $sequence, 'label' => $label,
        ]);

        return $label;
    }

    private function chunkAlreadyApplied(Connection $legacy, array $sourcePlan, array $rows, string $action, int $index, int $count): bool
    {
        $ids = [];
        for ($step = $index; $step < $index + $count; $step++) {
            $kind = $action === 'sources' ? 'source' : 'group';
            $ids[] = $sourcePlan['batch_id'].':'.$kind.':'.$rows[$step]['id'];
        }
        $records = $legacy->table('imports')->whereIn('id', $ids)->get(['id', 'details'])->keyBy('id');
        if ($records->count() !== count($ids)) {
            return false;
        }
        foreach ($ids as $id) {
            if (($this->decodeObject((string) $records->get($id)->details)['plan_sha256'] ?? null) !== $sourcePlan['plan_sha256']) {
                return false;
            }
        }

        return true;
    }

    private function hasRateIssue(array $group): bool
    {
        foreach ($group['review_flags'] ?? [] as $flag) {
            if (preg_match('/rate|tax|selling|amount|supplier|components|billing unit/i', (string) $flag) === 1) {
                return true;
            }
        }

        return false;
    }

    private function hasTechnicalIssue(array $group): bool
    {
        foreach ($group['review_flags'] ?? [] as $flag) {
            if (preg_match('/rate|tax|selling|amount|supplier|components/i', (string) $flag) !== 1) {
                return true;
            }
        }

        return ($group['classification'] ?? null) === 'Technical match requires review';
    }

    private function allRatesPositive(array $observations): bool
    {
        foreach ($observations as $observation) {
            if (! is_numeric($observation['rate'] ?? null) || (float) $observation['rate'] <= 0 || ! is_finite((float) $observation['rate'])) {
                return false;
            }
        }

        return true;
    }

    private function assertGroupShape(array $group): void
    {
        if (! is_string($group['title'] ?? null) || ! is_string($group['description'] ?? null)
            || ! is_string($group['unit'] ?? null) || ! is_array($group['observations'] ?? null)
            || $group['observations'] === []) {
            throw new LegacySourceImportException('The staged source group is invalid.', 409);
        }
        foreach ($group['observations'] as $observation) {
            if (! is_array($observation) || ! is_string($observation['id'] ?? null)
                || ! is_string($observation['source_id'] ?? null) || ! is_array($observation['data'] ?? null)) {
                throw new LegacySourceImportException('The staged source observation is invalid.', 409);
            }
        }
    }

    private function connection(): Connection
    {
        return DB::connection('legacy');
    }

    private function checkpoint(Connection $legacy, string $id, bool $lock = false): ?array
    {
        $query = $legacy->table('imports')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first(['details']);
        if (! $row) {
            return null;
        }

        return $this->decodeObject((string) $row->details);
    }

    private function writeCheckpoint(Connection $legacy, string $id, array $details, ?string $created = null): void
    {
        $legacy->table('imports')->insert([
            'id' => $id, 'created' => $created ?? now()->toISOString(), 'details' => $this->encode($details),
        ]);
    }

    private function decodeObject(string $json): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LegacySourceImportException('An existing import checkpoint or source record is invalid.', 409);
        }
        if (! is_array($decoded)) {
            return [];
        }

        return $decoded;
    }

    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RuntimeException('The source-import checkpoint could not be encoded.', previous: $exception);
        }
    }
}
