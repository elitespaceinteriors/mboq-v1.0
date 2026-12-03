<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class LegacyNumberingService
{
    private const CATEGORY_CODES = [
        'CAT-1' => 'CW', 'CAT-2' => 'E', 'CAT-3' => 'FS', 'CAT-4' => 'F',
        'CAT-5' => 'MF', 'CAT-6' => 'O', 'CAT-7' => 'P', 'CAT-8' => 'PC', 'CAT-9' => 'PS',
    ];

    public function process(array $input): array
    {
        $legacy = DB::connection('legacy');
        if ($input['report'] ?? false) {
            return $this->report($legacy);
        }

        $stage = $input['stage'] ?? null;
        $offset = $input['offset'] ?? null;
        if (! in_array($stage, ['items', 'specifications', 'quotations', 'drafts', 'resources'], true)
            || ! is_int($offset) || $offset < 0) {
            throw new InvalidArgumentException('Invalid numbering batch.');
        }

        return $legacy->transaction(function () use ($legacy, $stage, $offset): array {
            $records = $this->batch($legacy, $stage, $offset);
            foreach ($records as $record) {
                match ($stage) {
                    'items' => $this->numberItem($legacy, $record),
                    'specifications' => $this->number($legacy, 'spec', (string) $record->id, 'SP'),
                    'quotations' => $this->numberQuotation($legacy, (string) $record->id),
                    'drafts' => $this->number($legacy, 'draft', (string) $record->id, 'D'),
                    'resources' => $this->numberResource($legacy, $record),
                };
            }

            return [
                'ok' => true,
                'processed' => count($records),
                'next_offset' => count($records) === 20 ? $offset + count($records) : null,
            ];
        });
    }

    public function ensureQuotationNumber(string $id): string
    {
        $legacy = DB::connection('legacy');

        return $legacy->transaction(fn (): string => $this->numberQuotation($legacy, $id), 3);
    }

    public function ensureDraftNumber(string $id): string
    {
        $legacy = DB::connection('legacy');

        return $legacy->transaction(fn (): string => $this->number($legacy, 'draft', $id, 'D'), 3);
    }

    /** @param list<string> $itemIds @return array<string,string> */
    public function ensureItemNumbers(array $itemIds): array
    {
        $legacy = DB::connection('legacy');

        return $legacy->transaction(function () use ($legacy, $itemIds): array {
            $numbers = [];
            foreach (array_values(array_unique($itemIds)) as $id) {
                $item = $legacy->table('items as i')->where('i.id', $id)
                    ->select('i.*')
                    ->selectSub(static fn ($query) => $query->from('quotations as q')
                        ->join('quotation_lines as l', 'l.quote_id', '=', 'q.id')
                        ->whereColumn('l.item_id', 'i.id')->selectRaw('MIN(q.created)'), 'numbering_date')
                    ->first();
                if (! $item) {
                    continue;
                }
                $this->numberItem($legacy, $item);
                $numbers[$id] = (string) ($legacy->table('record_numbers')->where('kind', 'item')->where('entity_id', $id)->value('label') ?? $id);
            }

            return $numbers;
        }, 3);
    }

    public function renumberQuotation(string $id, string $number, int $sequence, string $financialYearStart, string $financialYearEnd, string $expectedNumber): array
    {
        $legacy = DB::connection('legacy');

        return $legacy->transaction(function () use ($legacy, $id, $number, $sequence, $financialYearStart, $financialYearEnd, $expectedNumber): array {
            $quote = $legacy->table('quotations')->where('id', $id)->first();
            if (! $quote) {
                return ['status' => 404, 'body' => ['error' => 'Quotation not found']];
            }

            $currentNumber = $this->numberQuotation($legacy, $id);
            if ($expectedNumber !== $currentNumber) {
                return ['status' => 409, 'body' => ['error' => 'Quotation number changed. Reopen it and retry.', 'conflict' => true]];
            }

            $root = $quote;
            $visited = [];
            while ($root->parent_id) {
                if (isset($visited[$root->id])) {
                    throw new RuntimeException('Quotation revision family is invalid.');
                }
                $visited[$root->id] = true;
                $parent = $legacy->table('quotations')->where('id', $root->parent_id)->first();
                if (! $parent) {
                    throw new RuntimeException('Quotation numbering root missing.');
                }
                $root = $parent;
            }

            $family = collect([$root]);
            for ($index = 0; $index < $family->count(); $index++) {
                if ($index >= 1000) {
                    throw new RuntimeException('Quotation revision family is too large.');
                }
                $parentId = $family[$index]->id;
                $children = $legacy->table('quotations')->where('parent_id', $parentId)->orderBy('id')->get();
                foreach ($children as $child) {
                    $family->push($child);
                }
            }
            $familyIds = $family->pluck('id')->all();

            $conflict = $legacy->table('record_numbers')->where('kind', 'quote')
                ->where(function ($query) use ($number): void {
                    $query->whereRaw('UPPER(label) = ?', [$number])
                        ->orWhereRaw('UPPER(label) LIKE ?', [$number.'-R%']);
                })->whereNotIn('entity_id', $familyIds)->exists();
            if ($conflict) {
                return ['status' => 409, 'body' => ['error' => 'This quotation number is already in use.']];
            }

            foreach ($family as $member) {
                $legacy->table('record_numbers')->where('kind', 'quote')->where('entity_id', $member->id)
                    ->update(['label' => 'renumber-'.Str::uuid()]);
            }

            foreach ($family as $member) {
                $label = $number.'-R'.(int) $member->revision.($member->amendment_po_id ? '-Amendment' : '');
                $changes = ['label' => $label];
                if ((string) $member->id === (string) $root->id) {
                    $changes['scope'] = 'QT-'.$financialYearStart.'-'.$financialYearEnd.'-';
                    $changes['sequence'] = $sequence;
                }
                $legacy->table('record_numbers')->where('kind', 'quote')->where('entity_id', $member->id)->update($changes);
            }

            $scope = 'QT-'.$financialYearStart.'-'.$financialYearEnd.'-';
            $legacy->table('number_counters')->insertOrIgnore(['scope' => $scope, 'value' => $sequence]);
            $counter = $legacy->table('number_counters')->where('scope', $scope)->lockForUpdate()->first();
            if (! $counter) {
                throw new RuntimeException('Quotation numbering counter unavailable.');
            }
            if ((int) $counter->value < $sequence) {
                $legacy->table('number_counters')->where('scope', $scope)->update(['value' => $sequence]);
            }

            return [
                'status' => 200,
                'body' => ['ok' => true, 'number' => $number.'-R'.(int) $quote->revision.($quote->amendment_po_id ? '-Amendment' : '')],
            ];
        });
    }

    private function report($legacy): array
    {
        $groups = $legacy->table('record_numbers')
            ->selectRaw('kind, scope, COUNT(*) AS count, MIN(sequence) AS first, MAX(sequence) AS last')
            ->groupBy('kind', 'scope')->get()
            ->map(static fn (object $row): array => [
                'kind' => $row->kind,
                'scope' => $row->scope,
                'count' => (int) $row->count,
                'first' => $row->first === null ? null : (int) $row->first,
                'last' => $row->last === null ? null : (int) $row->last,
            ])->all();

        $activeItems = "NOT EXISTS (SELECT 1 FROM item_merges m WHERE m.duplicate_id=i.id) AND i.status<>'Deleted'";
        $missing = [
            ['kind' => 'items', 'count' => (int) $legacy->table('items as i')->whereRaw($activeItems)
                ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('record_numbers as n')
                    ->where('n.kind', 'item')->whereColumn('n.entity_id', 'i.id'))->count()],
            ['kind' => 'specifications', 'count' => (int) $legacy->table('specifications as s')
                ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('record_numbers as n')
                    ->where('n.kind', 'spec')->whereColumn('n.entity_id', 's.id'))->count()],
            ['kind' => 'quotations', 'count' => (int) $legacy->table('quotations as q')
                ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('record_numbers as n')
                    ->where('n.kind', 'quote')->whereColumn('n.entity_id', 'q.id'))->count()],
            ['kind' => 'drafts', 'count' => (int) $legacy->table('quotation_drafts as d')
                ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('record_numbers as n')
                    ->where('n.kind', 'draft')->whereColumn('n.entity_id', 'd.id'))->count()],
        ];
        $quotations = $legacy->table('quotations as q')
            ->join('record_numbers as n', static function ($join): void {
                $join->on('n.entity_id', '=', 'q.id')->where('n.kind', '=', 'quote');
            })->orderBy('q.created')->orderBy('q.id')
            ->get(['q.id', 'n.label', 'q.revision']);

        return ['groups' => $groups, 'missing' => $missing, 'quotations' => $quotations];
    }

    private function batch($legacy, string $stage, int $offset): array
    {
        return match ($stage) {
            'items' => $legacy->table('items as i')
                ->whereRaw("NOT EXISTS (SELECT 1 FROM item_merges m WHERE m.duplicate_id=i.id) AND i.status<>'Deleted'")
                ->orderBy('i.category_id')->orderBy('i.id')
                ->select('i.*')
                ->selectSub(static fn ($query) => $query->from('quotations as q')
                    ->join('quotation_lines as l', 'l.quote_id', '=', 'q.id')
                    ->whereColumn('l.item_id', 'i.id')->selectRaw('MIN(q.created)'), 'numbering_date')
                ->limit(20)->offset($offset)->get()->all(),
            'specifications' => $legacy->table('specifications')->orderBy('id')->limit(20)->offset($offset)->get(['id'])->all(),
            'quotations' => $legacy->table('quotations')->orderBy('created')->orderBy('id')->limit(20)->offset($offset)->get()->all(),
            'drafts' => $legacy->table('quotation_drafts')->orderBy('updated')->orderBy('id')->limit(20)->offset($offset)->get(['id'])->all(),
            'resources' => $legacy->table('resources')->orderBy('kind')->orderBy('description')->orderBy('id')->limit(20)->offset($offset)->get()->all(),
        };
    }

    private function numberItem($legacy, object $item): void
    {
        $this->number($legacy, 'item', (string) $item->id, (self::CATEGORY_CODES[$item->category_id] ?? 'O').'-');
        if ($item->spec_id) {
            $this->number($legacy, 'spec', (string) $item->spec_id, 'SP');
        }
        if (str_starts_with((string) $item->id, 'ESI-QV-')) {
            $this->number($legacy, 'variant', (string) $item->id, 'QT-V-'.$this->financialYear($item->numbering_date ?: now()->toISOString()).'-');
        }
    }

    private function numberResource($legacy, object $resource): void
    {
        $data = json_decode((string) ($resource->data ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
        $categoryId = isset($data['category_id']) && $data['category_id'] !== ''
            ? (string) $data['category_id']
            : $this->categoryFromDescription((string) $resource->description);
        $prefix = match ($resource->kind) {
            'Material' => 'MAT', 'Labour' => 'LAB', 'Hardware' => 'HAR', default => 'undefined',
        }.'-'.(self::CATEGORY_CODES[$categoryId] ?? 'O').'-';
        $numberKind = 'resource:'.$prefix;
        if (($data['category_id'] ?? null) !== $categoryId) {
            $data['category_id'] = $categoryId;
            $legacy->table('resources')->where('id', $resource->id)->update([
                'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
        $this->number($legacy, $numberKind, (string) $resource->id, $prefix);
    }

    private function numberQuotation($legacy, string $id): string
    {
        $quote = $legacy->table('quotations')->where('id', $id)->first();
        if (! $quote) {
            throw new RuntimeException('Quotation numbering root missing.');
        }

        $root = $quote;
        $visited = [];
        while ($root->parent_id) {
            if (isset($visited[$root->id])) {
                throw new RuntimeException('Quotation revision family is invalid.');
            }
            $visited[$root->id] = true;
            $parent = $legacy->table('quotations')->where('id', $root->parent_id)->first();
            if (! $parent) {
                throw new RuntimeException('Quotation numbering root missing.');
            }
            $root = $parent;
        }

        $rootLabel = $this->number($legacy, 'quote', (string) $root->id, 'QT-'.$this->financialYear((string) $root->created).'-');
        $base = preg_replace('/-R\d+(?:-Amendment)?$/i', '', $rootLabel) ?: $rootLabel;
        $legacy->table('record_numbers')->where('kind', 'quote')->where('entity_id', $root->id)->update(['label' => $base.'-R0']);

        if ($id !== (string) $root->id) {
            $scope = 'quote-revisions:'.$root->id;
            $existing = $legacy->table('record_numbers')->where('kind', 'quote')->where('entity_id', $id)->first();
            if (! $existing) {
                $legacy->table('record_numbers')->insert([
                    'kind' => 'quote',
                    'entity_id' => $id,
                    'scope' => $scope,
                    'sequence' => (int) $quote->revision,
                    'label' => $base.'-R'.(int) $quote->revision.($quote->amendment_po_id ? '-Amendment' : ''),
                ]);
            }
        }

        return (string) ($legacy->table('record_numbers')->where('kind', 'quote')->where('entity_id', $id)->value('label') ?? $id);
    }

    private function number($legacy, string $kind, string $id, string $prefix): string
    {
        $existing = $legacy->table('record_numbers')->where('kind', $kind)->where('entity_id', $id)->value('label');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $scope = $prefix;
        $legacy->table('number_counters')->insertOrIgnore(['scope' => $scope, 'value' => 0]);
        $counter = $legacy->table('number_counters')->where('scope', $scope)->lockForUpdate()->first();
        if (! $counter) {
            throw new RuntimeException('Numbering counter unavailable.');
        }
        $sequence = (int) $counter->value + 1;
        $legacy->table('number_counters')->where('scope', $scope)->update(['value' => $sequence]);
        $label = $prefix.$sequence;
        $legacy->table('record_numbers')->insert([
            'kind' => $kind,
            'entity_id' => $id,
            'scope' => $scope,
            'sequence' => $sequence,
            'label' => $label,
        ]);

        return $label;
    }

    private function financialYear(string $date): string
    {
        $year = CarbonImmutable::parse($date)->setTimezone('Asia/Kolkata')->year;
        $month = CarbonImmutable::parse($date)->setTimezone('Asia/Kolkata')->month;
        $start = $year - ($month < 4 ? 1 : 0);

        return sprintf('%02d-%02d', $start % 100, ($start + 1) % 100);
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
