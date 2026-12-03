<?php

namespace Tests\Feature;

use App\Services\LegacySourceImportException;
use App\Services\LegacySourceImportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LegacySourceImportServiceTest extends TestCase
{
    private string $planPath;

    protected function setUp(): void
    {
        parent::setUp();

        $driver = (string) env('LEGACY_TEST_CONNECTION', 'sqlite');
        if ($driver === 'sqlite') {
            $legacyConnection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        } else {
            $this->assertContains($driver, ['mysql', 'mariadb']);
            $this->assertNotEmpty(env('LEGACY_TEST_DATABASE'));
            $legacyConnection = config('database.connections.'.$driver);
            $legacyConnection['database'] = (string) env('LEGACY_TEST_DATABASE');
        }
        config(['database.connections.legacy' => $legacyConnection]);
        DB::purge('legacy');

        Schema::connection('legacy')->create('imports', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('created');
            $table->text('details');
        });
        Schema::connection('legacy')->create('categories', static function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        Schema::connection('legacy')->create('sources', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->text('data');
        });
        Schema::connection('legacy')->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('category_id');
            $table->string('spec_id');
            $table->string('unit');
            $table->decimal('rate', 18, 4)->nullable();
            $table->decimal('historical_max', 18, 4)->nullable();
            $table->boolean('manual_lock')->default(false);
            $table->string('status');
            $table->string('condition_source')->nullable();
        });
        Schema::connection('legacy')->create('specifications', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('description');
            $table->text('details');
        });
        Schema::connection('legacy')->create('item_content', static function (Blueprint $table): void {
            $table->string('item_id')->primary();
            $table->string('title');
            $table->text('description');
            $table->text('provenance');
            $table->string('version');
            $table->string('updated');
        });
        Schema::connection('legacy')->create('item_merges', static function (Blueprint $table): void {
            $table->string('duplicate_id')->primary();
            $table->string('canonical_id');
        });
        Schema::connection('legacy')->create('history', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('item_id');
            $table->string('source_id');
            $table->decimal('rate', 18, 4)->nullable();
            $table->text('data');
        });
        Schema::connection('legacy')->create('rate_events', static function (Blueprint $table): void {
            $table->id();
            $table->string('item_id');
            $table->decimal('previous_rate', 18, 4)->nullable();
            $table->decimal('new_rate', 18, 4)->nullable();
            $table->string('action');
            $table->string('actor');
            $table->text('reason');
            $table->string('created');
        });
        Schema::connection('legacy')->create('record_numbers', static function (Blueprint $table): void {
            $table->string('kind');
            $table->string('entity_id');
            $table->string('scope');
            $table->unsignedBigInteger('sequence');
            $table->string('label');
            $table->primary(['kind', 'entity_id']);
        });
        Schema::connection('legacy')->create('number_counters', static function (Blueprint $table): void {
            $table->string('scope')->primary();
            $table->unsignedBigInteger('value');
        });
        DB::connection('legacy')->table('categories')->insert(['id' => 'CAT-6']);

        $sourceHash = str_repeat('a', 64);
        $sourcePlan = [
            'batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64),
            'sources' => [['id' => 'source-1', 'name' => 'Sample.xlsx', 'data' => ['sha256' => $sourceHash]]],
            'groups' => [[
                'id' => 'group-1', 'category_id' => 'CAT-6', 'title' => 'Synthetic Test Item',
                'description' => 'MDF panel finish', 'unit' => 'SFT', 'storage_token' => 'token1234',
                'review_required' => false, 'review_flags' => [],
                'observations' => [[
                    'id' => 'history-test-1', 'source_id' => 'source-1', 'title' => 'Synthetic Test Item',
                    'description' => 'MDF panel finish', 'rate' => 125.5,
                    'data' => ['sheet' => 'Rates', 'row' => 8, 'quantity' => 1, 'amount' => 125.5],
                ]],
            ]],
            'held' => [],
        ];
        $supplementPlan = [
            'batch_id' => 'test-source-supplement', 'parent_batch_id' => $sourcePlan['batch_id'],
            'parent_plan_sha256' => $sourcePlan['plan_sha256'], 'plan_sha256' => str_repeat('c', 64),
            'groups' => [[
                'id' => 'supplement-group-1', 'category_id' => 'CAT-6', 'title' => 'Qzxmpqlythium supplement 845732',
                'description' => 'Qzxmpqlythium supplementary custom assembly 845732', 'unit' => 'Lumsum',
                'storage_token' => 'supplement123', 'review_required' => false, 'review_flags' => [],
                'observations' => [[
                    'id' => 'history-supplement-1', 'source_id' => 'source-1',
                    'title' => 'Qzxmpqlythium supplement 845732',
                    'description' => 'Qzxmpqlythium supplementary custom assembly 845732', 'rate' => 130.25,
                    'data' => ['sheet' => 'Supplement', 'row' => 2, 'quantity' => 1, 'amount' => 130.25],
                ]],
            ]],
            'evidence' => [['source_id' => 'source-1', 'source_sha256' => $sourceHash, 'sheet' => 'Evidence', 'row' => 1]],
            'cost_analysis_candidates' => [],
        ];
        $payload = json_encode(['sourcePlan' => $sourcePlan, 'supplementPlan' => $supplementPlan], JSON_THROW_ON_ERROR);
        $this->planPath = tempnam(sys_get_temp_dir(), 'mboq-source-plan-');
        file_put_contents($this->planPath, $payload);
        config(['hub.source_import' => [
            'plan_path' => $this->planPath,
            'plan_file_sha256' => hash('sha256', $payload),
            'plan_sha256' => $sourcePlan['plan_sha256'],
            'supplement_sha256' => $supplementPlan['plan_sha256'],
            'max_backup_age_seconds' => 1800,
            'max_chunk_size' => 25,
        ]]);
    }

    protected function tearDown(): void
    {
        if (isset($this->planPath) && is_file($this->planPath)) {
            unlink($this->planPath);
        }
        foreach (['record_numbers', 'number_counters', 'rate_events', 'history', 'item_merges', 'item_content', 'specifications', 'items', 'sources', 'categories', 'imports'] as $table) {
            Schema::connection('legacy')->dropIfExists($table);
        }
        DB::purge('legacy');
        parent::tearDown();
    }

    public function test_start_requires_a_recent_complete_backup_declaration(): void
    {
        $input = ['batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64), 'action' => 'start'];

        try {
            app(LegacySourceImportService::class)->advance($input, 'admin');
            $this->fail('A backup declaration is required.');
        } catch (LegacySourceImportException $exception) {
            $this->assertSame(400, $exception->status);
        }

        $this->assertSame(0, DB::connection('legacy')->table('imports')->count());
    }

    public function test_progress_ignores_checkpoints_from_another_plan_version(): void
    {
        DB::connection('legacy')->table('imports')->insert([
            'id' => 'test-source-batch:source:source-1',
            'created' => now()->toIso8601String(),
            'details' => json_encode(['plan_sha256' => str_repeat('f', 64)], JSON_THROW_ON_ERROR),
        ]);

        $progress = app(LegacySourceImportService::class)->progress();

        $this->assertSame(0, $progress['sources_registered']);
        $this->assertSame(0, $progress['groups_applied']);
        $this->assertFalse($progress['complete']);
    }

    public function test_source_and_catalog_history_imports_are_idempotent_and_progress_tracks_checkpoints(): void
    {
        $imports = app(LegacySourceImportService::class);
        $start = [
            'batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64), 'action' => 'start',
            'backup_sha256' => str_repeat('d', 64), 'backup_bytes' => 1_000_001,
            'backup_exported_at' => now()->toIso8601String(), 'backup_validation' => 'disposable-restore-verified',
        ];
        $this->assertTrue($imports->advance($start, 'admin')['ok']);
        $source = ['batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64), 'action' => 'source', 'index' => 0];

        $this->assertSame('registered', $imports->advance($source, 'admin')['result']['status']);
        $this->assertSame('already applied', $imports->advance($source, 'admin')['result']['status']);
        $this->assertSame(1, DB::connection('legacy')->table('sources')->count());
        $group = ['batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64), 'action' => 'group', 'index' => 0];
        $this->assertSame('applied', $imports->advance($group, 'admin')['result']['status']);
        $this->assertSame('already applied', $imports->advance($group, 'admin')['result']['status']);
        $this->assertSame(1, DB::connection('legacy')->table('items')->count());
        $this->assertSame(1, DB::connection('legacy')->table('history')->count());
        $this->assertSame(1, DB::connection('legacy')->table('rate_events')->count());
        $this->assertSame(125.5, (float) DB::connection('legacy')->table('items')->value('rate'));
        $supplement = ['batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64), 'action' => 'supplement-evidence'];
        $this->assertSame('recorded', $imports->advance($supplement, 'admin')['status']);
        $supplementGroup = ['batch_id' => 'test-source-batch', 'plan_sha256' => str_repeat('b', 64), 'action' => 'supplement', 'index' => 0];
        $this->assertSame('applied', $imports->advance($supplementGroup, 'admin')['result']['status']);
        $this->assertSame('already applied', $imports->advance($supplementGroup, 'admin')['result']['status']);
        $this->assertSame(2, DB::connection('legacy')->table('items')->count());
        $this->assertSame(2, DB::connection('legacy')->table('history')->count());
        $this->assertSame(2, DB::connection('legacy')->table('rate_events')->count());
        $progress = $imports->progress();
        $this->assertSame(1, $progress['sources_registered']);
        $this->assertSame(1, $progress['groups_applied']);
        $this->assertTrue($progress['complete']);
        $this->assertTrue($progress['supplement']['evidence_recorded']);
        $this->assertTrue($progress['supplement']['complete']);
    }
}
