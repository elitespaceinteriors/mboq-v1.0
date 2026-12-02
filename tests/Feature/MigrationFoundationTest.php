<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase;
use Symfony\Component\Yaml\Yaml;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\Fixtures\NoopQueuedJob;

class MigrationFoundationTest extends TestCase
{
    public function test_laravel_framework_is_locked_to_the_requested_patch_release(): void
    {
        $manifest = json_decode(file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true, flags: JSON_THROW_ON_ERROR);
        $framework = collect($lock['packages'])->firstWhere('name', 'laravel/framework');

        $this->assertSame('13.42.0', $manifest['require']['laravel/framework']);
        $this->assertSame('v13.42.0', $framework['version']);
    }

    public function test_runtime_defaults_are_mysql_family_and_do_not_require_redis(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('DB_CONNECTION=mysql', $example);
        $this->assertStringContainsString('CACHE_STORE=database', $example);
        $this->assertStringContainsString('SESSION_DRIVER=database', $example);
        $this->assertStringContainsString('QUEUE_CONNECTION=database', $example);
        $this->assertStringNotContainsString('REDIS_HOST=', $example);
        $this->assertSame('mysql', config('database.connections.mysql.driver'));
        $this->assertSame('mariadb', config('database.connections.mariadb.driver'));
        $primaryDriver = config('database.connections.'.config('database.default').'.driver');
        $this->assertSame($primaryDriver, config('database.connections.legacy.driver'));
        $this->assertSame('utf8mb4_bin', config('database.connections.legacy.collation'));
        $this->assertStringContainsString('DB_LEGACY_DATABASE=elite_dashboard_legacy', file_get_contents(base_path('.env.example')));
    }

    public function test_laravel_keeps_every_existing_business_schema_contract_unchanged(): void
    {
        $sourceDirectory = base_path('../packages/db/schema');
        $laravelDirectory = database_path('schema/source');
        $sourceFiles = glob($sourceDirectory.'/00[1-8]_*.sql') ?: [];
        $laravelFiles = glob($laravelDirectory.'/00[1-8]_*.sql') ?: [];

        $this->assertCount(8, $sourceFiles);
        $this->assertCount(8, $laravelFiles);

        foreach ($sourceFiles as $sourceFile) {
            $laravelFile = $laravelDirectory.'/'.basename($sourceFile);
            $this->assertFileExists($laravelFile);
            $this->assertSame(file_get_contents($sourceFile), file_get_contents($laravelFile), basename($sourceFile).' drifted from its source SQL contract.');
        }

        $this->assertStringContainsString("['mysql', 'mariadb']", file_get_contents(database_path('migrations/2026_12_02_000003_create_application_schema_from_source_contracts.php')));
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS legacy_import_rows', file_get_contents(database_path('schema/source/009_legacy_import_rows.sql')));
    }

    public function test_openapi_spec_covers_the_existing_governed_api_route_inventory(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $actual = [];
        foreach ($spec['paths'] as $path => $pathItem) {
            foreach (array_keys($pathItem) as $method) {
                if (in_array($method, ['get', 'post', 'patch', 'put', 'delete'], true)) {
                    $actual[] = strtoupper($method).' '.$path;
                    $operation = $pathItem[$method];
                    $this->assertNotEmpty($operation['summary'] ?? null, "Missing summary for {$method} {$path}");
                    $this->assertNotEmpty($operation['responses'] ?? null, "Missing responses for {$method} {$path}");
                    if (str_starts_with($path, '/api/v1/')) {
                        $this->assertArrayHasKey('401', $operation['responses'], "Missing unauthorized response for {$method} {$path}");
                        $this->assertArrayHasKey('403', $operation['responses'], "Missing forbidden response for {$method} {$path}");
                    }
                }
            }
        }

        $expected = array_values(array_unique(array_merge($this->existingApiInventory(), $this->legacyDeployedApiInventory())));

        sort($actual);
        sort($expected);
        $this->assertCount(46, $actual, 'Swagger must retain all observed method/path operations.');
        $this->assertSame($expected, $actual);
    }

    public function test_every_current_laravel_api_route_is_documented_in_openapi(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $documented = [];
        foreach ($spec['paths'] as $path => $pathItem) {
            foreach (array_keys($pathItem) as $method) {
                if (in_array($method, ['get', 'post', 'patch', 'put', 'delete'], true)) {
                    $documented[] = strtoupper($method).' '.$path;
                }
            }
        }

        $registered = [];
        foreach (app('router')->getRoutes() as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            if (! str_starts_with($uri, '/auth/') && ! str_starts_with($uri, '/health/') && $uri !== '/api' && ! str_starts_with($uri, '/api/')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if (in_array($method, ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], true)) {
                    $registered[] = $method.' '.$uri;
                }
            }
        }

