<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hub_sessions')) {
            if (! Schema::hasColumns('hub_sessions', ['session_id', 'identity_json', 'expires_at', 'created_at'])) {
                throw new \RuntimeException('The existing hub_sessions table does not match the application session contract; it was left unchanged.');
            }

            return;
        }

        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
            $table->index('expires_at', 'idx_hub_sessions_expiry');
        });
    }

    public function down(): void
    {
        // Session records are retained across rollback and application changes.
    }
};
