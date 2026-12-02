<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CatalogController
{
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $pageSize = min(100, max(1, (int) $request->query('pageSize', 50)));
        $query = DB::table('mboq_catalog_items')
            ->where('organization_id', $this->organizationId())
            ->where('source_sha256', $this->sourceHash());

        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.$search.'%';
            $query->where(fn ($builder) => $builder->where('title', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('id', 'like', $like));
        }
        foreach (['categoryId' => 'category_id', 'unit' => 'unit', 'status' => 'status'] as $parameter => $column) {
            if (($value = trim((string) $request->query($parameter, ''))) !== '') {
                $query->where($column, $value);
            }
        }

        try {
            $total = (clone $query)->count();
            $items = $query->select([
                'id', 'category_id as categoryId', 'category_name as categoryName', 'spec_id as specId',
                'title', 'description', 'unit', 'current_rate as currentRate', 'historical_max as historicalMax',
                'manual_lock as manualLock', 'status',
            ])->orderBy('title')->orderBy('id')->offset(($page - 1) * $pageSize)->limit($pageSize)->get()
                ->map(fn ($row) => $this->normalizeItem((array) $row));

            return response()->json(['source' => 'mboq-catalog', 'items' => $items, 'page' => $page, 'pageSize' => $pageSize, 'total' => $total]);
        } catch (QueryException) {
            return $this->storageUnavailable();
        }
    }

    public function show(string $itemId): JsonResponse
    {
        try {
            $row = DB::table('mboq_catalog_items')
                ->where('id', $itemId)
                ->where('organization_id', $this->organizationId())
                ->where('source_sha256', $this->sourceHash())
                ->first([
                    'id', 'category_id as categoryId', 'category_name as categoryName', 'spec_id as specId',
                    'title', 'description', 'unit', 'current_rate as currentRate', 'historical_max as historicalMax',
                    'manual_lock as manualLock', 'status',
                ]);

            if (! $row) {
                return response()->json(['error' => 'item_not_found'], 404);
            }

            $history = DB::table('mboq_catalog_rate_events')
                ->where('item_id', $itemId)
                ->where('source_sha256', $this->sourceHash())
                ->orderByDesc('created_at')->orderByDesc('id')
                ->get([
                    'legacy_event_id as legacyEventId', 'previous_rate as previousRate', 'new_rate as newRate',
                    'action', 'legacy_actor as legacyActor', 'reason', 'created_at as createdAt',
                ]);

            return response()->json([...$this->normalizeItem((array) $row), 'rateHistory' => $history]);
        } catch (QueryException) {
            return $this->storageUnavailable();
        }
    }

    private function normalizeItem(array $item): array
    {
        foreach (['currentRate', 'historicalMax'] as $field) {
            $item[$field] = $item[$field] === null ? null : (float) $item[$field];
        }
        $item['manualLock'] = (int) ($item['manualLock'] ?? 0);

        return $item;
    }

    private function organizationId(): string
    {
        return (string) config('hub.organization_id');
    }

    private function sourceHash(): string
    {
        return (string) config('hub.migration_source_sha256');
    }

    private function storageUnavailable(): JsonResponse
    {
        return response()->json(['error' => 'catalog_storage_unavailable'], 503)->header('Cache-Control', 'no-store');
    }
}
