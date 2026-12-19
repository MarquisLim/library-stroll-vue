<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Services\AiService\ArtworkIndexingService;

class AssistantConstraintEvidence
{
    public const UNKNOWN = 'insufficient_evidence';

    public const VISION_FACTS = ['summary' => 'f3', 'themes' => 'f4', 'objects' => 'f5', 'colors' => 'f8',
        'styles' => 'f9', 'tags_ru' => 'f10', 'tags_en' => 'f11'];

    private const NUMBERS = [
        'zero' => 0, 'ноль' => 0, 'one' => 1, 'single' => 1, 'один' => 1, 'одна' => 1,
        'two' => 2, 'два' => 2, 'две' => 2, 'three' => 3, 'три' => 3, 'four' => 4, 'четыре' => 4,
        'five' => 5, 'пять' => 5, 'six' => 6, 'шесть' => 6, 'seven' => 7, 'семь' => 7,
        'eight' => 8, 'восемь' => 8, 'nine' => 9, 'девять' => 9, 'ten' => 10, 'десять' => 10,
    ];

    private const NEGATIVE = '(?:no|without|not any|not a|not an|без|нет)';

    public function __construct(private ArtworkIndexingService $indexing) {}

    public function conditions(array $plan, bool $semantic = false): array
    {
        $targets = array_map(function ($object) use ($semantic) {
            $forms = $semantic ? AssistantConstraintTerms::semanticObjects($object['name'])
                : AssistantConstraintTerms::forms('object', $object['name']);

            return $semantic && isset($object['concept'])
                ? AssistantConstraintTerms::openObjects($object['name'], $object['concept']) : $forms;
        }, $plan['objects']);
        $result = [];
        $precise = $semantic && ! empty($plan['precise_headwear']);
        if ($precise) {
            foreach ($plan['objects'] as $i => $object) {
                $targets[$i] = AssistantHeadwear::terms($object['name']) ?: $targets[$i];
            }
        }
        foreach ($plan['objects'] as $i => $object) {
            $weight = $object['role'] ?? 'primary';
            $mode = $object['mode'] ?? 'required';
            $result['object:'.($i + 1)] = $this->condition('object', $object['name'], $mode, $weight);
            if ($semantic) {
                $result['object:'.($i + 1)]['forms'] = $targets[$i];
            }
            if (isset($object['count'])) {
                $count = $object['count'];
                $result['count:'.($i + 1)] = $this->condition('count', $count['text'], $mode, 'condition',
                    target: $targets[$i], count: $count);
            }
        }
        foreach ($plan['conditions'] as $i => $item) {
            $result['condition:'.($i + 1)] = $this->condition($item['kind'], $item['text'], $item['mode'] ?? 'required',
                'condition', target: $targets[($item['target'] ?? 0) - 1] ?? [],
                other: $targets[($item['other'] ?? 0) - 1] ?? []);
            if ($semantic && $item['kind'] === 'presence') {
                $name = preg_replace('/^(?:without|no|not|без|нет) /u', '', AssistantConstraintTerms::normalize($item['text']));
                $result['condition:'.($i + 1)]['forms'] = AssistantConstraintTerms::semanticObjects($name);
            }
            if ($semantic && $item['kind'] === 'relation' && AssistantConstraintTerms::normalize($item['text']) === 'by') {
                $result['condition:'.($i + 1)]['forms'] = AssistantConstraintTerms::forms('relation', 'beside');
            }
            if ($semantic && $item['kind'] === 'media') {
                $result['condition:'.($i + 1)]['forms'] = AssistantConstraintTerms::semanticMedia($item['text']);
            }
            if ($semantic && in_array($item['kind'], ['color', 'background_color'], true)) {
                $result['condition:'.($i + 1)]['forms'] = AssistantConstraintTerms::semanticColor($item['kind'], $item['text']);
            }
            if ($item['kind'] === 'background_color' && isset($item['surface'])) {
                $result['condition:'.($i + 1)]['surface'] = $item['surface'];
                $result['condition:'.($i + 1)]['sky'] = $item['sky'] ?? false;
            }
            if ($semantic && isset($item['concept'])) {
                $key = 'condition:'.($i + 1);
                $result[$key]['open_concept'] = $item['concept'];
                if ($item['kind'] === 'genre' || ($item['kind'] === 'attribute' && $result[$key]['forms'] === [])) {
                    $result[$key]['forms'] = [$item['concept']];
                }
                if ($item['kind'] === 'relation' && $result[$key]['forms'] === []) {
                    $result[$key]['forms'] = AssistantConstraintTerms::forms('relation', $item['concept']);
                }
            }
            if ($precise && $item['kind'] === 'attribute' && ($headwear = AssistantHeadwear::terms($item['text'])) !== []) {
                $key = 'condition:'.($i + 1);
                $result[$key]['open_concept'] = $headwear[0];
                $result[$key]['forms'] = $headwear;
            }
        }
        // Compile query-dependent patterns once per plan instead of once per work.
        foreach ($result as &$binding) {
            $binding['patterns'] = array_map(AssistantConstraintTerms::pattern(...),
                [$binding['forms'], $binding['target'], $binding['other']]);
            if ($semantic && $binding['kind'] === 'object' && $binding['weight'] === 'primary') {
                $binding['alternatives'] = AssistantConstraintTerms::alternativeSubjects($binding['forms']);
            }
        }
        unset($binding);
        $seen = [];

        return array_filter($result, function (array $item) use (&$seen) {
            if (isset($seen[$item['key']])) {
                return false;
            }
            $seen[$item['key']] = true;

            return true;
        });
    }

