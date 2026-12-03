<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create only missing marketing tables from the schema-only legacy contract.
     * Existing tables are validated before any DDL runs, and rollback retains
     * all marketing records just like the original application tables.
     */
    public function up(): void
    {
        $contractPath = database_path('schema/marketing.json');
        $contract = json_decode((string) file_get_contents($contractPath), true, flags: JSON_THROW_ON_ERROR);
        $tables = $contract['tables'] ?? [];

        if (count($tables) !== 23) {
            throw new RuntimeException('The marketing schema contract must describe all 23 historical tables.');
        }

        foreach ($tables as $table) {
            if (Schema::hasTable($table['name']) && ! Schema::hasColumns($table['name'], array_column($table['columns'], 'name'))) {
                throw new RuntimeException('An existing marketing table does not match its historical column contract: '.$table['name']);
            }
        }

        foreach ($tables as $table) {
            if (Schema::hasTable($table['name'])) {
                continue;
            }

            Schema::create($table['name'], function (Blueprint $blueprint) use ($table): void {
                $primary = [];
                foreach ($table['columns'] as $column) {
                    $name = $column['name'];
                    $indexed = $this->isIndexedColumn($table, $name);
                    $length = match ($name) {
                        'email' => 254,
                        'phone' => 64,
                        default => 191,
                    };

                    if ($column['type'] === 'INTEGER') {
                        $definition = $blueprint->integer($name);
                    } elseif ($indexed) {
                        $definition = $blueprint->string($name, $length);
                    } else {
                        $definition = $blueprint->longText($name);
                    }

                    if (! $column['notnull']) {
                        $definition->nullable();
                    }

                    if ($column['default'] !== null) {
                        $default = $column['default'];
                        if (is_string($default) && str_starts_with($default, "'") && str_ends_with($default, "'")) {
                            $default = str_replace("''", "'", substr($default, 1, -1));
                        }

                        if ($column['type'] === 'INTEGER') {
                            $definition->default((int) $default);
                        } elseif ($indexed) {
                            $definition->default((string) $default);
                        } else {
                            $definition->default(DB::raw('('.DB::connection()->getPdo()->quote((string) $default).')'));
                        }
                    }

                    if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
                        && $column['type'] !== 'INTEGER') {
                        $definition->collation('utf8mb4_bin');
                    }

                    if ($column['primaryOrder'] > 0) {
                        $primary[$column['primaryOrder']] = $name;
                    }
                }

                if ($primary !== []) {
                    ksort($primary);
                    $blueprint->primary(array_values($primary), 'pk_'.$table['name']);
                }

                foreach ($table['indexes'] as $index) {
                    if ($index['unique']) {
                        $blueprint->unique($index['columns'], $index['name']);
                    } else {
                        $blueprint->index($index['columns'], $index['name']);
                    }
                }

                foreach ($table['foreignKeys'] as $foreignKey) {
                    $blueprint->foreign($foreignKey['column'], 'fk_'.$table['name'].'_'.$foreignKey['column'])
                        ->references($foreignKey['referencedColumn'])
                        ->on($foreignKey['table']);
                }
            });
        }
    }

    public function down(): void
    {
        // Marketing contacts, consent records, credentials, and audit history are retained.
    }

    private function isIndexedColumn(array $table, string $column): bool
    {
        foreach ($table['columns'] as $candidate) {
            if ($candidate['name'] === $column && $candidate['primaryOrder'] > 0) {
                return true;
            }
        }

        foreach ($table['indexes'] as $index) {
            if (in_array($column, $index['columns'], true)) {
                return true;
            }
        }

        foreach ($table['foreignKeys'] as $foreignKey) {
            if ($foreignKey['column'] === $column) {
                return true;
            }
        }

        return false;
    }
};
