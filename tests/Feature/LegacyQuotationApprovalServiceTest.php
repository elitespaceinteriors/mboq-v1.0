<?php

namespace Tests\Feature;

use App\Services\LegacyQuotationApprovalService;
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
        $schema = Schema::connection('legacy');

        $schema->create('categories', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('name');
        });
        $schema->create('specifications', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->text('description'); $table->text('details');
        });
        $schema->create('items', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('category_id')->nullable(); $table->string('spec_id')->nullable();
            $table->string('unit'); $table->float('rate')->nullable(); $table->float('historical_max')->nullable();
            $table->integer('manual_lock')->default(0); $table->string('status')->default('Review'); $table->string('condition_source')->nullable();
        });
        $schema->create('item_content', static function (Blueprint $table): void {
            $table->string('item_id')->primary(); $table->text('title'); $table->text('description');
            $table->text('provenance'); $table->string('version'); $table->string('updated');
        });
        $schema->create('item_merges', static function (Blueprint $table): void {
            $table->string('duplicate_id')->primary(); $table->string('canonical_id');
        });
        $schema->create('quotations', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('status');
        });
        $schema->create('quotation_lines', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('quote_id'); $table->string('item_id')->nullable();
            $table->integer('ordinal'); $table->text('description'); $table->text('specification');
            $table->string('unit'); $table->float('quantity'); $table->float('rate'); $table->text('conditions');
        });
        $schema->create('quotation_drafts', static function (Blueprint $table): void {
            $table->string('id')->primary(); $table->string('quote_id')->nullable(); $table->integer('deleted')->default(0);
        });
        $schema->create('quotation_line_approvals', static function (Blueprint $table): void {
            $table->string('line_id')->primary(); $table->string('status'); $table->string('recorded');
        });
        $schema->create('quotation_variants', static function (Blueprint $table): void {
            $table->string('variant_id'); $table->string('source_item_id'); $table->string('quote_id');
            $table->string('actor'); $table->string('created'); $table->primary(['variant_id', 'source_item_id', 'quote_id']);
        });
        $schema->create('rate_events', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('item_id'); $table->float('previous_rate')->nullable();
            $table->float('new_rate')->nullable(); $table->string('action'); $table->string('actor');
            $table->text('reason'); $table->string('created');
        });

        DB::connection('legacy')->table('categories')->insert(['id' => 'CAT-1', 'name' => 'Civil Works']);
        DB::connection('legacy')->table('specifications')->insert(['id' => 'SP-1', 'description' => 'Tile work', 'details' => 'Approved tile finish']);
        DB::connection('legacy')->table('items')->insert([
            'id' => 'I-1', 'category_id' => 'CAT-1', 'spec_id' => 'SP-1', 'unit' => 'SFT',
            'rate' => 10, 'historical_max' => 15, 'manual_lock' => 0, 'status' => 'Review', 'condition_source' => null,
        ]);
        DB::connection('legacy')->table('quotations')->insert(['id' => 'Q-1', 'status' => 'Draft']);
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

    public function test_convertible_unit_rate_is_stored_in_master_unit(): void
    {
        $this->line('L-1', 'I-1', 'SQM', 2, 100, 'Tile work', 'Approved tile finish');

        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');

        $this->assertEqualsWithDelta(9.290304, (float) DB::connection('legacy')->table('items')->where('id', 'I-1')->value('rate'), 0.000001);
        $this->assertSame('SFT', DB::connection('legacy')->table('items')->where('id', 'I-1')->value('unit'));
        $this->assertDatabaseHas('quotation_lines', ['id' => 'L-1', 'item_id' => 'I-1'], 'legacy');
    }

    public function test_non_convertible_unit_fails_without_partial_changes(): void
    {
        $this->line('L-1', 'I-1', 'KG', 2, 100, 'Tile work', 'Approved tile finish');
        try {
            app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');
            $this->fail('An area-to-mass conversion must require a measured takeoff.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('These units require a measured takeoff, not a direct conversion.', $exception->getMessage());
        }

        $this->assertDatabaseHas('quotations', ['id' => 'Q-1', 'status' => 'Draft'], 'legacy');
        $this->assertDatabaseHas('items', ['id' => 'I-1', 'rate' => 10, 'manual_lock' => 0], 'legacy');
        $this->assertDatabaseCount('rate_events', 0, 'legacy');
    }

    public function test_active_draft_blocks_approval_of_a_draft_quote(): void
    {
        $this->line('L-1', 'I-1', 'SFT', 2, 14);
        DB::connection('legacy')->table('quotation_drafts')->insert(['id' => 'D-1', 'quote_id' => 'Q-1', 'deleted' => 0]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Complete the working draft before approving');
        app(LegacyQuotationApprovalService::class)->approve('Q-1', 'Reviewer');
    }

    private function line(string $id, string $itemId, string $unit, float $quantity, float $rate, string $description = 'Tile work', string $specification = 'Approved tile finish'): void
    {
        DB::connection('legacy')->table('quotation_lines')->insert([
            'id' => $id, 'quote_id' => 'Q-1', 'item_id' => $itemId, 'ordinal' => 0,
            'description' => $description, 'specification' => $specification,
            'unit' => $unit, 'quantity' => $quantity, 'rate' => $rate, 'conditions' => '',
        ]);
    }
}