    private function condition(string $kind, string $text, string $mode, string $weight, array $target = [], array $other = [], ?array $count = null): array
    {
        $forms = AssistantConstraintTerms::forms($kind, $text);
        if ($kind === 'presence' && $forms !== []) {
            $named = preg_replace('/^(?:without|no|not|без|нет) /u', '', AssistantConstraintTerms::normalize($text));
            $forms = AssistantConstraintTerms::forms($kind, $named);
        }
        $key = [$kind, $target[0] ?? '', $other[0] ?? '', str_contains($mode, 'excluded') ? 'excluded' : 'positive'];
        $key[] = $count === null ? ($forms[0] ?? AssistantConstraintTerms::normalize($text))
            : [$count['op'], $count['n'] ?? null, $count['max'] ?? null];

        return compact('kind', 'text', 'mode', 'weight', 'forms', 'target', 'other', 'count') + ['key' => json_encode($key, JSON_THROW_ON_ERROR)];
    }

    public function evaluate(Artwork $artwork, array $conditions): array
    {
        $meta = $artwork->aiMetadata;
        $uuid = $artwork->getFirstMedia('artworks')?->uuid;
        if (! $meta?->isIndexed() || ! is_string($meta->vision_model) || trim($meta->vision_model) === ''
            || ! $uuid || $meta->source_media_uuid !== $uuid
            || $meta->content_hash !== $this->indexing->contentHash($artwork, sortedTagNames: $artwork->tags->pluck('name')->all())) {
            return array_map(fn () => self::decision(self::UNKNOWN, 'stale_or_missing_vision'), $conditions);
        }
        $summary = array_map($this->fragment(...), preg_split('/[.!?;\r\n]+/u', mb_strcut($meta->summary ?? '', 0, 3072, 'UTF-8')) ?: []);
        $fields = [];
        foreach ($meta->only(['objects', 'themes', 'colors', 'styles', 'tags_ru', 'tags_en']) as $field => $values) {
            $fields[$field] = array_map($this->fragment(...), array_filter(array_slice($values ?? [], 0, 24), 'is_string'));
        }

        return array_map(fn ($condition) => $this->judge($condition, $summary, $fields), $conditions);
    }

