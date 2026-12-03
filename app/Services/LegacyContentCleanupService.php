<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LegacyContentCleanupService
{
    private const TYPOS = [
        'incudling' => 'including', 'incluidng' => 'including', 'inlcuding' => 'including', 'includng' => 'including',
        'neccesary' => 'necessary', 'neccessary' => 'necessary', 'necessery' => 'necessary', 'ncessary' => 'necessary',
        'shifiting' => 'shifting', 'suppling' => 'supplying', 'intallation' => 'installation', 'instalation' => 'installation',
        'reparing' => 'repairing', 'reapiring' => 'repairing', 'maintenece' => 'maintenance', 'maintanance' => 'maintenance',
        'propsoed' => 'proposed', 'seperate' => 'separate', 'aproved' => 'approved', 'approoved' => 'approved',
        'equvalent' => 'equivalent', 'eqivalent' => 'equivalent', 'compelete' => 'complete', 'completly' => 'completely',
        'requried' => 'required', 'requred' => 'required', 'requirment' => 'requirement', 'requirments' => 'requirements',
        'dimention' => 'dimension', 'dimentions' => 'dimensions', 'fixingetc' => 'fixing etc', 'scaffloading' => 'scaffolding',
    ];

    private const LOWERCASE_TERMS = 'providing fixing supplying fitting installation laying removing removal repairing refixing works work complete completed necessary required approved equivalent details drawing drawings including excluding without with and or the of for to in on at as per by from formed out finished finish thick thickness top bottom surface wall partition panel corners size type colour color cost rate shall include made using all accessories materials tools suitable adhesive preparation cutting pattern matching trimming joint finishing design site requirements internal storage units framework carcass modesty panel granite marine plywood rods nos dia tray slide making provision kitchen plumbing drain lines coordination vendor basic minimum maximum height width length weight lifting capacity chain mechanism moulded plastic fibre reinforcement extruded aluminium glass tube smooth lowering blind locking member steel locks limit setting load bonding fabric spring boosters blinds above exceeding bar powder coated matching roller perfect fall avoid warpage floating insert end caps screens openness blackout selection based approval mock up contractor manually operated white grey staircase area tile loose detached new wherever alignment health faucet supply water paint coats painting position ground cleaning shifting scaffolding condition directed medium quality cement plaster vitrified dado existing spacer joints grout curing note between filled epoxy grouting';

    public function cleanBatch(int $offset, bool $preview): array
    {
        if ($offset < 0) {
            throw new RuntimeException('Invalid content batch');
        }

        $legacy = DB::connection('legacy');
        $rows = $legacy->table('item_content')->orderBy('item_id')->offset($offset)->limit(40)->get();
        $total = $legacy->table('item_content')->count();
        $changes = [];
        $changed = [];
        $unchanged = [];
        $skipped = [];

        foreach ($rows as $row) {
            try {
                $title = $this->normalize((string) ($row->title ?? ''), true);
                $description = $this->normalize((string) ($row->description ?? ''));
            } catch (RuntimeException $exception) {
                $skipped[] = ['id' => $row->item_id, 'reason' => $exception->getMessage()];

                continue;
            }

            if ($title === $row->title && $description === $row->description) {
                $unchanged[] = $row->item_id;

                continue;
            }

            $changes[] = [
                'id' => $row->item_id,
                'before_title' => $row->title,
                'before_description' => $row->description,
                'after_title' => $title,
                'after_description' => $description,
            ];
            $changed[] = $row->item_id;
        }

        if (! $preview && $changes !== []) {
            $legacy->transaction(function () use ($legacy, $changes): void {
                $now = now()->toISOString();

                foreach ($changes as $change) {
                    $current = $legacy->table('item_content')->where('item_id', $change['id'])->lockForUpdate()->first();
                    if (! $current || $current->title !== $change['before_title'] || $current->description !== $change['before_description']) {
                        continue;
                    }

                    $legacy->table('content_cleanup_audit')->insertOrIgnore([
                        'item_id' => $change['id'],
                        'before_title' => $change['before_title'],
                        'before_description' => $change['before_description'],
                        'after_title' => $change['after_title'],
                        'after_description' => $change['after_description'],
                        'updated' => $now,
                    ]);
                    $legacy->table('content_cleanup_audit')->where('item_id', $change['id'])->update([
                        'after_title' => $change['after_title'],
                        'after_description' => $change['after_description'],
                        'updated' => $now,
                    ]);
                    $legacy->table('item_content')->where('item_id', $change['id'])->update([
                        'title' => $change['after_title'],
                        'description' => $change['after_description'],
                        'version' => 'Manual',
                        'updated' => $now,
                    ]);
                }
            });
        }

        return [
            'ok' => true,
            'total' => $total,
            'processed' => $rows->count(),
            'changed' => count($changed),
            'unchanged' => count($unchanged),
            'skipped' => $skipped,
            'next_offset' => $offset + $rows->count() < $total ? $offset + $rows->count() : null,
        ];
    }

    private function normalize(string $value, bool $title = false): string
    {
        $original = $value;
        $value = $this->stripMarkdownEmphasis($this->replaceKnownErrors($value));
        $value = preg_replace('/\r\n?/', "\n", $value) ?? $value;
        $value = preg_replace('/[\t\x{00A0} ]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/ +\n|\n +/u', "\n", $value) ?? $value;
        $value = preg_replace('/\n{3,}/u', "\n\n", $value) ?? $value;
        $value = trim($value);
        if ($title) {
            $value = preg_replace('/\n+/u', ' ', $value) ?? $value;
        }

        $value = preg_replace('/\s+([,;:])/u', '$1', $value) ?? $value;
        $value = preg_replace('/([,;])(?=[A-Za-z])/u', '$1 ', $value) ?? $value;
        $value = preg_replace('/:(?=[A-Za-z])/u', ': ', $value) ?? $value;
        $value = preg_replace('/([a-z])\.(?=[A-Z][a-z])/u', '$1. ', $value) ?? $value;
        $value = preg_replace('/\( +/u', '(', $value) ?? $value;
        $value = preg_replace('/ +\)/u', ')', $value) ?? $value;
        $value = preg_replace('/(\d)(mm|cm|sqm|sft|sqmm|kgs?|mtr|rft|rmt)\b/iu', '$1 $2', $value) ?? $value;
        $value = preg_replace('/([a-z])\.(?=(?:including|providing|supplying|necessary|basic|complete|the|all|rate|work)\b)/iu', '$1. ', $value) ?? $value;
        $value = preg_replace('/(\d+(?:\.\d+)?\s*(?:mm|cm|m|ft|in)?)\s*\*\s*(?=\d)/iu', '$1 × ', $value) ?? $value;
        $value = $this->capitalizeSentences($this->replaceKnownErrors($value));

        if ($this->contentFingerprint($original) !== $this->contentFingerprint($value)) {
            throw new RuntimeException('Technical content preservation check failed');
        }
        preg_match_all('/\d+(?:[.,]\d+)*/u', $original, $beforeMeasurements);
        preg_match_all('/\d+(?:[.,]\d+)*/u', $value, $afterMeasurements);
        if ($beforeMeasurements[0] !== $afterMeasurements[0]) {
            throw new RuntimeException('Measurements changed');
        }

        return $value;
    }

    private function replaceKnownErrors(string $value): string
    {
        foreach (self::TYPOS as $typo => $correction) {
            $value = preg_replace('/\b'.preg_quote($typo, '/').'\b/iu', $correction, $value) ?? $value;
        }
        $patterns = [
            '/\bof\s+of\b/iu' => 'of',
            '/\bthe\s+the\b/iu' => 'the',
            '/\bcomplete\s+in\s+all\s+respect\b/iu' => 'complete in all respects',
            '/\bcompleted\s+in\s+all\s+respect\b/iu' => 'completed in all respects',
            '/\brate\s+shall\s+include\s+for\s+providing\b/iu' => 'Rate shall include providing',
            '/\bprovisions\s+for\s+plumbing\s+and\s+drain\s+lines\s+has\s+to\s+be\s+made\b/iu' => 'provisions for plumbing and drain lines have to be made',
            '/\blooping\s+form\s+neat\s+point\b/iu' => 'looping from neat point',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        return $value;
    }

    private function stripMarkdownEmphasis(string $value): string
    {
        $pattern = '/(^|[\s([:])(\*{1,3})([^*\n]+?)\2(?=$|[\s.,;:!?\/\]])/u';
        do {
            $previous = $value;
            $value = preg_replace_callback($pattern, static fn (array $match): string => trim($match[3]) !== '' ? $match[1].$match[3] : $match[0], $value) ?? $value;
        } while ($previous !== $value);

        return $value;
    }

    private function capitalizeSentences(string $value): string
    {
        $lowercase = array_fill_keys(explode(' ', self::LOWERCASE_TERMS), true);
        $value = preg_replace_callback('/\b[A-Za-z]+\b/u', static function (array $match) use ($lowercase): string {
            return isset($lowercase[strtolower($match[0])]) ? strtolower($match[0]) : $match[0];
        }, $value) ?? $value;

        return preg_replace_callback('/(^|\n\s*|[.!?]\s+)(["\'“‘(]*\s*)([a-z])/u', static fn (array $match): string => $match[1].$match[2].strtoupper($match[3]), $value) ?? $value;
    }

    private function contentFingerprint(string $value): string
    {
        $value = $this->replaceKnownErrors($this->stripMarkdownEmphasis($value));
        $value = mb_strtolower($value, 'UTF-8');
        $value = preg_replace('/\s+/u', '', $value) ?? $value;
        $value = preg_replace('/[.,;:!?()“”"‘’]/u', '', $value) ?? $value;

        return str_replace(['×', '*'], '×', $value);
    }
}
