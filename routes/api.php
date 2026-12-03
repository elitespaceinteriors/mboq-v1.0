<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HubController;
use App\Http\Controllers\LegacyBackupController;
use App\Http\Controllers\LegacyDocumentExportController;
use App\Http\Controllers\LegacyHealthController;
use App\Http\Controllers\LegacyMarketingController;
use App\Http\Controllers\LegacyMarketingWebhookController;
use App\Http\Controllers\GoogleContactsOAuthController;
use App\Http\Controllers\LegacyReadController;
use App\Http\Controllers\LegacySourceImportController;
use App\Http\Controllers\LegacyWhatsAppStatusController;
use App\Http\Controllers\LegacyWriteController;
use App\Http\Controllers\MarketingJobsController;
use App\Http\Controllers\MarketingWorkspaceController;
use App\Http\Controllers\MboqReadController;
use App\Http\Controllers\MboqWorkflowController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/', WorkspaceController::class)->name('workspace');
Route::get('/marketing', MarketingWorkspaceController::class)
    ->middleware(['hub.auth', 'hub.capability:workspace:read'])
    ->name('marketing.workspace');
Route::get('/docs/api', fn () => view('api-docs'))->name('docs.api');
Route::get('/docs/openapi.yaml', function () {
    return response()->file(base_path('docs/openapi.yaml'), [
        'Content-Type' => 'application/yaml; charset=utf-8',
        'Cache-Control' => 'no-cache',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->name('docs.openapi');

Route::get('/auth/config', [AuthController::class, 'config'])->name('auth.config');
Route::post('/auth/microsoft', [AuthController::class, 'establish'])->middleware('throttle:5,1')->name('auth.microsoft');
Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
Route::get('/health/live', [HealthController::class, 'live'])->name('health.live');
Route::get('/health/ready', [HealthController::class, 'ready'])->name('health.ready');
Route::get('/api/health', LegacyHealthController::class)->name('legacy.health');
Route::get('/api/marketing/webhook', [LegacyMarketingWebhookController::class, 'verify'])->name('legacy.marketing.webhook.verify');
Route::post('/api/marketing/webhook', [LegacyMarketingWebhookController::class, 'receive'])->name('legacy.marketing.webhook.receive');
Route::post('/api/marketing/jobs', MarketingJobsController::class)->middleware('throttle:30,1')->name('legacy.marketing.jobs');
Route::middleware(['hub.auth', 'hub.capability:workspace:write'])->group(function (): void {
    Route::post('/api/marketing/google/start', [GoogleContactsOAuthController::class, 'start'])->middleware('throttle:10,1')->name('legacy.marketing.google.start');
    Route::get('/api/marketing/google/callback', [GoogleContactsOAuthController::class, 'callback'])->name('legacy.marketing.google.callback');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read'])->group(function (): void {
    Route::get('/api/backup', LegacyBackupController::class)->name('legacy.backup');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read'])->group(function (): void {
    Route::get('/api/marketing', [LegacyMarketingController::class, 'show'])->name('legacy.marketing.read');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write'])->group(function (): void {
    Route::post('/api/marketing', [LegacyMarketingController::class, 'update'])->name('legacy.marketing.update');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:hub.integrations,read_status'])->group(function (): void {
    Route::get('/api/marketing/whatsapp/status', LegacyWhatsAppStatusController::class)->name('legacy.marketing.whatsapp.status');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.quotations,read'])->group(function (): void {
    Route::get('/api', LegacyReadController::class)->name('legacy.read');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.historical_rates,read'])->group(function (): void {
    Route::get('/api/source-import', [LegacySourceImportController::class, 'show'])->name('legacy.source-import.show');
});
Route::middleware(['hub.auth', 'hub.capability:settings:write', 'hub.permission:mboq.historical_rates,approve'])->group(function (): void {
    Route::post('/api/source-import', [LegacySourceImportController::class, 'advance'])->middleware('throttle:30,1')->name('legacy.source-import.advance');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write'])->group(function (): void {
    Route::post('/api', LegacyWriteController::class)->name('legacy.write');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.quotations,read'])->group(function (): void {
    Route::get('/api/v1/elite/summary', [HubController::class, 'summary'])->name('elite.summary');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:projects.site_reports,read'])->group(function (): void {
    Route::get('/api/v1/designbooth/capabilities', [HubController::class, 'designboothCapabilities'])->name('designbooth.capabilities');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.historical_rates,propose'])->group(function (): void {
    Route::post('/api/v1/mboq/rates/proposals', [MboqWorkflowController::class, 'proposeRate'])->name('mboq.rates.proposals.create');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.historical_rates,edit'])->group(function (): void {
    Route::patch('/api/v1/mboq/rates/proposals/{proposalId}', [MboqWorkflowController::class, 'updateRate'])->name('mboq.rates.proposals.update');
});
Route::middleware(['hub.auth', 'hub.capability:records:approve', 'hub.permission:mboq.historical_rates,approve'])->group(function (): void {
    Route::post('/api/v1/mboq/rates/proposals/{proposalId}/approve', [MboqWorkflowController::class, 'approveRate'])->name('mboq.rates.proposals.approve');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.quotations,create'])->group(function (): void {
    Route::post('/api/v1/mboq/quotations', [MboqWorkflowController::class, 'createQuotation'])->name('mboq.quotations.create');
    Route::post('/api/v1/mboq/quotations/{quotationId}/revisions', [MboqWorkflowController::class, 'createRevision'])->name('mboq.quotations.revisions');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.quotations,update'])->group(function (): void {
    Route::patch('/api/v1/mboq/quotations/{quotationId}', [MboqWorkflowController::class, 'updateQuotation'])->name('mboq.quotations.update');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.quotations,submit'])->group(function (): void {
    Route::post('/api/v1/mboq/quotations/{quotationId}/submit', [MboqWorkflowController::class, 'submitQuotation'])->name('mboq.quotations.submit');
});
Route::middleware(['hub.auth', 'hub.capability:records:approve', 'hub.permission:mboq.quotations,approve'])->group(function (): void {
    Route::post('/api/v1/mboq/quotations/{quotationId}/approve', [MboqWorkflowController::class, 'approveQuotation'])->name('mboq.quotations.approve');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.purchase_orders,create'])->group(function (): void {
    Route::post('/api/v1/mboq/quotations/{quotationId}/convert-to-po', [MboqWorkflowController::class, 'convertToPurchaseOrder'])->name('mboq.quotations.convert');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.quotations,export'])->group(function (): void {
    Route::get('/api/export', LegacyDocumentExportController::class)->name('legacy.export');
    Route::get('/api/v1/mboq/quotations/{quotationId}/export', [MboqWorkflowController::class, 'exportQuotation'])->name('mboq.quotations.export');
});
Route::middleware(['hub.auth', 'hub.capability:records:approve', 'hub.permission:mboq.purchase_orders,approve'])->group(function (): void {
    Route::post('/api/v1/mboq/purchase-orders/{purchaseOrderId}/approve', [MboqWorkflowController::class, 'approvePurchaseOrder'])->name('mboq.purchase-orders.approve');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:write', 'hub.permission:mboq.purchase_orders,amend'])->group(function (): void {
    Route::post('/api/v1/mboq/purchase-orders/{purchaseOrderId}/amendments', [MboqWorkflowController::class, 'proposeAmendment'])->name('mboq.purchase-orders.amendments');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.quotations,read'])->group(function (): void {
    Route::get('/api/v1/mboq/catalog', [CatalogController::class, 'index'])->name('mboq.catalog');
    Route::get('/api/v1/mboq/items/{itemId}', [CatalogController::class, 'show'])->name('mboq.items.show');
    Route::get('/api/v1/mboq/quotations', [MboqReadController::class, 'quotations'])->name('mboq.quotations.index');
    Route::get('/api/v1/mboq/quotations/{quotationId}', [MboqReadController::class, 'quotation'])->name('mboq.quotations.show');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.purchase_orders,read'])->group(function (): void {
    Route::get('/api/v1/mboq/purchase-orders', [MboqReadController::class, 'purchaseOrders'])->name('mboq.purchase-orders.index');
    Route::get('/api/v1/mboq/purchase-orders/{purchaseOrderId}', [MboqReadController::class, 'purchaseOrder'])->name('mboq.purchase-orders.show');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.clients,read'])->group(function (): void {
    Route::get('/api/v1/mboq/clients', [MboqReadController::class, 'clients'])->name('mboq.clients.index');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.suppliers,read'])->group(function (): void {
    Route::get('/api/v1/mboq/suppliers', [MboqReadController::class, 'suppliers'])->name('mboq.suppliers.index');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:mboq.audit,read'])->group(function (): void {
    Route::get('/api/v1/mboq/audit/events', [MboqReadController::class, 'auditEvents'])->name('mboq.audit.events');
});
Route::middleware(['hub.auth', 'hub.capability:workspace:read', 'hub.permission:hub.access_management,read'])->group(function (): void {
    Route::get('/api/v1/access/me', [AccessController::class, 'me'])->name('access.me');
    Route::get('/api/v1/access/registry', [AccessController::class, 'registry'])->name('access.registry');
});