        $this->assertNotEmpty($registered);
        $this->assertEmpty(array_diff($registered, $documented), 'A Laravel API route is missing from Swagger/OpenAPI.');
        $expected = $this->existingApiInventory();
        sort($registered);
        sort($expected);
        $this->assertSame($expected, $registered, 'The Laravel routes do not yet preserve the full existing API operation inventory.');
    }

    public function test_legacy_dispatcher_inventory_and_partial_implementation_are_documented(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $cases = [
            '/api' => ['file' => '../elite-mboq-hostinger-deploy-fixed/dist/server/_next/static/route-DTe6eKyT.js', 'selector' => 's', 'read_selector' => 'r'],
            '/api/marketing' => ['file' => '../elite-mboq-hostinger-deploy-fixed/dist/server/_next/static/route-BPIwf-wP.js', 'selector' => 'h', 'read_selector' => null],
        ];

        $implementedViews = $spec['paths']['/api']['get']['x-laravel-implemented-views'];
        sort($implementedViews);
        $this->assertSame(['detail', 'draft', 'duplicates', 'issues', 'items', 'meta', 'po', 'pos', 'questions', 'quotation-image', 'quotation-options', 'quote', 'quotes', 'resources', 'sources'], $implementedViews);
        $this->assertSame('implemented', $spec['paths']['/api/marketing/whatsapp/status']['get']['x-laravel-implementation']);
        $this->assertSame('#/components/schemas/LegacyWhatsAppStatus', $spec['paths']['/api/marketing/whatsapp/status']['get']['responses']['200']['content']['application/json']['schema']['$ref']);
        $this->assertSame('implemented', $spec['paths']['/api/backup']['get']['x-laravel-implementation']);
        $this->assertSame('#/components/schemas/LegacyBackup', $spec['paths']['/api/backup']['get']['responses']['200']['content']['application/json']['schema']['$ref']);
        $implementedActions = $spec['paths']['/api']['post']['x-laravel-implemented-actions'];
        sort($implementedActions);
        $this->assertSame(['add-client', 'add-terms-template', 'apply-deduplication', 'approve', 'cleanup-content', 'content', 'delete-draft', 'import-rates', 'number-records', 'organise', 'question', 'quotation-number', 'quotation-tracking', 'rate', 'recipe', 'resolve', 'resource', 'save-item', 'seed', 'seed-complete', 'unit', 'upload-quotation-image'], $implementedActions);
        $pendingActions = $spec['paths']['/api']['post']['x-laravel-pending-actions'];
        sort($pendingActions);
        $this->assertSame(['approve-quote', 'autosave-quote', 'save-quote'], $pendingActions);
        $requestSchemas = collect($spec['paths']['/api']['post']['requestBody']['content']['application/json']['schema']['anyOf'])
            ->pluck('$ref')->all();
        foreach (['LegacyApproveQuoteRequest', 'LegacyAutosaveQuoteRequest', 'LegacySaveQuoteRequest'] as $schema) {
            $this->assertContains('#/components/schemas/'.$schema, $requestSchemas, "Missing documented contract for pending action {$schema}");
        }

        foreach ($cases as $path => $source) {
            $operation = $spec['paths'][$path]['post'];
            $this->assertSame('pending', $operation['x-laravel-implementation']);
            $contents = file_get_contents(base_path($source['file']));
            $this->assertNotFalse($contents, "Missing shipped handler for {$path}");
            preg_match_all('/if\\(([A-Za-z_$][A-Za-z0-9_$]*)===`([^`]+)`\\)/', $contents, $matches, PREG_SET_ORDER);
            $observed = [];
            foreach ($matches as $match) {
                if ($match[1] === $source['selector']) {
                    $observed[] = $match[2];
                }
            }
            $observed = array_values(array_unique($observed));
            $documented = $operation['x-actions-observed-in-shipped-handler'];
            sort($observed);
            sort($documented);
            $this->assertSame($observed, $documented, "Swagger action inventory drifted for {$path}");

            if ($source['read_selector'] !== null) {
                $readStart = strpos($contents, 'async function oe(e)');
                $readEnd = strpos($contents, 'async function se(e)', $readStart);
                $this->assertNotFalse($readStart, 'Missing shipped GET dispatcher.');
                $this->assertNotFalse($readEnd, 'Missing shipped POST dispatcher.');
                $readContents = substr($contents, $readStart, $readEnd - $readStart);
                preg_match_all('/\\br===`([^`]+)`/', $readContents, $viewMatches);
                $observedViews = array_values(array_unique($viewMatches[1]));
                $observedViews = array_values(array_unique($observedViews));
                $documentedViews = $spec['paths'][$path]['get']['x-views-observed-in-shipped-handler'];
                sort($observedViews);
                sort($documentedViews);
                $this->assertSame($observedViews, $documentedViews, "Swagger view inventory drifted for {$path}");
            }
        }
    }

    public function test_legacy_seed_completion_refuses_to_mark_an_incomplete_dataset_as_initialized(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });
        $sessionId = str_repeat('b', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        config(['database.connections.legacy' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('legacy');
        foreach (['items', 'sources', 'history', 'resources'] as $tableName) {
            Schema::connection('legacy')->create($tableName, static function (Blueprint $table): void {
                $table->string('id')->primary();
            });
            DB::connection('legacy')->table($tableName)->insert(['id' => 'fixture']);
        }

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'seed-complete'])
            ->assertStatus(500)
            ->assertJsonPath('error', 'Database initialization is incomplete.');
        $this->assertFalse(DB::connection('legacy')->getSchemaBuilder()->hasTable('imports'));
    }

    public function test_legacy_content_cleanup_preserves_audit_and_supports_non_destructive_preview(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });
        $sessionId = str_repeat('c', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        config(['database.connections.legacy' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('legacy');
        $legacySchema = Schema::connection('legacy');
        $legacySchema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        DB::connection('legacy')->table('items')->insert(['id' => 'ITEM-1']);
        $legacySchema->create('item_content', static function (Blueprint $table): void {
            $table->string('item_id')->primary(); $table->string('title')->nullable(); $table->text('description')->nullable();
            $table->string('version')->nullable(); $table->string('updated')->nullable();
        });
        DB::connection('legacy')->table('item_content')->insert([
            'item_id' => 'ITEM-1', 'title' => 'incudling 12mm', 'description' => 'the the work', 'version' => 'Imported', 'updated' => '2026-01-01',
        ]);
        $legacySchema->create('content_cleanup_audit', static function (Blueprint $table): void {
            $table->string('item_id')->primary(); $table->text('before_title'); $table->text('before_description');
            $table->text('after_title'); $table->text('after_description'); $table->string('updated');
        });

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'cleanup-content', 'offset' => 0, 'preview' => true])
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('next_offset', null);
        $this->assertSame('incudling 12mm', DB::connection('legacy')->table('item_content')->value('title'));
        $this->assertDatabaseCount('content_cleanup_audit', 0, 'legacy');

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'cleanup-content', 'offset' => 0])
            ->assertOk()->assertJsonPath('changed', 1)->assertJsonPath('skipped', []);
        $this->assertSame('Including 12 mm', DB::connection('legacy')->table('item_content')->value('title'));
        $this->assertSame('The work', DB::connection('legacy')->table('item_content')->value('description'));
        $this->assertSame('incudling 12mm', DB::connection('legacy')->table('content_cleanup_audit')->value('before_title'));
        $this->assertSame('Manual', DB::connection('legacy')->table('item_content')->value('version'));
    }

    public function test_legacy_organise_imports_verified_content_in_batches_without_overwriting_manual_edits(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });
        $sessionId = str_repeat('d', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        $payload = json_decode(file_get_contents(resource_path('legacy/organized-content.json')), true, flags: JSON_THROW_ON_ERROR);
        $manual = $payload[0];
        $automatic = $payload[1];
        $legacyDriver = (string) env('LEGACY_TEST_CONNECTION', 'sqlite');
        if ($legacyDriver === 'sqlite') {
            $legacyConnection = [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ];
        } else {
            $this->assertContains($legacyDriver, ['mysql', 'mariadb']);
            $legacyConnection = config('database.connections.'.$legacyDriver);
            $legacyConnection['database'] = config('database.connections.mariadb.database');
        }
        config(['database.connections.legacy' => $legacyConnection]);
        DB::purge('legacy');
        $legacySchema = Schema::connection('legacy');
        $legacySchema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        DB::connection('legacy')->table('items')->insert([['id' => $manual['id']], ['id' => $automatic['id']]]);
        $legacySchema->create('item_content', static function (Blueprint $table): void {
            $table->string('item_id')->primary(); $table->string('title')->nullable(); $table->text('description')->nullable();
            $table->text('provenance')->nullable(); $table->string('version')->nullable(); $table->string('updated')->nullable();
        });
        DB::connection('legacy')->table('item_content')->insert([
            'item_id' => $manual['id'], 'title' => 'Manual title', 'description' => 'Manual description',
            'provenance' => '{}', 'version' => 'Manual', 'updated' => '2026-01-01',
        ]);

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'organise', 'offset' => 0])
            ->assertOk()->assertJsonPath('next', 80)->assertJsonPath('total', 2099);
        $rows = DB::connection('legacy')->table('item_content')->orderBy('item_id')->get()->keyBy('item_id');
        $this->assertSame('Manual title', $rows[$manual['id']]->title);
        $this->assertSame('Manual', $rows[$manual['id']]->version);
        $this->assertSame($automatic['title'], $rows[$automatic['id']]->title);
        $this->assertSame($automatic['description'], $rows[$automatic['id']]->description);
        $this->assertSame('content-v4', $rows[$automatic['id']]->version);
        $this->assertSame($automatic['source_id'], json_decode($rows[$automatic['id']]->provenance, true, flags: JSON_THROW_ON_ERROR)['source_id']);
    }

    public function test_legacy_seed_imports_all_stages_in_resumable_idempotent_batches(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary(); $table->json('identity_json');
            $table->dateTime('expires_at', 6); $table->dateTime('created_at', 6);
        });
        $sessionId = str_repeat('e', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        $legacyDriver = (string) env('LEGACY_TEST_CONNECTION', 'sqlite');
        if ($legacyDriver === 'sqlite') {
            $legacyConnection = [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ];
        } else {
            $this->assertContains($legacyDriver, ['mysql', 'mariadb']);
            $legacyConnection = config('database.connections.'.$legacyDriver);
            $legacyConnection['database'] = config('database.connections.mariadb.database');
        }
        config(['database.connections.legacy' => $legacyConnection]);
        DB::purge('legacy');
        $legacySchema = Schema::connection('legacy');
        $legacySchema->create('categories', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('name'); });
        $legacySchema->create('sources', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('name'); $table->text('data'); });
        $legacySchema->create('specifications', static function (Blueprint $table): void { $table->string('id')->primary(); $table->text('description'); $table->text('details'); });
        $legacySchema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('category_id')->nullable(); $table->string('spec_id')->nullable();
            $table->string('unit')->nullable(); $table->decimal('rate', 18, 4)->nullable(); $table->decimal('historical_max', 18, 4)->nullable();
            $table->boolean('manual_lock')->default(false); $table->string('status'); $table->string('condition_source')->nullable();
        });
        $legacySchema->create('history', static function (Blueprint $table): void { $table->string('id', 255)->primary(); $table->string('item_id'); $table->string('source_id'); $table->decimal('rate', 18, 4)->nullable(); $table->text('data'); });
        $legacySchema->create('resources', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('kind'); $table->text('description'); $table->string('unit'); $table->decimal('rate', 18, 4)->nullable(); $table->string('status'); $table->text('data'); });
        $legacySchema->create('issues', static function (Blueprint $table): void { $table->increments('id'); $table->string('source_id')->nullable(); $table->string('kind'); $table->text('data'); $table->string('status'); });
        $legacySchema->create('questions', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('item_id'); $table->text('question'); $table->text('answer')->nullable(); $table->string('status'); });
        $legacySchema->create('imports', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('created'); $table->text('details'); });

        $payload = json_decode(file_get_contents(resource_path('legacy/seed-data.json')), true, flags: JSON_THROW_ON_ERROR);
        $stages = ['categories', 'sources', 'specs', 'items', 'history', 'resources', 'issues', 'questions'];
        foreach ($stages as $stage) {
            $total = in_array($stage, ['specs', 'items', 'questions'], true) ? count($payload['items']) : count($payload[$stage]);
            $expectedNext = min(80, $total);
            $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
                ->postJson('/api', ['action' => 'seed', 'stage' => $stage, 'offset' => 0])
                ->assertOk()->assertJsonPath('next', $expectedNext)->assertJsonPath('total', $total);
        }

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'seed', 'stage' => 'categories', 'offset' => 0])
            ->assertOk()->assertJsonPath('next', 9);
        $this->assertDatabaseCount('categories', 9, 'legacy');
        $this->assertDatabaseCount('sources', 80, 'legacy');
        $this->assertDatabaseCount('specifications', 80, 'legacy');
        $this->assertDatabaseCount('items', 80, 'legacy');
        $this->assertDatabaseCount('history', 80, 'legacy');
        $this->assertDatabaseCount('resources', 80, 'legacy');
        $this->assertDatabaseCount('issues', 80, 'legacy');
        $this->assertDatabaseCount('questions', 80, 'legacy');
        $firstItem = $payload['items'][0];
        $this->assertSame($firstItem['source'] ?? $firstItem['condition_source'], DB::connection('legacy')->table('items')->where('id', $firstItem['id'])->value('condition_source'));
        $this->assertSame('Q-'.$firstItem['id'], DB::connection('legacy')->table('questions')->where('item_id', $firstItem['id'])->value('id'));

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'seed-complete'])
            ->assertStatus(500)->assertJsonPath('error', 'Database initialization is incomplete.');
        $this->assertDatabaseMissing('imports', ['id' => 'initial-complete'], 'legacy');
    }

    public function test_legacy_seed_completion_records_shipped_statistics_idempotently_after_required_counts(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary(); $table->json('identity_json');
            $table->dateTime('expires_at', 6); $table->dateTime('created_at', 6);
        });
        $sessionId = str_repeat('f', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        config(['database.connections.legacy' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('legacy');
        foreach (['items' => 2099, 'sources' => 119, 'history' => 2577, 'resources' => 352] as $tableName => $count) {
            Schema::connection('legacy')->create($tableName, static function (Blueprint $table): void {
                $table->string('id')->primary();
            });
            foreach (array_chunk(range(1, $count), 300) as $chunk) {
                DB::connection('legacy')->table($tableName)->insert(array_map(
                    fn (int $id): array => ['id' => $tableName.'-'.$id],
                    $chunk,
                ));
            }
        }
        Schema::connection('legacy')->create('imports', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('created'); $table->text('details');
        });

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'seed-complete'])->assertOk()->assertJsonPath('ok', true);
        $stats = json_decode(DB::connection('legacy')->table('imports')->where('id', 'initial-complete')->value('details'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(124, $stats['folder_files']);
        $this->assertSame(2577, $stats['historical_rows']);
        $this->assertSame(894, $stats['errors']);

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'seed-complete'])->assertOk();
        $this->assertDatabaseCount('imports', 1, 'legacy');
    }

    private function existingApiInventory(): array
    {
        return [
            'GET /auth/config', 'POST /auth/microsoft', 'POST /auth/logout', 'GET /auth/me',
            'GET /health/live', 'GET /health/ready', 'GET /api/health', 'GET /api/backup', 'GET /api/marketing/whatsapp/status', 'GET /api', 'POST /api', 'GET /api/v1/mboq/catalog', 'GET /api/v1/mboq/items/{itemId}',
            'POST /api/v1/mboq/rates/proposals', 'PATCH /api/v1/mboq/rates/proposals/{proposalId}',
            'POST /api/v1/mboq/rates/proposals/{proposalId}/approve', 'GET /api/v1/mboq/quotations', 'POST /api/v1/mboq/quotations',
            'GET /api/v1/mboq/quotations/{quotationId}', 'PATCH /api/v1/mboq/quotations/{quotationId}',
            'POST /api/v1/mboq/quotations/{quotationId}/submit', 'POST /api/v1/mboq/quotations/{quotationId}/approve',
            'POST /api/v1/mboq/quotations/{quotationId}/revisions', 'POST /api/v1/mboq/quotations/{quotationId}/convert-to-po',
            'GET /api/v1/mboq/quotations/{quotationId}/export', 'GET /api/v1/mboq/purchase-orders',
            'GET /api/v1/mboq/purchase-orders/{purchaseOrderId}', 'POST /api/v1/mboq/purchase-orders/{purchaseOrderId}/approve',
            'POST /api/v1/mboq/purchase-orders/{purchaseOrderId}/amendments', 'GET /api/v1/mboq/clients',
            'GET /api/v1/mboq/suppliers', 'GET /api/v1/mboq/audit/events', 'GET /api/v1/elite/summary',
            'GET /api/v1/designbooth/capabilities', 'GET /api/v1/access/me', 'GET /api/v1/access/registry',
        ];
    }

    private function legacyDeployedApiInventory(): array
    {
        return [
            'POST /api',
            'GET /api/backup', 'GET /api/export',
            'GET /api/marketing', 'POST /api/marketing', 'POST /api/marketing/google/start',
            'GET /api/marketing/google/callback', 'POST /api/marketing/jobs',
            'GET /api/marketing/webhook', 'POST /api/marketing/webhook',
            'GET /api/marketing/whatsapp/status', 'GET /api/source-import', 'POST /api/source-import',
        ];
    }

    public function test_legacy_backup_exports_complete_schema_and_rows_with_role_scoped_marketing_data(): void
    {
        $adminSession = $this->createAdminHubSession();
        $memberSession = str_repeat('m', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $memberSession,
            'identity_json' => json_encode(['id' => 'member', 'email' => 'member@example.invalid', 'role' => 'member', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
        ]);
        $legacyDriver = (string) env('LEGACY_TEST_CONNECTION', 'sqlite');
        if ($legacyDriver === 'sqlite') {
            $legacyConnection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        } else {
            $this->assertContains($legacyDriver, ['mysql', 'mariadb']);
            $legacyConnection = config('database.connections.'.$legacyDriver);
            $legacyConnection['database'] = (string) env('LEGACY_TEST_DATABASE', config('database.connections.'.$legacyDriver.'.database'));
        }
        config(['database.connections.legacy' => $legacyConnection]);
        DB::purge('legacy');
        $legacySchema = Schema::connection('legacy');
        $legacySchema->create('items', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('description'); });
        $legacySchema->create('mkt_state', static function (Blueprint $table): void { $table->string('key')->primary(); $table->text('value'); });
        $legacySchema->create('mkt_contacts', static function (Blueprint $table): void { $table->string('id')->primary(); $table->string('email'); });
        DB::connection('legacy')->table('items')->insert(['id' => 'ITEM-1', 'description' => 'Preserved item']);
        DB::connection('legacy')->table('mkt_state')->insert(['key' => 'owner', 'value' => 'admin']);
        DB::connection('legacy')->table('mkt_contacts')->insert(['id' => 'CONTACT-1', 'email' => 'contact@example.invalid']);
        DB::connection('legacy')->unprepared('CREATE VIEW backup_items_view AS SELECT id, description FROM items');
        if ($legacyDriver === 'sqlite') {
            DB::connection('legacy')->unprepared('CREATE TRIGGER backup_items_after_insert AFTER INSERT ON items BEGIN SELECT NEW.id; END');
        } else {
            DB::connection('legacy')->unprepared('CREATE TRIGGER backup_items_after_insert AFTER INSERT ON items FOR EACH ROW SET @backup_item_id = NEW.id');
            DB::connection('legacy')->unprepared('CREATE PROCEDURE backup_test_routine() SELECT 1');
        }

        $this->getJson('/api/backup')->assertUnauthorized();
        $adminBackup = $this->withCredentials()->withUnencryptedCookie('hub_session', $adminSession)
            ->getJson('/api/backup')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="Elite-MBOQ-Live-Backup.json"')
            ->assertJsonPath('format', 'elite-mboq-backup')
            ->assertJsonPath('version', 1)
            ->assertJsonPath('tables.items.0.description', 'Preserved item')
            ->assertJsonPath('tables.mkt_contacts.0.email', 'contact@example.invalid')
            ->assertJsonPath('counts.mkt_contacts', 1);
        $this->assertNotEmpty($adminBackup->json('schema'));
        $schemaTypes = array_column($adminBackup->json('schema'), 'type');
        $this->assertContains('table', $schemaTypes);
        $this->assertContains('view', $schemaTypes);
        $this->assertContains('trigger', $schemaTypes);
        $tableDefinition = collect($adminBackup->json('schema'))->firstWhere('name', 'items')['sql'];
        $this->assertStringContainsString('CREATE TABLE', $tableDefinition);
        if ($legacyDriver !== 'sqlite') {
            $this->assertContains('procedure', $schemaTypes);
        }

        $this->withCredentials()->withUnencryptedCookie('hub_session', $memberSession)
            ->getJson('/api/backup')->assertOk()
            ->assertJsonPath('format', 'elite-mboq-backup')
            ->assertJsonPath('tables.items.0.description', 'Preserved item')
            ->assertJsonMissingPath('tables.mkt_state')
            ->assertJsonMissingPath('tables.mkt_contacts')
            ->assertJsonMissingPath('counts.mkt_contacts');
    }

    public function test_legacy_whatsapp_status_reports_not_configured_without_contacting_a_service(): void
    {
        $sessionId = $this->createAdminHubSession();
        config(['hub.whatsapp_reporting_url' => null, 'hub.whatsapp_reporting_token' => null]);
        Http::preventStrayRequests();

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api/marketing/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('state', 'not_configured')
            ->assertJsonPath('message', 'Whatomate is installed locally but its secure hosted reporting connection is not configured. The hosted Meta integration operates independently.');
        Http::assertNothingSent();
    }

    public function test_legacy_whatsapp_status_validates_the_test_only_service_contract(): void
    {
        $sessionId = $this->createAdminHubSession();
        config([
            'hub.whatsapp_reporting_url' => 'https://status.example.test/integration/status',
            'hub.whatsapp_reporting_token' => 'test-only-secret',
        ]);
        Http::fake(['https://status.example.test/integration/status' => Http::response([
            'schema_version' => 1,
            'mode' => 'meta-test-only',
            'sending_enabled' => true,
            'account_connected' => true,
            'metrics' => array_fill_keys(['contacts', 'suppressed', 'submitted', 'delivered', 'read', 'replies', 'failed'], 0),
        ])]);

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api/marketing/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('state', 'connected')
            ->assertJsonPath('mode', 'meta-test-only')
            ->assertJsonPath('sendingEnabled', true)
            ->assertJsonPath('accountConnected', true)
            ->assertJsonPath('metrics.contacts', 0)
            ->assertJsonPath('message', 'Meta test account connected. Production sending is unavailable.');

        Http::assertSent(fn (HttpClientRequest $request): bool =>
            $request->url() === 'https://status.example.test/integration/status'
            && $request->hasHeader('Authorization', 'Bearer test-only-secret')
        );
    }

    public function test_legacy_whatsapp_status_rejects_unsafe_urls_and_malformed_reports(): void
    {
        $sessionId = $this->createAdminHubSession();
        config([
            'hub.whatsapp_reporting_url' => 'http://status.example.test/integration/status',
            'hub.whatsapp_reporting_token' => 'test-only-secret',
        ]);
        Http::preventStrayRequests();

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api/marketing/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('state', 'unavailable')
            ->assertJsonMissingPath('mode');

        Http::fake(['https://status.example.test/integration/status' => Http::response(['redirect' => 'not-followed'], 302, [
            'Location' => 'https://unexpected.example.test/collect',
        ])]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api/marketing/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('state', 'unavailable')
            ->assertJsonMissingPath('mode')
            ->assertJsonMissingPath('redirect');
        Http::assertNothingSent();

        config(['hub.whatsapp_reporting_url' => 'https://status.example.test/integration/status']);
        Http::fake(['https://status.example.test/integration/status' => Http::response([
            'schema_version' => 1,
            'mode' => 'production',
            'sending_enabled' => true,
            'account_connected' => true,
            'metrics' => [],
        ])]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api/marketing/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('connected', false)
            ->assertJsonPath('state', 'unavailable')
            ->assertJsonMissingPath('mode');
    }

    private function createAdminHubSession(): string
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });

        $sessionId = str_repeat('9', 43);
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
        ]);

        return $sessionId;
    }

    public function test_health_and_swagger_pages_are_available_without_database_writes(): void
    {
        $this->getJson('/health/live')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->get('/docs/api')->assertOk()->assertSee('swagger-ui');
        $this->get('/docs/openapi.yaml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/yaml; charset=utf-8');
    }

    public function test_legacy_health_counts_tables_and_excludes_merged_duplicate_items(): void
    {
        config(['database.connections.legacy' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        \Illuminate\Support\Facades\DB::purge('legacy');
        $schema = Schema::connection('legacy');

        foreach (['item_content', 'sources', 'history', 'resources', 'issues', 'specifications', 'categories', 'quotations', 'merge_groups'] as $tableName) {
            $schema->create($tableName, static function (Blueprint $table): void {
                $table->string('id')->primary();
            });
            \Illuminate\Support\Facades\DB::connection('legacy')->table($tableName)->insert([
                ['id' => 'a'], ['id' => 'b'],
            ]);
        }

        $schema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('items')->insert([
            ['id' => 'master'], ['id' => 'duplicate'], ['id' => 'other'],
        ]);
        $schema->create('item_merges', static function (Blueprint $table): void {
            $table->string('duplicate_id')->primary();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('item_merges')->insert(['duplicate_id' => 'duplicate']);

        $response = $this->getJson('/api/health')->assertOk();
        $response->assertJsonPath('ok', true)
            ->assertJsonPath('counts.item_content', 2)
            ->assertJsonPath('counts.items', 3)
            ->assertJsonPath('counts.item_merges', 1)
            ->assertJsonPath('counts.active_items', 2);
    }

    public function test_legacy_root_api_preserves_purchase_order_resource_and_image_views(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });
        $sessionId = str_repeat('a', 43);
        \Illuminate\Support\Facades\DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        config(['database.connections.legacy' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        \Illuminate\Support\Facades\DB::purge('legacy');
        $schema = Schema::connection('legacy');
        $schema->create('purchase_orders', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('quote_id')->nullable(); $table->string('po_number');
            $table->string('quote_number')->nullable(); $table->string('client')->nullable(); $table->string('project')->nullable();
            $table->text('snapshot'); $table->string('created')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('purchase_orders')->insert([
            'id' => 'PO-1', 'quote_id' => 'Q-1', 'po_number' => 'PO-2026-1', 'quote_number' => 'QT-2026-1',
            'client' => 'Client', 'project' => 'Project', 'snapshot' => json_encode(['quote' => ['client' => 'Client']], JSON_THROW_ON_ERROR), 'created' => '2026-01-01',
        ]);
        $schema->create('resources', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('kind'); $table->text('description'); $table->string('unit');
            $table->float('rate'); $table->string('status'); $table->text('data');
        });
        $schema->create('categories', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('name');
        });
        $schema->create('record_numbers', static function (Blueprint $table): void {
            $table->string('kind'); $table->string('entity_id'); $table->string('label');
            $table->string('scope')->nullable(); $table->integer('sequence')->nullable();
        });
        $schema->create('number_counters', static function (Blueprint $table): void {
            $table->string('scope')->primary(); $table->integer('value');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('categories')->insert(['id' => 'CAT-1', 'name' => 'Civil']);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('resources')->insert([
            'id' => 'R-1', 'kind' => 'Material', 'description' => 'Brick work', 'unit' => 'EA', 'rate' => 12.5, 'status' => 'Active', 'data' => '{}',
        ]);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('record_numbers')->insert([
            'kind' => 'resource:MAT-CW-', 'entity_id' => 'R-1', 'label' => 'MAT-CW-1',
        ]);
        $schema->create('clients', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('name'); $table->string('name_key')->unique(); $table->string('created')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('clients')->insert([
            'id' => 'C-1', 'name' => 'Existing Client', 'name_key' => 'existing client', 'created' => '2025-01-01',
        ]);
        $schema->create('quotations', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('client'); $table->string('project')->nullable(); $table->integer('revision');
            $table->string('parent_id')->nullable(); $table->string('status'); $table->float('tax')->nullable(); $table->text('terms')->nullable();
            $table->string('created')->nullable(); $table->string('location')->nullable(); $table->string('reference')->nullable();
            $table->text('custom_data')->nullable(); $table->string('amendment_po_id')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotations')->insert([
            ['id' => 'Q-2', 'client' => ' ACME ', 'project' => 'Project', 'revision' => 1, 'status' => 'Draft', 'tax' => 0, 'terms' => '', 'created' => '2026-02-01', 'custom_data' => '{}'],
            ['id' => 'Q-1', 'client' => 'Acme', 'project' => 'Project', 'revision' => 0, 'status' => 'Draft', 'tax' => 0, 'terms' => '', 'created' => '2026-01-01', 'custom_data' => '{"columns":[],"rows":[{"column":{"text":"A"}}]}'],
        ]);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('record_numbers')->insert([
            ['kind' => 'quote', 'entity_id' => 'Q-1', 'label' => 'QT-2026-1'],
            ['kind' => 'draft', 'entity_id' => 'D-1', 'label' => 'D-2026-1'],
        ]);
        $schema->create('quotation_drafts', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->text('data'); $table->string('quote_id')->nullable();
            $table->integer('version'); $table->string('updated'); $table->boolean('deleted')->default(false); $table->text('validation_issue')->nullable(); $table->string('actor')->nullable();
        });
        $schema->create('quotation_autosave_versions', static function (Blueprint $table): void {
            $table->string('draft_id'); $table->integer('version'); $table->string('updated');
            $table->primary(['draft_id', 'version']);
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotation_drafts')->insert([
            'id' => 'D-1', 'data' => '{"client":"Acme","lines":[{"id":"I-1","quantity":2,"unit":"EA","rate":5},{"id":"missing","quantity":1}]}', 'version' => 1, 'updated' => '2026-01-02', 'deleted' => 0,
        ]);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotation_drafts')->insert([
            'id' => 'D-Q1', 'data' => '{"client":"Acme","lines":[]}', 'quote_id' => 'Q-1', 'version' => 1,
            'updated' => '2026-01-03', 'deleted' => 0, 'validation_issue' => 'Missing details',
        ]);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotation_drafts')->insert([
            'id' => 'D-DEL', 'data' => '{"client":"Acme","lines":[]}', 'version' => 4, 'updated' => '2026-01-04', 'deleted' => 0,
        ]);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('record_numbers')->insert([
            'kind' => 'draft', 'entity_id' => 'D-Q1', 'label' => 'D-Q1-2026',
        ]);
        $schema->create('quotation_tracking', static function (Blueprint $table): void {
            $table->string('quote_id')->primary(); $table->string('status'); $table->string('po_number')->default(''); $table->string('updated');
        });
        $schema->create('quotation_lines', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('quote_id'); $table->string('item_id'); $table->integer('ordinal');
            $table->string('description'); $table->text('specification'); $table->string('unit'); $table->float('quantity');
            $table->float('rate'); $table->text('conditions')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotation_lines')->insert([
            'id' => 'L-1', 'quote_id' => 'Q-1', 'item_id' => 'I-1', 'ordinal' => 1, 'description' => 'Work', 'specification' => 'Spec', 'unit' => 'EA', 'quantity' => 2, 'rate' => 5,
        ]);
        $schema->create('quotation_line_approvals', static function (Blueprint $table): void {
            $table->string('line_id')->primary(); $table->string('status');
        });
        $schema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('category_id')->nullable(); $table->string('spec_id')->nullable();
            $table->float('rate')->nullable(); $table->float('historical_max')->nullable(); $table->boolean('manual_lock')->default(false);
            $table->string('status')->nullable(); $table->string('condition_source')->nullable(); $table->string('unit')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('items')->insert([
            'id' => 'I-1', 'category_id' => 'CAT-1', 'spec_id' => 'SP-1', 'rate' => 12, 'historical_max' => 10,
            'manual_lock' => 0, 'status' => 'Active', 'condition_source' => 'S-1', 'unit' => 'SFT',
        ]);
        $schema->create('specifications', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('description'); $table->text('details')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('specifications')->insert(['id' => 'SP-1', 'description' => 'Specification']);
        $schema->create('item_content', static function (Blueprint $table): void {
            $table->string('item_id')->primary(); $table->string('title')->nullable(); $table->text('description')->nullable();
            $table->text('provenance')->nullable(); $table->string('version')->nullable(); $table->string('updated')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('item_content')->insert(['item_id' => 'I-1', 'title' => 'Custom item title']);
        $schema->create('item_merges', static function (Blueprint $table): void {
            $table->string('duplicate_id')->primary(); $table->string('canonical_id')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('item_merges')->insert([
            'duplicate_id' => 'I-DUP', 'canonical_id' => 'I-1',
        ]);
        $schema->create('imports', static function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        $schema->create('questions', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('item_id'); $table->text('question'); $table->text('answer')->nullable(); $table->string('status');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('questions')->insert([
            'id' => 'QST-1', 'item_id' => 'I-1', 'question' => 'Clarify finish', 'status' => 'Open',
        ]);
        $schema->create('issues', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('source_id')->nullable(); $table->string('kind');
            $table->text('data'); $table->text('resolution')->nullable(); $table->string('status');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('issues')->insert([
            'source_id' => 'S-1', 'kind' => 'review', 'data' => '{"context":"Imported"}', 'status' => 'Open',
        ]);
        $schema->create('sources', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('name'); $table->text('data');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('sources')->insert([
            'id' => 'S-1', 'name' => 'Source One', 'data' => '{"id":"S-1","name":"Source One","reference":"Ref1","conditions":"Use approved finish"}',
        ]);
        $schema->create('history', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('item_id'); $table->string('source_id'); $table->float('rate')->nullable(); $table->text('data');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('history')->insert([
            'id' => 'H-1', 'item_id' => 'I-1', 'source_id' => 'S-1', 'rate' => 15, 'data' => '{"sheet":"Sheet1","row":4}',
        ]);
        $schema->create('recipes', static function (Blueprint $table): void {
            $table->string('item_id')->primary(); $table->text('data');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('recipes')->insert(['item_id' => 'I-1', 'data' => '{"formula":"test"}']);
        $schema->create('rate_events', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('item_id'); $table->float('previous_rate')->nullable();
            $table->float('new_rate')->nullable(); $table->string('action'); $table->string('actor');
            $table->text('reason'); $table->string('created');
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('rate_events')->insert([
            'item_id' => 'I-1', 'action' => 'updated', 'actor' => 'Fixture', 'reason' => 'Initial event', 'created' => '2026-01-01',
        ]);
        $schema->create('merge_groups', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('canonical_id'); $table->text('data')->nullable(); $table->string('created')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('merge_groups')->insert([
            'id' => 'DG-0001', 'canonical_id' => 'I-1',
            'data' => '{"similarity":100,"canonical_before":{"description":"Original"},"selected_rate":12,"historical_max":10}',
            'created' => '2026-01-01',
        ]);
        $schema->create('merge_members', static function (Blueprint $table): void {
            $table->string('group_id'); $table->string('item_id'); $table->text('snapshot');
        });
        $schema->create('terms_templates', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('title'); $table->string('title_key')->unique(); $table->text('body'); $table->string('created')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('terms_templates')->insert([
            'id' => 'T-1', 'title' => 'Standard', 'title_key' => 'standard', 'body' => 'Terms', 'created' => '2025-01-01',
        ]);
        $schema->create('quotation_images', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->text('data'); $table->string('name')->nullable(); $table->string('created')->nullable();
        });
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotation_images')->insert(['id' => 'IMG-1', 'data' => base64_encode('image-bytes')]);

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=pos')->assertOk()->assertJsonPath('rows.0.po_number', 'PO-2026-1');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=duplicates')->assertOk()
            ->assertJsonPath('analysis.run_id', 'DEDUP-2026-10-13-V1')
            ->assertJsonPath('groups.0.id', 'DG-0001')
            ->assertJsonPath('groups.0.canonical_id', 'I-1')
            ->assertJsonPath('aliases.0.duplicate_id', 'I-DUP')
            ->assertJsonCount(6005, 'review');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'apply-deduplication', 'run_id' => 'stale', 'offset' => 0])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'apply-deduplication', 'run_id' => 'DEDUP-2026-10-13-V1', 'offset' => 0])
            ->assertOk()->assertJsonPath('results.0.status', 'Skipped: missing source')
            ->assertJsonPath('next_offset', 12);
        $this->assertDatabaseCount('merge_groups', 1, 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'delete-draft', 'id' => 'D-DEL', 'expectedVersion' => 3])->assertConflict();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'delete-draft', 'id' => 'D-Q1', 'expectedVersion' => 1])->assertConflict();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'delete-draft', 'id' => 'D-DEL', 'expectedVersion' => 4])->assertOk();
        $this->assertDatabaseHas('quotation_drafts', ['id' => 'D-DEL', 'version' => 5, 'deleted' => 1], 'legacy');
        $this->assertDatabaseHas('quotation_autosave_versions', ['draft_id' => 'D-DEL', 'version' => 5], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'delete-draft', 'id' => 'D-DEL', 'expectedVersion' => 4])->assertOk();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('keywords', [])->assertJsonPath('rows.0.description', 'Custom item title')
            ->assertJsonPath('rows.0.source_labels', 'Source 1');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=items&q=custom%20title&match=all')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('keywords', ['custom', 'title']);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=items&q=custom%20missing&match=any')->assertOk()->assertJsonPath('total', 1);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=items&table='.urlencode('{"filters":{"1":"Electrical"}}'))->assertOk()->assertJsonPath('total', 0);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=items&table='.urlencode('{"ranges":{"3":{"min":"13"}}}'))->assertOk()->assertJsonPath('total', 0);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=items&match=invalid')->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'number-records', 'report' => true])->assertOk()
            ->assertJsonPath('missing.0.kind', 'items')->assertJsonPath('missing.0.count', 1);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'number-records', 'stage' => 'invalid', 'offset' => 0])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'number-records', 'stage' => 'specifications', 'offset' => 0])->assertOk()
            ->assertJsonPath('processed', 1)->assertJsonPath('next_offset', null);
        $this->assertDatabaseHas('record_numbers', ['kind' => 'spec', 'entity_id' => 'SP-1', 'label' => 'SP1'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'number-records', 'stage' => 'items', 'offset' => 0])->assertOk();
        $this->assertDatabaseHas('record_numbers', ['kind' => 'item', 'entity_id' => 'I-1', 'label' => 'CW-1'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'quotation-number', 'id' => 'Q-1', 'number' => 'QT-26-28-45', 'expectedNumber' => 'QT-2026-1'])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'quotation-number', 'id' => 'Q-1', 'number' => 'QT-26-27-45', 'expectedNumber' => 'stale'])->assertConflict();
        $this->assertDatabaseHas('record_numbers', ['kind' => 'quote', 'entity_id' => 'Q-1', 'label' => 'QT-2026-1-R0'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'quotation-number', 'id' => 'Q-1', 'number' => ' qt-26-27-45-r0 ', 'expectedNumber' => 'QT-2026-1-R0'])
            ->assertOk()->assertJsonPath('number', 'QT-26-27-45-R0');
        $this->assertDatabaseHas('record_numbers', ['kind' => 'quote', 'entity_id' => 'Q-1', 'scope' => 'QT-26-27-', 'sequence' => 45, 'label' => 'QT-26-27-45-R0'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'import-rates', 'rows' => [
                ['id' => 'I-DUP', 'source_id' => 'missing-source', 'sheet' => 'Imported', 'row' => 8, 'rate' => 16],
            ]])->assertBadRequest();
        $this->assertDatabaseCount('history', 1, 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'import-rates', 'rows' => [
                ['id' => 'I-DUP', 'source_id' => 'S-1', 'sheet' => 'Imported', 'row' => 8, 'date' => '2026-04-01', 'rate' => 16],
            ]])->assertOk()->assertJsonPath('results.0.id', 'I-1')->assertJsonPath('results.0.status', 'Historical maximum updated');
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'historical_max' => 16, 'rate' => 16, 'status' => 'Review'], 'legacy');
        $this->assertDatabaseHas('history', ['item_id' => 'I-1', 'source_id' => 'S-1', 'rate' => 16], 'legacy');
        $this->assertDatabaseHas('rate_events', ['item_id' => 'I-1', 'action' => 'Historical import', 'reason' => 'S-1 / Imported / row 8'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=po&id=PO-1')->assertOk()
            ->assertJsonPath('isPO', true)->assertJsonPath('quote.tracking_status', 'PO Received');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=resources')->assertOk()
            ->assertJsonPath('rows.0.category', 'Civil')->assertJsonPath('rows.0.number', 'MAT-CW-1');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=quotation-options')->assertOk()
            ->assertJsonPath('clients.0.id', 'LEGACY-Q-1')->assertJsonPath('clients.0.name', 'Acme')
            ->assertJsonPath('clients.1.id', 'C-1')->assertJsonPath('templates.0.body', 'Terms');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=quotation-options')->assertOk()->assertJsonPath('clients.0.id', 'LEGACY-Q-1');
        $this->assertSame(2, \Illuminate\Support\Facades\DB::connection('legacy')->table('clients')->count());
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=quotes')->assertOk()
            ->assertJsonPath('drafts.0.number', 'D-2026-1')->assertJsonPath('rows.1.number', 'QT-26-27-45-R0')
            ->assertJsonPath('rows.1.unapproved_count', 1);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=quote&id=Q-1')->assertOk()
            ->assertJsonPath('quote.number', 'QT-26-27-45-R0')->assertJsonPath('receivedPO.id', 'PO-1')
            ->assertJsonPath('incomplete', true)->assertJsonPath('recovery.problems.0.message', 'Missing details')
            ->assertJsonPath('lines.0.approval_status', 'Not recorded')->assertJsonPath('lines.0.extra.column.text', 'A');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=issues')->assertOk()->assertJsonPath('rows.0.context', 'Imported');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=questions')->assertOk()->assertJsonPath('rows.0.description', 'Custom item title');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=sources')->assertOk()->assertJsonPath('rows.0.name', 'Source One')
            ->assertJsonPath('worksheets', []);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=detail&id=I-1')->assertOk()
            ->assertJsonPath('item.description', 'Custom item title')
            ->assertJsonPath('quotation_sources.0.label', 'Source 1')
            ->assertJsonPath('quotation_sources.0.locations.0', 'Sheet1 · row 4')
            ->assertJsonPath('history.0.rate', 16)
            ->assertJsonPath('history.0.percent', 0)
            ->assertJsonPath('conditions', 'Use approved finish')
            ->assertJsonPath('recipe.formula', 'test')
            ->assertJsonPath('events.0.action', 'Historical import');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=meta')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('content_count', 1)->assertJsonPath('initialized', false)
            ->assertJsonPath('stats.worksheets', 320)->assertJsonPath('stages.7.total', 2099);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->getJson('/api?action=draft')->assertOk()->assertJsonPath('draft.number', 'D-2026-1')
            ->assertJsonPath('draft.data.lines.0.description', 'Custom item title')
            ->assertJsonPath('draft.data.lines.0.sourceMissing', false)
            ->assertJsonPath('draft.data.lines.1.sourceMissing', true);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->get('/api?action=quotation-image&id=IMG-1')->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')->assertSee('image-bytes', false);

        $newClient = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'add-client', 'name' => '  New   Client  '])->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('client.name', 'New Client');
        $clientId = $newClient->json('client.id');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'add-client', 'name' => 'New Client'])->assertOk()
            ->assertJsonPath('client.id', $clientId);
        $this->assertSame(3, \Illuminate\Support\Facades\DB::connection('legacy')->table('clients')->count());
        $template = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'add-terms-template', 'title' => '  Project   Terms ', 'body' => '  Full terms  '])->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('template.title', 'Project Terms')->assertJsonPath('template.body', 'Full terms');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'add-terms-template', 'title' => 'Project Terms', 'body' => 'Other terms'])->assertConflict();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'add-client', 'name' => ''])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'question', 'id' => 'QST-1', 'answer' => '  Confirmed finish  '])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('questions', ['id' => 'QST-1', 'answer' => '  Confirmed finish  ', 'status' => 'Resolved'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'question', 'id' => 'QST-1', 'answer' => '  '])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'resolve', 'id' => 1, 'resolution' => '  Reviewed and fixed  '])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('issues', ['id' => 1, 'resolution' => '  Reviewed and fixed  ', 'status' => 'Resolved'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'resolve', 'id' => 1, 'resolution' => ''])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'unit', 'id' => 'I-DUP', 'unit' => 'SQM'])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'unit' => 'SQM', 'manual_lock' => 1, 'status' => 'Review'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'unit', 'id' => 'I-1', 'unit' => 'EA'])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'rate', 'id' => 'I-DUP', 'rate' => 18.5, 'reason' => '  Verified supplier quote  '])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 18.5, 'manual_lock' => 1, 'status' => 'Review'], 'legacy');
        $this->assertDatabaseHas('rate_events', ['item_id' => 'I-1', 'previous_rate' => 16, 'new_rate' => 18.5, 'action' => 'Manual rate update', 'reason' => '  Verified supplier quote  '], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'rate', 'id' => 'I-1', 'rate' => -1, 'reason' => 'Invalid'])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'approve', 'id' => 'I-DUP', 'reason' => '  Scope confirmed  '])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('rate_events', ['item_id' => 'I-1', 'action' => 'Rate approved', 'reason' => '  Scope confirmed  '], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'approve', 'id' => 'I-1', 'reason' => ''])->assertBadRequest();
        $resource = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'resource', 'kind' => 'Material', 'description' => 'Brick work', 'unit' => 'CUM',
                'rate' => 8.5, 'category_id' => 'CAT-1', 'basis' => 'Supplier quote', 'date' => '2026-12-02'])
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('number', 'MAT-CW-1');
        $resourceId = $resource->json('id');
        $this->assertDatabaseHas('resources', ['id' => $resourceId, 'kind' => 'Material', 'rate' => 8.5, 'status' => 'Review'], 'legacy');
        $resourceData = json_decode(\Illuminate\Support\Facades\DB::connection('legacy')->table('resources')->where('id', $resourceId)->value('data'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('CAT-1', $resourceData['category_id']);
        $this->assertSame('Supplier quote', $resourceData['basis']);
        $this->assertSame('admin@example.invalid', $resourceData['actor']);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'resource', 'id' => $resourceId, 'kind' => 'Material', 'description' => 'Brick work updated',
                'unit' => 'CUM', 'rate' => 9, 'category_id' => 'CAT-1', 'status' => 'Approved'])
            ->assertOk()->assertJsonPath('number', 'MAT-CW-1');
        $this->assertDatabaseHas('resources', ['id' => $resourceId, 'description' => 'Brick work updated', 'rate' => 9, 'status' => 'Approved'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'resource', 'kind' => 'Material', 'description' => 'Brick', 'unit' => 'CUM', 'rate' => -1])->assertBadRequest();
        $recipe = ['lines' => [
            ['kind' => 'Material', 'resource_id' => $resourceId, 'quantity' => 2, 'factor' => 1.5, 'wastage' => 10],
            ['kind' => 'Labour', 'client_supplied' => true],
            ['kind' => 'Hardware', 'client_supplied' => true],
        ], 'transport' => 2, 'overheads' => 10, 'margin' => 20];
        $recipeResponse = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'recipe', 'id' => 'I-DUP', 'recipe' => $recipe])->assertOk();
        $estimate = $recipeResponse->json('estimate');
        $this->assertEqualsWithDelta(29.7, $estimate['Material'], 0.000001);
        $this->assertEqualsWithDelta(31.7, $estimate['direct'], 0.000001);
        $this->assertEqualsWithDelta(34.87, $estimate['cost'], 0.000001);
        $this->assertEqualsWithDelta(43.5875, $estimate['selling'], 0.000001);
        $storedRecipe = json_decode(\Illuminate\Support\Facades\DB::connection('legacy')->table('recipes')->where('item_id', 'I-1')->value('data'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsWithDelta(29.7, $storedRecipe['estimate']['Material'], 0.000001);
        $recipe['margin'] = 100;
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'recipe', 'id' => 'I-1', 'recipe' => $recipe])->assertBadRequest();
        $jpeg = "\xFF\xD8\xFF\xC0\x00\x11\x08\x00\x01\x00\x01\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00\xFF\xD9";
        $uploadedImage = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'upload-quotation-image', 'name' => str_repeat('x', 210), 'data' => base64_encode($jpeg)])
            ->assertOk();
        $imageId = $uploadedImage->json('id');
        $this->assertDatabaseHas('quotation_images', ['id' => $imageId, 'data' => base64_encode($jpeg), 'name' => str_repeat('x', 200)], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->get('/api?action=quotation-image&id='.$imageId)->assertOk();
        $this->assertSame($jpeg, $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->get('/api?action=quotation-image&id='.$imageId)->getContent());
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'upload-quotation-image', 'name' => 'bad.jpg', 'data' => base64_encode('not jpeg')])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'quotation-tracking', 'id' => 'Q-1', 'status' => 'PO Received', 'po_number' => 'PO-1'])->assertConflict()
            ->assertJsonPath('recovery.problems.0.message', 'Missing details');
        $this->assertDatabaseMissing('quotation_tracking', ['quote_id' => 'Q-1'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'quotation-tracking', 'id' => 'Q-1', 'status' => 'Invalid'])->assertBadRequest();
        \Illuminate\Support\Facades\DB::connection('legacy')->table('quotations')->insert([
            'id' => 'Q-3', 'client' => 'PO Client', 'project' => 'PO Project', 'revision' => 0, 'status' => 'Approved',
            'tax' => 0, 'terms' => '', 'created' => '2026-03-01', 'location' => '', 'reference' => '', 'custom_data' => '{}',
        ]);
        \Illuminate\Support\Facades\DB::connection('legacy')->table('record_numbers')->insert([
            'kind' => 'quote', 'entity_id' => 'Q-3', 'label' => 'QT-2026-3', 'scope' => 'QT-26-27-', 'sequence' => 3,
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'quotation-tracking', 'id' => 'Q-3', 'status' => 'PO Received', 'po_number' => ' po-2026-3 '])
            ->assertOk()->assertJsonPath('status', 'PO Received')->assertJsonPath('po_number', 'PO-2026-3');
        $this->assertDatabaseHas('quotation_tracking', ['quote_id' => 'Q-3', 'status' => 'PO Received', 'po_number' => 'PO-2026-3'], 'legacy');
        $purchaseOrder = \Illuminate\Support\Facades\DB::connection('legacy')->table('purchase_orders')->where('quote_id', 'Q-3')->first();
        $this->assertNotNull($purchaseOrder);
        $this->assertSame('QT-2026-3', $purchaseOrder->quote_number);
        $this->assertSame('QT-2026-3', json_decode($purchaseOrder->snapshot, true, flags: JSON_THROW_ON_ERROR)['quote']['number']);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'content', 'id' => 'I-DUP', 'title' => '  Manual title  ', 'description' => '  Manual description  '])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('item_content', ['item_id' => 'I-1', 'title' => 'Manual title', 'description' => 'Manual description', 'version' => 'Manual'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'content', 'id' => 'I-1', 'title' => "two\nlines", 'description' => 'Description'])->assertBadRequest();
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'save-item', 'id' => 'I-DUP', 'title' => '  Approved item  ', 'description' => '  Approved specification  ',
                'rate' => 11.25, 'unit' => 'KG'])->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 11.25, 'unit' => 'KG', 'manual_lock' => 1, 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('item_content', ['item_id' => 'I-1', 'title' => 'Approved item', 'description' => 'Approved specification', 'version' => 'Manual'], 'legacy');
        $this->assertDatabaseHas('rate_events', ['item_id' => 'I-1', 'action' => 'Item saved', 'reason' => 'Saved from item editor; rate and unit approved'], 'legacy');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', ['action' => 'save-item', 'id' => 'I-1', 'title' => 'Item', 'description' => 'Description', 'rate' => 2, 'unit' => 'EA'])->assertBadRequest();
    }

    public function test_readiness_reports_not_configured_without_attempting_a_database_connection(): void
    {
        config(['database.default' => 'mysql', 'database.connections.mysql.database' => '', 'database.connections.mysql.username' => '']);
        $this->getJson('/health/ready')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('database.mode', 'not_configured');
    }

    public function test_microsoft_id_token_becomes_a_persistent_normalized_session(): void
    {
        Schema::create('hub_sessions', function (Blueprint $table): void {
            $table->char('session_id', 43)->primary();
            $table->json('identity_json');
            $table->dateTime('expires_at', 6);
            $table->dateTime('created_at', 6);
        });

        $key = openssl_pkey_get_private($this->generatedTestPrivateKey());
        $details = openssl_pkey_get_details($key);
        $jwk = [
            'kid' => 'migration-test-key',
            'kty' => 'RSA',
            'use' => 'sig',
            'n' => $this->base64UrlEncode($details['rsa']['n']),
            'e' => $this->base64UrlEncode($details['rsa']['e']),
        ];
        Http::fake([
            'login.microsoftonline.com/*/discovery/v2.0/keys' => Http::response(['keys' => [$jwk]], 200),
        ]);

        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'kid' => $jwk['kid'], 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64UrlEncode(json_encode([
            'aud' => config('entra.client_id'),
            'iss' => 'https://login.microsoftonline.com/'.config('entra.tenant_id').'/v2.0',
            'tid' => config('entra.tenant_id'),
            'sub' => 'subject-123',
            'oid' => 'user-123',
            'email' => 'admin@example.invalid',
            'name' => 'Test Admin',
            'roles' => ['elite.admin'],
            'iat' => now()->timestamp,
            'nbf' => now()->timestamp,
            'exp' => now()->addHour()->timestamp,
        ], JSON_THROW_ON_ERROR));
        openssl_sign($header.'.'.$claims, $signature, $key, OPENSSL_ALGO_SHA256);
        $token = $header.'.'.$claims.'.'.$this->base64UrlEncode($signature);

        $response = $this->postJson('/auth/microsoft', ['idToken' => $token])->assertOk()->assertJson(['ok' => true]);
        $cookie = collect(explode(';', (string) $response->headers->get('Set-Cookie')))
            ->first(fn (string $part): bool => str_starts_with(trim($part), 'hub_session='));
        $this->assertNotNull($cookie);
        $sessionId = substr(trim($cookie), strlen('hub_session='));
        $this->assertSame(43, strlen($sessionId));

        $row = \Illuminate\Support\Facades\DB::table('hub_sessions')->where('session_id', $sessionId)->first();
        $identity = json_decode($row->identity_json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('admin', $identity['role']);
        $this->assertSame('user-123', $identity['id']);
        $this->assertArrayNotHasKey('idToken', $identity);

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/auth/me')
            ->assertOk()
            ->assertJsonPath('user.role', 'admin');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->get('/')
            ->assertOk()->assertSee('Elite Space Interiors');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->withHeader('X-Forwarded-Host', 'designbooth.example.test')->get('/')
            ->assertOk()->assertSee('Designbooth OS');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/access/me')
            ->assertOk()
            ->assertJsonPath('identity.id', 'user-123')
            ->assertJsonPath('permissions.0.allowed', true);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/access/registry')
            ->assertOk()
            ->assertJsonPath('features.0.key', 'mboq.quotations');
        Schema::create('mboq_catalog_items', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('organization_id');
            $table->string('category_id')->nullable();
            $table->string('category_name')->nullable();
            $table->string('spec_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('unit');
            $table->decimal('current_rate', 18, 4)->nullable();
            $table->decimal('historical_max', 18, 4)->nullable();
            $table->boolean('manual_lock')->default(false);
            $table->string('status');
            $table->string('source_sha256', 64);
            $table->dateTime('updated_at')->nullable();
        });
        $sourceHash = '7832EE43025F69F33507B1529B0B89C63F96FEBDEF4AB2E37E4168E61AE746F7';
        \Illuminate\Support\Facades\DB::table('mboq_catalog_items')->insert([
            ['id' => 'M-1', 'organization_id' => 'elite-organization', 'category_id' => 'wood', 'category_name' => 'Wood', 'spec_id' => null, 'title' => 'Oak panel', 'description' => 'Solid oak', 'unit' => 'EA', 'current_rate' => 125.5, 'historical_max' => 130, 'manual_lock' => 0, 'status' => 'Review', 'source_sha256' => $sourceHash],
            ['id' => 'OTHER-ORG', 'organization_id' => 'other-org', 'category_id' => 'wood', 'category_name' => 'Wood', 'spec_id' => null, 'title' => 'Oak panel', 'description' => 'Other organization', 'unit' => 'EA', 'current_rate' => 999, 'historical_max' => 999, 'manual_lock' => 0, 'status' => 'Review', 'source_sha256' => $sourceHash],
        ]);
        Schema::create('mboq_catalog_rate_events', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('legacy_event_id');
            $table->string('item_id');
            $table->decimal('previous_rate', 18, 4)->nullable();
            $table->decimal('new_rate', 18, 4)->nullable();
            $table->string('action');
            $table->string('legacy_actor')->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('source_sha256', 64);
        });
        \Illuminate\Support\Facades\DB::table('mboq_catalog_rate_events')->insert([
            'legacy_event_id' => 'e1', 'item_id' => 'M-1', 'previous_rate' => 120, 'new_rate' => 125.5,
            'action' => 'Rate updated', 'legacy_actor' => 'fixture', 'reason' => 'verified', 'created_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/catalog?search=Oak')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', 'M-1')
            ->assertJsonPath('items.0.currentRate', 125.5);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/items/M-1')
            ->assertOk()
            ->assertJsonPath('rateHistory.0.legacyEventId', 'e1');
        Schema::create('mboq_quotations', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('organization_id'); $table->string('client_name')->nullable();
            $table->string('project_name')->nullable(); $table->integer('revision'); $table->string('parent_id')->nullable();
            $table->string('number_label')->nullable(); $table->string('status'); $table->decimal('tax', 8, 4)->nullable();
            $table->text('terms')->nullable(); $table->string('location')->nullable(); $table->string('reference_text')->nullable();
            $table->text('custom_data')->nullable(); $table->dateTime('created_at')->nullable(); $table->string('source_sha256', 64);
        });
        Schema::create('mboq_quotation_lines', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('quotation_id'); $table->string('item_id')->nullable();
            $table->integer('ordinal'); $table->text('description')->nullable(); $table->text('specification')->nullable();
            $table->string('unit')->nullable(); $table->decimal('quantity', 18, 4)->nullable(); $table->decimal('rate', 18, 4)->nullable();
            $table->text('conditions')->nullable(); $table->string('source_sha256', 64);
        });
        \Illuminate\Support\Facades\DB::table('mboq_quotations')->insert([
            'id' => 'Q-1', 'organization_id' => 'elite-organization', 'client_name' => 'Example Client', 'project_name' => 'Office',
            'revision' => 0, 'parent_id' => null, 'number_label' => 'Q-1', 'status' => 'Draft', 'tax' => 5,
            'terms' => 'Net 30', 'location' => null, 'reference_text' => null, 'custom_data' => null, 'created_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        \Illuminate\Support\Facades\DB::table('mboq_quotation_lines')->insert([
            'id' => 'Q-1:L1', 'quotation_id' => 'Q-1', 'item_id' => 'M-1', 'ordinal' => 0, 'description' => 'Oak panel',
            'specification' => null, 'unit' => 'EA', 'quantity' => 2, 'rate' => 125.5, 'conditions' => null, 'source_sha256' => $sourceHash,
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/quotations?search=Example')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.tax', 5);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/quotations', [
            'clientName' => 'Second Client', 'projectName' => 'Studio', 'tax' => 8, 'terms' => 'Net 15',
            'lines' => [['itemId' => 'M-1', 'description' => 'Oak desk', 'unit' => 'EA', 'quantity' => 1, 'rate' => 150]],
        ])->assertCreated()->assertJsonPath('status', 'Draft')->assertJsonPath('lines.0.description', 'Oak desk');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/quotations/Q-1')
            ->assertOk()->assertJsonPath('lines.0.quantity', 2);
        Schema::create('mboq_purchase_orders', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('organization_id'); $table->string('quotation_id')->nullable();
            $table->string('po_number'); $table->string('quote_number')->nullable(); $table->string('client_name')->nullable();
            $table->string('project_name')->nullable(); $table->string('status'); $table->text('snapshot')->nullable();
            $table->dateTime('created_at')->nullable(); $table->string('source_sha256', 64);
        });
        Schema::create('mboq_purchase_order_actions', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('purchase_order_id'); $table->string('action');
            $table->string('actor_subject'); $table->string('actor_name')->nullable(); $table->text('reason')->nullable();
            $table->text('payload')->nullable(); $table->dateTime('created_at')->nullable(); $table->string('source_sha256', 64);
        });
        \Illuminate\Support\Facades\DB::table('mboq_purchase_orders')->insert([
            'id' => 'PO-1', 'organization_id' => 'elite-organization', 'quotation_id' => 'Q-1', 'po_number' => 'PO-0001',
            'quote_number' => 'Q-1', 'client_name' => 'Example Client', 'project_name' => 'Office', 'status' => 'approved',
            'snapshot' => '{"quotationId":"Q-1"}', 'created_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        \Illuminate\Support\Facades\DB::table('mboq_purchase_order_actions')->insert([
            'id' => 'A-1', 'purchase_order_id' => 'PO-1', 'action' => 'approved', 'actor_subject' => 'user-123',
            'actor_name' => 'Test Admin', 'reason' => null, 'payload' => '{"ok":true}', 'created_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/purchase-orders?search=PO-0001')
            ->assertOk()->assertJsonPath('items.0.id', 'PO-1');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/purchase-orders/PO-1')
            ->assertOk()->assertJsonPath('snapshot.quotationId', 'Q-1')->assertJsonPath('actions.0.payload.ok', true);
        Schema::create('mboq_clients', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('organization_id'); $table->string('name');
            $table->string('name_key')->nullable(); $table->dateTime('created_at')->nullable(); $table->string('source_sha256', 64);
        });
        Schema::create('mboq_suppliers', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('organization_id'); $table->string('name');
            $table->string('email')->nullable(); $table->string('phone')->nullable(); $table->string('status');
            $table->dateTime('created_at')->nullable(); $table->string('source_sha256', 64);
        });
        \Illuminate\Support\Facades\DB::table('mboq_clients')->insert([
            'id' => 'C-1', 'organization_id' => 'elite-organization', 'name' => 'Example Client', 'name_key' => 'example client', 'created_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        \Illuminate\Support\Facades\DB::table('mboq_suppliers')->insert([
            'id' => 'S-1', 'organization_id' => 'elite-organization', 'name' => 'Example Supplier', 'email' => null, 'phone' => null, 'status' => 'active', 'created_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/clients')
            ->assertOk()->assertJsonPath('items.0.name', 'Example Client');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/suppliers')
            ->assertOk()->assertJsonPath('items.0.name', 'Example Supplier');
        Schema::create('mboq_audit_events', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('organization_id'); $table->string('event_type');
            $table->string('entity_id')->nullable(); $table->string('action'); $table->string('actor')->nullable();
            $table->text('summary')->nullable(); $table->dateTime('occurred_at')->nullable(); $table->string('source_sha256', 64);
        });
        \Illuminate\Support\Facades\DB::table('mboq_audit_events')->insert([
            'id' => 'EV-1', 'organization_id' => 'elite-organization', 'event_type' => 'quotation_status', 'entity_id' => 'Q-1',
            'action' => 'created', 'actor' => 'Test Admin', 'summary' => '{"status":"Draft"}', 'occurred_at' => now(), 'source_sha256' => $sourceHash,
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/mboq/audit/events?eventType=quotation_status')
            ->assertOk()->assertJsonPath('items.0.summary.status', 'Draft');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/designbooth/capabilities')
            ->assertOk()->assertJsonPath('graphFiles', 'not_configured')->assertJsonPath('metaWhatsApp', 'test_only_not_configured');
        Schema::create('legacy_import_rows', function (Blueprint $table): void {
            $table->bigIncrements('id'); $table->string('source_name'); $table->string('source_sha256', 64);
            $table->string('legacy_table_name'); $table->unsignedInteger('row_index'); $table->text('payload');
            $table->dateTime('imported_at')->nullable();
        });
        \Illuminate\Support\Facades\DB::table('legacy_import_rows')->insert([
            ['source_name' => 'fixture', 'source_sha256' => $sourceHash, 'legacy_table_name' => 'items', 'row_index' => 1, 'payload' => '{}', 'imported_at' => now()],
            ['source_name' => 'fixture', 'source_sha256' => $sourceHash, 'legacy_table_name' => 'items', 'row_index' => 2, 'payload' => '{}', 'imported_at' => now()],
            ['source_name' => 'fixture', 'source_sha256' => $sourceHash, 'legacy_table_name' => 'clients', 'row_index' => 1, 'payload' => '{}', 'imported_at' => now()],
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->getJson('/api/v1/elite/summary')
            ->assertOk()->assertJsonPath('source', 'isolated-migration-restore')->assertJsonPath('counts.items', 2)->assertJsonPath('totalRows', 3);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->patchJson('/api/v1/mboq/quotations/Q-1', [
            'clientName' => 'Example Client Updated', 'projectName' => 'Office', 'tax' => 7, 'terms' => 'Net 45',
            'lines' => [['itemId' => 'M-1', 'description' => 'Oak panel', 'unit' => 'EA', 'quantity' => 3, 'rate' => 125.5]],
        ])->assertOk()->assertJsonPath('clientName', 'Example Client Updated')->assertJsonPath('lines.0.quantity', 3);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/quotations/Q-1/submit')
            ->assertOk()->assertJsonPath('status', 'Awaiting approval');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/quotations/Q-1/approve')
            ->assertOk()->assertJsonPath('status', 'Approved');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/quotations/Q-1/revisions')
            ->assertCreated()->assertJsonPath('revision', 1)->assertJsonPath('parentId', 'Q-1');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->get('/api/v1/mboq/quotations/Q-1/export')
            ->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8')->assertSeeText('Example Client Updated');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/quotations/Q-1/convert-to-po')
            ->assertCreated()->assertJsonPath('status', 'draft');
        $newPurchaseOrderId = \Illuminate\Support\Facades\DB::table('mboq_purchase_orders')->where('quotation_id', 'Q-1')->where('status', 'draft')->value('id');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/purchase-orders/'.$newPurchaseOrderId.'/approve', ['reason' => 'Reviewed'])
            ->assertOk()->assertJsonPath('status', 'approved');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/purchase-orders/'.$newPurchaseOrderId.'/amendments', ['reason' => 'Scope change', 'payload' => ['lineCount' => 1]])
            ->assertCreated()->assertJsonPath('action', 'amendment_proposed');
        Schema::create('mboq_rate_proposals', function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('organization_id'); $table->string('item_id'); $table->decimal('proposed_rate', 18, 4);
            $table->string('status'); $table->text('reason'); $table->string('requested_by_subject'); $table->string('requested_by_name')->nullable();
            $table->string('reviewed_by_subject')->nullable(); $table->string('reviewed_by_name')->nullable(); $table->dateTime('reviewed_at')->nullable();
            $table->dateTime('created_at')->nullable(); $table->dateTime('updated_at')->nullable(); $table->string('source_sha256', 64);
        });
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/rates/proposals', [
            'itemId' => 'M-1', 'proposedRate' => 140, 'reason' => 'Supplier adjustment',
        ])->assertCreated()->assertJsonPath('status', 'proposed');
        $proposalId = \Illuminate\Support\Facades\DB::table('mboq_rate_proposals')->value('id');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->patchJson('/api/v1/mboq/rates/proposals/'.$proposalId, ['proposedRate' => 145])
            ->assertOk()->assertJsonPath('proposedRate', 145);
        $rateApproval = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/api/v1/mboq/rates/proposals/'.$proposalId.'/approve');
        $this->assertSame(200, $rateApproval->status(), $rateApproval->getContent());
        $rateApproval->assertJsonPath('proposedRate', 145)->assertJsonPath('status', 'approved');
        $this->assertDatabaseHas('mboq_catalog_items', ['id' => 'M-1', 'current_rate' => 145]);
        $this->getJson('/health/ready')->assertOk()
            ->assertJsonPath('database.mode', 'connected')
            ->assertJsonPath('database.mboqCatalog.catalogItems', 1)
            ->assertJsonPath('database.mboqCatalog.quotations', 3)
            ->assertJsonPath('integrations.graph.name', 'microsoft_graph')
            ->assertJsonPath('integrations.metaWhatsApp.reason', 'test_only_not_configured');
        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)->postJson('/auth/logout')->assertOk();
        $this->assertDatabaseMissing('hub_sessions', ['session_id' => $sessionId]);
    }

    public function test_access_control_endpoints_reject_requests_without_a_hub_session(): void
    {
        $this->getJson('/api/v1/access/me')->assertUnauthorized()->assertJsonPath('error', 'unauthorized');
        $this->getJson('/api/v1/access/registry')->assertUnauthorized()->assertJsonPath('error', 'unauthorized');
    }

    public function test_workspace_requires_a_session_and_shows_the_microsoft_sign_in_page(): void
    {
        $this->get('/')->assertOk()->assertSee('Secure workspace sign-in')->assertSee('/auth/config');
    }

    public function test_database_backed_runtime_tables_support_cache_sessions_and_queued_jobs(): void
    {
        (require base_path('database/migrations/2026_12_02_000001_create_hub_session_store.php'))->up();
        (require base_path('database/migrations/2026_12_02_000002_create_laravel_runtime_tables.php'))->up();

        config(['cache.default' => 'database', 'cache.stores.database.table' => 'laravel_cache']);
        \Illuminate\Support\Facades\Cache::put('migration-runtime-check', 'cached', 60);
        $this->assertSame('cached', \Illuminate\Support\Facades\Cache::get('migration-runtime-check'));

        config(['session.driver' => 'database', 'session.table' => 'laravel_sessions']);
        $session = app('session')->driver('database');
        $session->start();
        $session->put('migration-runtime-check', 'session-value');
        $session->save();
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('laravel_sessions')->count());

        config(['queue.connections.database.table' => 'laravel_jobs']);
        \Illuminate\Support\Facades\Queue::connection('database')->push(new NoopQueuedJob());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('laravel_jobs')->count());
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1])->assertExitCode(0);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('laravel_jobs')->count());
        $this->assertFalse(Schema::hasTable('mboq_quotations'), 'Runtime infrastructure migrations must not modify business tables.');
    }

    public function test_legacy_snapshot_import_is_hash_verified_and_idempotent(): void
    {
        Schema::create('legacy_import_rows', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('source_name');
            $table->char('source_sha256', 64);
            $table->string('legacy_table_name');
            $table->unsignedInteger('row_index');
            $table->json('payload');
            $table->dateTime('imported_at', 6)->useCurrent();
            $table->unique(['source_sha256', 'legacy_table_name', 'row_index']);
        });

        $file = storage_path('framework/testing/legacy-snapshot.json');
        file_put_contents($file, json_encode([
            'tables' => [
                'items' => [['id' => 'item-1'], ['id' => 'item-2']],
                'clients' => [['id' => 'client-1']],
                'empty' => [],
            ],
        ], JSON_THROW_ON_ERROR));
        $hash = hash_file('sha256', $file);

        try {
            $this->artisan('legacy:import-snapshot', ['file' => $file, '--source-sha256' => $hash])
                ->assertExitCode(0)
                ->expectsOutputToContain('"storedRowCount":3');

            $this->artisan('legacy:import-snapshot', ['file' => $file, '--source-sha256' => $hash])->assertExitCode(0);
            $this->assertDatabaseCount('legacy_import_rows', 3);
            $this->assertSame(2, (int) \Illuminate\Support\Facades\DB::table('legacy_import_rows')->distinct()->count('legacy_table_name'));
        } finally {
            @unlink($file);
        }
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function generatedTestPrivateKey(): string
    {
        $code = <<<'PHP'
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($key === false || ! openssl_pkey_export($key, $privateKey)) {
                exit(1);
            }
            echo base64_encode($privateKey);
            PHP;
        $environment = getenv();
        $environment['OPENSSL_CONF'] = base_path('tests/Fixtures/openssl.cnf');
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            $environment,
        );

        if (! is_resource($process)) {
            $this->fail('Unable to start the isolated RSA key fixture process.');
        }

        fclose($pipes[0]);
        $encoded = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $privateKey = base64_decode($encoded, true);

        $this->assertSame(0, $exitCode, 'RSA fixture generation failed: '.$error);
        $this->assertNotFalse($privateKey);

        return $privateKey;
    }
}
