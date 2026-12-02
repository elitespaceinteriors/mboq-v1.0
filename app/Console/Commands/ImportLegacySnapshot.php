<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

class ImportLegacySnapshot extends Command
{
    protected $signature = 'legacy:import-snapshot {file : Path to the verified JSON recovery snapshot} {--source-sha256= : Expected SHA-256 of the source file}';

    protected $description = 'Import a verified legacy recovery snapshot into the append-only legacy row store';

    public function handle(): int
    {
        $file = $this->argument('file');
        $expectedHash = strtolower((string) $this->option('source-sha256'));

        if (! preg_match('/^[a-f0-9]{64}$/', $expectedHash)) {
            $this->error('Provide the expected 64-character SHA-256 using --source-sha256.');

            return self::FAILURE;
        }

        if (! is_file($file) || ! is_readable($file)) {
            $this->error('The recovery snapshot is not a readable file.');

            return self::FAILURE;
        }

        if (! hash_equals($expectedHash, hash_file('sha256', $file))) {
            $this->error('The recovery snapshot SHA-256 does not match the expected value.');

            return self::FAILURE;
        }

        try {
            $snapshot = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException|\ValueError $exception) {
            $this->error('The recovery snapshot is not valid JSON.');

            return self::FAILURE;
        }

        if (! is_array($snapshot) || ! is_array($snapshot['tables'] ?? null)) {
            $this->error('The recovery snapshot does not contain a tables map.');

            return self::FAILURE;
        }

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            $this->error('Legacy snapshot import is supported only on MySQL, MariaDB, or SQLite test fixtures.');

            return self::FAILURE;
        }

        if (! DB::getSchemaBuilder()->hasTable('legacy_import_rows')) {
            $this->error('Run the additive legacy import storage migration before importing.');

            return self::FAILURE;
        }

        $sourceHash = strtoupper($expectedHash);
        $sourceName = basename($file);
        $importedRows = 0;
        $sourceTables = count($snapshot['tables']);

        DB::transaction(function () use ($snapshot, $sourceName, $sourceHash, &$importedRows, &$sourceTables): void {
            foreach ($snapshot['tables'] as $tableName => $rows) {
                if (! is_string($tableName) || ! is_array($rows)) {
                    throw new RuntimeException('The recovery snapshot contains an invalid table entry.');
                }

                if ($rows === []) {
                    continue;
                }

                if (! array_is_list($rows)) {
                    throw new RuntimeException('The recovery snapshot contains a non-list row collection.');
                }

                // The original importer used 25-row batches; preserve this
                // limit so large JSON payloads stay below local MySQL packet caps.
                foreach (array_chunk($rows, 25, true) as $batch) {
                    $records = [];

                    foreach ($batch as $rowIndex => $row) {
                        if (! is_int($rowIndex) || ! is_array($row)) {
                            throw new RuntimeException('The recovery snapshot contains a malformed row.');
                        }

                        $records[] = [
                            'source_name' => $sourceName,
                            'source_sha256' => $sourceHash,
                            'legacy_table_name' => $tableName,
                            'row_index' => $rowIndex,
                            'payload' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ];
                    }

                    DB::table('legacy_import_rows')->insertOrIgnore($records);
                    $importedRows += count($records);
                }
            }
        });

        $storedRows = DB::table('legacy_import_rows')->where('source_sha256', $sourceHash)->count();
        $storedTables = DB::table('legacy_import_rows')
            ->where('source_sha256', $sourceHash)
            ->selectRaw('COUNT(DISTINCT legacy_table_name) AS aggregate')
            ->value('aggregate');

        $this->info(json_encode([
            'ok' => true,
            'sourceSha256' => $sourceHash,
            'sourceTableCount' => $sourceTables,
            'importedRowsAttempted' => $importedRows,
            'storedTableCount' => $storedTables,
            'storedRowCount' => $storedRows,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
