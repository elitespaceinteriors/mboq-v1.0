<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LegacyBackupService
{
    public function export(string $requesterId): array
    {
        $legacy = DB::connection('legacy');
        $ownerId = $legacy->getSchemaBuilder()->hasTable('mkt_state')
            ? (string) $legacy->table('mkt_state')->where('key', 'owner')->value('value')
            : '';
        $includeMarketing = $requesterId !== '' && $ownerId !== '' && hash_equals($ownerId, $requesterId);

        return $legacy->transaction(function () use ($legacy, $includeMarketing): array {
            $schema = $this->schema($legacy, $includeMarketing);
            $tableNames = array_values(array_map(
                static fn (array $object): string => $object['name'],
                array_filter($schema, static fn (array $object): bool => $object['type'] === 'table'),
            ));
            $tables = [];
            foreach ($tableNames as $tableName) {
                $tables[$tableName] = $legacy->table($tableName)->get()
                    ->map(static fn (object $row): array => (array) $row)
                    ->all();
            }

            if ($schema !== $this->schema($legacy, $includeMarketing)) {
                throw new RuntimeException('Database schema changed during backup. Retry the export.');
            }

            return [
                'format' => 'elite-mboq-backup',
                'version' => 1,
                'exportedAt' => now()->utc()->toISOString(),
                'schema' => $schema,
                'tables' => (object) $tables,
                'counts' => (object) array_map('count', $tables),
            ];
        });
    }

    /** @return array<int, array{type: string, name: string, tbl_name: ?string, sql: string}> */
    private function schema(Connection $connection, bool $includeMarketing): array
    {
        $schema = match ($connection->getDriverName()) {
            'sqlite' => $this->sqliteSchema($connection, $includeMarketing),
            'mysql', 'mariadb' => $this->mysqlFamilySchema($connection, $includeMarketing),
            default => throw new RuntimeException('The configured legacy database engine cannot be exported.'),
        };

        usort($schema, static fn (array $left, array $right): int => [$left['type'], $left['name']] <=> [$right['type'], $right['name']]);

        return $schema;
    }

    private function sqliteSchema(Connection $connection, bool $includeMarketing): array
    {
        $rows = $connection->select(
            "SELECT type, name, tbl_name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' AND name NOT LIKE '_cf_%' AND name NOT LIKE 'd1_%' ORDER BY type, name",
        );

        return array_values(array_filter(array_map(static function (object $row): array {
            return [
                'type' => (string) $row->type,
                'name' => (string) $row->name,
                'tbl_name' => $row->tbl_name === null ? null : (string) $row->tbl_name,
                'sql' => (string) $row->sql,
            ];
        }, $rows), fn (array $object): bool => $includeMarketing || ! $this->isMarketingObject($object)));
    }

    private function mysqlFamilySchema(Connection $connection, bool $includeMarketing): array
    {
        $database = $connection->getDatabaseName();
        if (! is_string($database) || $database === '') {
            throw new RuntimeException('The legacy database name is not configured.');
        }

        $objects = [];
        foreach ($connection->select(
            'SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_TYPE, TABLE_NAME',
            [$database],
        ) as $row) {
            $name = (string) $row->TABLE_NAME;
            if ($this->isExcludedName($name) || (! $includeMarketing && $this->isMarketingName($name))) {
                continue;
            }

            $type = strtoupper((string) $row->TABLE_TYPE) === 'VIEW' ? 'view' : 'table';
            $sql = $this->showCreate($connection, $type, $name);
            $objects[] = ['type' => $type, 'name' => $name, 'tbl_name' => $name, 'sql' => $sql];
        }

        foreach ($connection->select(
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
            [$database],
        ) as $row) {
            $name = (string) $row->TRIGGER_NAME;
            $tableName = (string) $row->EVENT_OBJECT_TABLE;
            if ($this->isExcludedName($name) || (! $includeMarketing && ($this->isMarketingName($name) || $this->isMarketingName($tableName)))) {
                continue;
            }
            $objects[] = ['type' => 'trigger', 'name' => $name, 'tbl_name' => $tableName, 'sql' => $this->showCreate($connection, 'trigger', $name)];
        }

        foreach ($connection->select(
            'SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_TYPE, ROUTINE_NAME',
            [$database],
        ) as $row) {
            $name = (string) $row->ROUTINE_NAME;
            if ($this->isExcludedName($name) || (! $includeMarketing && $this->isMarketingName($name))) {
                continue;
            }
            $type = strtolower((string) $row->ROUTINE_TYPE);
            $objects[] = ['type' => $type, 'name' => $name, 'tbl_name' => null, 'sql' => $this->showCreate($connection, $type, $name)];
        }

        foreach ($connection->select(
            'SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME',
            [$database],
        ) as $row) {
            $name = (string) $row->EVENT_NAME;
            if ($this->isExcludedName($name) || (! $includeMarketing && $this->isMarketingName($name))) {
                continue;
            }
            $objects[] = ['type' => 'event', 'name' => $name, 'tbl_name' => null, 'sql' => $this->showCreate($connection, 'event', $name)];
        }

        return $objects;
    }

    private function showCreate(Connection $connection, string $type, string $name): string
    {
        $statement = match ($type) {
            'table' => 'SHOW CREATE TABLE ',
            'view' => 'SHOW CREATE VIEW ',
            'trigger' => 'SHOW CREATE TRIGGER ',
            'procedure' => 'SHOW CREATE PROCEDURE ',
            'function' => 'SHOW CREATE FUNCTION ',
            'event' => 'SHOW CREATE EVENT ',
            default => throw new RuntimeException('Unsupported database object type.'),
        }.$connection->getQueryGrammar()->wrapTable($name);

        $row = $connection->selectOne($statement);
        foreach ((array) $row as $value) {
            if (is_string($value) && preg_match('/^\s*CREATE\b/i', $value) === 1) {
                return $value;
            }
        }

        throw new RuntimeException('Could not read the complete definition for database object '.$name.'.');
    }

    private function isMarketingObject(array $object): bool
    {
        return $this->isMarketingName((string) $object['name'])
            || ($object['tbl_name'] !== null && $this->isMarketingName((string) $object['tbl_name']));
    }

    private function isMarketingName(string $name): bool
    {
        return str_starts_with(strtolower($name), 'mkt_');
    }

    private function isExcludedName(string $name): bool
    {
        $name = strtolower($name);

        return str_starts_with($name, 'sqlite_') || str_starts_with($name, '_cf_') || str_starts_with($name, 'd1_');
    }
}
