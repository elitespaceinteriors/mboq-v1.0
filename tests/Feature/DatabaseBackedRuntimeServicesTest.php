<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\NoopQueuedJob;

final class DatabaseBackedRuntimeServicesTest extends TestCase
{
    public function test_database_backed_cache_session_and_queue_round_trip_on_mysql_family(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('This integration test requires a MySQL-family connection.');
        }

        config([
            'cache.default' => 'database',
            'session.driver' => 'database',
            'queue.default' => 'database',
        ]);

        $cacheKey = 'runtime-probe-'.bin2hex(random_bytes(16));
        $sessionId = bin2hex(random_bytes(20));
        $queueName = 'runtime-probe-'.bin2hex(random_bytes(8));
        $queueJobId = null;

        try {
            Cache::store('database')->put($cacheKey, 'cache-round-trip', 60);
            $this->assertSame('cache-round-trip', Cache::store('database')->get($cacheKey));

            $sessionHandler = app('session')->driver('database')->getHandler();
            $sessionHandler->write($sessionId, serialize(['probe' => 'session-round-trip']));
            $this->assertStringContainsString('session-round-trip', $sessionHandler->read($sessionId));

            $queue = Queue::connection('database');
            NoopQueuedJob::$handled = false;
            $queueJobId = $queue->push(new NoopQueuedJob, '', $queueName);
            $exitCode = Artisan::call('queue:work', [
                'connection' => 'database',
                '--once' => true,
                '--queue' => $queueName,
                '--sleep' => 0,
                '--tries' => 1,
            ]);
            $this->assertSame(0, $exitCode);
            $this->assertTrue(NoopQueuedJob::$handled, 'The database queue worker must execute the queued job.');
            $this->assertSame(0, DB::table(config('queue.connections.database.table'))->where('id', $queueJobId)->count());
        } finally {
            Cache::store('database')->forget($cacheKey);
            app('session')->driver('database')->getHandler()->destroy($sessionId);
            if ($queueJobId !== null) {
                DB::table(config('queue.connections.database.table'))->where('id', $queueJobId)->delete();
            }
        }
    }

    public function test_relational_constraints_json_and_transactions_work_on_mysql_family(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('This integration test requires a MySQL-family connection.');
        }

        $userId = (string) str()->uuid();
        $clientId = (string) str()->uuid();
        $itemId = (string) str()->uuid();
        $quotationId = (string) str()->uuid();
        $revisionId = (string) str()->uuid();
        $missingRateId = (string) str()->uuid();
        $externalSubject = 'db-compat-'.bin2hex(random_bytes(8));
        $quotationNumber = 'DB-COMPAT-'.bin2hex(random_bytes(6));

        $this->assertNotEmpty(Schema::getIndexes('quotation_revisions'));
        $this->assertNotEmpty(Schema::getForeignKeys('quotation_revisions'));

        DB::beginTransaction();
        try {
            DB::table('app_users')->insert([
                'id' => $userId,
                'external_subject' => $externalSubject,
                'email' => $externalSubject.'@example.test',
                'display_name' => 'Database Compatibility Probe',
                'role' => 'member',
                'status' => 'active',
            ]);
            DB::table('clients')->insert(['id' => $clientId, 'name' => 'Compatibility Probe']);
            DB::table('boq_items')->insert([
                'id' => $itemId,
                'code' => 'DB-COMPAT-'.bin2hex(random_bytes(6)),
                'name' => 'Compatibility Probe Item',
                'unit' => 'EA',
            ]);
            DB::table('boq_item_rates')->insert([
                'id' => (string) str()->uuid(),
                'item_id' => $itemId,
                'rate' => 12.3456,
                'valid_from' => '2026-01-01',
                'created_by' => $userId,
            ]);
            DB::table('quotations')->insert([
                'id' => $quotationId,
                'number' => $quotationNumber,
                'client_id' => $clientId,
                'created_by' => $userId,
            ]);
            DB::table('quotation_revisions')->insert([
                'id' => $revisionId,
                'quotation_id' => $quotationId,
                'revision_number' => 1,
                'snapshot_json' => json_encode(['probe' => 'json-round-trip'], JSON_THROW_ON_ERROR),
                'created_by' => $userId,
            ]);

            $snapshot = DB::table('quotation_revisions')->where('id', $revisionId)->value('snapshot_json');
            $this->assertSame('json-round-trip', json_decode((string) $snapshot, true, flags: JSON_THROW_ON_ERROR)['probe']);

            try {
                DB::table('quotation_revisions')->insert([
                    'id' => (string) str()->uuid(),
                    'quotation_id' => $quotationId,
                    'revision_number' => 1,
                    'snapshot_json' => '{}',
                    'created_by' => $userId,
                ]);
                $this->fail('Duplicate quotation revision numbers must be rejected.');
            } catch (QueryException) {
                $this->assertSame(1, DB::table('quotation_revisions')->where('quotation_id', $quotationId)->count());
            }

            try {
                DB::table('boq_item_rates')->insert([
                    'id' => $missingRateId,
                    'item_id' => (string) str()->uuid(),
                    'rate' => 1,
                    'valid_from' => '2026-01-01',
                    'created_by' => $userId,
                ]);
                $this->fail('Orphaned rate rows must be rejected by the foreign key.');
            } catch (QueryException) {
                $this->assertSame(1, DB::table('boq_item_rates')->count());
            }
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseMissing('app_users', ['id' => $userId]);
        $this->assertDatabaseMissing('quotation_revisions', ['id' => $revisionId]);
    }
}
