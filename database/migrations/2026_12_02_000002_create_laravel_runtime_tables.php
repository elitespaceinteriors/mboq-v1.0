<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->createWhenMissing('laravel_sessions', ['id', 'user_id', 'ip_address', 'user_agent', 'payload', 'last_activity'], function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        $this->createWhenMissing('laravel_cache', ['key', 'value', 'expiration'], function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        $this->createWhenMissing('laravel_cache_locks', ['key', 'owner', 'expiration'], function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });

        $this->createWhenMissing('laravel_jobs', ['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at'], function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $this->createWhenMissing('laravel_job_batches', ['id', 'name', 'total_jobs', 'pending_jobs', 'failed_jobs', 'failed_job_ids', 'options', 'cancelled_at', 'created_at', 'finished_at'], function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        $this->createWhenMissing('laravel_failed_jobs', ['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'], function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
            $table->index(['connection', 'queue', 'failed_at']);
        });
    }

    private function createWhenMissing(string $name, array $columns, \Closure $definition): void
    {
        if (Schema::hasTable($name)) {
            if (! Schema::hasColumns($name, $columns)) {
                throw new \RuntimeException("Existing {$name} table does not match Laravel's runtime contract; it was left unchanged.");
            }

            return;
        }

        Schema::create($name, $definition);
    }

    public function down(): void
    {
        // Runtime records and queued jobs are retained across rollback.
    }
};
