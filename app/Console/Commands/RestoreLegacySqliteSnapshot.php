<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class RestoreLegacySqliteSnapshot extends Command
{
    protected $signature = 'legacy:restore-sqlite {file : Read-only historical SQLite snapshot} {--source-sha256= : Required SHA-256 of the SQLite file} {--database= : New local target schema, defaults to DB_LEGACY_DATABASE} {--dry-run : Validate schema conversion without connecting to or creating a target database} {--resume : Resume a prior interrupted restore only when its schema matches this converter}';

    protected $description = 'Restore the historical SQLite schema and data into an empty local MySQL-family compatibility database';

    private const TEXT_INDEX_BYTES = 768;

    public function handle(): int
    {
        try {
            return $this->restore();
        } catch (Throwable $error) {
            $location = app()->environment(['local', 'testing'])
                ? ' ('.basename($error->getFile()).':'.$error->getLine().')'
                : '';
            $this->error($error->getMessage().$location);

            return self::FAILURE;
        }
    }

    private function restore(): int
    {
        $file = $this->resolveFile((string) $this->argument('file'));
        $expectedHash = strtolower((string) $this->option('source-sha256'));
        $targetDatabase = (string) ($this->option('database') ?: config('database.connections.legacy.database'));

        if (! preg_match('/^[a-f0-9]{64}$/', $expectedHash)) {
            throw new RuntimeException('Provide the exact SQLite SHA-256 using --source-sha256.');
        }

        if (! hash_equals($expectedHash, hash_file('sha256', $file))) {
            throw new RuntimeException('The SQLite source SHA-256 did not match; no target database was changed.');
        }

        if (! in_array(app()->environment(), ['local', 'testing'], true)) {
            throw new RuntimeException('This restore command is restricted to local or test environments.');
        }

        if (! preg_match('/^elite_dashboard_legacy_[a-z0-9_]{1,36}$/', $targetDatabase)) {
            throw new RuntimeException('The target must be a new local schema named elite_dashboard_legacy_<suffix>.');
        }

        $connection = config('database.connections.legacy', []);
        $driver = $connection['driver'] ?? null;
        $host = strtolower((string) ($connection['host'] ?? ''));
        $port = (string) ($connection['port'] ?? '3306');
        $socket = (string) ($connection['unix_socket'] ?? '');

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('The legacy connection must select Laravel mysql or mariadb.');
        }

        if (! in_array($host, ['localhost', '127.0.0.1', '::1'], true) && $socket === '') {
            throw new RuntimeException('The restore target must use a local MySQL-family server.');
        }

        if (filled($connection['url'] ?? null)) {
            throw new RuntimeException('Use DB_LEGACY_HOST/PORT for this local-only restore; DB_LEGACY_URL is not accepted.');
        }

        $primary = config('database.connections.'.config('database.default'), []);
        if (($primary['database'] ?? null) === $targetDatabase) {
            throw new RuntimeException('The legacy restore target must be separate from the active Laravel application database.');
        }

        $source = $this->openSqliteReadOnly($file);
        $this->assertSourceIntegrity($source);
        $tables = $this->readTableMetadata($source);
        $this->assertSupportedSchema($tables);

        if ($this->option('dry-run')) {
            foreach ($tables as $table) {
                $this->createTableSql($table);
                foreach ($table['foreign_keys'] as $foreignKey) {
                    $this->foreignKeyAction($foreignKey['on_update']);
                    $this->foreignKeyAction($foreignKey['on_delete']);
                }
            }
            $this->info('Legacy SQLite restore preflight passed.');
            $this->line(json_encode([
                'sourceSha256' => strtoupper($expectedHash),
                'tables' => count($tables),
                'rows' => array_sum(array_map(fn (array $table): int => (int) $source->query('SELECT COUNT(*) FROM '.$this->quote($table['name']))->fetchColumn(), $tables)),
                'foreignKeys' => array_sum(array_map(static fn (array $table): int => count($table['foreign_keys']), $tables)),
                'indexes' => array_sum(array_map(static fn (array $table): int => count($table['indexes']), $tables)),
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $admin = $this->openMysql($connection, null);
        if ($this->option('resume')) {
            $this->assertResumableDatabase($admin, $targetDatabase, $tables, $source);
        } else {
            $this->createEmptyDatabase($admin, $targetDatabase);
        }
        $target = $this->openMysql($connection, $targetDatabase);
        $target->exec('SET SESSION foreign_key_checks = 0');

        if (! $this->option('resume')) {
            foreach ($tables as $table) {
                $target->exec($this->createTableSql($table));
            }
        }

        $copiedRows = 0;
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table['name']] = $this->copyTableRows($source, $target, $table, (bool) $this->option('resume'));
            $copiedRows += $counts[$table['name']];
        }

        foreach ($tables as $table) {
            foreach ($table['indexes'] as $index) {
                if ($index['origin'] !== 'c') {
                    continue;
                }

                $unique = $index['unique'] ? 'UNIQUE ' : '';
                $indexName = $index['origin'] === 'u'
                    ? $this->shortName('uq_'.$table['name'].'_'.$index['seq'])
                    : $index['name'];
                $columns = $this->indexColumnSql($index);
                if (! $this->indexExists($target, $table['name'], $indexName)) {
                    $target->exec('CREATE '.$unique.'INDEX '.$this->quote($indexName).' ON '.$this->quote($table['name']).' ('.$columns.')');
                }
            }
        }

        foreach ($tables as $table) {
            foreach ($table['foreign_keys'] as $foreignKey) {
                $columns = array_map(fn (array $part): string => $this->quote($part['from']), $foreignKey['parts']);
                $references = array_map(fn (array $part): string => $this->quote($part['to']), $foreignKey['parts']);
                $name = $this->shortName('fk_'.substr(hash('sha256', $table['name'].':'.$foreignKey['id']), 0, 24));
                $sql = 'ALTER TABLE '.$this->quote($table['name'])
                    .' ADD CONSTRAINT '.$this->quote($name)
                    .' FOREIGN KEY ('.implode(', ', $columns).')'
                    .' REFERENCES '.$this->quote($foreignKey['table']).' ('.implode(', ', $references).')'
                    .' ON UPDATE '.$this->foreignKeyAction($foreignKey['on_update'])
                    .' ON DELETE '.$this->foreignKeyAction($foreignKey['on_delete']);
                if (! $this->foreignKeyExists($target, $table['name'], $name)) {
                    $target->exec($sql);
                }
            }
        }

        $target->exec('SET SESSION foreign_key_checks = 1');
        $sequenceCount = $this->restoreSequences($source, $target);
        $this->assertTargetCounts($target, $counts);
        $this->assertTableDataMatches($source, $target, $tables);

        $this->info('Legacy SQLite restore completed.');
        $this->line(json_encode([
            'database' => $targetDatabase,
            'sourceSha256' => strtoupper($expectedHash),
            'tablesRestored' => count($tables),
            'rowsRestored' => $copiedRows,
            'foreignKeyConstraints' => array_sum(array_map(static fn (array $table): int => count($table['foreign_keys']), $tables)),
            'indexesRestored' => array_sum(array_map(static fn (array $table): int => count($table['indexes']), $tables)),
            'autoIncrementSequencesRestored' => $sequenceCount,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function resolveFile(string $file): string
    {
        $path = str_starts_with($file, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $file)
            ? $file
            : base_path($file);
        $resolved = realpath($path);

        if ($resolved === false || ! is_file($resolved) || ! is_readable($resolved)) {
            throw new RuntimeException('The historical SQLite file is not readable.');
        }

        return $resolved;
    }

    private function openSqliteReadOnly(string $file): PDO
    {
        $path = str_replace(['?', '#'], ['%3f', '%23'], str_replace('\\', '/', $file));
        $pdo = new PDO('sqlite:file:'.$path.'?mode=ro', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA query_only = ON');

        return $pdo;
    }

    private function assertSourceIntegrity(PDO $source): void
    {
        if ($source->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('SQLite integrity check failed; no target database was changed.');
        }

        foreach ($source->query('PRAGMA foreign_key_check') as $_) {
            throw new RuntimeException('The SQLite snapshot has foreign-key violations; no target database was changed.');
        }

        $unsupportedObjects = (int) $source->query("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('view','trigger')")->fetchColumn();
        if ($unsupportedObjects !== 0) {
            throw new RuntimeException('Views or triggers were found; restore was stopped rather than silently dropping database objects.');
        }
    }

    private function readTableMetadata(PDO $source): array
    {
        $objects = $source->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name <> 'sqlite_sequence' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $tables = [];

        foreach ($objects as $object) {
            $name = (string) $object['name'];
            $quoted = $this->quote($name);
            $columns = $source->query('PRAGMA table_info('.$quoted.')')->fetchAll(PDO::FETCH_ASSOC);
            $indexes = [];
            $keyColumns = [];
            $primary = [];

            foreach ($columns as $column) {
                if ((int) $column['pk'] > 0) {
                    $primary[(int) $column['pk']] = (string) $column['name'];
                    $keyColumns[(string) $column['name']] = true;
                }
            }
            ksort($primary);

            foreach ($source->query('PRAGMA index_list('.$quoted.')')->fetchAll(PDO::FETCH_ASSOC) as $index) {
                if ((int) $index['partial'] === 1) {
                    throw new RuntimeException('A partial index was found in '.$name.'; automatic conversion would be lossy.');
                }

                $indexName = (string) $index['name'];
                $indexInfo = $source->query('PRAGMA index_xinfo('.$this->quote($indexName).')')->fetchAll(PDO::FETCH_ASSOC);
                $indexColumns = [];
                foreach ($indexInfo as $part) {
                    if ((int) ($part['key'] ?? 1) !== 1) {
                        continue;
                    }
                    if ($part['name'] === null || strtoupper((string) ($part['coll'] ?? 'BINARY')) !== 'BINARY') {
                        throw new RuntimeException('An expression or non-binary index was found in '.$name.'; automatic conversion would be lossy.');
                    }
                    $columnName = (string) $part['name'];
                    $indexColumns[] = ['name' => $columnName, 'desc' => (int) ($part['desc'] ?? 0) === 1];
                    $keyColumns[$columnName] = true;
                }

                $indexes[] = [
                    'name' => $indexName,
                    'seq' => (int) $index['seq'],
                    'unique' => (int) $index['unique'] === 1,
                    'origin' => (string) $index['origin'],
                    'columns' => $indexColumns,
                ];
            }

            $foreignKeys = [];
            $foreignParts = [];
            foreach ($source->query('PRAGMA foreign_key_list('.$quoted.')')->fetchAll(PDO::FETCH_ASSOC) as $part) {
                $id = (int) $part['id'];
                $foreignParts[$id]['id'] = $id;
                $foreignParts[$id]['table'] = (string) $part['table'];
                $foreignParts[$id]['on_update'] = (string) $part['on_update'];
                $foreignParts[$id]['on_delete'] = (string) $part['on_delete'];
                $foreignParts[$id]['parts'][(int) $part['seq']] = ['from' => (string) $part['from'], 'to' => (string) $part['to']];
                $keyColumns[(string) $part['from']] = true;
            }
            foreach ($foreignParts as $foreignKey) {
                ksort($foreignKey['parts']);
                $foreignKeys[] = $foreignKey;
            }

            $columnMap = [];
            foreach ($columns as $column) {
                $column['name'] = (string) $column['name'];
                $column['type'] = strtoupper(trim((string) $column['type']));
                $column['max_bytes'] = $this->maxBytes($source, $name, $column['name']);
                $column['is_key'] = isset($keyColumns[$column['name']]);
                if ($column['is_key'] && $column['type'] === 'TEXT' && $column['max_bytes'] > self::TEXT_INDEX_BYTES) {
                    throw new RuntimeException('An indexed text value exceeds the portable 768-byte key limit in '.$name.'.'.$column['name'].'; no target database was changed.');
                }
                $columnMap[$column['name']] = $column;
            }

            $createSql = (string) ($object['sql'] ?? '');
            if (preg_match('/\\b(?:CHECK|GENERATED|WITHOUT\\s+ROWID|STRICT)\\b/i', $createSql)) {
                throw new RuntimeException('An unsupported SQLite table feature was found in '.$name.'; no target database was changed.');
            }

            $tables[] = [
                'name' => $name,
                'create_sql' => $createSql,
                'columns' => array_values($columnMap),
                'primary' => array_values($primary),
                'indexes' => $indexes,
                'foreign_keys' => $foreignKeys,
                'auto_increment' => preg_match('/\\bAUTOINCREMENT\\b/i', $createSql) === 1,
            ];
        }

        if (count($tables) !== 54) {
            throw new RuntimeException('Expected 54 application and metadata tables in the recovered SQLite snapshot.');
        }

        return $tables;
    }

    private function maxBytes(PDO $source, string $table, string $column): int
    {
        $statement = $source->query('SELECT COALESCE(MAX(length(CAST('.$this->quote($column).' AS BLOB))), 0) FROM '.$this->quote($table));

        return (int) $statement->fetchColumn();
    }

    private function assertSupportedSchema(array $tables): void
    {
        $foreignKeyCount = array_sum(array_map(static fn (array $table): int => count($table['foreign_keys']), $tables));
        if ($foreignKeyCount !== 39) {
            throw new RuntimeException('The source foreign-key inventory changed; inspect and update the converter before restoring.');
        }

        foreach ($tables as $table) {
            foreach ($table['indexes'] as $index) {
                $bytes = 0;
                foreach ($index['columns'] as $part) {
                    $column = collect($table['columns'])->firstWhere('name', $part['name']);
                    $bytes += $column['type'] === 'TEXT' ? self::TEXT_INDEX_BYTES : $this->numericIndexBytes($column['type']);
                }
                if ($bytes > 3072) {
                    throw new RuntimeException('An index exceeds InnoDB portable key limits in '.$table['name'].'; no target database was changed.');
                }
            }
        }
    }

    private function numericIndexBytes(string $type): int
    {
        return match (true) {
            str_contains($type, 'INT') => 8,
            str_contains($type, 'REAL'), str_contains($type, 'FLOA'), str_contains($type, 'DOUB') => 8,
            default => self::TEXT_INDEX_BYTES,
        };
    }

    private function openMysql(array $config, ?string $database): PDO
    {
        $socket = (string) ($config['unix_socket'] ?? '');
        $dsn = $socket !== ''
            ? 'mysql:unix_socket='.$socket.';charset=utf8mb4'
            : 'mysql:host='.$config['host'].';port='.$config['port'].';charset=utf8mb4';
        if ($database !== null) {
            $dsn .= ';dbname='.$database;
        }

        return new PDO($dsn, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 30,
        ]);
    }

    private function createEmptyDatabase(PDO $admin, string $database): void
    {
        $statement = $admin->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $statement->execute([$database]);
        $exists = (int) $statement->fetchColumn() === 1;

        if ($exists) {
            $statement = $admin->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
            $statement->execute([$database]);
            if ((int) $statement->fetchColumn() !== 0) {
                throw new RuntimeException('The destination schema already contains tables; no objects or data were changed.');
            }
        } else {
            $admin->exec('CREATE DATABASE '.$this->quote($database).' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
        }
    }

    private function assertResumableDatabase(PDO $admin, string $database, array $tables, PDO $source): void
    {
        $statement = $admin->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $statement->execute([$database]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new RuntimeException('Resume requires the exact prior restore schema to exist.');
        }

        $statement = $admin->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME');
        $statement->execute([$database, 'BASE TABLE']);
        $actualTables = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
        $expectedTables = array_map(static fn (array $table): string => $table['name'], $tables);
        sort($actualTables);
        sort($expectedTables);
        if ($actualTables !== $expectedTables) {
            throw new RuntimeException('Resume target table names do not match this exact restore; no target objects or rows were changed.');
        }

        $target = $this->openMysql(config('database.connections.legacy', []), $database);
        foreach ($tables as $table) {
            $statement = $admin->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
            $statement->execute([$database, $table['name']]);
            $actualColumns = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
            $expectedColumns = array_column($table['columns'], 'name');
            if ($actualColumns !== $expectedColumns) {
                throw new RuntimeException('Resume target columns do not match the verified restore schema.');
            }

            $expectedRows = (int) $source->query('SELECT COUNT(*) FROM '.$this->quote($table['name']))->fetchColumn();
            $actualRows = (int) $target->query('SELECT COUNT(*) FROM '.$this->quote($table['name']))->fetchColumn();
            if ($actualRows > $expectedRows) {
                throw new RuntimeException('Resume target has more rows than the source snapshot.');
            }
        }
    }

    private function indexExists(PDO $target, string $table, string $index): bool
    {
        $statement = $target->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $statement->execute([$table, $index]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function foreignKeyExists(PDO $target, string $table, string $constraint): bool
    {
        $statement = $target->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?');
        $statement->execute([$table, $constraint, 'FOREIGN KEY']);

        return (int) $statement->fetchColumn() > 0;
    }

    private function createTableSql(array $table): string
    {
        $definitions = [];
        foreach ($table['columns'] as $column) {
            $type = $this->mysqlType($column, $table);
            $sql = $this->quote($column['name']).' '.$type;
            if ($column['dflt_value'] !== null) {
                $sql .= ' '.$this->defaultSql((string) $column['dflt_value']);
            }
            if ((int) $column['notnull'] === 1 || (int) $column['pk'] > 0) {
                $sql .= ' NOT NULL';
            }
            if ($table['auto_increment'] && (int) $column['pk'] > 0 && str_contains($column['type'], 'INT')) {
                $sql .= ' AUTO_INCREMENT';
            }
            $definitions[] = $sql;
        }

        if ($table['primary'] !== []) {
            $definitions[] = 'PRIMARY KEY ('.implode(', ', array_map(fn (string $column): string => $this->quote($column), $table['primary'])).')';
        }

        foreach ($table['indexes'] as $index) {
            if ($index['origin'] !== 'u') {
                continue;
            }
            $definitions[] = 'UNIQUE KEY '.$this->quote($this->shortName('uq_'.$table['name'].'_'.$index['seq'])).' ('.$this->indexColumnSql($index).')';
        }

        return 'CREATE TABLE '.$this->quote($table['name']).' ('.implode(', ', $definitions).') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin ROW_FORMAT=DYNAMIC';
    }

    private function mysqlType(array $column, array $table): string
    {
        $type = $column['type'];
        if (str_contains($type, 'INT')) {
            return 'BIGINT';
        }
        if (str_contains($type, 'REAL') || str_contains($type, 'FLOA') || str_contains($type, 'DOUB')) {
            return 'DOUBLE';
        }
        if (str_contains($type, 'BLOB') || $type === '') {
            return $column['is_key'] ? 'VARBINARY('.self::TEXT_INDEX_BYTES.')' : 'LONGBLOB';
        }
        if (str_contains($type, 'TEXT') || $type === 'TIMESTAMP') {
            return $column['is_key'] ? 'VARBINARY('.self::TEXT_INDEX_BYTES.')' : 'LONGTEXT';
        }

        throw new RuntimeException('Unsupported declared SQLite type "'.$type.'" in '.$table['name'].'.'.$column['name'].'.');
    }

    private function defaultSql(string $default): string
    {
        if (preg_match("/^'(?:[^']|'')*'$/s", $default) === 1) {
            return 'DEFAULT ('.$default.')';
        }
        if (preg_match('/^-?[0-9]+(?:\\.[0-9]+)?$/', $default) === 1 || strtoupper($default) === 'NULL') {
            return 'DEFAULT '.$default;
        }
        if (preg_match('/^CURRENT_(?:TIMESTAMP|DATE|TIME)(?:\\(\\d+\\))?$/i', $default) === 1) {
            return 'DEFAULT '.$default;
        }

        throw new RuntimeException('An unsupported SQLite default expression was found; no default was silently discarded.');
    }

    private function indexColumnSql(array $index): string
    {
        return implode(', ', array_map(fn (array $part): string => $this->quote($part['name']).($part['desc'] ? ' DESC' : ' ASC'), $index['columns']));
    }

    private function copyTableRows(PDO $source, PDO $target, array $table, bool $resume): int
    {
        $columns = array_map(static fn (array $column): string => $column['name'], $table['columns']);
        $quotedColumns = implode(', ', array_map(fn (string $column): string => $this->quote($column), $columns));
        $select = $source->query('SELECT '.$quotedColumns.' FROM '.$this->quote($table['name']));
        $insertType = $resume ? 'INSERT IGNORE INTO ' : 'INSERT INTO ';
        $prefix = $insertType.$this->quote($table['name']).' ('.$quotedColumns.') VALUES ';
        $count = 0;
        $batch = [];

        while (($row = $select->fetch(PDO::FETCH_NUM)) !== false) {
            $batch[] = $row;
            $count++;
            if (count($batch) === 25) {
                $this->insertBatch($target, $prefix, $batch, count($columns));
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->insertBatch($target, $prefix, $batch, count($columns));
        }

        return $count;
    }

    private function insertBatch(PDO $target, string $prefix, array $rows, int $columnCount): void
    {
        $rowPlaceholder = '('.implode(', ', array_fill(0, $columnCount, '?')).')';
        $sql = $prefix.implode(', ', array_fill(0, count($rows), $rowPlaceholder));
        $values = array_merge(...$rows);
        $target->beginTransaction();
        try {
            $target->prepare($sql)->execute($values);
            $target->commit();
        } catch (Throwable $error) {
            if ($target->inTransaction()) {
                $target->rollBack();
            }
            throw $error;
        }
    }

    private function restoreSequences(PDO $source, PDO $target): int
    {
        if (! $source->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='sqlite_sequence'")->fetchColumn()) {
            return 0;
        }

        $rows = $source->query('SELECT name, seq FROM sqlite_sequence')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $row['name'])) {
                throw new RuntimeException('An invalid SQLite auto-increment table name was found.');
            }
            $next = max(1, (int) $row['seq'] + 1);
            $target->exec('ALTER TABLE '.$this->quote((string) $row['name']).' AUTO_INCREMENT = '.$next);
        }

        return count($rows);
    }

    private function assertTargetCounts(PDO $target, array $expected): void
    {
        foreach ($expected as $table => $expectedCount) {
            $actual = (int) $target->query('SELECT COUNT(*) FROM '.$this->quote($table))->fetchColumn();
            if ($actual !== $expectedCount) {
                throw new RuntimeException('A restored table row count did not match the read-only source inventory.');
            }
        }

        $violations = (int) $target->query('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()')->fetchColumn();
        if ($violations < 39) {
            throw new RuntimeException('Not all source foreign-key constraints were restored.');
        }
    }

    private function assertTableDataMatches(PDO $source, PDO $target, array $tables): void
    {
        foreach ($tables as $table) {
            $columns = array_map(static fn (array $column): string => $column['name'], $table['columns']);
            $columnSql = implode(', ', array_map(fn (string $column): string => $this->quote($column), $columns));
            $sourceRows = $source->query('SELECT '.$columnSql.' FROM '.$this->quote($table['name']));
            $targetRows = $target->query('SELECT '.$columnSql.' FROM '.$this->quote($table['name']));
            $sourceDigests = [];
            $targetDigests = [];
            foreach ($sourceRows->fetchAll(PDO::FETCH_NUM) as $row) {
                $sourceDigests[] = $this->rowDigest($row, $table['columns']);
            }
            foreach ($targetRows->fetchAll(PDO::FETCH_NUM) as $row) {
                $targetDigests[] = $this->rowDigest($row, $table['columns']);
            }
            sort($sourceDigests);
            sort($targetDigests);
            if ($sourceDigests !== $targetDigests) {
                throw new RuntimeException('Restored table data did not exactly match the read-only SQLite source: '.$table['name']);
            }
        }
    }

    private function rowDigest(array $row, array $columns): string
    {
        $hash = hash_init('sha256');
        foreach ($row as $index => $value) {
            if ($value === null) {
                hash_update($hash, "N;");
                continue;
            }

            $type = $columns[$index]['type'];
            $normalized = str_contains($type, 'INT')
                ? (string) (int) $value
                : ((str_contains($type, 'REAL') || str_contains($type, 'FLOA') || str_contains($type, 'DOUB'))
                    ? sprintf('%.14g', (float) $value)
                    : (string) $value);
            hash_update($hash, 'V'.strlen($normalized).':'.$normalized.';');
        }

        return hash_final($hash);
    }

    private function foreignKeyAction(string $action): string
    {
        $action = strtoupper($action);
        if (! in_array($action, ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'], true)) {
            throw new RuntimeException('An unsupported foreign-key action was found.');
        }

        return $action;
    }

    private function shortName(string $name): string
    {
        return strlen($name) <= 60 ? $name : substr($name, 0, 42).'_'.substr(hash('sha256', $name), 0, 16);
    }

    private function quote(string $identifier): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new RuntimeException('An unsafe database identifier was encountered; restore stopped.');
        }

        return '`'.$identifier.'`';
    }
}
