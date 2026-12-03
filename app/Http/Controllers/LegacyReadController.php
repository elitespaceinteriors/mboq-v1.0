<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

final class LegacyReadController
{
    private const CATEGORY_CODES = [
        'CAT-1' => 'CW', 'CAT-2' => 'E', 'CAT-3' => 'FS', 'CAT-4' => 'F',
        'CAT-5' => 'MF', 'CAT-6' => 'O', 'CAT-7' => 'P', 'CAT-8' => 'PC', 'CAT-9' => 'PS',
    ];

    private const LEGACY_STATS = [
        'folder_files' => 124, 'excel_files' => 119, 'worksheets' => 320, 'raw_rows' => 18309,
        'historical_rows' => 2577, 'master_items' => 2099, 'material_base_prices' => 352,
        'exact_duplicate_files' => 1, 'errors' => 894,
    ];

    private const STAGES = [
        'categories' => 9, 'sources' => 119, 'specs' => 2099, 'items' => 2099,
        'history' => 2577, 'resources' => 352, 'issues' => 894, 'questions' => 2099,
    ];

    private const CATEGORIES = [
        ['id' => 'CAT-1', 'name' => 'Civil Works'], ['id' => 'CAT-2', 'name' => 'Electrical'],
        ['id' => 'CAT-3', 'name' => 'Flooring & Stone'], ['id' => 'CAT-4', 'name' => 'Furniture & Joinery'],
        ['id' => 'CAT-5', 'name' => 'Metal & Facade'], ['id' => 'CAT-6', 'name' => 'Other / Review'],
        ['id' => 'CAT-7', 'name' => 'Painting'], ['id' => 'CAT-8', 'name' => 'Partitions & Ceilings'],
        ['id' => 'CAT-9', 'name' => 'Plumbing & Sanitary'],
    ];

    public function __invoke(Request $request): JsonResponse|Response
    {
        $legacy = DB::connection('legacy');

        try {
            return match ((string) $request->query('action', 'items')) {
                'items' => $this->items($legacy, $request),
                'pos' => response()->json(['rows' => $legacy->table('purchase_orders')
                    ->orderByDesc('created')->get(['id', 'quote_id', 'po_number', 'quote_number', 'client', 'project', 'created'])]),
                'po' => $this->purchaseOrder($legacy, (string) $request->query('id', '')),
                'quote' => $this->quotation($legacy, (string) $request->query('id', '')),
                'meta' => $this->metadata($legacy),
                'quotation-options' => $this->quotationOptions($legacy),
                'quotes' => $this->quotations($legacy),
                'draft' => $this->draft($legacy, $request),
                'detail' => $this->itemDetail($legacy, (string) $request->query('id', '')),
                'duplicates' => $this->duplicates($legacy),
                'issues' => $this->issues($legacy),
                'questions' => $this->questions($legacy),
                'resources' => $this->resources($legacy),
                'sources' => $this->sources($legacy),
                'quotation-image' => $this->quotationImage($legacy, (string) $request->query('id', '')),
                default => response()->json(['error' => 'This legacy API view has not yet been ported.'], 501),
            };
        } catch (Throwable) {
            return response()->json(['error' => 'Legacy API data is unavailable.'], 500)
                ->header('Cache-Control', 'no-store');
        }
    }

