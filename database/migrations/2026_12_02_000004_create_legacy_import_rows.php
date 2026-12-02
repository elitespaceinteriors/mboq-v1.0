<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $sql = file_get_contents(database_path('schema/source/009_legacy_import_rows.sql'));

        if ($sql === false) {
            throw new \RuntimeException('Unable to read the legacy import storage schema contract.');
        }

        DB::unprepared(trim($sql));
    }

    public function down(): void
    {
        // This table preserves the original imported rows; rollback never drops it.
    }
};
