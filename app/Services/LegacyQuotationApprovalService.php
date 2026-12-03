<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Ports the shipped approve-quote action against the preserved legacy tables.
 * Reuses master items only when the shipped technical compatibility checks
 * confirm that the category, unit, specification, and working conditions match.
 */
final class LegacyQuotationApprovalService
{
    private const UNITS = ['SFT', 'SQM', 'RFT', 'RMT', 'CFT', 'CUM', 'KG', 'No.', 'Point', 'Set', 'Lumsum'];

    public function __construct(private readonly LegacyTechnicalCompatibilityService $technicalCompatibility) {}

    public function approve(string $quoteId, string $actor): array
    {
        $legacy = DB::connection('legacy');

        return $legacy->transaction(function () use ($legacy, $quoteId, $actor): array {
            $quote = $legacy->table('quotations')->where('id', $quoteId)->lockForUpdate()->first();
            if (! $quote) {
                throw new InvalidArgumentException('Quotation not found');
            }

            $lines = $legacy->table('quotation_lines')->where('quote_id', $quoteId)->orderBy('ordinal')->orderBy('id')->lockForUpdate()->get();
            if ($lines->isEmpty()) {
                throw new InvalidArgumentException('Quotation has no lines');
            }

            $workingDraft = $legacy->table('quotation_drafts')->where('deleted', 0)->where('quote_id', $quoteId)->exists();
            if ($workingDraft && $quote->status === 'Draft') {
                throw new InvalidArgumentException('Complete the working draft before approving');
            }

            $saved = [];
            foreach ($lines as $ordinal => $line) {
                $item = $this->resolveLineItem($legacy, $line, $quoteId, $ordinal, $actor);
                $pricing = $this->pricing($item, $line);
                $legacy->table('quotation_lines')->where('id', $line->id)->update(['item_id' => $item->id]);
                $legacy->table('quotation_line_approvals')->updateOrInsert(
                    ['line_id' => $line->id],
                    ['status' => 'Approved', 'recorded' => now()->toISOString()],
                );
                $saved[] = ['item' => $item, 'pricing' => $pricing];
            }

            $this->applyApprovedRates($legacy, $saved, $quoteId, $actor);

            $legacy->table('quotations')->where('id', $quoteId)->update(['status' => 'Approved']);

            return ['ok' => true];
        }, 3);
    }

    /** @param list<array{item:object,pricing:array}> $saved */
    public function applyApprovedRates($legacy, array $saved, string $quoteId, string $actor): void
    {
        $this->assertConsistentRates($saved);
        foreach ($this->uniqueSavedItems($saved) as $entry) {
            $item = $entry['item'];
            $pricing = $entry['pricing'];
            if ($item->rate !== null && abs((float) $item->rate - $pricing['master_rate']) < 1.0e-12
                && $item->unit === $pricing['master_unit']
                && $item->status === 'Approved'
                && (int) $item->manual_lock === 1) {
                continue;
            }

            $legacy->table('items')->where('id', $item->id)->update([
                'rate' => $pricing['master_rate'],
                'unit' => $pricing['master_unit'],
                'manual_lock' => 1,
                'status' => 'Approved',
            ]);
            $legacy->table('rate_events')->insert([
                'item_id' => $item->id,
                'previous_rate' => $item->rate,
                'new_rate' => $pricing['master_rate'],
                'action' => 'Quotation rate reviewed and approved',
                'actor' => $actor,
                'reason' => 'Reviewed by saving quotation '.$quoteId,
                'created' => now()->toISOString(),
            ]);
        }
    }