    /** Evaluate the same conditions against the revision-checked RAG facts. */
    public function evaluateFacts(array $snapshot, array $conditions, ?array $excerpts = null, bool $visionV1Matching = false,
        bool $withFragments = false): array
    {
        if (! $snapshot['vision']) {
            return array_map(fn () => self::decision(self::UNKNOWN, 'stale_or_missing_vision'), $conditions);
        }
        $references = self::VISION_FACTS;
        $fields = [];
        foreach ($references as $field => $ref) {
            $fact = $snapshot['facts'][$ref] ?? [];
            $value = $excerpts === null ? ($fact['value'] ?? '') : ($excerpts[$ref] ?? '');
            $units = ($excerpts === null ? ($fact['units'] ?? null) : null)
                ?? AssistantCanonicalEvidence::units($ref, $value, clipped: str_ends_with($value, '…'));
            $fields[$field] = array_map(fn ($unit) => [$unit, $withFragments ? $unit : ''], $units);
        }

        return array_map(function (array $condition) use ($snapshot, $fields, $references, $visionV1Matching, $withFragments): array {
            $result = $this->judge($condition, $fields['summary'], $fields, semantic: true, visionV1Matching: $visionV1Matching);
            $result['evidence'] = array_map(function (array $entry) use ($snapshot, $references, $withFragments): array {
                $ref = $references[$entry['field']];
                $fact = $snapshot['facts'][$ref];

                return ['fact_ref' => $ref, 'origin' => $fact['origin'], 'fact_sha256' => AssistantCanonicalEvidence::factHash($fact),
                    ...($withFragments ? ['fragment' => mb_substr($entry['fragment'], 0, 300)] : [])];
            }, $result['evidence']);

            return $result;
        }, $conditions);
    }

    private function fragment(string $value): array
    {
        return [AssistantConstraintTerms::normalize($value), AssistantSearchDiagnostics::publicText(trim($value), 144)];
    }

