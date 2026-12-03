<?php

namespace App\Services;

/** Mirrors the shipped technical compatibility analyzer used during quote item resolution. */
final class LegacyTechnicalCompatibilityService
{
    private const MATERIALS = 'steel wood leather honed polished fluted slimline wideline viking hindware tile roll slab shoe tee elbow bend reducer socket union coupling inspection plate mesh blackout motorised manual plywood bwp bwr mr marine veneer laminate mdf hdf particleboard chipboard bisonboard cementboard gypsumboard aerocon aac brick block cement mortar concrete rcc pcc sand manufacturedsand glass toughened laminated frosted clear mirror granite marble quartz corian acrylic ss ms gi aluminium copper brass bronze pvc upvc cpvc hdpe nylon rubber vinyl linoleum carpet vitrified ceramic porcelain mosaic terrazzo epoxy polyurethane duco enamel emulsion primer putty melamine hpl teakwood salwood hardwood softwood rockwool glasswool polywool pet polyester mineralfibre fiberglass fireproof acoustic moisture waterproof waterresistant galvanised galvanized anodised anodized powdercoated merino greenply century archidply kitply tesa godrej dorma hafele hettich rehau dorset ozone geze gyproc armstrong hunterdouglas nerolac dulux berger jotun shaw interface tarkett forbo welspun finolex polycab havells anchor legrand schneider siemens abb nitco kajaria somany johnson jaquar cera parryware kohler roca grohe toto astral supreme duro sika fosroc pidilite fevicol mccoy 3m';

    private const PRIMARY = 'partition ceiling flooring skirting plaster waterproofing painting paint door window cladding panelling panel counter table cabinet storage wardrobe chair sofa blind curtain handrail railing pipe duct wiring cable switch socket light luminaire earthing drain valve basin urinal toilet commode demolition excavation reinforcement formwork grating ladder shelving rack insulation';

    private const CONSTRAINTS = 'scaffolding scaffold ladder staging crane lift hoisting height risk hazardous confined live operational inspection motorised manual non shutdown shutdowns night external internal outdoor indoor safety chemical acid hospital pharmaceutical cleanroom waterproofing fireproof acoustic dismantle demolition demolish removal remove excavate excavation test testing transport transportation wastage waste disposal debris painting reinforcement shuttering formwork hardware support anchor horizontal vertical concealed exposed';

    private const STOPWORDS = 'a an the and or of for to by in on at as per with from into is are be shall should will would this that all any etc complete completed including include supply install cost rate approved approval make brand specification specifications drawing drawings detail details necessary required require accordance direction engineer charge architect project manager provide item work works surface surfaces labour material materials';

    /** @return array{compatible:bool,similarity:float,reasons:list<string>} */
    public function compare(string $leftTitle, string $leftSpecification, string $leftConditions, string $rightTitle, string $rightSpecification, string $rightConditions): array
    {
        $left = $this->analyze($leftTitle, $leftSpecification, $leftConditions);
        $right = $this->analyze($rightTitle, $rightSpecification, $rightConditions);

        return $this->compatibility($left, $right);
    }

