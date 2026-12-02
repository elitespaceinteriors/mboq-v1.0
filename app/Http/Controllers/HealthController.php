<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HealthController
{
    public function live(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'service' => 'hub-api',
            'environment' => app()->environment(),
        ])->header('Cache-Control', 'no-store');
    }

    public function ready(): JsonResponse
    {
        $connection = config('database.connections.'.config('database.default'), []);
        $configured = ($connection['driver'] ?? null) === 'sqlite'
            ? filled($connection['database'] ?? null)
            : filled($connection['database'] ?? null) && filled($connection['username'] ?? null);

        if (! $configured) {
            $database = ['mode' => 'not_configured'];
        } else {
            try {
                DB::select('SELECT 1 AS ok');
                $database = $this->catalogHealth();
            } catch (Throwable) {
                $database = ['mode' => 'unhealthy', 'reason' => 'database_unavailable'];
            }
        }

        $integrations = [
            'graph' => $this->providerState('microsoft_graph', 'graph_enabled', 'not_configured'),
            'zoho' => $this->providerState('zoho_crm', 'zoho_enabled', 'read_only_not_configured'),
            'googleContacts' => $this->providerState('google_contacts', 'google_contacts_enabled', 'not_configured'),
            'metaWhatsApp' => $this->providerState('meta_whatsapp', 'meta_whatsapp_enabled', 'test_only_not_configured', 'test_adapter_pending'),
        ];

        $ok = $database['mode'] !== 'unhealthy';

        return response()->json([
            'ok' => $ok,
            'database' => $database,
            'providers' => 'fail_closed',
            'integrations' => $integrations,
        ], $ok ? 200 : 503)->header('Cache-Control', 'no-store');
    }

    private function catalogHealth(): array
    {
        $organization = config('hub.organization_id');
        $source = config('hub.migration_source_sha256');

        try {
            $catalogItems = DB::table('mboq_catalog_items')->where('organization_id', $organization)->where('source_sha256', $source)->count();
            $rateEvents = DB::table('mboq_catalog_rate_events')->where('source_sha256', $source)->count();
            $quotations = DB::table('mboq_quotations')->where('organization_id', $organization)->where('source_sha256', $source)->count();
            $quotationLines = DB::table('mboq_quotation_lines')->where('source_sha256', $source)->count();
            $purchaseOrders = DB::table('mboq_purchase_orders')->where('organization_id', $organization)->where('source_sha256', $source)->count();
            $clients = DB::table('mboq_clients')->where('organization_id', $organization)->where('source_sha256', $source)->count();
            $suppliers = DB::table('mboq_suppliers')->where('organization_id', $organization)->where('source_sha256', $source)->count();
            $auditEvents = DB::table('mboq_audit_events')->where('organization_id', $organization)->where('source_sha256', $source)->count();

            return [
                'mode' => 'connected',
                'mboqCatalog' => [
                    'source' => $source, 'catalogItems' => $catalogItems, 'rateEvents' => $rateEvents,
                    'quotations' => $quotations, 'quotationLines' => $quotationLines, 'purchaseOrders' => $purchaseOrders,
                    'clients' => $clients, 'suppliers' => $suppliers, 'auditEvents' => $auditEvents,
                ],
            ];
        } catch (QueryException $error) {
            $driverError = $error->errorInfo[1] ?? null;
            if ($error->getCode() === '42S02' || $driverError === 1146) {
                return ['mode' => 'connected', 'catalog' => 'not_available'];
            }

            throw $error;
        }
    }

    private function providerState(string $name, string $flag, string $unavailableReason, string $enabledReason = 'adapter_pending'): array
    {
        return [
            'name' => $name,
            'mode' => 'disabled',
            'reason' => config('hub.integrations.'.$flag) ? $enabledReason : $unavailableReason,
        ];
    }
}
