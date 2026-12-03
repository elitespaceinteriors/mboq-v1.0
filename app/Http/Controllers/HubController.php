<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class HubController
{
    public function summary(): JsonResponse
    {
        $source = (string) config('hub.migration_source_sha256');
        try {
            $rows = DB::table('legacy_import_rows')->select('legacy_table_name as table_name')->selectRaw('COUNT(*) AS row_count')
                ->where('source_sha256', $source)->groupBy('legacy_table_name')->orderBy('legacy_table_name')->get();
            $counts = [];
            foreach ($rows as $row) {
                $counts[$row->table_name] = (int) $row->row_count;
            }

            return response()->json(['source' => 'isolated-migration-restore', 'counts' => (object) $counts, 'totalRows' => array_sum($counts)]);
        } catch (QueryException) {
            return response()->json(['error' => 'migration_summary_unavailable'], 503)->header('Cache-Control', 'no-store');
        }
    }

    public function designboothCapabilities(): JsonResponse
    {
        $metaReason = config('hub.integrations.meta_whatsapp_enabled') ? 'test_adapter_pending' : 'test_only_not_configured';

        return response()->json([
            'source' => 'synthetic-fixture',
            'graphFiles' => 'not_configured',
            'zoho' => 'read_only_not_configured',
            'metaWhatsApp' => $metaReason,
        ]);
    }
}