    /** @return array<string,mixed> */
    public function analyze(string $title, string $specification, string $conditions = ''): array
    {
        $normalizedTitle = $this->normalize($title);
        $normalizedSpec = $this->normalize($specification);
        $all = $normalizedTitle.' '.$normalizedSpec;
        $words = array_map(fn (string $word): string => $this->stem($word), explode(' ', $all));
        $titleWords = array_map(fn (string $word): string => $this->stem($word), explode(' ', $normalizedTitle));
        $stop = array_fill_keys(explode(' ', self::STOPWORDS), true);
        $tokens = $this->sortedUnique(array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) > 1 && ! isset($stop[$word]))));
        $titleTokens = $this->sortedUnique(array_values(array_filter($titleWords, static fn (string $word): bool => mb_strlen($word) > 1 && ! isset($stop[$word]))));

        $measurements = $this->measurements($title, $specification, $all, $normalizedSpec);
        $materialSet = array_fill_keys(explode(' ', self::MATERIALS), true);
        $materials = array_values(array_filter($words, static fn (string $word): bool => isset($materialSet[$word])));
        foreach ([
            '/\bfire (?:rated|resistant|retardant)\b/', '/\bwater (?:proof|resistant|based)\b/', '/\bmoisture resistant\b/',
            '/\bchemical resistant\b/', '/\bmedium back\b/', '/\bhigh back\b/', '/\blow back\b/', '/\bhead rest\b/',
            '/\bfixed arm\b/', '/\badjustable arm\b/', '/\bsoft close\b/', '/\bnon perforated\b/', '/\bperforated\b/',
            '/\bpowder coat(?:ed|ing)?\b/', '/\basian paints\b/', '/\bsaint gobain\b/', '/\bdr fixit\b/', '/\bdow corning\b/',
        ] as $pattern) {
            $materials = [...$materials, ...$this->matches($pattern, $all)];
        }

        $primarySet = array_fill_keys(explode(' ', self::PRIMARY), true);
        $primaryWords = array_map(fn (string $word): string => $this->stem($word), explode(' ', $normalizedTitle.' '.mb_substr($normalizedSpec, 0, 220)));
        $primary = array_values(array_filter($primaryWords, static fn (string $word): bool => isset($primarySet[$word])));
        $constraintSet = array_fill_keys(explode(' ', self::CONSTRAINTS), true);
        $constraints = array_values(array_filter($words, static fn (string $word): bool => isset($constraintSet[$word])));
        $operations = array_values(array_filter(['supply', 'install', 'fabricate', 'demolish', 'dismantle', 'remove'], static fn (string $word): bool => in_array($word, $words, true)));
        $negations = $this->matches('/\b(?:not|non|without)\s+[a-z]+\b/', $all);
        $brands = $this->brands($normalizedSpec, $stop);
        $exclusions = $this->exclusions($normalizedSpec, $stop);

        $attributeTerms = 'fluted blackout sunscreen opaque transparent plain perforated low full high medium heavy light sliding hinged pivot fixed adjustable recessed surface pantry planter toilet urinal cock faucet sensor ground first second third fourth fifth';

        return [
            'normalized' => $normalizedSpec,
            'tokens' => $tokens,
            'titleTokens' => $titleTokens,
            'titleAttributes' => $this->sortedUnique($this->matches('/\b(?:'.str_replace(' ', '|', $attributeTerms).')\b/', $normalizedTitle)),
            'titleMeasurements' => $this->sortedUnique($this->matches('/\b\d+(?:\.\d+)?\b/', $normalizedTitle)),
            'brands' => $this->sortedUnique($brands),
            'negations' => $this->sortedUnique($negations),
            'materials' => $this->sortedUnique($materials),
            'primary' => $this->sortedUnique($primary),
            'measurements' => $measurements,
            'constraints' => $this->sortedUnique($constraints),
            'operations' => $this->sortedUnique($operations),
            'exclusions' => $this->sortedUnique($exclusions),
            'working_notes' => $this->workingNotes($conditions, $stop),
        ];
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right @return array{compatible:bool,similarity:float,reasons:list<string>} */
    public function compatibility(array $left, array $right): array
    {
        $leftTokens = $left['tokens'];
        $rightTokens = $right['tokens'];
        $common = array_intersect($leftTokens, $rightTokens);
        $similarity = (count($leftTokens) + count($rightTokens)) === 0
            ? 0.0
            : 200.0 * count($common) / (count($leftTokens) + count($rightTokens));
        if ($similarity <= 70.0) {
            return ['compatible' => false, 'similarity' => $similarity, 'reasons' => ['Similarity does not exceed 70%']];
        }

        $reasons = [];
        $titleSimilarity = (count($left['titleTokens']) + count($right['titleTokens'])) === 0
            ? 0.0
            : 200.0 * count(array_intersect($left['titleTokens'], $right['titleTokens'])) / (count($left['titleTokens']) + count($right['titleTokens']));
        if ($titleSimilarity <= 70.0 || $left['titleAttributes'] !== $right['titleAttributes']) {
            $reasons[] = 'Item titles distinguish different work, location, type or finish';
        }
        if ($left['measurements'] !== $right['measurements'] || $left['titleMeasurements'] !== $right['titleMeasurements']) {
            $reasons[] = 'Measurements, component roles, grades or numeric constraints differ';
        }
        if ($left['materials'] !== $right['materials'] || $left['brands'] !== $right['brands']) {
            $reasons[] = 'Materials, finishes, brands or material properties differ';
        }
        if ($left['primary'] !== $right['primary']) {
            $reasons[] = 'Work type or target differs';
        }
        if ($left['working_notes'] !== $right['working_notes']) {
            $reasons[] = 'Quotation-wide working conditions differ';
        }
        foreach (['negations', 'constraints', 'operations', 'exclusions'] as $field) {
            if ($left[$field] !== $right[$field]) {
                $reasons[] = 'Working constraints, operations, inclusions or exclusions differ';
                break;
            }
        }
        $ignored = ['said', 'type', 'specified', 'respective'];
        $unresolved = array_values(array_diff(array_merge(array_diff($leftTokens, $rightTokens), array_diff($rightTokens, $leftTokens)), $ignored));
        if ($unresolved !== []) {
            $reasons[] = 'Unresolved wording changes may alter scope: '.implode(', ', $unresolved);
        }
        if ($left['materials'] === [] && $left['primary'] === [] && $left['normalized'] !== $right['normalized']) {
            $reasons[] = 'Insufficient specification detail';
        }

        return ['compatible' => $reasons === [], 'similarity' => $similarity, 'reasons' => $reasons];
    }

    private function normalize(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace('&', ' and ', $text);
        $text = preg_replace('/[×*]/u', ' x ', $text) ?? $text;
        $text = preg_replace('/\bdouble\b/', '2', $text) ?? $text;
        $text = preg_replace('/\bsingle\b/', '1', $text) ?? $text;
        $text = preg_replace('/\btriple\b/', '3', $text) ?? $text;
        $text = preg_replace('/\bw\s*\/\s*c\b|\bwc\b/', 'toilet', $text) ?? $text;
        $aliases = [
            '/\bwooden\b/' => 'wood', '/\bpanelling\b/' => 'cladding', '/\bfix\b/' => 'install',
            '/\bremoving\b/' => 'remove', '/\bceling\b/' => 'ceiling', '/\bpuch\b/' => 'push',
            '/\bhinware\b/' => 'hindware', '/\bply\s*wood\b/' => 'plywood', '/\baluminum\b/' => 'aluminium',
            '/\bfiber\b/' => 'fibre', '/\blabor\b/' => 'labour', '/\bthk\b|\bthick\b/' => 'thickness',
            '/\bgypsum\s*board\b|\bgyp\s*board\b/' => 'gypsumboard', '/\bteak\s*wood\b/' => 'teakwood',
            '/\bglass\s*wool\b/' => 'glasswool', '/\brock\s*wool\b/' => 'rockwool', '/\bpoly\s*wool\b/' => 'polywool',
            '/\bstainless\s*steel\b|\bs\.?\s*s\.?\b/' => 'ss', '/\bmild\s*steel\b|\bm\.?\s*s\.?\b/' => 'ms',
            '/\bgalvanized\s*iron\b|\bgalvanised\s*iron\b|\bg\.?\s*i\.?\b/' => 'gi',
            '/\bp\.?\s*v\.?\s*c\.?\b/' => 'pvc', '/\bu\.?\s*pvc\b/' => 'upvc',
            '/\bproviding\b|\bsupplying\b/' => 'supply', '/\bfixing\b|\binstallation\b|\binstalling\b/' => 'install',
            '/\bfabricating\b|\bfabrication\b/' => 'fabricate', '/\btoughened\b|\btempered\b/' => 'toughened',
            '/\bmillimetres?\b|\bmillimeters?\b/' => 'mm', '/\bcentimetres?\b|\bcentimeters?\b/' => 'cm',
            '/\bmetres?\b|\bmeters?\b/' => 'm', '/\bfeet\b|\bfoot\b/' => 'ft', '/\binches\b|\binch\b/' => 'in',
            '/\bmanufacturing\s+sand\b|\bm\s*sand\b/' => 'manufacturedsand',
            '/\bminimum\b|\bat least\b|\bnot less than\b/' => 'minimum',
            '/\bmaximum\b|\bnot more than\b/' => 'maximum', '/\bupto\b|\bup to\b/' => 'upto',
        ];
        foreach ($aliases as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }
        $text = preg_replace('/(?<!\d)\.|\.(?!\d)/', ' ', $text) ?? $text;
        $numberWords = ['one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9', 'ten' => '10', 'eleven' => '11', 'twelve' => '12'];
        $text = preg_replace_callback('/\b(one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)\b/', static fn (array $m): string => $numberWords[$m[1]], $text) ?? $text;
        $text = preg_replace('/(\d)(mm|cm|ft|sqm|sft|rmt|rft|kg|gsm|micron|m|in)\b/', '$1 $2', $text) ?? $text;
        $text = preg_replace('/\bnos?\.?\b|\bnumbers?\b/', 'no', $text) ?? $text;
        $text = preg_replace_callback('/\b([0-9]+(?:\.[0-9]+)?)\b/', static function (array $m): string {
            return self::javascriptNumberString((float) $m[1]);
        }, $text) ?? $text;

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9.%]+/', ' ', $text) ?? $text) ?? $text);
    }

    /** @return array<string,list<string>> */
    private function measurements(string $title, string $specification, string $all, string $normalizedSpec): array
    {
        $numbers = $this->sortedUnique($this->matches('/\b\d+(?:\.\d+)?\b/', $all));
        $codes = $this->sortedUnique($this->matches('/\b(?:[a-z]+\d+[a-z0-9]*|\d+[a-z]+)\b/', $all));
        $dimensions = $this->sortedUnique($this->matches('/\b\d+(?:\.\d+)?(?:\s*x\s*\d+(?:\.\d+)?){1,3}\s*(?:mm|cm|ft|m|in)?\b/', $all));
        $ordered = $this->orderedDimensions($all);
        $ratios = $this->sortedUnique(array_map(static fn (string $v): string => preg_replace('/\s+/', '', $v) ?? $v, $this->matches('/\b\d+(?:\.\d+)?(?:\s*[:\/]\s*\d+(?:\.\d+)?){1,3}\b/', $title.' '.$specification)));
        $roles = $this->explicitRoles($all);
        $quantities = $this->sortedUnique($this->matches('/\b\d+(?:\.\d+)?\s*(?:mm|cm|ft|m|in|kg|gsm|micron|%|coat|no)\b/', $all));
        $contextRoles = [];
        foreach ($this->allMatches('/\b(\d+(?:\.\d+)?)\s*(mm|cm|ft|m|in)\b/', $normalizedSpec) as $match) {
            $offset = $match[0][1];
            $start = max(0, $offset - 28);
            $length = $offset + strlen($match[0][0]) + 40 - $start;
            $terms = $this->matches('/\b(top|bottom|side|shutter|back|shelf|carcass|height|width|length|depth|diameter|spacing)\b/', mb_substr($normalizedSpec, $start, $length));
            foreach ($terms as $term) {
                $contextRoles[] = $term.':'.$match[0][0];
            }
        }
        $relations = $this->sortedUnique($this->matches('/\b(?:minimum|maximum|upto|above|below|between)\b.{0,30}\b\d+(?:\.\d+)?\s*(?:mm|cm|ft|m|in|kg)?\b/', $normalizedSpec));

        return [
            'numbers' => $numbers, 'codes' => $codes, 'dimensions' => $dimensions,
            'orderedDimensions' => $ordered, 'ratios' => $ratios, 'explicitRoles' => $roles,
            'quantities' => $quantities, 'roles' => $this->sortedUnique($contextRoles), 'relations' => $relations,
        ];
    }

    private function orderedDimensions(string $text): array
    {
        $out = [];
        foreach ($this->allMatches('/\b\d+(?:\.\d+)?\s*(?:mm|cm|ft|m|in)?(?:\s*x\s*\d+(?:\.\d+)?\s*(?:mm|cm|ft|m|in)?){1,3}\b/', $text) as $match) {
            $parts = preg_split('/\s*x\s*/', $match[0][0]) ?: [];
            $lastUnit = '';
            if ($parts !== [] && preg_match('/(mm|cm|ft|m|in)$/', end($parts), $unit) === 1) {
                $lastUnit = $unit[1];
            }
            $out[] = implode(' x ', array_map(static function (string $part) use ($lastUnit): string {
                $part = trim($part);

                return preg_match('/(mm|cm|ft|m|in)$/', $part) === 1 || $lastUnit === '' ? $part : $part.' '.$lastUnit;
            }, $parts));
        }

        return $this->sortedUnique($out);
    }

    private function explicitRoles(string $text): array
    {
        $out = [];
        $numberOffsets = [];
        foreach ($this->allMatches('/\b(width|height|length|depth|diameter|thickness)\s*(?:of\s*)?(\d+(?:\.\d+)?)\s*(mm|cm|ft|m|in)?\b/', $text) as $match) {
            $out[] = $match[1][0].':'.$match[2][0].($match[3][0] ?? '');
            $numberOffsets[$match[2][1]] = true;
        }
        foreach ($this->allMatches('/\b(\d+(?:\.\d+)?)\s*(mm|cm|ft|m|in)\s*(?:in\s*)?(width|height|length|depth|diameter|thickness)\b/', $text) as $match) {
            if (isset($numberOffsets[$match[0][1]])) {
                continue;
            }

            $out[] = $match[3][0].':'.$match[1][0].$match[2][0];
        }

        return $this->sortedUnique($out);
    }

    private function brands(string $text, array $stop): array
    {
        $out = [];
        foreach ($this->allMatches('/\b(?:make|brand)\s+([a-z][a-z0-9]+)\b/', $text) as $match) {
            $out[] = $match[1][0];
        }
        foreach ($this->allMatches('/\b([a-z][a-z0-9]+)\s+(?:make|brand)\b/', $text) as $match) {
            $out[] = $match[1][0];
        }

        return array_values(array_filter($out, static fn (string $word): bool => ! isset($stop[$word]) && ! in_array($word, ['all', 'of', 'as', 'with', 'and', 'approved', 'the', 'or', 'shall'], true)));
    }

    private function exclusions(string $text, array $stop): array
    {
        $out = [];
        foreach ($this->allMatches('/\b(excluding|exclude|excluded|not included|without|client supplied|supplied by client|provided by client|client supply|free of cost)\b([^.;]{0,100})/', $text) as $match) {
            $tail = preg_split('/\b(?:including|include|but|unless|complete)\b/', $match[2][0])[0] ?? '';
            $words = array_values(array_filter(array_map(fn (string $word): string => $this->stem($word), explode(' ', $tail)), static fn (string $word): bool => ! isset($stop[$word])));
            $words = array_slice($words, 0, 12);
            $marker = str_replace(['excluded', 'excluding'], 'exclude', $match[1][0]);
            $out[] = $marker.':'.implode(' ', $this->sortedUnique($words));
        }

        return $this->sortedUnique($out);
    }

    private function workingNotes(string $conditions, array $stop): array
    {
        $out = [];
        $pattern = '/^(?:\d+[.)]\s*)?(?:water(?:\s+and\s+power)?\s+(?:and|will|would|shall|is)|power\s+(?:will|would|shall|is)|wastage\s|we will not interfere|work permits?\s|any and all extra charges related to covid|(?:all|any)\s+(?:rates|work)\b.*(?:height|risk|scaffold|night|hazard|confined)|(?:transportation|materials?)\s+(?:will|shall|provided|supplied|excluded)|client\s+(?:supplies|provides))/i';
        foreach (preg_split('/\r?\n/', $conditions) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || preg_match($pattern, $line) !== 1) {
                continue;
            }
            $words = array_map(fn (string $word): string => $this->stem($word), explode(' ', $this->normalize($line)));
            sort($words, SORT_STRING);
            $out[] = implode(' ', array_values(array_filter($words, static fn (string $word): bool => ! isset($stop[$word]))));
        }

        return $this->sortedUnique($out);
    }

    private function stem(string $word): string
    {
        return mb_strlen($word) > 4 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss') ? mb_substr($word, 0, -1) : $word;
    }

    private static function javascriptNumberString(float $number): string
    {
        if ($number === 0.0) {
            return '0';
        }

        $serialized = strtolower(json_encode($number, JSON_THROW_ON_ERROR));
        if (! str_contains($serialized, 'e')) {
            return str_ends_with($serialized, '.0') ? substr($serialized, 0, -2) : $serialized;
        }

        [$mantissa, $exponent] = explode('e', $serialized, 2);
        $exponent = (int) $exponent;
        $negative = str_starts_with($mantissa, '-');
        $unsignedMantissa = $negative ? substr($mantissa, 1) : $mantissa;
        $digits = rtrim(str_replace('.', '', $unsignedMantissa), '0');
        $point = (strpos($unsignedMantissa, '.') === false ? strlen($unsignedMantissa) : strpos($unsignedMantissa, '.')) + $exponent;

        if (abs($number) >= 1.0e-6 && abs($number) < 1.0e21) {
            if ($point <= 0) {
                $decimal = '0.'.str_repeat('0', -$point).$digits;
            } elseif ($point >= strlen($digits)) {
                $decimal = $digits.str_repeat('0', $point - strlen($digits));
            } else {
                $decimal = substr($digits, 0, $point).'.'.substr($digits, $point);
            }

            if (str_contains($decimal, '.')) {
                $decimal = rtrim(rtrim($decimal, '0'), '.');
            }

            return ($negative ? '-' : '').$decimal;
        }

        $normalizedMantissa = rtrim(rtrim($unsignedMantissa, '0'), '.');
        $exponentText = ($exponent >= 0 ? '+' : '').$exponent;

        return ($negative ? '-' : '').$normalizedMantissa.'e'.$exponentText;
    }

    private function sortedUnique(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values, SORT_STRING);

        return $values;
    }

    private function matches(string $pattern, string $text): array
    {
        return array_values(array_map(static fn (array $match): string => $match[0][0], $this->allMatches($pattern, $text)));
    }

    private function allMatches(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return $matches ?: [];
    }
}