    private function judge(array $item, array $summary, array $fields, bool $semantic = false, bool $visionV1Matching = false): array
    {
        ['kind' => $kind, 'forms' => $forms, 'mode' => $mode, 'target' => $target, 'other' => $other, 'count' => $count] = $item;
        $format = $visionV1Matching && $kind === 'media' ? AssistantVisionV1Matching::formatTarget($item['text'], $forms) : null;
        if (($kind !== 'count' && $forms === [] && $format === null) || (in_array($kind, ['count', 'relation', 'attribute', 'color'], true) && $target === [])
            || ($kind === 'relation' && $other === [])) {
            return self::decision(self::UNKNOWN, 'unsupported_binding');
        }
        [$term, $subject, $second] = $item['patterns'] ?? array_map(AssistantConstraintTerms::pattern(...), [$forms, $target, $other]);
        $positive = [];
        $negative = [];
        $alternative = null;
        $incidental = null;
        $portraitClothing = $visionV1Matching && $kind === 'object' && $item['weight'] === 'primary'
            && ! str_contains($mode, 'excluded') && array_any($summary,
                fn ($fragment) => AssistantVisionV1Matching::incidentalClothingInPortrait($fragment[0], $forms));
        $alternateForms = $semantic && $kind === 'object' && $item['weight'] === 'primary'
            ? ($item['alternatives'] ?? AssistantConstraintTerms::alternativeSubjects($forms)) : [];
        foreach ($summary as [$sentence, $fragment]) {
            if ($sentence === '' || $this->contains($sentence, 'perhaps|possibly|maybe|unclear|возможно|предположительно')) {
                continue;
            }
            $evidence = ['field' => 'summary', 'fragment' => $fragment];
            if ($portraitClothing && (AssistantVisionV1Matching::incidentalClothingInPortrait($sentence, $forms)
                || AssistantVisionV1Matching::incidentalClothingDetail($sentence))) {
                $incidental ??= $evidence;
                continue;
            }
            [$yes, $no] = match ($kind) {
                'object', 'presence' => $this->presence($semantic && $kind === 'object' ? $this->withoutAccessoryUse($sentence, $forms) : $sentence, $term, $forms),
                'count' => $this->quantity($sentence, $subject, $count),
                'color', 'background_color' => $this->color($sentence, $kind, $forms, $subject, $item),
                'attribute' => isset($item['open_concept'])
                    ? $this->openAttribute($sentence, $subject, $item['open_concept'], $term, $forms[0])
                    : $this->attribute($sentence, $term, $subject, $forms[0]),
                'relation' => $this->relation($sentence, $term, $subject, $second, $forms, $semantic, $other),
                'media' => $format === null ? $this->described($sentence, $term, $kind) : $this->visualFormat($sentence, $format),
                'style', 'scene' => $this->described($sentence, $term, $kind),
                'genre' => $this->genre($sentence, $term),
            };
            if (! $yes && $this->depictsAlternative($sentence, $alternateForms)) {
                $alternative ??= $evidence;
            }
            if ($semantic && $kind === 'media' && ! $visionV1Matching && ! $yes) {
                $no = $no || $this->explicitOtherFormat($sentence, $forms);
            }
            if ($yes) {
                $positive['summary'] ??= $evidence;
            }
            if ($no) {
                $negative['summary'] ??= $evidence;
            }
        }
        $usable = match ($kind) {
            'object', 'presence' => ['objects', 'tags_ru', 'tags_en'],
            'style' => ['styles'],
            'media' => $visionV1Matching ? [] : ['styles'],
            'scene' => ['themes', 'objects'],
            default => [],
        };
        foreach ($usable as $field) {
            foreach ($fields[$field] ?? [] as [$normalized, $fragment]) {
                if (in_array($normalized, $forms, true) || ($kind === 'presence' && VisualScope::people($forms)
                    && VisualScope::presence($normalized, $term, true)[0])) {
                    $positive[$field] = ['field' => $field, 'fragment' => $fragment];
                    break;
                }
            }
        }
        if ($incidental !== null && ! isset($positive['summary']) && $negative === []) {
            return self::decision(self::UNKNOWN, 'clothing_incidental_to_portrait', [$incidental]);
        }
        if ($alternative !== null && ! isset($positive['summary']) && $negative === []) {
            // Topic tags can describe an association, such as a garment to which an accessory belongs.
            return isset($positive['objects'])
                ? self::decision(self::UNKNOWN, 'conflicting_metadata', [$alternative, $positive['objects']])
                : self::decision('irrelevant', 'different_depicted_subject', [$alternative]);
        }
        if ($positive !== [] && $negative !== []) {
            // Legacy reranking treats a list-only conflict as uncertain. Direct statements always veto absence.
            if (($semantic || isset($positive['summary'])) && $kind === 'presence'
                && str_contains($mode, 'excluded') && VisualScope::people($forms)) {
                return self::decision('contradicted', 'conflicting_metadata', [reset($positive), reset($negative)]);
            }
            return self::decision(self::UNKNOWN, 'conflicting_metadata', [reset($positive), reset($negative)]);
        }
        if ($positive === [] && $negative === []) {
            if (in_array($kind, ['color', 'background_color'], true)) {
                foreach ($fields['colors'] ?? [] as [$normalized, $fragment]) {
                    if ($this->contains($normalized, $term)) {
                        return self::decision(self::UNKNOWN, 'palette_without_binding', [['field' => 'colors', 'fragment' => $fragment]]);
                    }
                }
            }

            return self::decision(self::UNKNOWN, 'no_explicit_evidence');
        }
        $excluded = str_contains($mode, 'excluded');
        $confirmed = ($positive !== []) !== $excluded;

        return self::decision($confirmed ? 'confirmed' : 'contradicted', $positive === [] ? 'explicit_contrary_statement' : 'explicit_match',
            array_slice(array_values($positive ?: $negative), 0, 2));
    }

    private function contains(string $sentence, string $pattern): bool
    {
        return preg_match('~(?<![\pL\pN])(?:'.$pattern.')(?![\pL\pN])~u', $sentence) === 1;
    }

    private function withoutAccessoryUse(string $sentence, array $forms): string
    {
        static $clothing;
        $clothing ??= AssistantConstraintTerms::semanticObjects('costume');
        if (array_intersect($forms, $clothing) === []) {
            return $sentence;
        }
        $accessory = AssistantConstraintTerms::pattern(AssistantConstraintTerms::semanticObjects('ornament'));
        $garment = AssistantConstraintTerms::pattern($clothing);

        return preg_replace('~(?<![\pL\pN])'.$garment.' '.$accessory.'(?![\pL\pN])~u', 'ornament', $sentence) ?? $sentence;
    }

