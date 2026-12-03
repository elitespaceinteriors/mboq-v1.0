<?php

namespace Tests\Feature;

use App\Services\LegacyQuotationApprovalService;
use App\Services\LegacyQuotationSaveService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class LegacyQuotationApprovalServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $driver = (string) env('LEGACY_TEST_CONNECTION', 'sqlite');
        if ($driver !== 'sqlite') {
            $this->assertContains($driver, ['mysql', 'mariadb']);
            $this->assertNotEmpty(env('LEGACY_TEST_DATABASE'));
            $legacyConnection = config('database.connections.'.$driver);
            $legacyConnection['database'] = (string) env('LEGACY_TEST_DATABASE');
            config(['database.connections.legacy' => $legacyConnection]);
            DB::purge('legacy');
        }
        $schema = Schema::connection('legacy');

        $schema->create('categories', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
        });
        $schema->create('specifications', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->text('description');
            $table->text('details');
        });
        $schema->create('sources', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->text('data');
        });
        $schema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('category_id')->nullable();
            $table->string('spec_id')->nullable();
            $table->string('unit');
            $table->float('rate')->nullable();
            $table->float('historical_max')->nullable();
            $table->integer('manual_lock')->default(0);
            $table->string('status')->default('Review');
            $table->string('condition_source')->nullable();
        });
        $schema->create('item_content', static function (Blueprint $table): void {
            $table->string('item_id')->primary();
            $table->text('title');
            $table->text('description');
            $table->text('provenance');
            $table->string('version');
            $table->string('updated');
        });
        $schema->create('item_merges', static function (Blueprint $table): void {
            $table->string('duplicate_id')->primary();
            $table->string('canonical_id');
        });
        $schema->create('quotations', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('client')->nullable();
            $table->string('project')->nullable();
            $table->integer('revision')->default(0);
            $table->string('parent_id')->nullable();
            $table->string('status');
            $table->float('tax')->nullable();
            $table->text('terms')->nullable();
            $table->string('created')->nullable();
            $table->string('location')->default('');
            $table->string('reference')->default('');
            $table->text('custom_data')->default('{}');
            $table->string('amendment_po_id')->nullable();
        });
        $schema->create('quotation_lines', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('quote_id');
            $table->string('item_id')->nullable();
            $table->string('category_id')->nullable();
            $table->integer('ordinal');
            $table->text('description');
            $table->text('specification');
            $table->string('unit');
            $table->float('quantity');
            $table->float('rate')->nullable();
            $table->text('conditions');
        });
        $schema->create('quotation_drafts', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->text('data')->nullable();
            $table->string('quote_id')->nullable();
            $table->integer('version')->default(0);
            $table->string('updated')->nullable();
            $table->string('actor')->nullable();
            $table->string('parent_id')->nullable();
            $table->integer('deleted')->default(0);
            $table->text('validation_issue')->default('');
        });
        $schema->create('quotation_line_approvals', static function (Blueprint $table): void {
            $table->string('line_id')->primary();
            $table->string('status');
            $table->string('recorded');
        });
        $schema->create('quotation_variants', static function (Blueprint $table): void {
            $table->string('variant_id');
            $table->string('source_item_id');
            $table->string('quote_id');
            $table->string('actor');
            $table->string('created');
            $table->primary(['variant_id', 'source_item_id', 'quote_id']);
        });
        $schema->create('rate_events', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('item_id');
            $table->float('previous_rate')->nullable();
            $table->float('new_rate')->nullable();
            $table->string('action');
            $table->string('actor');
            $table->text('reason');
            $table->string('created');
        });
        $schema->create('quotation_autosave_versions', static function (Blueprint $table): void {
            $table->string('draft_id');
            $table->integer('version');
            $table->string('updated');
            $table->primary(['draft_id', 'version']);
        });
        $schema->create('number_counters', static function (Blueprint $table): void {
            $table->string('scope')->primary();
            $table->integer('value');
        });
        $schema->create('record_numbers', static function (Blueprint $table): void {
            $table->string('kind');
            $table->string('entity_id');
            $table->string('scope');
            $table->integer('sequence');
            $table->string('label');
            $table->primary(['kind', 'entity_id']);
        });
        $schema->create('purchase_orders', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('quote_id')->nullable();
            $table->string('po_number')->nullable();
            $table->string('created')->nullable();
        });
        $schema->create('quotation_images', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->text('data')->nullable();
            $table->string('name')->nullable();
            $table->string('created')->nullable();
        });

        DB::connection('legacy')->table('categories')->insert([
            ['id' => 'CAT-1', 'name' => 'Civil Works'], ['id' => 'CAT-6', 'name' => 'Other'],
        ]);
        DB::connection('legacy')->table('specifications')->insert(['id' => 'SP-1', 'description' => 'Tile work', 'details' => 'Approved tile finish']);
        DB::connection('legacy')->table('items')->insert([
            'id' => 'I-1', 'category_id' => 'CAT-1', 'spec_id' => 'SP-1', 'unit' => 'SFT',
            'rate' => 10, 'historical_max' => 15, 'manual_lock' => 0, 'status' => 'Review', 'condition_source' => null,
        ]);
        DB::connection('legacy')->table('quotations')->insert(['id' => 'Q-1', 'status' => 'Draft', 'created' => '2026-01-15T00:00:00.000Z']);
    }

    protected function tearDown(): void
    {
        foreach (['quotation_line_approvals', 'quotation_autosave_versions', 'quotation_variants', 'quotation_lines', 'quotation_drafts', 'item_content', 'items', 'specifications', 'sources', 'categories', 'quotations', 'rate_events', 'item_merges', 'number_counters', 'record_numbers', 'purchase_orders', 'quotation_images'] as $table) {
            Schema::connection('legacy')->dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_approval_records_line_and_updates_rate_with_audit(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 2, 14);

        $result = app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $this->assertSame(['ok' => true], $result);
        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('quotation_line_approvals', ['line_id' => 'L-1', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 14, 'unit' => 'SFT', 'manual_lock' => 1, 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('rate_events', ['item_id' => 'I-1', 'action' => 'Quotation rate reviewed and approved', 'actor' => 'Reviewer'], 'legacy');
    }

    public function test_changed_specification_creates_a_deterministic_review_variant(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 2, 0, 'Tile work', 'Client-selected premium finish');

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $variantId = 'ESI-QV-'.strtoupper(substr(hash('sha256', json_encode(
            ['CAT-1', 'SFT', 'Tile work', 'Client-selected premium finish'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )), 0, 20));
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => $variantId], 'legacy');
        $this->assertDatabaseHas('items', ['id' => $variantId, 'rate' => 0, 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('quotation_variants', ['variant_id' => $variantId, 'source_item_id' => 'I-1', 'quote_id' => 'Q-1'], 'legacy');
    }

    public function test_new_quotation_item_is_accepted_and_created_from_the_item_id(): void
    {
        $description = 'New office partition';
        $specification = 'Providing and fixing 12 mm gypsum board partition including accessories';
        $this->line('L-NEW', 'NEW-client-entry-1', 'SFT', 2, 100, $description, $specification);

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $variantId = 'ESI-QV-'.strtoupper(substr(hash('sha256', json_encode(
            ['CAT-6', 'SFT', $description, $specification],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )), 0, 20));
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-NEW', 'item_id' => $variantId], 'legacy');
        $this->assertDatabaseHas('items', ['id' => $variantId, 'category_id' => 'CAT-6', 'unit' => 'SFT', 'rate' => 100, 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('specifications', ['id' => 'SP-QV-'.substr($variantId, 7), 'description' => $description, 'details' => $specification], 'legacy');
        $this->assertDatabaseHas('quotation_line_approvals', ['line_id' => 'L-NEW', 'status' => 'Approved'], 'legacy');
    }

    public function test_approve_quote_endpoint_enforces_session_permissions_and_approves_new_items(): void
    {
        $description = 'Route-level partition';
        $specification = 'Providing and installing 12 mm gypsum board partition with approved finish';
        $this->line('L-API', 'NEW-route-entry', 'SFT', 2, 75, $description, $specification);

        if (! Schema::hasTable('hub_sessions')) {
            Schema::create('hub_sessions', static function (Blueprint $table): void {
                $table->char('session_id', 43)->primary();
                $table->json('identity_json');
                $table->dateTime('expires_at', 6);
                $table->dateTime('created_at', 6);
            });
        }
        $memberSession = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::table('hub_sessions')->insert([
            'session_id' => $memberSession,
            'identity_json' => json_encode(['id' => 'member', 'email' => 'member@example.invalid', 'role' => 'member', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);

        $this->withCredentials()->withUnencryptedCookie('hub_session', $memberSession)
            ->postJson('/api', ['action' => 'approve-quote', 'id' => 'Q-1'])->assertUnauthorized();
        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Draft'], 'legacy');
        $this->assertDatabaseCount('quotation_line_approvals', 0, 'legacy');

        $adminSession = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::table('hub_sessions')->insert([
            'session_id' => $adminSession,
            'identity_json' => json_encode(['id' => 'admin', 'email' => 'admin@example.invalid', 'role' => 'admin', 'tenantId' => 'tenant'], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(), 'created_at' => now(),
        ]);
        $this->withCredentials()->withUnencryptedCookie('hub_session', $adminSession)
            ->postJson('/api', ['action' => 'approve-quote', 'id' => 'Q-1'])->assertOk()->assertJsonPath('ok', true);

        $variantId = 'ESI-QV-'.strtoupper(substr(hash('sha256', json_encode(
            ['CAT-6', 'SFT', $description, $specification],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )), 0, 20));
        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-API', 'item_id' => $variantId], 'legacy');
        $this->assertDatabaseHas('quotation_line_approvals', ['line_id' => 'L-API', 'status' => 'Approved'], 'legacy');
    }

    public function test_save_and_autosave_quote_actions_dispatch_through_the_authenticated_api(): void
    {
        $sessionId = $this->createHubSession('admin');

        $saved = $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', [
                'action' => 'save-quote',
                'client' => 'Acme',
                'project' => 'API saved quote',
                'tax' => 0,
                'lines' => [[
                    'id' => 'I-1', 'description' => 'Tile work', 'specification' => 'Approved tile finish',
                    'unit' => 'SFT', 'quantity' => 2, 'rate' => 14,
                ]],
            ])->assertOk()->assertJsonPath('ok', true);

        $this->assertDatabaseHas('quotations', [
            'id' => $saved->json('id'), 'client' => 'Acme', 'project' => 'API saved quote', 'status' => 'Approved',
        ], 'legacy');

        $this->withCredentials()->withUnencryptedCookie('hub_session', $sessionId)
            ->postJson('/api', [
                'action' => 'autosave-quote',
                'draftId' => 'ESI-D-api-route-dispatch',
                'expectedVersion' => 0,
                'client' => 'Acme',
                'project' => 'API autosaved quote',
                'tax' => 5,
                'lines' => [[
                    'id' => 'I-1', 'description' => 'Tile work', 'specification' => 'Approved tile finish',
                    'unit' => 'SFT', 'quantity' => 1, 'rate' => 12,
                ]],
            ])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('ready', true)->assertJsonPath('version', 1);

        $this->assertDatabaseHas('quotation_drafts', [
            'id' => 'ESI-D-api-route-dispatch', 'version' => 1, 'validation_issue' => '',
        ], 'legacy');
        $this->assertDatabaseHas('quotation_autosave_versions', [
            'draft_id' => 'ESI-D-api-route-dispatch', 'version' => 1,
        ], 'legacy');
    }

    public function test_technical_normalization_reuses_the_existing_item_for_equivalent_wording(): void
    {
        DB::connection('legacy')->table('specifications')->where('id', 'SP-1')->update(['details' => 'Providing and fixing 12 mm thick gypsum board partition including accessories']);
        $this->line('L-1', 'I-1', 'SFT', 2, 14, 'Tile work', 'Supply and install 12mm thickness gypsum board partition including accessories');

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => 'I-1'], 'legacy');
        $this->assertSame(0, DB::connection('legacy')->table('items')->where('id', 'like', 'ESI-QV-%')->count());
        $this->assertDatabaseCount('quotation_variants', 0, 'legacy');
    }

    public function test_deleted_master_items_are_not_selected_for_new_quotation_lines(): void
    {
        $description = 'Deleted candidate item';
        $specification = '12 mm gypsum board partition with approved finish';
        DB::connection('legacy')->table('specifications')->insert([
            'id' => 'SP-DELETED', 'description' => $description, 'details' => $specification,
        ]);
        DB::connection('legacy')->table('items')->insert([
            'id' => 'I-DELETED', 'category_id' => 'CAT-6', 'spec_id' => 'SP-DELETED', 'unit' => 'SFT',
            'rate' => 80, 'historical_max' => 80, 'manual_lock' => 0, 'status' => 'Deleted', 'condition_source' => null,
        ]);
        $this->line('L-DEL', 'NEW-deleted-candidate', 'SFT', 1, 50, $description, $specification);

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $variantId = 'ESI-QV-'.strtoupper(substr(hash('sha256', json_encode(
            ['CAT-6', 'SFT', $description, $specification],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )), 0, 20));
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-DEL', 'item_id' => $variantId], 'legacy');
        $this->assertDatabaseHas('items', ['id' => 'I-DELETED', 'status' => 'Deleted'], 'legacy');
        $this->assertDatabaseHas('items', ['id' => $variantId, 'status' => 'Approved', 'rate' => 50], 'legacy');
    }

    public function test_convertible_unit_rate_is_stored_in_master_unit(): void
    {
        $this->line('L-1', 'I-1', 'SQM', 2, 100, 'Tile work', 'Approved tile finish');

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $this->assertEqualsWithDelta(9.290304, (float) DB::connection('legacy')->table('items')->where('id', 'I-1')->value('rate'), 0.000001);
        $this->assertSame('SFT', DB::connection('legacy')->table('items')->where('id', 'I-1')->value('unit'));
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => 'I-1'], 'legacy');
    }

    public function test_non_convertible_unit_change_creates_a_separate_item_variant(): void
    {
        $this->line('L-1', 'I-1', 'KG', 2, 100, 'Tile work', 'Approved tile finish');
        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $variantId = 'ESI-QV-'.strtoupper(substr(hash('sha256', json_encode(
            ['CAT-1', 'KG', 'Tile work', 'Approved tile finish'],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )), 0, 20));
        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => $variantId], 'legacy');
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 10, 'unit' => 'SFT', 'manual_lock' => 0], 'legacy');
        $this->assertDatabaseHas('items', ['id' => $variantId, 'unit' => 'KG', 'rate' => 100, 'status' => 'Approved'], 'legacy');
    }

    public function test_active_draft_blocks_approval_of_a_draft_quote(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 2, 14);
        DB::connection('legacy')->table('quotation_drafts')->insert(['id' => 'D-1', 'quote_id' => 'Q-1', 'deleted' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Complete the working draft before approving');
        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');
    }

    public function test_merged_item_alias_is_replaced_with_its_canonical_id(): void
    {
        DB::connection('legacy')->table('item_merges')->insert(['duplicate_id' => 'I-ALIAS', 'canonical_id' => 'I-1']);
        $this->line('L-1', 'I-ALIAS', 'SFT', 1, 10);

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => 'I-1'], 'legacy');
        $this->assertDatabaseHas('quotation_line_approvals', ['line_id' => 'L-1', 'status' => 'Approved'], 'legacy');
    }

    public function test_conflicting_rates_for_the_same_item_roll_back_the_entire_approval(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 1, 10);
        $this->line('L-2', 'I-1', 'SFT', 2, 11);
        try {
            app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');
            $this->fail('A quotation must use one consistent rate for each item.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('different rates', $exception->getMessage());
        }

        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Draft'], 'legacy');
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 10, 'manual_lock' => 0], 'legacy');
        $this->assertDatabaseCount('quotation_line_approvals', 0, 'legacy');
        $this->assertDatabaseCount('rate_events', 0, 'legacy');
    }

    public function test_explicit_null_line_rate_is_rejected_and_rolls_back_approval(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 1, 10);
        DB::connection('legacy')->table('quotation_lines')->where('id', 'L-1')->update(['rate' => null]);

        try {
            app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');
            $this->fail('An explicit null rate must not fall back to the item master rate.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Enter a valid nonnegative selling rate for every quotation item, including explicit zero where intended', $exception->getMessage());
        }

        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Draft'], 'legacy');
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'rate' => null], 'legacy');
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 10, 'manual_lock' => 0], 'legacy');
        $this->assertDatabaseCount('quotation_line_approvals', 0, 'legacy');
        $this->assertDatabaseCount('rate_events', 0, 'legacy');
    }

    public function test_empty_line_category_falls_back_to_the_source_item_category(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 1, 10);
        DB::connection('legacy')->table('quotation_lines')->where('id', 'L-1')->update(['category_id' => '']);

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => 'I-1'], 'legacy');
        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('quotation_line_approvals', ['line_id' => 'L-1', 'status' => 'Approved'], 'legacy');
    }

    public function test_save_quote_persists_line_approval_rate_audit_and_numbers(): void
    {
        $saved = app(LegacyQuotationSaveService::class)->save([
            'client' => 'Acme', 'project' => 'Reception', 'tax' => 0, 'terms' => 'Terms',
            'customColumns' => [['id' => 'finish-note', 'title' => 'Finish note', 'type' => 'text']],
            'lines' => [[
                'id' => 'I-1', 'description' => 'Tile work', 'specification' => 'Approved tile finish',
                'unit' => 'SFT', 'quantity' => 3, 'rate' => 14,
                'extra' => ['finish-note' => ['text' => 'Client selected', 'imageId' => '']],
            ]],
        ], 'Reviewer', '2026-12-02T10:00:00.000Z');

        $this->assertTrue($saved['ok']);
        $this->assertSame(0, $saved['revision']);
        $this->assertSame(1, $saved['approved_items']);
        $this->assertStringStartsWith('QT-26-27-', $saved['number']);
        $this->assertDatabaseHas('quotations', ['id' => $saved['id'], 'client' => 'Acme', 'status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('quotation_lines', ['quote_id' => $saved['id'], 'item_id' => 'I-1', 'rate' => 14], 'legacy');
        $customData = json_decode((string) DB::connection('legacy')->table('quotations')->where('id', $saved['id'])->value('custom_data'), true);
        $this->assertSame('Client selected', $customData['rows'][0]['finish-note']['text']);
        $this->assertDatabaseHas('quotation_line_approvals', ['status' => 'Approved'], 'legacy');
        $this->assertDatabaseHas('rate_events', ['item_id' => 'I-1', 'action' => 'Quotation rate reviewed and approved'], 'legacy');
        $this->assertDatabaseHas('record_numbers', ['kind' => 'quote', 'entity_id' => $saved['id']], 'legacy');
        $this->assertDatabaseHas('record_numbers', ['kind' => 'item', 'entity_id' => 'I-1'], 'legacy');
    }

    public function test_autosave_is_versioned_idempotent_and_returns_the_saved_quote(): void
    {
        $request = [
            'draftId' => 'ESI-D-abcdefghijklmnop', 'expectedVersion' => 0,
            'client' => 'Acme', 'project' => 'Kitchen', 'tax' => 5, 'terms' => '',
            'lines' => [[
                'id' => 'I-1', 'description' => 'Tile work', 'specification' => 'Approved tile finish',
                'unit' => 'SFT', 'quantity' => 2, 'rate' => 12,
            ]],
        ];
        $service = app(LegacyQuotationSaveService::class);
        $saved = $service->autosave($request, 'Reviewer', '2026-12-02T10:00:00.000Z');

        $this->assertTrue($saved['ready']);
        $this->assertSame(1, $saved['version']);
        $this->assertSame('Approved', DB::connection('legacy')->table('quotations')->where('id', $saved['id'])->value('status'));
        $this->assertDatabaseHas('quotation_drafts', ['id' => $request['draftId'], 'quote_id' => $saved['id'], 'version' => 1], 'legacy');
        $this->assertDatabaseHas('quotation_autosave_versions', ['draft_id' => $request['draftId'], 'version' => 1], 'legacy');

        $replayed = $service->autosave($request, 'Reviewer', '2026-12-02T10:01:00.000Z');
        $this->assertTrue($replayed['ready']);
        $this->assertSame($saved['id'], $replayed['id']);
        $this->assertSame(1, $replayed['version']);
        $this->assertDatabaseCount('quotation_autosave_versions', 1, 'legacy');
    }

    public function test_save_quote_creates_numbered_revision_under_its_parent(): void
    {
        $saved = app(LegacyQuotationSaveService::class)->save([
            'client' => 'Acme', 'project' => 'Reception revision', 'tax' => 0, 'parentId' => 'Q-1',
            'lines' => [[
                'id' => 'I-1', 'description' => 'Tile work', 'specification' => 'Approved tile finish',
                'unit' => 'SFT', 'quantity' => 1, 'rate' => 10,
            ]],
        ], 'Reviewer', '2026-12-02T10:00:00.000Z');

        $this->assertSame(1, $saved['revision']);
        $this->assertFalse($saved['forked']);
        $this->assertDatabaseHas('quotations', ['id' => $saved['id'], 'parent_id' => 'Q-1', 'revision' => 1], 'legacy');
        $this->assertSame('QT-25-26-1-R1', $saved['number']);
        $this->assertDatabaseHas('number_counters', ['scope' => 'quotation-revisions:Q-1', 'value' => 1], 'legacy');
    }

    public function test_save_quote_forks_when_the_existing_quote_has_a_purchase_order(): void
    {
        DB::connection('legacy')->table('purchase_orders')->insert([
            'id' => 'PO-1', 'quote_id' => 'Q-1', 'po_number' => 'PO-2026-1', 'created' => '2026-02-01T00:00:00.000Z',
        ]);
        $saved = app(LegacyQuotationSaveService::class)->save([
            'quoteId' => 'Q-1', 'client' => 'Acme', 'project' => 'Reception amendment', 'tax' => 0,
            'lines' => [[
                'id' => 'I-1', 'description' => 'Tile work', 'specification' => 'Approved tile finish',
                'unit' => 'SFT', 'quantity' => 1, 'rate' => 10,
            ]],
        ], 'Reviewer', '2026-12-02T10:00:00.000Z');

        $this->assertTrue($saved['forked']);
        $this->assertSame('PO-1', $saved['amendment_po_id']);
        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Draft', 'parent_id' => null], 'legacy');
        $this->assertDatabaseHas('quotations', ['id' => $saved['id'], 'parent_id' => 'Q-1', 'revision' => 1, 'amendment_po_id' => 'PO-1'], 'legacy');
        $this->assertStringEndsWith('-R1-Amendment', $saved['number']);
    }

    public function test_invalid_autosave_is_retained_as_a_versioned_draft_with_issue(): void
    {
        $saved = app(LegacyQuotationSaveService::class)->autosave([
            'draftId' => 'ESI-D-zyxwvutsrqponmlk', 'expectedVersion' => 0,
            'client' => '', 'project' => '', 'tax' => null, 'lines' => [],
        ], 'Reviewer', '2026-12-02T10:00:00.000Z');

        $this->assertFalse($saved['ready']);
        $this->assertSame('Provide client, subject and 1–200 items', $saved['issue']);
        $this->assertDatabaseHas('quotation_drafts', [
            'id' => 'ESI-D-zyxwvutsrqponmlk', 'version' => 1,
            'validation_issue' => 'Provide client, subject and 1–200 items',
        ], 'legacy');
        $this->assertDatabaseHas('quotation_autosave_versions', ['draft_id' => 'ESI-D-zyxwvutsrqponmlk', 'version' => 1], 'legacy');
        $this->assertDatabaseHas('record_numbers', ['kind' => 'draft', 'entity_id' => 'ESI-D-zyxwvutsrqponmlk'], 'legacy');
    }

    private function line(string $id, string $itemId, string $unit, float $quantity, float $rate, string $description = 'Tile work', string $specification = 'Approved tile finish'): void
    {
        DB::connection('legacy')->table('quotation_lines')->insert([
            'id' => $id, 'quote_id' => 'Q-1', 'item_id' => $itemId, 'ordinal' => 0,
            'description' => $description, 'specification' => $specification,
            'unit' => $unit, 'quantity' => $quantity, 'rate' => $rate, 'conditions' => '',
        ]);
    }

    private function createHubSession(string $role): string
    {
        if (! Schema::hasTable('hub_sessions')) {
            Schema::create('hub_sessions', static function (Blueprint $table): void {
                $table->char('session_id', 43)->primary();
                $table->json('identity_json');
                $table->dateTime('expires_at', 6);
                $table->dateTime('created_at', 6);
            });
        }

        $sessionId = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::table('hub_sessions')->insert([
            'session_id' => $sessionId,
            'identity_json' => json_encode([
                'id' => $role, 'email' => $role.'@example.invalid', 'role' => $role, 'tenantId' => 'tenant',
            ], JSON_THROW_ON_ERROR),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
        ]);

        return $sessionId;
    }
}
