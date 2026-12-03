<?php

namespace Tests\Feature;

use App\Services\LegacyQuotationDocumentExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class LegacyQuotationDocumentExportTest extends TestCase
{
    private const IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/xV0AAAAASUVORK5CYII=';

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
        $schema->create('quotations', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('client');
            $table->string('project');
            $table->integer('revision')->default(0);
            $table->string('parent_id')->nullable();
            $table->string('status');
            $table->float('tax')->default(0);
            $table->text('terms')->nullable();
            $table->string('created')->nullable();
            $table->string('location')->default('');
            $table->string('reference')->default('');
            $table->text('custom_data')->nullable();
            $table->string('amendment_po_id')->nullable();
        });
        $schema->create('record_numbers', static function (Blueprint $table): void {
            $table->string('kind');
            $table->string('entity_id');
            $table->string('label');
            $table->primary(['kind', 'entity_id']);
        });
        $schema->create('quotation_drafts', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('quote_id');
            $table->integer('deleted')->default(0);
            $table->string('updated')->nullable();
            $table->text('data')->nullable();
        });
        $schema->create('quotation_lines', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('quote_id');
            $table->integer('ordinal');
            $table->text('description');
            $table->text('specification');
            $table->string('unit');
            $table->float('quantity');
            $table->float('rate');
        });
        $schema->create('quotation_line_approvals', static function (Blueprint $table): void {
            $table->string('line_id')->primary();
            $table->string('status');
        });
        $schema->create('quotation_images', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->text('data');
        });
        $schema->create('purchase_orders', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('po_number');
            $table->string('quote_number');
            $table->text('snapshot');
            $table->string('created');
        });

        DB::connection('legacy')->table('quotations')->insert([
            'id' => 'Q-1', 'client' => 'Acme', 'project' => 'Reception', 'status' => 'Approved', 'tax' => 5,
            'terms' => 'Payment due within 30 days.', 'created' => '2026-12-02T10:00:00.000Z', 'location' => 'Mumbai', 'reference' => 'R-123',
            'custom_data' => json_encode([
                'columns' => [['id' => 'finish', 'title' => 'Finish note', 'type' => 'text-image']],
                'rows' => [['finish' => ['text' => 'Client selected', 'imageId' => 'IMG-1']]],
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::connection('legacy')->table('record_numbers')->insert(['kind' => 'quote', 'entity_id' => 'Q-1', 'label' => 'QT-26-27-12-R0']);
        DB::connection('legacy')->table('quotation_lines')->insert([
            'id' => 'L-1', 'quote_id' => 'Q-1', 'ordinal' => 0, 'description' => 'Reception counter',
            'specification' => '20 mm quartz finish', 'unit' => 'RFT', 'quantity' => 12.5, 'rate' => 800,
        ]);
        DB::connection('legacy')->table('quotation_line_approvals')->insert(['line_id' => 'L-1', 'status' => 'Approved']);
        DB::connection('legacy')->table('quotation_images')->insert(['id' => 'IMG-1', 'data' => self::IMAGE]);
        DB::connection('legacy')->table('purchase_orders')->insert([
            'id' => 'PO-1', 'po_number' => 'PO-2026-1', 'quote_number' => 'QT-26-27-12-R0', 'created' => '2026-12-03T10:00:00.000Z',
            'snapshot' => json_encode([
                'quote' => ['client' => 'Acme', 'project' => 'Reception', 'number' => 'QT-26-27-12-R0', 'tax' => 5, 'terms' => 'PO terms', 'created' => '2026-12-02T10:00:00.000Z'],
                'lines' => [['description' => 'Reception counter', 'specification' => '20 mm quartz finish', 'unit' => 'RFT', 'quantity' => 12.5, 'rate' => 800, 'extra' => ['finish' => ['text' => 'Client selected', 'imageId' => 'IMG-1']]]],
                'customColumns' => [['id' => 'finish', 'title' => 'Finish note', 'type' => 'text-image']],
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['quotation_line_approvals', 'quotation_lines', 'quotation_drafts', 'quotation_images', 'purchase_orders', 'quotations', 'record_numbers'] as $table) {
            Schema::connection('legacy')->dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_default_quotation_xlsx_contains_branded_quote_data_formulas_and_extra_images(): void
    {
        $response = app(LegacyQuotationDocumentExportService::class)->export(['id' => 'Q-1']);
        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('QT-26-27-12-R0.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $bytes = $this->streamBytes($response);
        $this->assertStringStartsWith("PK\x03\x04", $bytes);

        $file = tempnam(sys_get_temp_dir(), 'esi-xlsx-test-');
        try {
            file_put_contents($file, $bytes);
            $workbook = IOFactory::load($file);
            $sheet = $workbook->getActiveSheet();
            $this->assertSame('QUOTATION', $sheet->getCell('E1')->getValue());
            $this->assertSame('Reception counter', $sheet->getCell('B11')->getValue());
            $this->assertSame('=E11*F11', $sheet->getCell('G11')->getValue());
            $this->assertSame('=SUM(G11:G11)', $sheet->getCell('G13')->getValue());
            $this->assertSame('=G13*5/100', $sheet->getCell('G14')->getValue());
            $this->assertCount(3, $sheet->getDrawingCollection(), 'The workbook should include the logo, signatory and saved custom image.');
            $workbook->disconnectWorksheets();
        } finally {
            @unlink($file);
        }
    }

    public function test_quotation_pdf_renders_the_original_brand_and_custom_line_data(): void
    {
        $response = app(LegacyQuotationDocumentExportService::class)->export(['id' => 'Q-1', 'format' => 'pdf']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertGreaterThan(20_000, strlen($response->getContent()));
    }

    public function test_po_defaults_to_pdf_and_uses_the_saved_snapshot(): void
    {
        $response = app(LegacyQuotationDocumentExportService::class)->export(['id' => 'PO-1', 'kind' => 'po']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('PO-2026-1.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_legacy_export_errors_and_unfinished_quote_recovery_are_preserved(): void
    {
        $service = app(LegacyQuotationDocumentExportService::class);
        $this->assertSame(403, $service->export([])->getStatusCode());
        $this->assertSame(400, $service->export(['id' => 'Q-1', 'format' => 'csv'])->getStatusCode());
        $this->assertSame(400, $service->export(['id' => 'PO-1', 'kind' => 'po', 'format' => 'xlsx'])->getStatusCode());
        $this->assertSame(404, $service->export(['id' => 'missing'])->getStatusCode());

        DB::connection('legacy')->table('quotations')->where('id', 'Q-1')->update(['status' => 'Draft']);
        DB::connection('legacy')->table('quotation_drafts')->insert(['id' => 'D-1', 'quote_id' => 'Q-1', 'deleted' => 0, 'updated' => '2026-12-02']);
        $conflict = $service->export(['id' => 'Q-1']);
        $this->assertSame(409, $conflict->getStatusCode());
        $this->assertStringContainsString('Resume unfinished changes', $conflict->getContent());
    }

    public function test_legacy_export_route_requires_authentication(): void
    {
        $this->get('/api/export?id=Q-1')->assertUnauthorized();
    }

    private function streamBytes(StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}
