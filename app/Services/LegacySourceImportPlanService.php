<?php

namespace App\Services;

use JsonException;
use RuntimeException;

final class LegacySourceImportPlanService
{
    private ?array $cachedPlan = null;

    /** @return array{sourcePlan:array,supplementPlan:array} */
    public function load(): array
    {
        if ($this->cachedPlan !== null) {
            return $this->cachedPlan;
        }

        $configuredPath = config('hub.source_import.plan_path');
        if (! is_string($configuredPath) || trim($configuredPath) === '') {
            throw new RuntimeException('The source-import plan is not configured.');
        }

        $path = $this->absolutePath($configuredPath);
        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            throw new RuntimeException('The source-import plan is unavailable.');
        }

        $expectedFileHash = strtolower((string) config('hub.source_import.plan_file_sha256'));
        if (preg_match('/^[a-f0-9]{64}$/D', $expectedFileHash) !== 1
            || ! hash_equals($expectedFileHash, hash('sha256', $contents))) {
            throw new RuntimeException('The source-import plan failed its integrity check.');
        }

        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The source-import plan is invalid.', previous: $exception);
        }

        $sourcePlan = $payload['sourcePlan'] ?? null;
        $supplementPlan = $payload['supplementPlan'] ?? null;
        $expectedPlanHash = strtolower((string) config('hub.source_import.plan_sha256'));
        $expectedSupplementHash = strtolower((string) config('hub.source_import.supplement_sha256'));

        if (! is_array($sourcePlan) || ! is_array($supplementPlan)
            || ! is_string($sourcePlan['batch_id'] ?? null)
            || ! is_string($sourcePlan['plan_sha256'] ?? null)
            || ! hash_equals($expectedPlanHash, strtolower($sourcePlan['plan_sha256']))
            || ! is_string($supplementPlan['plan_sha256'] ?? null)
            || ! hash_equals($expectedSupplementHash, strtolower($supplementPlan['plan_sha256']))
            || ($supplementPlan['parent_batch_id'] ?? null) !== $sourcePlan['batch_id']
            || ($supplementPlan['parent_plan_sha256'] ?? null) !== $sourcePlan['plan_sha256']
            || ! array_is_list($sourcePlan['sources'] ?? null)
            || ! array_is_list($sourcePlan['groups'] ?? null)
            || ! array_is_list($supplementPlan['groups'] ?? null)
            || ! array_is_list($supplementPlan['evidence'] ?? null)) {
            throw new RuntimeException('The source-import plan does not match its configured version.');
        }

        return $this->cachedPlan = ['sourcePlan' => $sourcePlan, 'supplementPlan' => $supplementPlan];
    }

    private function absolutePath(string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }
}
