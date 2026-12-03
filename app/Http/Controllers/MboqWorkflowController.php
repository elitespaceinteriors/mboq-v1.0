<?php

namespace App\Http\Controllers;

use App\Services\MboqWorkflowService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class MboqWorkflowController
{
    public function __construct(private readonly MboqWorkflowService $workflows) {}

    public function createQuotation(Request $request): JsonResponse
    {
        $input = $request->all();
        if (! trim((string) ($input['clientName'] ?? '')) || ! trim((string) ($input['projectName'] ?? ''))) {
            return response()->json(['error' => 'client_and_project_required'], 422);
        }
        try {
            return response()->json($this->workflows->createQuotation($input), 201);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function updateQuotation(Request $request, string $quotationId): JsonResponse
    {
        try {
            return response()->json($this->workflows->updateQuotation($quotationId, $request->all()));
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['quotation_not_found' => 404, 'quotation_not_editable' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function submitQuotation(string $quotationId): JsonResponse
    {
        try {
            return response()->json($this->workflows->submitQuotation($quotationId));
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['quotation_not_submittable' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function approveQuotation(Request $request, string $quotationId): JsonResponse
    {
        try {
            return response()->json($this->workflows->approveQuotation($quotationId, $this->identity($request)));
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['quotation_not_found' => 404, 'quotation_not_approvable' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function createRevision(string $quotationId): JsonResponse
    {
        try {
            return response()->json($this->workflows->createRevision($quotationId), 201);
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['quotation_not_found' => 404, 'quotation_not_revisable' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function convertToPurchaseOrder(string $quotationId): JsonResponse
    {
        try {
            return response()->json($this->workflows->createPurchaseOrder($quotationId), 201);
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['quotation_not_found' => 404, 'quotation_not_approved' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function exportQuotation(string $quotationId): mixed
    {
        try {
            $quote = $this->workflows->getQuotation($quotationId);
            if (! $quote) {
                return response()->json(['error' => 'quotation_not_found'], 404);
            }
            $rows = [
                ['Number', 'Revision', 'Client', 'Project', 'Status'],
                [$quote['numberLabel'] ?: $quote['id'], $quote['revision'], $quote['clientName'] ?? '', $quote['projectName'] ?? '', $quote['status']],
                [], ['Description', 'Unit', 'Quantity', 'Rate'],
            ];
            foreach ($quote['lines'] as $line) {
                $rows[] = [$line['description'] ?: ($line['itemId'] ?? ''), $line['unit'] ?? '', $line['quantity'] ?? '', $line['rate'] ?? ''];
            }
            $csv = implode("\n", array_map(fn (array $row): string => implode(',', array_map(fn ($cell): string => '"'.str_replace('"', '""', (string) ($cell ?? '')).'"', $row)), $rows));

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="'.($quote['numberLabel'] ?: $quote['id']).'.csv"',
                'Cache-Control' => 'no-store',
            ]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function approvePurchaseOrder(Request $request, string $purchaseOrderId): JsonResponse
    {
        try {
            return response()->json($this->workflows->approvePurchaseOrder($purchaseOrderId, $this->identity($request), $request->input('reason')));
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['purchase_order_not_found' => 404, 'purchase_order_already_approved' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function proposeAmendment(Request $request, string $purchaseOrderId): JsonResponse
    {
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return response()->json(['error' => 'invalid_amendment'], 422);
        }
        try {
            return response()->json($this->workflows->proposeAmendment($purchaseOrderId, $this->identity($request), $reason, (array) $request->input('payload', [])), 201);
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['purchase_order_not_found' => 404]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function proposeRate(Request $request): JsonResponse
    {
        $itemId = trim((string) $request->input('itemId', ''));
        $rate = $request->input('proposedRate');
        $reason = trim((string) $request->input('reason', ''));
        if ($itemId === '' || ! is_numeric($rate) || (float) $rate < 0 || $reason === '') {
            return response()->json(['error' => 'invalid_proposal'], 422);
        }
        try {
            return response()->json($this->workflows->proposeRate(['itemId' => $itemId, 'proposedRate' => (float) $rate, 'reason' => $reason], $this->identity($request)), 201);
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['item_not_found' => 404]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function updateRate(Request $request, string $proposalId): JsonResponse
    {
        $input = [];
        if ($request->exists('proposedRate')) {
            $rate = $request->input('proposedRate');
            if (! is_numeric($rate) || (float) $rate < 0) {
                return response()->json(['error' => 'invalid_proposal'], 422);
            }
            $input['proposedRate'] = (float) $rate;
        }
        if ($request->filled('reason')) {
            $input['reason'] = trim((string) $request->input('reason'));
        }
        try {
            return response()->json($this->workflows->updateRate($proposalId, $input, $this->identity($request)));
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['proposal_not_editable' => 409]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    public function approveRate(Request $request, string $proposalId): JsonResponse
    {
        try {
            return response()->json($this->workflows->approveRate($proposalId, $this->identity($request)));
        } catch (RuntimeException $error) {
            return $this->domainError($error, ['proposal_not_approvable' => 409, 'item_not_found' => 404]);
        } catch (QueryException) {
            return $this->unavailable();
        }
    }

    private function identity(Request $request): array
    {
        return (array) $request->attributes->get('hub_identity');
    }

    private function domainError(RuntimeException $error, array $statuses): JsonResponse
    {
        $key = $error->getMessage();

        return response()->json(['error' => $key], $statuses[$key] ?? 400);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['error' => 'mboq_storage_unavailable'], 503)->header('Cache-Control', 'no-store');
    }
}
