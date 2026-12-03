<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;
use RuntimeException;

final class CopyLegacyMarketingData extends Command
{
    protected $signature = 'marketing:copy-legacy-data {--source=legacy} {--target=marketing}';

    protected $description = 'Copy historical marketing tables into an empty Laravel marketing database and verify row digests.';

    public function handle(): int
    {
        $sourceName = (string) $this->option('source');
        $targetName = (string) $this->option('target');
        if ($sourceName === $targetName) {
            $this->error('Source and target connections must be different.');

            return self::FAILURE;
        }

        $contract = json_decode((string) file_get_contents(database_path('schema/marketing.json')), true, flags: JSON_THROW_ON_ERROR);
        $source = DB::connection($sourceName);
        $target = DB::connection($targetName);

        try {
            $this->assertContract($contract, $source, $target, $sourceName, $targetName);
            $targetCounts = [];
            foreach ($contract['tables'] as $table) {
                $targetCounts[$table['name']] = $target->table($table['name'])->count();
            }
            if (array_sum($targetCounts) !== 0) {
                throw new RuntimeException('Target marketing tables are not empty; no rows were copied or changed.');
            }

            $results = [];
            $target->transaction(function () use ($contract, $source, $target, &$results): void {
                foreach ($contract['tables'] as $table) {
                    $name = $table['name'];
                    $columns = array_column($table['columns'], 'name');
                    $primary = [];
                    foreach ($table['columns'] as $column) {
                        if ($column['primaryOrder'] > 0) {
                            $primary[$column['primaryOrder']] = $column['name'];
                        }
                    }
                    ksort($primary);

                    $sourceHash = hash_init('sha256');
                    $targetHash = null;
                    $count = 0;
                    $batch = [];
                    $query = $source->table($name)->select($columns);
                    foreach ($primary as $key) {
                        $query->orderBy($key);
                    }
                    foreach ($query->cursor() as $row) {
                        $values = [];
                        foreach ($columns as $column) {
                            $value = $row->{$column};
                            $values[$column] = $value === null ? null : (string) $value;
                        }
                        $this->updateDigest($sourceHash, $values);
                        $batch[] = (array) $row;
                        $count++;
                        if (count($batch) === 250) {
                            $target->table($name)->insert($batch);
                            $batch = [];
                        }
                    }
                    if ($batch !== []) {
                        $target->table($name)->insert($batch);
                    }

                    $targetHash = hash_init('sha256');
                    $targetQuery = $target->table($name)->select($columns);
                    foreach ($primary as $key) {
                        $targetQuery->orderBy($key);
                    }
                    foreach ($targetQuery->cursor() as $row) {
                        $values = [];
                        foreach ($columns as $column) {
                            $value = $row->{$column};
                            $values[$column] = $value === null ? null : (string) $value;
                        }
                        $this->updateDigest($targetHash, $values);
                    }

                    $sourceDigest = hash_final($sourceHash);
                    $targetDigest = hash_final($targetHash);
                    $targetCount = $target->table($name)->count();
                    if ($targetCount !== $count || ! hash_equals($sourceDigest, $targetDigest)) {
                        throw new RuntimeException('Row verification failed for '.$name.'; the destination transaction will be rolled back.');
                    }
                    $results[$name] = ['rows' => $count, 'sha256' => $sourceDigest];
                }
            });

            $this->line(json_encode([
                'source' => $sourceName,
                'target' => $targetName,
                'tables' => count($results),
                'rows' => array_sum(array_column($results, 'rows')),
                'verified' => $results,
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @param array<string, mixed> $contract */
    private function assertContract(array $contract, ConnectionInterface $source, ConnectionInterface $target, string $sourceName, string $targetName): void
    {
        if (count($contract['tables'] ?? []) !== 23) {
            throw new RuntimeException('The marketing contract must include all 23 historical tables.');
        }

        foreach ($contract['tables'] as $table) {
            foreach ([[$sourceName, $source], [$targetName, $target]] as [$connectionName, $connection]) {
                $schema = Schema::connection($connectionName);
                if (! $schema->hasTable($table['name']) || ! $schema->hasColumns($table['name'], array_column($table['columns'], 'name'))) {
                    throw new RuntimeException('Missing or incompatible marketing table '.$table['name'].' on '.$connectionName.'.');
                }
            }
        }
    }

    /** @param resource $context
     * @param  array<string, string|null>  $values
     *
     * @throws JsonException
     */
    private function updateDigest($context, array $values): void
    {
        hash_update($context, json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        hash_update($context, "\n");
    }
}