    private function purchaseOrder($legacy, string $id): JsonResponse
    {
        $record = $legacy->table('purchase_orders')->where('id', $id)->first();
        if (! $record) {
            return response()->json(['error' => 'PO not found'], 404);
        }

        $snapshot = json_decode((string) $record->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $quote = (array) ($snapshot['quote'] ?? []);
        $quote['number'] = $record->po_number;
        $quote['po_number'] = $record->po_number;
        $quote['quote_number'] = $record->quote_number;
        $quote['tracking_status'] = 'PO Received';

        return response()->json([...$snapshot, 'isPO' => true, 'poId' => $record->id, 'quote' => $quote]);
    }

    private function duplicates($legacy): JsonResponse
    {
        $analysis = json_decode(
            (string) file_get_contents(resource_path('legacy/dedup-analysis.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $groups = $legacy->table('merge_groups')->orderBy('id')->get(['id', 'canonical_id', 'data', 'created'])
            ->map(static function (object $group): array {
                $data = json_decode((string) $group->data, true, flags: JSON_THROW_ON_ERROR);
                $before = is_array($data['canonical_before'] ?? null) ? $data['canonical_before'] : [];
                $summary = [
                    'similarity' => $data['similarity'] ?? null,
                    'canonical_before' => ['description' => $before['description'] ?? null],
                    'selected_rate' => $data['selected_rate'] ?? null,
                    'historical_max' => $data['historical_max'] ?? null,
                ];

                return [
                    'id' => $group->id,
                    'canonical_id' => $group->canonical_id,
                    'data' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'created' => $group->created,
                ];
            })->all();

        return response()->json([
            'analysis' => [
                'run_id' => $analysis['run_id'],
                'analyzed_at' => $analysis['analyzed_at'],
                'items' => $analysis['items'],
                'comparisons' => $analysis['comparisons'],
                'blocked_candidates' => $analysis['blocked_candidates'],
            ],
            'groups' => $groups,
            'aliases' => $legacy->table('item_merges')->get(),
            'review' => $analysis['review'],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function items($legacy, Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($query, \Normalizer::FORM_KC);
            if (is_string($normalized)) {
                $query = $normalized;
            }
        }
        $query = mb_strtolower($query, 'UTF-8');
        if (mb_strlen($query, 'UTF-8') > 500) {
            return response()->json(['error' => 'Keep the search under 500 characters.'], 400);
        }
        preg_match_all('/[\p{L}]+|[\p{N}]+(?:\.[\p{N}]+)?/u', $query, $matches);
        $keywords = array_values(array_unique($matches[0] ?: ($query === '' ? [] : [$query])));
        if (count($keywords) > 32) {
            return response()->json(['error' => 'Use up to 32 search keywords.'], 400);
        }
        $matchMode = (string) $request->query('match', 'all');
        if (! in_array($matchMode, ['all', 'any'], true)) {
            return response()->json(['error' => 'Invalid search match mode.'], 400);
        }

        $table = [];
        try {
            $table = json_decode((string) $request->query('table', '{}'), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return response()->json(['error' => 'Invalid table filters'], 400);
        }
        if (! is_array($table)) {
            return response()->json(['error' => 'Invalid table filters'], 400);
        }
        $filters = $table['filters'] ?? [];
        $ranges = $table['ranges'] ?? [];
        if (! is_array($filters) || ! is_array($ranges)) {
            return response()->json(['error' => 'Invalid table filters'], 400);
        }
        foreach ($filters as $column => $value) {
            if (! ctype_digit((string) $column) || (int) $column < 0 || (int) $column >= 6
                || (int) $column === 3 || ! is_string($value) || mb_strlen($value) > 500) {
                return response()->json(['error' => 'Invalid column filter'], 400);
            }
        }
        foreach ($ranges as $column => $range) {
            if ((string) $column !== '3' || ! is_array($range)) {
                return response()->json(['error' => 'Invalid rate filter'], 400);
            }
            foreach (['min', 'max'] as $bound) {
                if (($range[$bound] ?? '') !== '' && isset($range[$bound]) && ! is_numeric($range[$bound])) {
                    return response()->json(['error' => 'Invalid rate range'], 400);
                }
            }
        }
        $sort = $table['sort'] ?? 1;
        $direction = empty($table['direction']) ? 'asc' : $table['direction'];
        if (! is_int($sort) || $sort < -1 || $sort >= 6 || ! in_array($direction, ['asc', 'desc'], true)) {
            return response()->json(['error' => 'Invalid sort column'], 400);
        }

        $rows = $legacy->table('items as i')->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->leftJoin('categories as c', 'c.id', '=', 'i.category_id')
            ->whereNotExists(fn ($builder) => $builder->selectRaw('1')->from('item_merges as merged')
                ->whereColumn('merged.duplicate_id', 'i.id'))
            ->where('i.status', '<>', 'Deleted')
            ->when((string) $request->query('category', '') !== '', fn ($builder) => $builder->where('i.category_id', $request->query('category')))
            ->when((string) $request->query('unit', '') !== '', fn ($builder) => $builder->where('i.unit', $request->query('unit')))
            ->when((string) $request->query('status', '') !== '', fn ($builder) => $builder->where('i.status', $request->query('status')))
            ->select('i.*', 's.description as source_description', 's.details as source_specification',
                'ic.provenance as content_provenance', 'c.name as category')
            ->selectRaw('COALESCE(ic.title, s.description) AS description')
            ->selectRaw('COALESCE(ic.description, s.details) AS specification')->get();

        $sourceLabels = $this->itemSourceLabels($legacy);
        $recordNumbers = $legacy->table('record_numbers')->where('kind', 'item')->pluck('label', 'entity_id')->all();
        $rows = $rows->map(function ($row) use ($sourceLabels, $recordNumbers, $keywords, $matchMode, $filters, $ranges): ?array {
            $item = (array) $row;
            $item['source_labels'] = $sourceLabels[$item['id']] ?? 'No source';
            $item['number'] = (string) ($recordNumbers[$item['id']] ?? $item['id']);
            $searchable = [
                $item['description'] ?? '', $item['specification'] ?? '', $item['id'] ?? '',
                $item['number'] ?? '', $item['category'] ?? '', $item['unit'] ?? '',
            ];
            foreach ($keywords as $keyword) {
                $found = false;
                foreach ($searchable as $text) {
                    if (mb_strpos(mb_strtolower((string) $text, 'UTF-8'), $keyword) !== false) {
                        $found = true;
                        break;
                    }
                }
                if ($matchMode === 'all' && ! $found) {
                    return null;
                }
            }
            if ($matchMode === 'any' && $keywords !== [] && ! $this->itemMatchesAny($searchable, $keywords)) {
                return null;
            }

            $columns = [$item['description'] ?? '', $item['category'] ?? '', $item['unit'] ?? '', $item['rate'] ?? '', $item['status'] ?? '', $item['source_labels']];
            foreach ($filters as $column => $value) {
                if ($value !== '' && ! str_contains(mb_strtolower((string) ($columns[(int) $column] ?? ''), 'UTF-8'), mb_strtolower($value, 'UTF-8'))) {
                    return null;
                }
            }
            $rate = $item['rate'] ?? null;
            $range = $ranges['3'] ?? [];
            if (isset($range['min']) && $range['min'] !== '' && ($rate === null || (float) $rate < (float) $range['min'])) {
                return null;
            }
            if (isset($range['max']) && $range['max'] !== '' && ($rate === null || (float) $rate > (float) $range['max'])) {
                return null;
            }

            return $item;
        })->filter()->values();

        $sortFields = ['description', 'category', 'unit', 'rate', 'status', 'source_labels'];
        $rows = $rows->sort(function (array $left, array $right) use ($sort, $sortFields, $direction): int {
            if ($sort < 0) {
                $comparison = strnatcasecmp((string) ($left['category'] ?? ''), (string) ($right['category'] ?? ''));
            } else {
                $field = $sortFields[$sort];
                $a = $left[$field] ?? null;
                $b = $right[$field] ?? null;
                $comparison = ($a === null) <=> ($b === null);
                if ($comparison === 0) {
                    $comparison = $field === 'rate'
                        ? ((float) $a <=> (float) $b)
                        : strnatcasecmp((string) $a, (string) $b);
                }
                if ($direction === 'desc') {
                    $comparison *= -1;
                }
            }

            return $comparison ?: (strnatcasecmp((string) ($left['description'] ?? ''), (string) ($right['description'] ?? ''))
                ?: strcmp((string) $left['id'], (string) $right['id']));
        })->values();

        $total = $rows->count();
        $offset = max(0, (int) $request->query('offset', 0));

        return response()->json(['rows' => $this->withRecordNumbers($legacy, 'item', $rows->slice($offset, 60)->values()),
            'total' => $total, 'keywords' => $keywords]);
    }

    private function itemMatchesAny(array $fields, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            foreach ($fields as $field) {
                if (mb_strpos(mb_strtolower((string) $field, 'UTF-8'), $keyword) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private function itemSourceLabels($legacy): array
    {
        $sources = $legacy->table('sources')->get(['id', 'data'])->mapWithKeys(function ($source): array {
            $data = json_decode((string) $source->data, true) ?: [];

            return [$source->id => $this->sourceLabel((string) $source->id, $data)];
        })->all();
        $parents = $legacy->table('item_merges')->get(['canonical_id', 'duplicate_id']);
        $children = [];
        foreach ($parents as $merge) {
            $children[(string) $merge->canonical_id][] = (string) $merge->duplicate_id;
        }
        $evidence = [];
        foreach ($legacy->table('history')->get(['item_id', 'source_id']) as $history) {
            $evidence[(string) $history->item_id][] = (string) $history->source_id;
        }
        foreach ($legacy->table('items')->whereNotNull('condition_source')->where('condition_source', '<>', '')
            ->get(['id', 'condition_source']) as $item) {
            $evidence[(string) $item->id][] = (string) $item->condition_source;
        }
        $labels = [];
        foreach ($legacy->table('items')->pluck('id') as $root) {
            $family = [(string) $root];
            for ($index = 0; $index < count($family); $index++) {
                foreach ($children[$family[$index]] ?? [] as $child) {
                    if (! in_array($child, $family, true)) {
                        $family[] = $child;
                    }
                }
            }
            $found = [];
            foreach ($family as $member) {
                foreach ($evidence[$member] ?? [] as $sourceId) {
                    if (isset($sources[$sourceId])) {
                        $found[$sources[$sourceId]] = true;
                    }
                }
            }
            $values = array_keys($found);
            usort($values, static fn (string $a, string $b): int => strnatcasecmp($a, $b));
            $labels[(string) $root] = $values === [] ? 'No source' : implode(', ', $values);
        }

        return $labels;
    }

    private function quotationImage($legacy, string $id): Response|JsonResponse
    {
        $image = $legacy->table('quotation_images')->where('id', $id)->first(['data']);
        if (! $image) {
            return response()->json(['error' => 'Image not found'], 404);
        }

        $bytes = base64_decode((string) $image->data, true);
        if ($bytes === false) {
            return response()->json(['error' => 'Image data is invalid'], 500);
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function quotationOptions($legacy): JsonResponse
    {
        $candidates = [];
        foreach ($legacy->table('quotations')->get(['id', 'client', 'created']) as $quotation) {
            $name = trim((string) $quotation->client);
            if ($name === '') {
                continue;
            }

            $key = strtolower($name);
            if (! isset($candidates[$key]) || strcmp((string) $quotation->id, $candidates[$key]['source_id']) < 0) {
                $candidates[$key] = [
                    'id' => 'LEGACY-'.$quotation->id,
                    'name' => $name,
                    'name_key' => $key,
                    'created' => $quotation->created,
                    'source_id' => (string) $quotation->id,
                ];
            }
            if ($quotation->created !== null && ($candidates[$key]['created'] === null || strcmp((string) $quotation->created, (string) $candidates[$key]['created']) < 0)) {
                $candidates[$key]['created'] = $quotation->created;
            }
        }

        foreach ($candidates as $candidate) {
            unset($candidate['source_id']);
            $legacy->table('clients')->insertOrIgnore($candidate);
        }

        return response()->json([
            'clients' => $legacy->table('clients')->orderByRaw('LOWER(name)')->get(['id', 'name']),
            'templates' => $legacy->table('terms_templates')->orderByRaw('LOWER(title)')->get(['id', 'title', 'body']),
        ]);
    }

    private function quotations($legacy): JsonResponse
    {
        $drafts = $legacy->table('quotation_drafts')->where('deleted', 0)->whereNull('quote_id')
            ->orderByDesc('updated')->get(['id', 'data', 'updated', 'version']);
        $rows = $legacy->table('quotations as q')
            ->leftJoin('quotation_tracking as t', 't.quote_id', '=', 'q.id')
            ->select('q.*')
            ->selectRaw("COALESCE(t.status, CASE WHEN q.status = 'Approved' THEN 'Prepared' ELSE 'Other' END) AS tracking_status")
            ->selectRaw("CASE WHEN t.status = 'PO Received' THEN t.po_number ELSE 'NA' END AS po_number")
            ->selectRaw("(SELECT COUNT(*) FROM quotation_lines l LEFT JOIN quotation_line_approvals a ON a.line_id = l.id WHERE l.quote_id = q.id AND COALESCE(a.status, 'Not recorded') <> 'Approved') AS unapproved_count")
            ->orderByDesc('q.created')->get();

        return response()->json([
            'drafts' => $this->withRecordNumbers($legacy, 'draft', $drafts),
            'rows' => $this->withRecordNumbers($legacy, 'quote', $rows),
        ]);
    }

    private function quotation($legacy, string $id): JsonResponse
    {
        $record = $legacy->table('quotations as q')
            ->leftJoin('quotation_tracking as t', 't.quote_id', '=', 'q.id')
            ->where('q.id', $id)
            ->select('q.*')
            ->selectRaw("COALESCE(t.status, CASE WHEN q.status = 'Approved' THEN 'Prepared' ELSE 'Other' END) AS tracking_status")
            ->selectRaw("CASE WHEN t.status = 'PO Received' THEN t.po_number ELSE 'NA' END AS po_number")
            ->first();
        if (! $record) {
            return response()->json(['error' => 'Quotation not found'], 404);
        }

        $quote = $this->withRecordNumbers($legacy, 'quote', collect([$record]))[0];
        $draft = $legacy->table('quotation_drafts')->where('deleted', 0)->where('quote_id', $id)
            ->orderByDesc('updated')->first(['id', 'data', 'validation_issue']);
        $customData = json_decode((string) ($record->custom_data ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
        $lineExtras = $customData['rows'] ?? [];
        $lines = $legacy->table('quotation_lines as l')
            ->leftJoin('items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('quotation_line_approvals as a', 'a.line_id', '=', 'l.id')
            ->where('l.quote_id', $id)
            ->orderBy('l.ordinal')->select('l.*', 'i.category_id')
            ->selectRaw("COALESCE(a.status, 'Not recorded') AS approval_status")
            ->get()->map(function ($line, int $index) use ($lineExtras): array {
                $line = (array) $line;
                $line['extra'] = $lineExtras[$index] ?? (object) [];

                return $line;
            })->all();
        $result = [
            'customColumns' => $customData['columns'] ?? [],
            'quote' => $quote,
            'receivedPO' => $this->latestFamilyPurchaseOrder($legacy, $id),
            'incomplete' => $draft !== null && $record->status === 'Draft',
            'lines' => $lines,
        ];
        if ($draft) {
            $result['draftId'] = $draft->id;
        }
        if ($record->status === 'Draft') {
            $result['recovery'] = [
                'quoteId' => $id,
                'draftId' => $draft?->id,
                'problems' => $draft?->validation_issue ? [['message' => $draft->validation_issue]] : [],
                'guidance' => 'Open the quotation → Resume unfinished changes → correct the highlighted fields → wait for Saved automatically → return to Saved quotations and retry the PO number.',
            ];
        }

        return response()->json($result);
    }

    private function latestFamilyPurchaseOrder($legacy, string $quotationId): ?array
    {
        $rootId = $quotationId;
        $seen = [];
        while (! isset($seen[$rootId])) {
            $seen[$rootId] = true;
            $parentId = $legacy->table('quotations')->where('id', $rootId)->value('parent_id');
            if (! is_string($parentId) || $parentId === '') {
                break;
            }
            $rootId = $parentId;
        }

        $family = [$rootId];
        $known = [$rootId => true];
        for ($index = 0; $index < count($family); $index++) {
            foreach ($legacy->table('quotations')->where('parent_id', $family[$index])->pluck('id') as $childId) {
                $childId = (string) $childId;
                if (! isset($known[$childId])) {
                    $known[$childId] = true;
                    $family[] = $childId;
                }
            }
        }

        $purchaseOrder = $legacy->table('purchase_orders')->whereIn('quote_id', $family)
            ->orderByDesc('created')->orderBy('id')->first();

        return $purchaseOrder ? (array) $purchaseOrder : null;
    }

    private function issues($legacy): JsonResponse
    {
        $rows = $legacy->table('issues')->orderBy('id')->get()->map(static function ($issue): array {
            $issue = (array) $issue;
            $details = json_decode((string) ($issue['data'] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);

            return [...$issue, ...(is_array($details) ? $details : [])];
        });

        return response()->json(['rows' => $rows]);
    }

    private function metadata($legacy): JsonResponse
    {
        $count = $legacy->table('items as i')->whereNotExists(fn ($query) => $query
            ->selectRaw('1')->from('item_merges as merged')->whereColumn('merged.duplicate_id', 'i.id'))->count();

        return response()->json([
            'stats' => self::LEGACY_STATS,
            'count' => $count,
            'content_count' => $legacy->table('item_content')->count(),
            'initialized' => $legacy->table('imports')->where('id', 'initial-complete')->exists(),
            'categories' => self::CATEGORIES,
            'stages' => collect(self::STAGES)->map(static fn (int $total, string $stage): array => ['stage' => $stage, 'total' => $total])->values(),
        ]);
    }

    private function questions($legacy): JsonResponse
    {
        $rows = $legacy->table('questions as q')
            ->join('items as i', 'i.id', '=', 'q.item_id')
            ->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('item_merges as merged')
                ->whereColumn('merged.duplicate_id', 'i.id'))
            ->where('q.status', '<>', 'Resolved')
            ->limit(300)
            ->select('q.*')->selectRaw('COALESCE(ic.title, s.description) AS description')
            ->get();

        return response()->json(['rows' => $rows]);
    }

    private function sources($legacy): JsonResponse
    {
        $rows = $legacy->table('sources')->orderBy('name')->get()->map(static function ($source): array {
            return json_decode((string) $source->data, true, flags: JSON_THROW_ON_ERROR);
        });

        return response()->json(['rows' => $rows, 'worksheets' => []]);
    }

    private function itemDetail($legacy, string $id): JsonResponse
    {
        $id = $this->canonicalItemId($legacy, $id);
        $item = $legacy->table('items as i')
            ->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->leftJoin('categories as c', 'c.id', '=', 'i.category_id')
            ->where('i.id', $id)
            ->select('i.*', 's.description as source_description', 's.details as source_specification',
                'ic.provenance as content_provenance', 'c.name as category')
            ->selectRaw('COALESCE(ic.title, s.description) AS description')
            ->selectRaw('COALESCE(ic.description, s.details) AS specification')
            ->first();
        if (! $item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        $family = $this->itemFamily($legacy, $id);
        $history = $legacy->table('history as h')->join('sources as s', 's.id', '=', 'h.source_id')
            ->whereIn('h.item_id', $family)->orderByDesc('h.rate')->get(['h.*', 's.name as source_name'])
            ->map(function ($event) use ($item): array {
                $event = (array) $event;
                $data = json_decode((string) ($event['data'] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
                $event = [...$event, ...(is_array($data) ? $data : [])];
                $event['percent'] = ($event['rate'] ?? null) === null || ! ($item->historical_max ?? null)
                    ? null
                    : 100 * ((float) $event['rate'] / (float) $item->historical_max - 1);

                return $event;
            })->all();
        $source = empty($item->condition_source) ? null : $legacy->table('sources')->where('id', $item->condition_source)->value('data');
        $recipeData = $legacy->table('recipes')->where('item_id', $id)->value('data');
        $events = $legacy->table('rate_events')->whereIn('item_id', $family)->orderByDesc('id')->get()->all();
        $mergeSources = $legacy->table('merge_members as mm')->join('merge_groups as mg', 'mg.id', '=', 'mm.group_id')
            ->where('mg.canonical_id', $id)->get(['mm.item_id', 'mm.snapshot'])
            ->map(static function ($member): array {
                $snapshot = json_decode((string) $member->snapshot, true, flags: JSON_THROW_ON_ERROR);

                return ['id' => $member->item_id, ...(is_array($snapshot) ? $snapshot : [])];
            })->all();
        $itemData = $this->withRecordNumbers($legacy, 'item', collect([(array) $item]))[0];

        return response()->json([
            'item' => $itemData,
            'quotation_sources' => $this->quotationSources($legacy, $family),
            'merge_sources' => $mergeSources,
            'history' => $history,
            'conditions' => $this->conditions($item, $source),
            'recipe' => $recipeData === null ? null : json_decode((string) $recipeData, true, flags: JSON_THROW_ON_ERROR),
            'events' => $events,
        ]);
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

    private function itemFamily($legacy, string $canonicalId): array
    {
        $family = [$canonicalId];
        $seen = [$canonicalId => true];
        for ($index = 0; $index < count($family); $index++) {
            foreach ($legacy->table('item_merges')->where('canonical_id', $family[$index])->pluck('duplicate_id') as $duplicateId) {
                $duplicateId = (string) $duplicateId;
                if (! isset($seen[$duplicateId])) {
                    $seen[$duplicateId] = true;
                    $family[] = $duplicateId;
                }
            }
        }

        return $family;
    }

    private function quotationSources($legacy, array $family): array
    {
        $evidence = [];
        foreach ($legacy->table('history')->whereIn('item_id', $family)->get(['source_id', 'data']) as $history) {
            $data = json_decode((string) $history->data, true) ?: [];
            $evidence[] = ['source_id' => $history->source_id, 'sheet' => $data['sheet'] ?? null, 'row_number' => $data['row'] ?? null];
        }
        foreach ($legacy->table('items')->whereIn('id', $family)->whereNotNull('condition_source')->where('condition_source', '<>', '')->get(['condition_source']) as $item) {
            $evidence[] = ['source_id' => $item->condition_source, 'sheet' => null, 'row_number' => null];
        }

        $sourceIds = array_values(array_unique(array_column($evidence, 'source_id')));
        if ($sourceIds === []) {
            return [];
        }
        $sources = $legacy->table('sources')->whereIn('id', $sourceIds)->get(['id', 'name', 'data'])->keyBy('id');
        $result = [];
        foreach ($evidence as $row) {
            $source = $sources->get($row['source_id']);
            if (! $source) {
                continue;
            }
            $data = json_decode((string) $source->data, true) ?: [];
            $entry = $result[$source->id] ?? [
                'id' => $source->id,
                'name' => $source->name,
                'label' => $this->sourceLabel($source->id, $data),
                'url' => $this->safeSourceUrl($data['url'] ?? null),
                'reference' => (string) ($data['reference'] ?? ''),
                'locations' => [],
            ];
            $location = implode(' · ', array_filter([
                $row['sheet'] ?? null,
                isset($row['row_number']) ? 'row '.$row['row_number'] : null,
            ], static fn ($value): bool => is_string($value) && $value !== ''));
            if ($location !== '' && ! in_array($location, $entry['locations'], true)) {
                $entry['locations'][] = $location;
            }
            $result[$source->id] = $entry;
        }

        $result = array_values($result);
        usort($result, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']) ?: strcasecmp($a['name'], $b['name']));

        return $result;
    }

    private function sourceLabel(string $id, array $data): string
    {
        if (array_key_exists('reference', $data) && array_key_exists('name', $data)) {
            return 'Source 1';
        }
        if (($data['source_folder_id'] ?? null) === '1auoSV6vlCXntpLtwDavHwM-UORjgzSur'
            || ($data['folder_id'] ?? null) === '1auoSV6vlCXntpLtwDavHwM-UORjgzSur') {
            return 'Source 1';
        }
        if (($data['source_folder_id'] ?? null) === '1TaoRBzg3e_UVabsXIW0qLPUk47beWAmA'
            || ($data['folder_id'] ?? null) === '1TaoRBzg3e_UVabsXIW0qLPUk47beWAmA'
            || ($data['import_batch_id'] ?? null) === 'ESI-STAGE-20261015-881d75408ece') {
            return 'Source 2';
        }
        $number = filter_var($data['source_number'] ?? null, FILTER_VALIDATE_INT);

        return is_int($number) && $number > 0 ? 'Source '.$number : 'Unassigned source';
    }

    private function safeSourceUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? '', ['drive.google.com', 'docs.google.com'], true)) {
            return null;
        }

        return $url;
    }

    private function conditions(object $item, ?string $sourceData): string
    {
        try {
            $source = json_decode((string) ($sourceData ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
            if (array_key_exists('conditions', $source)) {
                return (string) ($source['conditions'] ?? '');
            }
            $provenance = json_decode((string) ($item->content_provenance ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
            $key = (string) ($item->condition_source ?? '').'|'.(string) ($provenance['sheet'] ?? '');
            $values = [];
            foreach (($source['conditions_by_sheet'][$key] ?? []) as $condition) {
                foreach (($condition['cells'] ?? []) as $cell) {
                    if (is_string($cell)) {
                        $values[] = $cell;
                    }
                }
            }

            return implode("\n", $values);
        } catch (Throwable) {
            return '';
        }
    }

    private function withRecordNumbers($legacy, string $kind, $rows): array
    {
        $rows = $rows->map(static fn ($row): array => (array) $row)->all();
        $entityIds = [];
        foreach ($rows as $row) {
            foreach (['id', 'spec_id', 'parent_id', 'quote_id'] as $field) {
                if (! empty($row[$field])) {
                    $entityIds[] = (string) $row[$field];
                }
            }
        }
        $entityIds = array_values(array_unique($entityIds));
        $numbers = $entityIds === [] ? collect() : $legacy->table('record_numbers')
            ->whereIn('entity_id', $entityIds)->whereIn('kind', ['quote', 'draft', 'item', 'spec', 'variant'])->get(['kind', 'entity_id', 'label']);
        $labels = [];
        foreach ($numbers as $number) {
            $labels[$number->kind.'|'.$number->entity_id] = $number->label;
        }

        $purchaseOrderIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): ?string => empty($row['amendment_po_id']) ? null : (string) $row['amendment_po_id'],
            $rows,
        ))));
        $purchaseOrders = $purchaseOrderIds === [] ? collect() : $legacy->table('purchase_orders')
            ->whereIn('id', $purchaseOrderIds)->get(['id', 'po_number']);
        $poNumbers = [];
        foreach ($purchaseOrders as $purchaseOrder) {
            $poNumbers[$purchaseOrder->id] = $purchaseOrder->po_number;
        }

        return array_map(static function (array $row) use ($kind, $labels, $poNumbers): array {
            $row['number'] = $labels[$kind.'|'.$row['id']] ?? $row['id'];
            foreach (['parent_id' => 'parent_number', 'quote_id' => 'quote_number'] as $idField => $numberField) {
                if (! empty($row[$idField])) {
                    $row[$numberField] = $labels['quote|'.$row[$idField]] ?? $row[$idField];
                }
            }
            if (! empty($row['spec_id']) && isset($labels['spec|'.$row['spec_id']])) {
                $row['spec_number'] = $labels['spec|'.$row['spec_id']];
            }
            if (isset($labels['variant|'.$row['id']])) {
                $row['variant_number'] = $labels['variant|'.$row['id']];
            }
            if (! empty($row['amendment_po_id']) && isset($poNumbers[$row['amendment_po_id']])) {
                $row['amendment_po_number'] = $poNumbers[$row['amendment_po_id']];
            }

            return $row;
        }, $rows);
    }

    private function draft($legacy, Request $request): JsonResponse
    {
        $id = (string) $request->query('id', '');
        $query = $legacy->table('quotation_drafts as d')->leftJoin('quotations as q', 'q.id', '=', 'd.quote_id')
            ->where('d.deleted', 0);
        $query = $id !== '' ? $query->where('d.id', $id) : $query->whereNull('d.quote_id')->orderByDesc('d.updated');
        $draft = $query->first(['d.*', 'q.status as quote_status']);
        if (! $draft) {
            return response()->json(['draft' => null]);
        }

        $data = json_decode((string) $draft->data, true, flags: JSON_THROW_ON_ERROR);
        $lines = [];
        foreach (($data['lines'] ?? []) as $line) {
            $item = $legacy->table('items as i')->join('specifications as s', 's.id', '=', 'i.spec_id')
                ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
                ->where('i.id', (string) ($line['id'] ?? ''))
                ->select('i.*')->selectRaw('COALESCE(ic.title, s.description) AS description')
                ->selectRaw('COALESCE(ic.description, s.details) AS specification')->first();
            $lines[] = [...(array) ($item ?? []), ...$line, 'sourceMissing' => $item === null];
        }
        $data['lines'] = $this->withRecordNumbers($legacy, 'item', collect($lines));
        $draftRow = $this->withRecordNumbers($legacy, 'draft', collect([$draft]))[0];
        $draftRow['data'] = $data;

        return response()->json(['draft' => $draftRow]);
    }

    private function resources($legacy): JsonResponse
    {
        $categories = $legacy->table('categories')->pluck('name', 'id')->all();
        $numberRows = $legacy->table('record_numbers')->get(['kind', 'entity_id', 'label']);
        $numbers = [];
        foreach ($numberRows as $number) {
            $numbers[$number->kind.'|'.$number->entity_id] = $number->label;
        }

        $rows = $legacy->table('resources')->orderBy('kind')->orderBy('description')->get()
            ->map(function ($resource) use ($categories, $numbers): array {
                $row = (array) $resource;
                $payload = json_decode((string) ($row['data'] ?? '{}'), true);
                $categoryId = is_array($payload) && ! empty($payload['category_id'])
                    ? (string) $payload['category_id']
                    : $this->categoryFromDescription((string) ($row['description'] ?? ''));
                $prefix = ['Material' => 'MAT', 'Labour' => 'LAB', 'Hardware' => 'HAR'][$row['kind'] ?? ''] ?? 'undefined';
                $prefix .= '-'.(self::CATEGORY_CODES[$categoryId] ?? 'O').'-';
                $numberKind = 'resource:'.$prefix;

                return [...$row,
                    'category_id' => $categoryId,
                    'category' => $categories[$categoryId] ?? 'Other / Review',
                    'number_kind' => $numberKind,
                    'prefix' => $prefix,
                    'number' => $numbers[$numberKind.'|'.$row['id']] ?? $row['id'],
                ];
            });

        return response()->json(['rows' => $rows]);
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
}
