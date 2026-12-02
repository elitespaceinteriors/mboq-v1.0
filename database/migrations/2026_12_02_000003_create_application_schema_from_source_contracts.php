<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The checked-in MySQL/MariaDB schema contracts are the authoritative
     * application schema. CREATE TABLE IF NOT EXISTS keeps this additive when
     * it is pointed at a pre-existing database; it never rewrites rows.
     */
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $files = glob(database_path('schema/source/00[1-8]_*.sql'));

        if (count($files) !== 8) {
            throw new \RuntimeException('Expected all eight source application schema contracts in database/schema/source.');
        }

        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $sql = file_get_contents($file);

            if ($sql === false) {
                throw new \RuntimeException('Unable to read application schema contract: '.$file);
            }

            // The source contracts use standalone SQL line comments and contain
            // one CREATE TABLE statement per semicolon-delimited segment.
            $sql = preg_replace('/^\s*--.*(?:\R|$)/m', '', $sql) ?? $sql;

            foreach (explode(';', $sql) as $statement) {
                $statement = trim($statement);

                if ($statement !== '') {
                    DB::unprepared($statement);
                }
            }
        }
    }

    /**
     * Source business tables can hold customer and historical records. Keep
     * rollback non-destructive; restore from a verified backup if removal is
     * ever explicitly required.
     */
    public function down(): void
    {
        // Intentionally does not drop application tables or data.
    }
};
