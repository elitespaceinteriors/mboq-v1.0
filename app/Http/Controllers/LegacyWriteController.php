<?php

namespace App\Http\Controllers;

use App\Services\AccessControlService;
use App\Services\LegacyContentCleanupService;
use App\Services\LegacyContentOrganizationService;
use App\Services\LegacyDeduplicationService;
use App\Services\LegacyNumberingService;
use App\Services\LegacyQuotationApprovalService;
use App\Services\LegacyQuotationSaveService;
use App\Services\LegacySeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class LegacyWriteController
{
    private const CATEGORY_CODES = [
        'CAT-1' => 'CW', 'CAT-2' => 'E', 'CAT-3' => 'FS', 'CAT-4' => 'F',
        'CAT-5' => 'MF', 'CAT-6' => 'O', 'CAT-7' => 'P', 'CAT-8' => 'PC', 'CAT-9' => 'PS',
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $legacy = DB::connection('legacy');
        $action = (string) $request->input('action', '');

        $permission = match ($action) {
            'add-client', 'add-terms-template' => ['mboq.quotations', 'create'],
            'unit' => ['mboq.historical_rates', 'edit'],
            'rate' => ['mboq.historical_rates', 'edit'],
            'resource' => ['mboq.historical_rates', 'edit'],
            'recipe' => ['mboq.historical_rates', 'edit'],
            'approve' => ['mboq.historical_rates', 'approve'],
            'approve-quote' => ['mboq.quotations', 'approve'],
            'save-quote' => $request->filled('quoteId') ? ['mboq.quotations', 'update'] : ['mboq.quotations', 'create'],
            'autosave-quote' => $legacy->table('quotation_drafts')->where('id', (string) $request->input('draftId', ''))->exists()
                ? ['mboq.quotations', 'update']
                : ['mboq.quotations', 'create'],
            'content' => ['mboq.quotations', 'update'],
            'cleanup-content' => ['mboq.quotations', 'update'],
            'organise' => ['mboq.quotations', 'update'],
            'save-item' => ['mboq.historical_rates', 'approve'],
            'upload-quotation-image' => ['mboq.quotations', 'update'],
            'quotation-tracking' => $request->input('status') === 'PO Received'
                ? ['mboq.purchase_orders', 'create']
                : ['mboq.quotations', 'update'],
            'apply-deduplication' => ['mboq.historical_rates', 'approve'],
            'delete-draft' => ['mboq.quotations', 'update'],
            'number-records' => ['mboq.historical_rates', 'approve'],
            'quotation-number' => ['mboq.quotations', 'update'],
            'import-rates' => ['mboq.historical_rates', 'edit'],
            'seed', 'seed-complete' => ['mboq.historical_rates', 'approve'],
            'question', 'resolve' => ['mboq.quotations', 'update'],
            default => ['mboq.quotations', 'create'],
        };
        $context = $request->attributes->get('policy_context');
        $requiredPermissions = in_array($action, ['approve-quote', 'save-quote', 'autosave-quote'], true)
            ? [$permission, ['mboq.historical_rates', 'approve']]
            : [$permission];
        $access = app(AccessControlService::class);
        $authorized = is_array($context);
        foreach ($requiredPermissions as [$resource, $verb]) {
            $authorized = $authorized && $access->evaluate($context, $resource, $verb, [
                'organizationId' => $context['selectedOrganizationId'] ?? null,
            ])['allowed'];
        }
        if (! $authorized) {
            return response()->json(['error' => 'forbidden'], 403)->header('Cache-Control', 'no-store');
        }

        try {
            return match ($action) {
                'add-client' => $this->addClient($legacy, $request),
                'add-terms-template' => $this->addTermsTemplate($legacy, $request),
                'question' => $this->answerQuestion($legacy, $request),
                'resolve' => $this->resolveIssue($legacy, $request),
                'unit' => $this->updateUnit($legacy, $request),
                'rate' => $this->updateRate($legacy, $request),
                'approve' => $this->approveRate($legacy, $request),
                'approve-quote' => $this->approveQuote($request),
                'save-quote' => $this->saveQuote($request),
                'autosave-quote' => $this->autosaveQuote($request),
                'resource' => $this->saveResource($legacy, $request),
                'content' => $this->updateItemContent($legacy, $request),
                'cleanup-content' => $this->cleanupContent($request),
                'organise' => $this->organiseContent($request),
                'save-item' => $this->saveItem($legacy, $request),
                'recipe' => $this->saveRecipe($legacy, $request),
                'upload-quotation-image' => $this->uploadQuotationImage($legacy, $request),
                'quotation-tracking' => $this->updateQuotationTracking($legacy, $request),
                'apply-deduplication' => $this->applyDeduplication($request),
                'delete-draft' => $this->deleteDraft($legacy, $request),
                'number-records' => $this->numberRecords($request),
                'quotation-number' => $this->quotationNumber($legacy, $request),
                'import-rates' => $this->importRates($legacy, $request),
                'seed' => $this->seed($request),
                'seed-complete' => $this->completeSeed($legacy),
                default => response()->json(['error' => 'This legacy API action has not yet been ported.'], 501),
            };
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['error' => 'Legacy API data is unavailable.'], 500)
                ->header('Cache-Control', 'no-store');
        }
    }

    private function approveQuote(Request $request): JsonResponse
    {
        $id = $request->input('id');
        if (! is_string($id) || $id === '') {
            return response()->json(['error' => 'Quotation not found'], 400);
        }

        try {
            return response()->json(app(LegacyQuotationApprovalService::class)->approve(
                $id,
                (string) ($request->attributes->get('policy_context')['displayName'] ?? 'Workspace user'),
            ));
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 400);
        }
    }

    private function saveQuote(Request $request): JsonResponse
    {
        try {
            return response()->json(app(LegacyQuotationSaveService::class)->save(
                $request->all(),
                (string) ($request->attributes->get('policy_context')['displayName'] ?? 'Workspace user'),
                now()->toISOString(),
            ));
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 400);
        }
    }

    private function autosaveQuote(Request $request): JsonResponse
    {
        try {
            $result = app(LegacyQuotationSaveService::class)->autosave(
                $request->all(),
                (string) ($request->attributes->get('policy_context')['displayName'] ?? 'Workspace user'),
                now()->toISOString(),
            );
            $status = (int) ($result['_status'] ?? 200);
            unset($result['_status']);

            return response()->json($result, $status);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 400);
        }
    }

    private function completeSeed($legacy): JsonResponse
    {
        if (! app(LegacySeedService::class)->seedComplete($legacy)) {
            return response()->json(['error' => 'Database initialization is incomplete.'], 500);
        }

        return response()->json(['ok' => true]);
    }

    private function seed(Request $request): JsonResponse
    {
        $stage = $request->input('stage');
        $offset = $request->input('offset', 0);
        if (! is_string($stage) || ! in_array($stage, ['categories', 'sources', 'specs', 'items', 'history', 'resources', 'issues', 'questions'], true)
            || ! is_int($offset) || $offset < 0) {
            return response()->json(['error' => 'Invalid seed stage or offset'], 400);
        }

        return response()->json(app(LegacySeedService::class)->seedBatch($stage, $offset));
    }

    private function cleanupContent(Request $request): JsonResponse
    {
        $offset = $request->input('offset');
        if (! is_int($offset) || $offset < 0) {
            return response()->json(['error' => 'Invalid content batch'], 400);
        }

        return response()->json(app(LegacyContentCleanupService::class)->cleanBatch(
            $offset,
            $request->boolean('preview'),
        ));
    }

    private function organiseContent(Request $request): JsonResponse
    {
        $offset = $request->input('offset', 0);
        if (! is_int($offset) || $offset < 0) {
            return response()->json(['error' => 'Invalid content batch'], 400);
        }

        return response()->json(app(LegacyContentOrganizationService::class)->organizeBatch($offset));
    }

    private function applyDeduplication(Request $request): JsonResponse
    {
        $offset = $request->input('offset');
        if (! is_int($offset) || $offset < 0) {
            return response()->json(['error' => 'Unknown approved merge plan'], 400);
        }

        try {
            $result = app(LegacyDeduplicationService::class)->apply(
                (string) $request->input('run_id', ''),
                $offset,
                (string) ($request->attributes->get('policy_context')['displayName'] ?? 'Owner-authorized deduplication'),
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 400);
        }

        return response()->json($result);
    }

    private function deleteDraft($legacy, Request $request): JsonResponse
    {
        $id = (string) $request->input('id', '');
        $draft = $legacy->table('quotation_drafts')->where('id', $id)->first();
        if (! $draft) {
            return response()->json(['error' => 'Draft not found'], 404);
        }
        if ((bool) $draft->deleted) {
            return response()->json(['ok' => true]);
        }
        if ($draft->quote_id) {
            return response()->json(['error' => 'This draft is linked to a saved quotation and cannot be deleted here.'], 409);
        }

        $expectedVersion = $request->input('expectedVersion');
        if (! is_int($expectedVersion) || (int) $draft->version !== $expectedVersion) {
            return response()->json(['error' => 'This draft changed. Refresh before deleting it.', 'conflict' => true], 409);
        }

        $context = $request->attributes->get('policy_context');
        $actor = (string) ($context['displayName'] ?? 'Workspace user');
        $updated = now()->toISOString();
        $deleted = $legacy->transaction(function () use ($legacy, $id, $expectedVersion, $actor, $updated): bool {
            $locked = $legacy->table('quotation_drafts')->where('id', $id)->lockForUpdate()->first();
            if (! $locked || $locked->deleted || $locked->quote_id || (int) $locked->version !== $expectedVersion) {
                return false;
            }

            $nextVersion = $expectedVersion + 1;
            $legacy->table('quotation_autosave_versions')->insert([
                'draft_id' => $id,
                'version' => $nextVersion,
                'updated' => $updated,
            ]);
            $legacy->table('quotation_drafts')->where('id', $id)->update([
                'deleted' => true,
                'version' => $nextVersion,
                'updated' => $updated,
                'actor' => $actor,
            ]);

            return true;
        });

        if (! $deleted) {
            return response()->json(['error' => 'This draft changed. Refresh before deleting it.', 'conflict' => true], 409);
        }

        return response()->json(['ok' => true]);
    }

    private function numberRecords(Request $request): JsonResponse
    {
        try {
            return response()->json(app(LegacyNumberingService::class)->process($request->all()));
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['error' => $exception->getMessage()], 400);
        }
    }

    private function quotationNumber($legacy, Request $request): JsonResponse
    {
        $id = (string) $request->input('id', '');
        if (! $legacy->table('quotations')->where('id', $id)->exists()) {
            return response()->json(['error' => 'Quotation not found'], 404);
        }

        $number = preg_replace('/-R\d+(?:-Amendment)?$/i', '', mb_strtoupper(trim((string) $request->input('number', '')), 'UTF-8'));
        if (! is_string($number) || preg_match('/^QT-(\d{2})-(\d{2})-([1-9]\d*)$/', $number, $matches) !== 1
            || (int) $matches[2] !== (((int) $matches[1] + 1) % 100)
            || (float) $matches[3] > 9007199254740991) {
            return response()->json(['error' => 'Use QT-26-27-45 with a valid financial year and positive sequence.'], 400);
        }

        $result = app(LegacyNumberingService::class)->renumberQuotation(
            $id,
            $number,
            (int) $matches[3],
            $matches[1],
            $matches[2],
            (string) $request->input('expectedNumber', ''),
        );

        return response()->json($result['body'], $result['status']);
    }

    private function importRates($legacy, Request $request): JsonResponse
    {
        $rows = $request->input('rows');
        if (! is_array($rows) || $rows === [] || count($rows) > 200) {
            return response()->json(['error' => 'Import 1–200 observations per batch'], 400);
        }

        $validated = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return response()->json(['error' => 'Unknown or invalid rate observation'], 400);
            }
            $originalId = (string) ($row['id'] ?? '');
            $id = $this->canonicalItemId($legacy, $originalId);
            $item = $legacy->table('items')->where('id', $id)->first();
            if (! $item) {
                return response()->json(['error' => 'Unknown Item ID: '.$originalId], 400);
            }
            $sourceId = $row['source_id'] ?? null;
            if (! is_string($sourceId) || ! $legacy->table('sources')->where('id', $sourceId)->exists()
                || ! is_string($row['sheet'] ?? null) || trim($row['sheet']) === ''
                || (! is_int($row['row'] ?? null) && ! (is_float($row['row'] ?? null) && floor($row['row']) === $row['row']))
                || (float) ($row['row'] ?? 0) < 1) {
                return response()->json(['error' => 'Each rate needs an existing source_id, sheet and positive source row'], 400);
            }
            $rateInput = $row['rate'] ?? null;
            if ($rateInput === null || $rateInput === '' || (! is_numeric($rateInput) && ! is_bool($rateInput))) {
                return response()->json(['error' => 'Missing or invalid import rate'], 400);
            }
            $rate = (float) $rateInput;
            if (! is_finite($rate) || $rate < 0) {
                return response()->json(['error' => 'Missing or invalid import rate'], 400);
            }
            $validated[] = [
                'item' => $item,
                'source_id' => $sourceId,
                'sheet' => $row['sheet'],
                'row' => $row['row'],
                'date' => $row['date'] ?? '',
                'rate' => $rate,
            ];
        }

        $identity = $request->attributes->get('hub_identity', []);
        $actor = (string) ($identity['name'] ?? $identity['email'] ?? 'Unknown');
        $created = now()->toISOString();
        $results = $legacy->transaction(function () use ($legacy, $validated, $actor, $created): array {
            $results = [];
            foreach ($validated as $observation) {
                $item = $observation['item'];
                $rate = $observation['rate'];
                $historicalMax = max($item->historical_max === null ? $rate : (float) $item->historical_max, $rate);
                $locked = (bool) $item->manual_lock;
                $historyId = 'IMP-'.Str::uuid();
                $data = [
                    'id' => $historyId,
                    'item_id' => $item->id,
                    'source' => $observation['source_id'],
                    'sheet' => $observation['sheet'],
                    'row' => $observation['row'],
                    'date' => $observation['date'] ?: '',
                    'unit' => $item->unit,
                    'quantity' => null,
                    'amount' => null,
                    'rate' => $rate,
                    'remarks' => $item->remarks ?? '',
                    'duplicate_of' => '',
                ];
                $legacy->table('history')->insert([
                    'id' => $historyId,
                    'item_id' => $item->id,
                    'source_id' => $observation['source_id'],
                    'rate' => $rate,
                    'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                $legacy->table('items')->where('id', $item->id)->update([
                    'historical_max' => $historicalMax,
                    'rate' => $locked ? $item->rate : $historicalMax,
                    'status' => $locked ? $item->status : 'Review',
                ]);
                $legacy->table('rate_events')->insert([
                    'item_id' => $item->id,
                    'previous_rate' => $item->rate,
                    'new_rate' => $locked ? $item->rate : $historicalMax,
                    'action' => 'Historical import',
                    'actor' => $actor,
                    'reason' => $observation['source_id'].' / '.$observation['sheet'].' / row '.$observation['row'],
                    'created' => $created,
                ]);
                $results[] = ['id' => $item->id, 'status' => $locked ? 'Manual rate preserved' : 'Historical maximum updated'];
            }

            return $results;
        });

        return response()->json(['ok' => true, 'results' => $results]);
    }

    private function addClient($legacy, Request $request): JsonResponse
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) $request->input('name', '')));
        if (! is_string($name) || $name === '' || mb_strlen($name, 'UTF-8') > 200) {
            return response()->json(['error' => 'Enter a client name of 1–200 characters'], 400);
        }

        $key = mb_strtolower($name, 'UTF-8');
        $legacy->table('clients')->insertOrIgnore([
            'id' => 'CLIENT-'.Str::uuid(),
            'name' => $name,
            'name_key' => $key,
            'created' => now()->toISOString(),
        ]);
        $client = $legacy->table('clients')->where('name_key', $key)->first(['id', 'name']);

        return response()->json(['ok' => true, 'client' => $client]);
    }

    private function addTermsTemplate($legacy, Request $request): JsonResponse
    {
        $title = preg_replace('/\s+/u', ' ', trim((string) $request->input('title', '')));
        $body = trim((string) $request->input('body', ''));
        if (! is_string($title) || $title === '' || mb_strlen($title, 'UTF-8') > 120
            || $body === '' || mb_strlen($body, 'UTF-8') > 100000) {
            return response()->json(['error' => 'Enter a title (up to 120 characters) and the full terms and conditions'], 400);
        }

        $key = mb_strtolower($title, 'UTF-8');
        if ($legacy->table('terms_templates')->where('title_key', $key)->exists()) {
            return response()->json(['error' => 'A template with this title already exists. Use a different title.'], 409);
        }

        $id = 'TC-'.Str::uuid();
        try {
            $legacy->table('terms_templates')->insert([
                'id' => $id,
                'title' => $title,
                'title_key' => $key,
                'body' => $body,
                'created' => now()->toISOString(),
            ]);
        } catch (Throwable $exception) {
            if ($legacy->table('terms_templates')->where('title_key', $key)->exists()) {
                return response()->json(['error' => 'A template with this title already exists. Use a different title.'], 409);
            }

            throw $exception;
        }

        return response()->json(['ok' => true, 'template' => ['id' => $id, 'title' => $title, 'body' => $body]]);
    }

    private function answerQuestion($legacy, Request $request): JsonResponse
    {
        $answer = (string) $request->input('answer', '');
        if (trim($answer) === '') {
            return response()->json(['error' => 'Enter an answer'], 400);
        }

        $legacy->table('questions')->where('id', (string) $request->input('id', ''))
            ->update(['answer' => $answer, 'status' => 'Resolved']);

        return response()->json(['ok' => true]);
    }

    private function resolveIssue($legacy, Request $request): JsonResponse
    {
        $resolution = (string) $request->input('resolution', '');
        if (trim($resolution) === '') {
            return response()->json(['error' => 'Add the resolution'], 400);
        }

        $legacy->table('issues')->where('id', (string) $request->input('id', ''))
            ->update(['resolution' => $resolution, 'status' => 'Resolved']);

        return response()->json(['ok' => true]);
    }

    private function updateUnit($legacy, Request $request): JsonResponse
    {
        $unit = $request->input('unit');
        $supportedUnits = ['SFT', 'SQM', 'RFT', 'RMT', 'CFT', 'CUM', 'KG', 'No.', 'Point', 'Set', 'Lumsum'];
        if (! in_array($unit, $supportedUnits, true)) {
            return response()->json(['error' => 'Select a supported unit'], 400);
        }

        $id = $this->canonicalItemId($legacy, (string) $request->input('id', ''));
        $legacy->table('items')->where('id', $id)->update([
            'unit' => $unit,
            'manual_lock' => 1,
            'status' => 'Review',
        ]);

        return response()->json(['ok' => true]);
    }

    private function updateRate($legacy, Request $request): JsonResponse
    {
        $id = $this->canonicalItemId($legacy, (string) $request->input('id', ''));
        $item = $legacy->table('items')->where('id', $id)->first();
        if (! $item) {
            return response()->json(['error' => 'Item not found'], 400);
        }

        $input = $request->input('rate');
        $rate = $input === '' || $input === null ? null : (is_numeric($input) ? (float) $input : NAN);
        if (! $request->exists('rate') || ($rate !== null && (! is_finite($rate) || $rate < 0))) {
            return response()->json(['error' => 'Enter a nonnegative rate'], 400);
        }
        $reason = (string) $request->input('reason', '');
        if (trim($reason) === '') {
            return response()->json(['error' => 'Add a reason for the rate change'], 400);
        }

        $now = now()->toISOString();
        $legacy->transaction(function () use ($legacy, $id, $item, $rate, $reason, $request, $now): void {
            $legacy->table('items')->where('id', $id)->update([
                'rate' => $rate,
                'manual_lock' => 1,
                'status' => 'Review',
            ]);
            $legacy->table('rate_events')->insert([
                'item_id' => $id,
                'previous_rate' => $item->rate,
                'new_rate' => $rate,
                'action' => 'Manual rate update',
                'actor' => (string) ($request->attributes->get('hub_identity')['name'] ?? $request->attributes->get('hub_identity')['email'] ?? 'Unknown'),
                'reason' => $reason,
                'created' => $now,
            ]);
        });

        return response()->json(['ok' => true]);
    }

    private function approveRate($legacy, Request $request): JsonResponse
    {
        $id = $this->canonicalItemId($legacy, (string) $request->input('id', ''));
        $item = $legacy->table('items')->where('id', $id)->first();
        if (! $item || $item->rate === null || (float) $item->rate < 0
            || ! in_array($item->unit, ['SFT', 'SQM', 'RFT', 'RMT', 'CFT', 'CUM', 'KG', 'No.', 'Point', 'Set', 'Lumsum'], true)) {
            return response()->json(['error' => 'An approved rate and recognized billing unit are required'], 400);
        }
        $reason = (string) $request->input('reason', '');
        if (trim($reason) === '') {
            return response()->json(['error' => 'Confirm the specification and scope in an approval note'], 400);
        }

        $identity = $request->attributes->get('hub_identity', []);
        $legacy->transaction(function () use ($legacy, $id, $item, $reason, $identity): void {
            $legacy->table('items')->where('id', $id)->update(['status' => 'Approved']);
            $legacy->table('rate_events')->insert([
                'item_id' => $id,
                'previous_rate' => $item->rate,
                'new_rate' => $item->rate,
                'action' => 'Rate approved',
                'actor' => (string) ($identity['name'] ?? $identity['email'] ?? 'Unknown'),
                'reason' => $reason,
                'created' => now()->toISOString(),
            ]);
        });

        return response()->json(['ok' => true]);
    }

    private function saveResource($legacy, Request $request): JsonResponse
    {
        $kind = $request->input('kind');
        $description = (string) $request->input('description', '');
        if (! in_array($kind, ['Material', 'Labour', 'Hardware'], true) || trim($description) === '') {
            return response()->json(['error' => 'Provide component type and specification'], 400);
        }
        if (! $request->exists('rate')) {
            return response()->json(['error' => 'Invalid component rate'], 400);
        }
        $rateInput = $request->input('rate');
        $rate = $rateInput === '' ? null : ($rateInput === null ? 0.0 : (is_numeric($rateInput) ? (float) $rateInput : NAN));
        if ($rate !== null && (! is_finite($rate) || $rate < 0)) {
            return response()->json(['error' => 'Invalid component rate'], 400);
        }
        $unit = $request->input('unit');
        if (! is_string($unit) || $unit === '') {
            return response()->json(['error' => 'Provide resource unit'], 400);
        }

        $id = (string) $request->input('id', '');
        $existing = $id === '' ? null : $legacy->table('resources')->where('id', $id)->first();
        $categoryId = (string) ($request->input('category_id') ?: $this->categoryFromDescription($description));
        if (! array_key_exists($categoryId, self::CATEGORY_CODES)) {
            return response()->json(['error' => 'Select a resource category'], 400);
        }
        $id = $id !== '' ? $id : mb_strtoupper(mb_substr($kind, 0, 3, 'UTF-8'), 'UTF-8').'-'.Str::uuid();

        try {
            $data = json_decode((string) ($existing->data ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return response()->json(['error' => 'Invalid resource data'], 400);
        }
        if (! is_array($data)) {
            $data = [];
        }
        $identity = $request->attributes->get('hub_identity', []);
        $data = [...$data,
            'category_id' => $categoryId,
            'basis' => $request->input('basis') ?: '',
            'date' => $request->input('date') ?: '',
            'updated' => now()->toISOString(),
            'actor' => (string) ($identity['name'] ?? $identity['email'] ?? 'Unknown'),
        ];

        $legacy->table('resources')->updateOrInsert(['id' => $id], [
            'kind' => $kind,
            'description' => $description,
            'unit' => $unit,
            'rate' => $rate,
            'status' => $request->input('status') === 'Approved' ? 'Approved' : 'Review',
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $prefix = ['Material' => 'MAT', 'Labour' => 'LAB', 'Hardware' => 'HAR'][$kind]
            .'-'.(self::CATEGORY_CODES[$categoryId] ?? 'O').'-';
        $numberKind = 'resource:'.$prefix;
        $number = $this->resourceNumber($legacy, $numberKind, $id, $prefix);

        return response()->json(['ok' => true, 'id' => $id, 'number' => $number]);
    }

    private function updateItemContent($legacy, Request $request): JsonResponse
    {
        [$title, $description, $error] = $this->itemText($request);
        if ($error !== null) {
            return response()->json(['error' => $error], 400);
        }
        $id = $this->canonicalItemId($legacy, (string) $request->input('id', ''));
        $content = $legacy->table('item_content')->where('item_id', $id)->first();
        if (! $content) {
            return response()->json(['error' => 'Item content not initialized'], 400);
        }
        $legacy->table('item_content')->where('item_id', $id)->update([
            'title' => $title,
            'description' => $description,
            'version' => 'Manual',
            'updated' => now()->toISOString(),
        ]);

        return response()->json(['ok' => true]);
    }

    private function saveItem($legacy, Request $request): JsonResponse
    {
        [$title, $description, $error] = $this->itemText($request);
        if ($error !== null) {
            return response()->json(['error' => $error], 400);
        }
        $rateInput = $request->input('rate');
        if (! $request->exists('rate') || $rateInput === null || $rateInput === ''
            || (! is_bool($rateInput) && ! is_numeric($rateInput)) || ! is_finite((float) $rateInput) || (float) $rateInput < 0) {
            return response()->json(['error' => 'Enter a nonnegative rate'], 400);
        }
        $unit = $request->input('unit');
        $supportedUnits = ['SFT', 'SQM', 'RFT', 'RMT', 'CFT', 'CUM', 'KG', 'No.', 'Point', 'Set', 'Lumsum'];
        if (! in_array($unit, $supportedUnits, true)) {
            return response()->json(['error' => 'Select a supported unit'], 400);
        }

        $id = $this->canonicalItemId($legacy, (string) $request->input('id', ''));
        $item = $legacy->table('items')->where('id', $id)->first();
        if (! $item) {
            return response()->json(['error' => 'Item not found'], 404);
        }
        $identity = $request->attributes->get('hub_identity', []);
        $actor = (string) ($identity['name'] ?? $identity['email'] ?? 'Unknown');
        $now = now()->toISOString();
        $rate = (float) $rateInput;

        $legacy->transaction(function () use ($legacy, $id, $title, $description, $unit, $rate, $item, $actor, $now): void {
            $content = $legacy->table('item_content')->where('item_id', $id)->first();
            if ($content) {
                $legacy->table('item_content')->where('item_id', $id)->update([
                    'title' => $title, 'description' => $description, 'version' => 'Manual', 'updated' => $now,
                ]);
            } else {
                $legacy->table('item_content')->insert([
                    'item_id' => $id, 'title' => $title, 'description' => $description,
                    'provenance' => '{}', 'version' => 'Manual', 'updated' => $now,
                ]);
            }
            $legacy->table('items')->where('id', $id)->update([
                'rate' => $rate, 'unit' => $unit, 'manual_lock' => 1, 'status' => 'Approved',
            ]);
            $legacy->table('rate_events')->insert([
                'item_id' => $id,
                'previous_rate' => $item->rate,
                'new_rate' => $rate,
                'action' => 'Item saved',
                'actor' => $actor,
                'reason' => 'Saved from item editor; rate and unit approved',
                'created' => $now,
            ]);
        });

        return response()->json(['ok' => true]);
    }

    private function saveRecipe($legacy, Request $request): JsonResponse
    {
        $recipe = $request->input('recipe');
        if (! is_array($recipe) || ! isset($recipe['lines']) || ! is_array($recipe['lines']) || $recipe['lines'] === []) {
            return response()->json(['error' => 'Add component consumption lines.'], 400);
        }

        $requiredKinds = ['Material', 'Labour', 'Hardware'];
        foreach ($requiredKinds as $kind) {
            if (! collect($recipe['lines'])->contains(fn ($line): bool => is_array($line) && ($line['kind'] ?? null) === $kind)) {
                return response()->json(['error' => 'Account explicitly for material, labour and hardware. Use an explicit zero quantity or client-supplied component where applicable.'], 400);
            }
        }

        $totals = ['Material' => 0.0, 'Labour' => 0.0, 'Hardware' => 0.0];
        $resources = $legacy->table('resources')->get(['id', 'rate', 'status'])->keyBy('id');
        foreach ($recipe['lines'] as $line) {
            if (! is_array($line) || ! in_array($line['kind'] ?? null, $requiredKinds, true)) {
                return response()->json(['error' => 'Invalid component type.'], 400);
            }
            if (! empty($line['client_supplied'])) {
                continue;
            }
            $resource = $resources->get($line['resource_id'] ?? null);
            if (! $resource || $resource->rate === null || $resource->status !== 'Approved') {
                return response()->json(['error' => 'Every included component requires an approved resource cost.'], 400);
            }

            $numbers = [];
            foreach (['quantity', 'factor', 'wastage'] as $field) {
                $value = $line[$field] ?? null;
                if ($value === null || $value === '' || (! is_bool($value) && ! is_numeric($value))
                    || ! is_finite((float) $value) || (float) $value < 0) {
                    return response()->json(['error' => 'Enter quantity, unit factor and wastage for every component.'], 400);
                }
                $numbers[$field] = (float) $value;
            }
            $wastage = $line['kind'] === 'Material' ? $numbers['wastage'] : 0.0;
            $totals[$line['kind']] += $numbers['quantity'] * $numbers['factor'] * (1 + $wastage / 100) * (float) $resource->rate;
        }

        $costInputs = [];
        foreach (['transport', 'overheads', 'margin'] as $field) {
            $value = $recipe[$field] ?? null;
            if ($value === null || $value === '' || (! is_bool($value) && ! is_numeric($value))
                || ! is_finite((float) $value) || (float) $value < 0) {
                return response()->json(['error' => 'Enter transport, overhead and profit margin, including explicit zero where appropriate.'], 400);
            }
            $costInputs[$field] = (float) $value;
        }
        if ($costInputs['margin'] >= 100) {
            return response()->json(['error' => 'Profit margin must be below 100%.'], 400);
        }

        $direct = $totals['Material'] + $totals['Labour'] + $totals['Hardware'] + $costInputs['transport'];
        $overhead = $direct * $costInputs['overheads'] / 100;
        $cost = $direct + $overhead;
        $estimate = [
            ...$totals,
            'direct' => $direct,
            'overhead' => $overhead,
            'cost' => $cost,
            'selling' => $cost / (1 - $costInputs['margin'] / 100),
        ];

        $id = $this->canonicalItemId($legacy, (string) $request->input('id', ''));
        $recipe['estimate'] = $estimate;
        $recipe['updated'] = now()->toISOString();
        $legacy->table('recipes')->updateOrInsert(['item_id' => $id], [
            'data' => json_encode($recipe, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return response()->json(['ok' => true, 'estimate' => $estimate]);
    }

    private function uploadQuotationImage($legacy, Request $request): JsonResponse
    {
        $data = $request->input('data');
        if (! is_string($data) || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $data) !== 1 || strlen($data) > 1100000) {
            return response()->json(['error' => 'Upload a smaller image'], 400);
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false) {
            return response()->json(['error' => 'Upload a valid JPEG image'], 400);
        }
        $dimensions = $this->jpegDimensions($bytes);
        if ($dimensions === null) {
            return response()->json(['error' => 'Upload an image up to 1920 pixels per side'], 400);
        }

        $id = (string) Str::uuid();
        $name = (string) $request->input('name', 'Image');
        $legacy->table('quotation_images')->insert([
            'id' => $id,
            'data' => $data,
            'name' => mb_substr($name, 0, 200, 'UTF-8'),
            'created' => now()->toISOString(),
        ]);

        return response()->json(['id' => $id]);
    }

    private function updateQuotationTracking($legacy, Request $request): JsonResponse
    {
        $status = $request->input('status');
        if (! in_array($status, ['Prepared', 'Submitted', 'Negotiating', 'PO Received', 'Other'], true)) {
            return response()->json(['error' => 'Invalid quotation status'], 400);
        }
        $id = (string) $request->input('id', '');
        $quote = $legacy->table('quotations')->where('id', $id)->first();
        if (! $quote) {
            return response()->json(['error' => 'Quotation not found'], 404);
        }

        $poNumber = $status === 'PO Received'
            ? mb_strtoupper(trim((string) $request->input('po_number', '')), 'UTF-8')
            : '';
        if (mb_strlen($poNumber, 'UTF-8') > 120) {
            return response()->json([
                'error' => 'PO number is too long (maximum 120 characters).',
                'recovery' => ['guidance' => 'Saved quotations → PO number: shorten the entry to 120 characters or fewer, then retry.'],
            ], 400);
        }

        if ($status === 'PO Received' && $poNumber !== '' && $quote->status === 'Draft') {
            $draft = $legacy->table('quotation_drafts')->where('deleted', 0)->where('quote_id', $id)
                ->orderByDesc('updated')->first(['id', 'validation_issue']);
            $problems = $draft?->validation_issue ? [['message' => $draft->validation_issue]] : [];
            $recovery = [
                'quoteId' => $id,
                'draftId' => $draft?->id,
                'problems' => $problems,
                'guidance' => 'Open the quotation → Resume unfinished changes → correct the highlighted fields → wait for Saved automatically → return to Saved quotations and retry the PO number.',
            ];

            return response()->json([
                'error' => $problems !== []
                    ? 'PO could not be created because this quotation has incomplete or invalid fields.'
                    : 'PO could not be created because this quotation has unfinished changes. Open the quotation → Resume unfinished changes and check its save status.',
                'recovery' => $recovery,
            ], 409);
        }

        $numberedQuote = (array) $quote;
        $numberedQuote['number'] = (string) ($legacy->table('record_numbers')
            ->where('kind', 'quote')->where('entity_id', $id)->value('label') ?? $id);
        $customData = json_decode((string) ($quote->custom_data ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
        $lines = $legacy->table('quotation_lines as l')
            ->leftJoin('quotation_line_approvals as a', 'a.line_id', '=', 'l.id')
            ->where('l.quote_id', $id)->orderBy('l.ordinal')
            ->select('l.*')->selectRaw("COALESCE(a.status, 'Not recorded') AS approval_status")
            ->get()->map(function ($line, int $index) use ($customData): array {
                $row = (array) $line;
                $row['extra'] = $customData['rows'][$index] ?? (object) [];

                return $row;
            })->all();

        $legacy->transaction(function () use ($legacy, $id, $status, $poNumber, $quote, $numberedQuote, $lines, $customData): void {
            $legacy->table('quotation_tracking')->updateOrInsert(['quote_id' => $id], [
                'status' => $status,
                'po_number' => $poNumber,
                'updated' => now()->toISOString(),
            ]);

            if ($status !== 'PO Received' || $poNumber === '') {
                return;
            }

            $snapshot = json_encode([
                'quote' => $numberedQuote,
                'lines' => $lines,
                'customColumns' => $customData['columns'] ?? [],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $existing = $legacy->table('purchase_orders')->where('quote_id', $id)->first(['id']);
            if ($existing) {
                $legacy->table('purchase_orders')->where('id', $existing->id)->update(['po_number' => $poNumber]);

                return;
            }
            $legacy->table('purchase_orders')->insert([
                'id' => 'PO-'.Str::uuid(),
                'quote_id' => $id,
                'po_number' => $poNumber,
                'quote_number' => $numberedQuote['number'],
                'client' => $quote->client,
                'project' => $quote->project,
                'snapshot' => $snapshot,
                'created' => now()->toISOString(),
            ]);
        });

        return response()->json([
            'ok' => true,
            'status' => $status,
            'po_number' => $status === 'PO Received' ? $poNumber : 'NA',
        ]);
    }

    private function jpegDimensions(string $bytes): ?array
    {
        $length = strlen($bytes);
        if ($length < 4 || ord($bytes[0]) !== 0xFF || ord($bytes[1]) !== 0xD8) {
            return null;
        }
        $offset = 2;
        while ($offset + 8 < $length) {
            if (ord($bytes[$offset]) !== 0xFF) {
                $offset++;

                continue;
            }
            $marker = ord($bytes[$offset + 1]);
            $offset += 2;
            if (in_array($marker, [0xD8, 0xD9, 0xD0, 0xD1, 0xD2, 0xD3, 0xD4, 0xD5, 0xD6, 0xD7], true)) {
                continue;
            }
            $segmentLength = ord($bytes[$offset]) * 256 + ord($bytes[$offset + 1]);
            if ($segmentLength < 2 || $offset + $segmentLength > $length) {
                return null;
            }
            if (in_array($marker, [0xC0, 0xC1, 0xC2], true)) {
                $height = ord($bytes[$offset + 3]) * 256 + ord($bytes[$offset + 4]);
                $width = ord($bytes[$offset + 5]) * 256 + ord($bytes[$offset + 6]);

                return $width > 0 && $height > 0 && $width <= 1920 && $height <= 1920
                    ? ['width' => $width, 'height' => $height]
                    : null;
            }
            $offset += $segmentLength;
        }

        return null;
    }

    /** @return array{string, string, string|null} */
    private function itemText(Request $request): array
    {
        $title = trim((string) $request->input('title', ''));
        $description = trim((string) $request->input('description', ''));
        if ($title === '' || mb_strlen($title, 'UTF-8') > 120 || preg_match('/[\r\n]/', $title) === 1 || $description === '') {
            return [$title, $description, 'Enter a one-line title (up to 120 characters) and full description'];
        }

        return [$title, $description, null];
    }

    private function resourceNumber($legacy, string $kind, string $id, string $prefix): string
    {
        $label = $legacy->table('record_numbers')->where('kind', $kind)->where('entity_id', $id)->value('label');
        if (is_string($label) && $label !== '') {
            return $label;
        }

        $legacy->transaction(function () use ($legacy, $kind, $id, $prefix): void {
            if ($legacy->table('record_numbers')->where('kind', $kind)->where('entity_id', $id)->exists()) {
                return;
            }
            $scope = $prefix;
            $legacy->table('number_counters')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
            $counter = $legacy->table('number_counters')->where('scope', $scope)->lockForUpdate()->first();
            if (! $counter) {
                throw new \RuntimeException('Resource numbering counter unavailable.');
            }
            $sequence = (int) $counter->value + 1;
            $legacy->table('number_counters')->where('scope', $scope)->update(['value' => $sequence]);
            $legacy->table('record_numbers')->insertOrIgnore([
                'kind' => $kind,
                'entity_id' => $id,
                'scope' => $scope,
                'sequence' => $sequence,
                'label' => $prefix.$sequence,
            ]);
        });

        return (string) ($legacy->table('record_numbers')->where('kind', $kind)->where('entity_id', $id)->value('label') ?? $id);
    }

    private function categoryFromDescription(string $description): string
    {
        return match (true) {
            preg_match('/electrical|wiring|cable|switch|socket|luminaire|light fitting/i', $description) === 1 => 'CAT-2',
            preg_match('/acoustic|cement board|bison board|baffle|ceiling|gypsum|frosted film/i', $description) === 1 => 'CAT-8',
            preg_match('/granite|marble|tile|carpet|vinyl flooring|stone/i', $description) === 1 => 'CAT-3',
            preg_match('/\bply\b|plywood|laminate|veneer|hdhmr|mdf|furniture|blind|hinge|drawer|cabinet/i', $description) === 1 => 'CAT-4',
            preg_match('/paint|duco|lacqu|wall paper/i', $description) === 1 => 'CAT-7',
            preg_match('/structural steel|metal|facade|glazing/i', $description) === 1 => 'CAT-5',
            preg_match('/cement|tmt steel|brick|concrete|masonry/i', $description) === 1 => 'CAT-1',
            preg_match('/plumbing|sanitary|cpvc|drain|faucet|pipe/i', $description) === 1 => 'CAT-9',
            default => 'CAT-6',
        };
    }

    private function canonicalItemId($legacy, string $id): string
    {
        $seen = [];
        for ($index = 0; $index < 8; $index++) {
            if (isset($seen[$id])) {
                throw new \RuntimeException('Invalid merge reference.');
            }
            $seen[$id] = true;
            $canonical = $legacy->table('item_merges')->where('duplicate_id', $id)->value('canonical_id');
            if (! is_string($canonical) || $canonical === '') {
                return $id;
            }
            $id = $canonical;
        }

        throw new \RuntimeException('Invalid merge reference.');
    }
}