    private function depictsAlternative(string $sentence, array $forms): bool
    {
        if ($forms === [] || $this->contains($sentence, 'no|not|without|без|нет|unlike')) {
            return false;
        }
        $name = AssistantConstraintTerms::pattern($forms);
        $descriptiveWords = '(?:[\pL\pN]+ ){0,5}';
        $end = '(?=$| (?:stands?|sits?|perch\pL*|floats?|rests?|swims?|walks?|gather\pL*|is|are|with|on|in|near|against|shape\pL*|from|for|made)(?: |$))';

        return $this->contains($sentence, '^(?:a |an |the |one |two |three |four )?(?:group of )?'.$descriptiveWords.$name.$end
            .'|(?:depict\pL*|show\pL*|featur\pL*|(?:portrait|photograph|illustration|drawing|painting) of) (?:a |an |the )?'.$descriptiveWords.$name.$end);
    }

    private function explicitOtherFormat(string $sentence, array $forms): bool
    {
        $known = ['photo', 'painting', 'illustration', 'drawing', 'logo', 'print'];
        if (! in_array($forms[0], ['photograph', ...$known], true)) {
            return false;
        }
        $formats = array_merge(...array_map(fn ($format) => AssistantConstraintTerms::forms('media', $format), $known));
        $other = AssistantConstraintTerms::pattern(array_values(array_diff($formats, $forms)));

        return $this->contains($sentence, '^(?:a |an |the |this )?(?:detailed |digital |vintage |color |black and white )?'.$other.' (?:of|depict\pL*|show\pL*|featur\pL*)');
    }

    private function presence(string $sentence, string $term, array $forms): array
    {
        return VisualScope::presence($sentence, $term, VisualScope::people($forms), in_array('mountain lake', $forms, true));
    }

    private function quantity(string $sentence, string $subject, array $requested): array
    {
        if ($this->contains($sentence, 'not|no|without|без|нет|other|additional|остальных')) {
            return [false, false];
        }
        $number = '(?:'.implode('|', array_keys(self::NUMBERS)).'|[0-9]{1,3})';
        $qualifier = 'at least|at most|about|approximately|around|roughly|more than|less than|close to|не менее|не более|около|примерно|более|менее';
        $yes = $requested['op'] === 'vague' && $this->contains($sentence, '(?:several|a few|несколько) '.$subject)
            && $this->contains(AssistantConstraintTerms::normalize($requested['text']), 'several|a few|few|несколько|нескольких');
        $no = false;
        preg_match_all('~(?<![\pL\pN])(?:(?<qualifier>'.$qualifier.') )?(?<n>'.$number.')(?: '.AssistantConstraintTerms::colorForms().')? '.$subject.'(?![\pL\pN])~u',
            $sentence, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if ($match['qualifier'] !== '' || $this->contains($sentence, 'between|от|additional|others|остальных')) {
                continue;
            }
            $n = self::NUMBERS[$match['n']] ?? (int) $match['n'];
            $applies = match ($requested['op']) {
                'exact' => $n === $requested['n'],
                'at_least' => $n >= $requested['n'],
                'at_most' => $n <= $requested['n'],
                'range' => $n >= $requested['n'] && $n <= $requested['max'],
                default => null,
            };
            $yes = $yes || $applies === true;
            $no = $no || $applies === false;
        }

        return [$yes, $no];
    }