    public function resolveLineItem($legacy, object $line, string $quoteId, int $ordinal, string $actor): object
    {
        $requestedId = (string) ($line->item_id ?? '');
        $source = $requestedId !== '' ? $this->canonicalItem($legacy, $requestedId) : null;
        if (! $source && preg_match('/^NEW-[a-zA-Z0-9-]+$/D', $requestedId) !== 1) {
            throw new InvalidArgumentException('Quotation item no longer exists');
        }

        $categoryId = (string) (($line->category_id ?? '') ?: ($source->category_id ?? 'CAT-6'));
        if (! $legacy->table('categories')->where('id', $categoryId)->exists()) {
            throw new InvalidArgumentException('Select a work category for each quotation item');
        }

        $description = trim((string) ($line->description ?? $source->description ?? ''));
        $specification = trim((string) ($line->specification ?? $source->specification ?? ''));
        if ($description === '' || $specification === '') {
            throw new InvalidArgumentException('Each quotation item needs a title and specification');
        }
        if (mb_strlen($description, 'UTF-8') > 120 || mb_strlen($specification, 'UTF-8') > 100000) {
            throw new InvalidArgumentException('Quotation item title or specification is too long');
        }

        $unit = (string) ($line->unit ?: ($source->unit ?? ''));
        $sourceConditions = $source ? $this->conditions($source) : '';
        if ($source && $categoryId === $source->category_id && $unit === $source->unit
            && $this->technicalCompatibility->compare(
                $description, $specification, $sourceConditions,
                (string) $source->description, (string) $source->specification, $sourceConditions,
            )['compatible']) {
            return $source;
        }
        if ($source && $categoryId === $source->category_id
            && $this->sameText($description, (string) $source->description)
            && $this->sameText($specification, (string) $source->specification)) {
            try {
                if ($source->unit === '' || $this->conversionFactor((string) $source->unit, $unit) > 0) {
                    return $source;
                }
            } catch (InvalidArgumentException) {
                // Non-convertible units need a separate reviewable quotation variant.
            }
        }
        if (! in_array($unit, self::UNITS, true)) {
            throw new InvalidArgumentException('Confirm a supported billing unit');
        }

        $candidates = $legacy->table('items as i')
            ->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->leftJoin('sources as so', 'so.id', '=', 'i.condition_source')
            ->where('i.category_id', $categoryId)->where('i.unit', $unit)->where('i.status', '<>', 'Deleted')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM item_merges m WHERE m.duplicate_id=i.id)')
            ->select(['i.*', 's.description as source_description', 's.details as source_specification', 'ic.provenance as content_provenance', 'so.data as source_data'])
            ->selectRaw('COALESCE(ic.title,s.description) AS description')
            ->selectRaw('COALESCE(ic.description,s.details) AS specification');
        $existing = (clone $candidates)
            ->whereRaw('TRIM(COALESCE(ic.title,s.description)) = ?', [$description])
            ->whereRaw('TRIM(COALESCE(ic.description,s.details)) = ?', [$specification])
            ->first();
        if (! $existing) {
            $existing = (clone $candidates)->get()->first(fn (object $candidate): bool => $this->technicalCompatibility->compare(
                $description, $specification, $sourceConditions,
                (string) $candidate->description, (string) $candidate->specification, $this->conditions($candidate),
            )['compatible']);
        }
        if ($existing) {
            $item = $existing;
        } else {
            $variantHash = strtoupper(substr(hash('sha256', json_encode(
                [$categoryId, $unit, $description, $specification],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )), 0, 20));
            $itemId = 'ESI-QV-'.$variantHash;
            $specId = 'SP-QV-'.$variantHash;
            $legacy->table('specifications')->insertOrIgnore([
                'id' => $specId, 'description' => $description, 'details' => $specification,
            ]);
            $legacy->table('items')->insertOrIgnore([
                'id' => $itemId, 'category_id' => $categoryId, 'spec_id' => $specId, 'unit' => $unit,
                'rate' => null, 'historical_max' => null, 'manual_lock' => 1, 'status' => 'Review',
                'condition_source' => $source->condition_source ?? null,
            ]);
            $legacy->table('item_content')->insertOrIgnore([
                'item_id' => $itemId,
                'title' => $description,
                'description' => $specification,
                'provenance' => json_encode([
                    'source_item_id' => $source->id ?? null, 'quotation_id' => $quoteId,
                    'sheet' => 'Quotation '.$quoteId, 'rows' => [$ordinal + 1], 'review' => false,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'version' => 'Manual', 'updated' => now()->toISOString(),
            ]);
            $item = $this->loadItem($legacy, $itemId);
        }

        if ($source && $item->id !== $source->id) {
            $legacy->table('quotation_variants')->insertOrIgnore([
                'variant_id' => $item->id, 'source_item_id' => $source->id, 'quote_id' => $quoteId,
                'actor' => $actor, 'created' => now()->toISOString(),
            ]);
        }

        return $item;
    }

    public function pricing(object $item, object $line): array
    {
        $quantity = is_numeric($line->quantity ?? null) ? (float) $line->quantity : NAN;
        if (! is_finite($quantity) || $quantity <= 0) {
            throw new InvalidArgumentException('Each quantity must be positive');
        }
        $unit = (string) ($line->unit ?: $item->unit);
        if (! in_array($unit, self::UNITS, true)) {
            throw new InvalidArgumentException('Confirm a supported billing unit for each item');
        }
        if ($item->unit !== '' && ! in_array($item->unit, self::UNITS, true)) {
            throw new InvalidArgumentException('Confirm the Master BOQ billing unit before saving this item');
        }
        $masterUnit = (string) ($item->unit ?: $unit);
        $factor = $this->conversionFactor($masterUnit, $unit);
        $rateValue = property_exists($line, 'rate') ? $line->rate : null;
        if (! property_exists($line, 'rate')) {
            $rateValue = $item->rate === null ? null : (float) $item->rate / $factor;
        }
        if ($rateValue === null || ! is_numeric($rateValue) || ! is_finite((float) $rateValue) || (float) $rateValue < 0) {
            throw new InvalidArgumentException('Enter a valid nonnegative selling rate for every quotation item, including explicit zero where intended');
        }
        $rate = (float) $rateValue;
        $masterRate = $rate * $factor;
        if (! is_finite($masterRate)) {
            throw new InvalidArgumentException('Converted rate is too large');
        }

        return ['quantity' => $quantity, 'unit' => $unit, 'rate' => $rate, 'master_rate' => $masterRate, 'master_unit' => $masterUnit];
    }

    private function conversionFactor(string $from, string $to): float
    {
        if ($from === $to) {
            return 1.0;
        }
        $units = [
            'SFT' => ['area', 0.09290304], 'SQM' => ['area', 1.0],
            'RFT' => ['length', 0.3048], 'RMT' => ['length', 1.0],
            'CFT' => ['volume', 0.028316846592], 'CUM' => ['volume', 1.0],
        ];
        if (! isset($units[$from], $units[$to]) || $units[$from][0] !== $units[$to][0]) {
            throw new InvalidArgumentException('These units require a measured takeoff, not a direct conversion.');
        }

        return $units[$from][1] / $units[$to][1];
    }

    private function assertConsistentRates(array $saved): void
    {
        $seen = [];
        foreach ($saved as $entry) {
            $id = (string) $entry['item']->id;
            $pricing = $entry['pricing'];
            if (isset($seen[$id]) && ($seen[$id]['master_unit'] !== $pricing['master_unit']
                || abs($seen[$id]['master_rate'] - $pricing['master_rate']) > 1.0e-6)) {
                throw new InvalidArgumentException('The same item has different rates in this quotation. Use one consistent rate for '.$id);
            }
            $seen[$id] = $pricing;
        }
    }

    private function uniqueSavedItems(array $saved): array
    {
        $items = [];
        foreach ($saved as $entry) {
            $items[(string) $entry['item']->id] = $entry;
        }

        return array_values($items);
    }

    private function canonicalItem($legacy, string $id): ?object
    {
        $seen = [];
        for ($index = 0; $index < 8; $index++) {
            if (isset($seen[$id])) {
                throw new RuntimeException('Invalid merge reference.');
            }
            $seen[$id] = true;
            $canonical = $legacy->table('item_merges')->where('duplicate_id', $id)->value('canonical_id');
            if (! is_string($canonical) || $canonical === '') {
                return $this->loadItem($legacy, $id);
            }
            $id = $canonical;
        }

        throw new RuntimeException('Invalid merge reference.');
    }

    private function loadItem($legacy, string $id): ?object
    {
        return $legacy->table('items as i')
            ->join('specifications as s', 's.id', '=', 'i.spec_id')
            ->leftJoin('item_content as ic', 'ic.item_id', '=', 'i.id')
            ->leftJoin('sources as so', 'so.id', '=', 'i.condition_source')
            ->select(['i.*', 's.description as source_description', 's.details as source_specification', 'ic.provenance as content_provenance', 'so.data as source_data'])
            ->selectRaw('COALESCE(ic.title,s.description) AS description')
            ->selectRaw('COALESCE(ic.description,s.details) AS specification')
            ->where('i.id', $id)->first();
    }

    public function conditions(object $item): string
    {
        try {
            $source = json_decode((string) ($item->source_data ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
            if (array_key_exists('conditions', $source)) {
                return is_string($source['conditions']) ? $source['conditions'] : '';
            }
            $provenance = json_decode((string) ($item->content_provenance ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
            $sheetKey = (string) ($item->condition_source ?? '').'|'.(string) ($provenance['sheet'] ?? '');
            $rows = $source['conditions_by_sheet'][$sheetKey] ?? [];
            $lines = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                foreach (is_array($row['cells'] ?? null) ? $row['cells'] : [] as $cell) {
                    if (is_string($cell)) {
                        $lines[] = $cell;
                    }
                }
            }

            return implode("\n", $lines);
        } catch (\Throwable) {
            return '';
        }
    }

    private function sameText(string $left, string $right): bool
    {
        $normalize = static fn (string $value): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? $value, 'UTF-8');

        return $normalize($left) === $normalize($right);
    }
}
