<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MboqReadController
{
    public function quotations(Request $request): JsonResponse
    {
        return $this->paged($request, 'mboq_quotations', [
            'id', 'client_name as clientName', 'project_name as projectName', 'revision', 'parent_id as parentId',
            'number_label as numberLabel', 'status', 'tax', 'terms', 'location', 'reference_text as referenceText', 'created_at as createdAt',
        ], ['id', 'client_name', 'project_name', 'number_label'], 'mboq-quotations', fn ($q) => $q->where('organization_id', $this->organizationId()));
    }

    public function quotation(string $quotationId): JsonResponse
    {
        try {
            $query = DB::table('mboq_quotations')->where('id', $quotationId)
                ->where('organization_id', $this->organizationId())->where('source_sha256', $this->sourceHash());
            $row = $query->first([
                'id', 'client_name as clientName', 'project_name as projectName', 'revision', 'parent_id as parentId',
                'number_label as numberLabel', 'status', 'tax', 'terms', 'location', 'reference_text as referenceText',
                'custom_data as customData', 'created_at as createdAt',
            ]);
            if (! $row) {
                return response()->json(['error' => 'quotation_not_found'], 404);
            }
            $lines = DB::table('mboq_quotation_lines')->where('quotation_id', $quotationId)
                ->where('source_sha256', $this->sourceHash())->orderBy('ordinal')->orderBy('id')
                ->get(['id', 'item_id as itemId', 'ordinal', 'description', 'specification', 'unit', 'quantity', 'rate', 'conditions'])
                ->map(function ($line): array {
                    $line = (array) $line;
                    foreach (['quantity', 'rate'] as $field) {
                        $line[$field] = $line[$field] === null ? null : (float) $line[$field];
                    }

                    return $line;
                });

            $result = (array) $row;
            $result['tax'] = $result['tax'] === null ? null : (float) $result['tax'];
            $result['customData'] = $this->decodeJson($result['customData']);
            $result['lines'] = $lines;

            return response()->json($result);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function purchaseOrders(Request $request): JsonResponse
    {
        return $this->paged($request, 'mboq_purchase_orders', [
            'id', 'quotation_id as quotationId', 'po_number as poNumber', 'quote_number as quoteNumber',
            'client_name as clientName', 'project_name as projectName', 'status', 'created_at as createdAt',
        ], ['id', 'po_number', 'client_name', 'project_name', 'quote_number'], 'mboq-purchase-orders', fn ($q) => $q->where('organization_id', $this->organizationId()));
    }

    public function purchaseOrder(string $purchaseOrderId): JsonResponse
    {
        try {
            $row = DB::table('mboq_purchase_orders')->where('id', $purchaseOrderId)
                ->where('organization_id', $this->organizationId())->where('source_sha256', $this->sourceHash())
                ->first(['id', 'quotation_id as quotationId', 'po_number as poNumber', 'quote_number as quoteNumber', 'client_name as clientName', 'project_name as projectName', 'status', 'snapshot', 'created_at as createdAt']);
            if (! $row) {
                return response()->json(['error' => 'purchase_order_not_found'], 404);
            }
            $actions = DB::table('mboq_purchase_order_actions')->where('purchase_order_id', $purchaseOrderId)
                ->where('source_sha256', $this->sourceHash())->orderByDesc('created_at')->orderByDesc('id')
                ->get(['id', 'action', 'actor_subject as actorSubject', 'actor_name as actorName', 'reason', 'payload', 'created_at as createdAt'])
                ->map(function ($action): array {
                    $action = (array) $action;
                    $action['payload'] = $this->decodeJson($action['payload']);

                    return $action;
                });
            $result = (array) $row;
            $result['snapshot'] = $this->decodeJson($result['snapshot']);
            $result['actions'] = $actions;

            return response()->json($result);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function clients(Request $request): JsonResponse
    {
        return $this->paged($request, 'mboq_clients', ['id', 'name', 'name_key as nameKey', 'created_at as createdAt'], ['id', 'name', 'name_key'], 'mboq-clients', fn ($q) => $q->where('organization_id', $this->organizationId()), ['name', 'id']);
    }

    public function suppliers(Request $request): JsonResponse
    {
        return $this->paged($request, 'mboq_suppliers', ['id', 'name', 'email', 'phone', 'status', 'created_at as createdAt'], ['id', 'name', 'email'], 'mboq-suppliers', fn ($q) => $q->where('organization_id', $this->organizationId()), ['name', 'id']);
    }

    public function auditEvents(Request $request): JsonResponse
    {
        try {
            $query = DB::table('mboq_audit_events')->where('organization_id', $this->organizationId())->where('source_sha256', $this->sourceHash());
            if (($type = trim((string) $request->query('eventType', ''))) !== '') {
                $query->where('event_type', $type);
            }
            if (($search = trim((string) $request->query('search', ''))) !== '') {
                $like = '%'.$search.'%';
                $query->where(fn ($q) => $q->where('id', 'like', $like)->orWhere('entity_id', 'like', $like)->orWhere('action', 'like', $like)->orWhere('actor', 'like', $like));
            }

            return $this->finishPage($request, $query, ['id', 'event_type as eventType', 'entity_id as entityId', 'action', 'actor', 'summary', 'occurred_at as occurredAt'], 'mboq-audit', ['occurred_at', 'id'], true);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    private function paged(Request $request, string $table, array $columns, array $searchColumns, string $source, \Closure $scope, array $order = ['created_at', 'id']): JsonResponse
    {
        try {
            $query = DB::table($table)->where('source_sha256', $this->sourceHash());
            $scope($query);
            if (($search = trim((string) $request->query('search', ''))) !== '') {
                $like = '%'.$search.'%';
                $query->where(function ($q) use ($searchColumns, $like): void {
                    foreach ($searchColumns as $index => $column) {
                        $index === 0 ? $q->where($column, 'like', $like) : $q->orWhere($column, 'like', $like);
                    }
                });
            }

            return $this->finishPage($request, $query, $columns, $source, $order);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    private function finishPage(Request $request, $query, array $columns, string $source, array $order, bool $decodeSummary = false): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $pageSize = min(100, max(1, (int) $request->query('pageSize', 50)));
        $total = (clone $query)->count();
        $direction = in_array($source, ['mboq-clients', 'mboq-suppliers'], true) ? 'asc' : 'desc';
        foreach ($order as $column) {
            $query->orderBy($column, $direction);
        }
        $items = $query->offset(($page - 1) * $pageSize)->limit($pageSize)->get($columns)->map(function ($item) use ($decodeSummary): array {
            $item = (array) $item;
            if (array_key_exists('tax', $item)) {
                $item['tax'] = $item['tax'] === null ? null : (float) $item['tax'];
            }
            if ($decodeSummary) {
                $item['summary'] = $this->decodeJson($item['summary']);
            }

            return $item;
        });

        return response()->json(['source' => $source, 'items' => $items, 'page' => $page, 'pageSize' => $pageSize, 'total' => (int) $total]);
    }

    private function organizationId(): string
    {
        return (string) config('hub.organization_id');
    }

    private function sourceHash(): string
    {
        return (string) config('hub.migration_source_sha256');
    }

    private function decodeJson(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['error' => 'mboq_storage_unavailable'], 503)->header('Cache-Control', 'no-store');
    }
}