    private function color(string $sentence, string $kind, array $forms, string $subject, array $item): array
    {
        if ($this->contains($sentence, 'not|no|without|без|нет')) {
            return [false, false];
        }
        if (isset($item['surface'])) {
            $modifier = match ($item['surface']) {
                'clear', 'чистом' => '(?:clear|clean|чистом|чистый) ',
                'plain', 'однотонном' => '(?:plain|solid|однотонном|однотонный) ',
                default => '',
            };
            $target = $item['sky'] ? 'sky' : '(?:background|backdrop|фон|фоне)';
            $prefix = $modifier.AssistantConstraintTerms::pattern($forms).' ';
            $yes = $this->contains($sentence, $prefix.$target.'|against (?:a |the )?'.$prefix.'sky');

            return [$yes, false];
        }
        $color = AssistantConstraintTerms::colorForms();
        $colors = $color.'(?: (?:and|и) '.$color.')?';
        $target = $kind === 'background_color' ? '(?:background|backdrop|фон|фоне)' : $subject;
        $bound = '~(?<![\pL\pN])(?:(?<before>'.$colors.') '.$target.'|'.$target.' (?:is|are|was|has color|имеет цвет|выглядит) (?<after>'.$colors.'))(?![\pL\pN])~u';
        preg_match_all($bound, $sentence, $matches, PREG_SET_ORDER);
        $yes = $no = false;
        foreach ($matches as $match) {
            $palette = preg_split('/ (?:and|и) /u', $match['before'] ?: $match['after']);
            foreach ($palette as $value) {
                $matchesColor = in_array($value, $forms, true);
                $yes = $yes || $matchesColor;
                $no = $no || ! $matchesColor;
            }
        }

        return [$yes, $no];
    }

    private function attribute(string $sentence, string $term, string $subject, string $canonical): array
    {
        $positive = $this->contains($sentence, $term.' '.$subject.'|'.$subject.' (?:is|are|with|has|made of|с) (?:a |an )?'.$term);
        if ($canonical === 'dry' || $canonical === 'wet') {
            $positive = $positive || $this->contains($sentence, $term.' (?:grass|marsh|tree) '.$subject);
        }
        $negative = $this->contains($sentence, $subject.' (?:is not|without|has no|без) (?:a |any )?'.$term);
        if ($canonical === 'bearded') {
            $positive = $positive || $this->contains($sentence, $subject.' with (?:a )?(?:short |long |full |dark |white )?beard');
            $negative = $negative || $this->contains($sentence, '(?:clean shaven|безбородый) '.$subject.'|'.$subject.' (?:is clean shaven|without (?:a )?beard|без бороды)');
        }

        return [$positive, $negative];
    }

    private function genre(string $sentence, string $term): array
    {
        $negative = $this->contains($sentence, 'not (?:a |an )?'.$term);

        return [! $negative && $this->contains($sentence,
            '^(?:(?:a|an|the|this) )?'.$term.'|'.$term.' (?:of|depicting|showing)|(?:is|presented as) (?:a |an )?'.$term), $negative];
    }

    private function openAttribute(string $sentence, string $subject, string $concept, string $term, string $canonical): array
    {
        [$yes, $no] = $this->attribute($sentence, $term, $subject, $canonical);
        $words = explode(' ', $concept);
        $modifier = '(?:(?!(?:and|or|with|in|on|by|of|from|beside|is|are|has|wears|wearing|holding|without|not|no) )[a-z]+ )';
        $phrase = count($words) === 2
            ? AssistantConstraintTerms::pattern([$words[0]]).' '.$modifier.'{0,2}'.AssistantConstraintTerms::pattern([$words[1]])
            : AssistantConstraintTerms::pattern([$concept]);
        $no = $no || $this->contains($sentence, $subject.' (?:(?:is|are) )?(?:without|has no|wears no|not wearing) (?:a |an |any )?'.$phrase);
        if ($this->contains($sentence, 'no|not|without|нет|без')) {
            return [false, $no];
        }
        if (str_ends_with($canonical, 'cap')) {
            $yes = $yes || $this->contains($sentence, $subject.' with (?:(?:long|short|dark|light|curly|brown|blond|black) ){0,3}hair wearing (?:a |the )?'.$modifier.'{0,2}'.$phrase);
            $no = $no || $this->contains($sentence, $subject.' (?:wears?|wearing|with|in) (?:a |the )?'
                .'(?:top hat|bowler hat|wide brimmed hat|straw hat|fedora|цилиндре|широкополой шляпе)');
        }
        $direct = $this->contains($sentence, $subject.' (?:(?:is|are) )?(?:wears?|wearing|with|in|has|have|having|holds?|holding|carrying) '
            .'(?:a |an |the )?'.$modifier.'{0,2}'.$phrase.'|'.$phrase.' '.$subject);

        return [$yes || $direct, $no];
    }

