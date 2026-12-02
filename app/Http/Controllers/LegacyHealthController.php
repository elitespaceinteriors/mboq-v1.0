<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LegacyHealthController
{
    private const TABLES = [
        'item_content', 'items', 'sources', 'history', 'resources', 'issues',
        'specifications', 'categories', 'quotations', 'item_merges', 'merge_groups',
    ];

    public function __invoke(): JsonResponse
    {
        try {
            $legacy = DB::connection('legacy');
            $counts = [];

            foreach (self::TABLES as $table) {
                $counts[$table] = $legacy->table($table)->count();
            }

            $counts['active_items'] = $legacy->table('items as i')
                ->whereNotExists(fn ($query) => $query
                    ->selectRaw('1')
                    ->from('item_merges as m')
                    ->whereColumn('m.duplicate_id', 'i.id'))
                ->count();

            return response()->json(['ok' => true, 'counts' => $counts])
                ->header('Cache-Control', 'no-store');
        } catch (Throwable) {
            return response()->json(['error' => 'Legacy database health is unavailable.'], 500)
                ->header('Cache-Control', 'no-store');
        }
    }
}