    private function relation(string $sentence, string $term, string $subject, string $other, array $forms, bool $semantic, array $otherForms): array
    {
        if ($this->contains($sentence, 'not|no|without|без|нет')) {
            return [false, false];
        }
        if ($forms[0] === 'background_of') {
            $withLayer = fn ($main, $secondary, $layer) => $this->contains($sentence,
                $main.' (?:[\pL\pN]+ ){0,10}with (?:a |an |the )?(?:[\pL-]+ ){0,4}'.$secondary.' (?:in the |in )'.$layer);
            $yes = $this->contains($sentence, $subject.' (?:на фоне|against the backdrop of) '.$other)
                || $withLayer($subject, $other, 'background');
            $opposite = $withLayer($subject, $other, 'foreground') || $withLayer($other, $subject, 'background');

            return [$yes, $opposite];
        }
        $opposite = AssistantConstraintTerms::oppositeRelation($forms);
        $bind = fn ($cue) => $this->contains($sentence, $subject.' (?:(?:is|are) )?'.$cue.' (?:a |an |the )?'.$other);

        $yes = $bind($term);
        if ($semantic && $forms[0] === 'on') {
            $yes = $yes || $this->contains($sentence, $subject.' (?:(?:perch\pL*|sit\pL*|stand\pL*|rest\pL*|сидит|стоит) '
                .'(?:\pL+ly )?)?'.$term.' (?:a |an |the )?(?:(?:slender|marsh|grass|dry|wet|bare|thin|thick|сухом|сухой|тонкой|мокрой) ){0,4}'.$other);
        }
        if ($semantic && $forms[0] === 'beside') {
            $cue = in_array('water', $otherForms, true) ? '(?:'.$term.'|by|in|on|at)' : '(?:'.$term.'|by)';
            $descriptor = '(?:with (?:[\pL\pN]+ ){1,7})?';
            $position = '(?:stands?|sits?|perch\pL*|rests?|walks?|swims?|floats?|is|are)(?: on(?: [\pL\pN]+){1,5})?';
            $yes = $yes || $this->contains($sentence, $subject.' '.$descriptor.$position.' '.$cue.' (?:a |an |the )?'
                .'(?:(?:shallow|deep|blue|rippling|calm|clear) ){0,2}'.$other)
                || $this->contains($sentence, $subject.' (?:is |are )?'.$cue.' (?:a |an |the )?'.$other);
        }

        return [$yes, $opposite !== [] && $bind(AssistantConstraintTerms::pattern($opposite))];
    }

    private function described(string $sentence, string $term, string $kind): array
    {
        if ($kind === 'scene') {
            return [$this->contains($sentence, '(?:in|at|within|inside|в|на) (?:a |the )?'.$term.'|'.$term.' (?:scene|landscape|setting)'), false];
        }
        $yes = $this->contains($sentence, '^(?:(?:a|an|the|this) )?'.$term.'|(?:is|shows|depicts) (?:a |an )?'.$term.'|'.$term.' (?:style|technique)');

        return [$yes, $this->contains($sentence, '(?:not|rather than|а не) (?:a |an )?'.$term)];
    }

    private function visualFormat(string $sentence, string $requested): array
    {
        $assertion = AssistantVisionV1Matching::formatAssertion($sentence);
        if ($assertion === null) {
            return [false, false];
        }
        if ($requested === 'engraving' && $assertion['format'] === 'print') {
            return [false, $assertion['negated']];
        }
        $matches = AssistantVisionV1Matching::formatMatches($requested, $assertion['format']);

        return [$matches && ! $assertion['negated'], $matches === $assertion['negated']];
    }

    private static function decision(string $state, string $reason, array $evidence = []): array
    {
        return compact('state', 'reason', 'evidence');
    }
}
