<?php

namespace App\Services\AiService;

use App\Services\Search\AssistantConstraintTerms;

final class AssistantQueryCoverage
{
    public static function inspect(string $query, array $plan): string
    {
        if (AssistantQueryRules::backgroundRoleConflict($query, $plan)) {
            return 'ambiguous_query';
        }
        if (($issue = self::semanticIssue($query, $plan)) !== null) {
            return $issue;
        }
        $hasTarget = $plan['objects'] !== [] || array_any($plan['conditions'],
            fn ($condition) => in_array($condition['kind'], ['background_color', 'media', 'scene', 'style'], true));
        if (array_any($plan['ambiguities'], fn ($ambiguity) => ! ($hasTarget && $ambiguity['kind'] === 'missing_subject'
            && AssistantQueryRules::content($ambiguity['text']) === ''))) {
            return 'ambiguous_query';
        }
        $rule = AssistantQueryRules::parse($query);
        if ($rule !== null && ! self::includes($plan, $rule)) {
            return 'missing_query_condition';
        }
        $spans = [];
        foreach ($plan['objects'] as $object) {
            array_push($spans, $object['name'], $object['count']['text'] ?? '');
            if (($object['mode'] ?? 'required') !== 'required') {
                $spans[] = $object['cue'] ?? '';
            }
        }
        foreach ($plan['conditions'] as $condition) {
            $spans[] = $condition['text'];
            if (($condition['mode'] ?? 'required') !== 'required') {
                $spans[] = $condition['cue'] ?? '';
            }
            if ($condition['kind'] === 'background_color') {
                array_push($spans, 'background', 'backdrop', 'фон', 'фоне', 'фона', 'фоном', 'фону');
            }
        }
        $content = AssistantQueryRules::visualContent(AssistantQueryRules::content($query));
        $content = preg_replace('~\A(на\s+(?:фото|фотографии))\s+(?:должн[оыа]\s+быть|видн[оыа])\s+~iu', '$1 ', $content);
        $remaining = ' '.AssistantConstraintTerms::normalize($content).' ';
        usort($spans, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($spans as $span) {
            $normalized = AssistantConstraintTerms::normalize($span);
            if ($normalized !== '') {
                $remaining = preg_replace('~(?<!\S)'.preg_quote($normalized, '~').'(?!\S)~u', ' ', $remaining);
            }
        }
        $grammar = explode(' ', 'a an the of in on at with against and is are image images picture pictures с на в и а изображение изображения изображений картинку картинки картинок');
        if (AssistantQueryRules::genericPaintingCue($query)) {
            $grammar[] = 'картины';
        }
        $uncovered = array_diff(explode(' ', trim($remaining)), ['', ...$grammar]);
        if ($uncovered === []) {
            return 'complete';
        }

        return array_any($uncovered, fn ($term) => AssistantQueryStructure::number($term) !== null
            || AssistantConstraintTerms::semanticMedia($term) !== []
            || AssistantConstraintTerms::semanticColor('color', $term) !== []
            || in_array($term, ['background', 'backdrop', 'фон', 'фоне', 'без', 'не', 'нет', 'у', 'by', 'without', 'not',
                'no', 'preferably', 'желательно', 'около', 'ровно', 'exactly'], true))
            ? 'missing_query_condition' : 'unresolved_query_terms';
    }

    public static function semanticIssue(string $query, array $plan): ?string
    {
        $text = AssistantConstraintTerms::normalize($query);
        foreach ($plan['conditions'] as $condition) {
            $literal = AssistantConstraintTerms::normalize($condition['text']);
            if (preg_match('~\A(?:не|без|кроме|no|not|without|except)\b~u', $literal)
                && ! str_contains($condition['mode'] ?? 'required', 'excluded')) {
                return 'unbound_negation';
            }
            if ($condition['kind'] === 'relation' && in_array($literal, ['and', 'и', 'or', 'или'], true)) {
                return 'conjunction_as_relation';
            }
            if ($condition['kind'] === 'background_color') {
                $color = AssistantConstraintTerms::semanticColor('background_color', $literal);
                $background = '(?:background|backdrop|фон(?:а|е|ом|у)?)';
                $binding = '\b(?:'.preg_quote($literal, '~').' '.$background.'|'.$background.' (?:is |был |будет )?'
                    .preg_quote($literal, '~').')\b';
                if ($color === [] || ! preg_match('~'.$binding.'~u', $text)) {
                    return 'background_without_bound_color';
                }
            }
            if ($condition['kind'] === 'relation' && in_array($literal, ['на фоне', 'in the background'], true)) {
                $target = self::name($plan['objects'][$condition['target'] - 1]['name']);
                $other = self::name($plan['objects'][$condition['other'] - 1]['name']);
                $ordered = $literal === 'на фоне' ? [$target, $literal, $other] : [$target, $other, $literal];
                if (! preg_match('~\b'.implode('\b.*\b', array_map(fn ($value) => preg_quote($value, '~'), $ordered)).'\b~u', $text)) {
                    return 'background_relation_binding';
                }
            }
        }

        return null;
    }

    private static function includes(array $plan, array $rule): bool
    {
        $objects = [];
        foreach ($rule['objects'] as $index => $expected) {
            $found = array_find_key($plan['objects'], fn ($object) => self::name($object['name']) === self::name($expected['name'])
                && ($object['role'] ?? 'primary') === ($expected['role'] ?? 'primary')
                && ($object['mode'] ?? 'required') === 'required'
                && (! isset($expected['count']) || array_intersect_key($object['count'] ?? [], ['op' => true, 'n' => true])
                    == array_intersect_key($expected['count'], ['op' => true, 'n' => true])));
            if ($found === null) {
                return false;
            }
            $objects[$index + 1] = $found + 1;
        }

        return array_all($rule['conditions'], function ($expected) use ($plan, $objects): bool {
            return array_any($plan['conditions'], fn ($condition) => $condition['kind'] === $expected['kind']
                && ($condition['mode'] ?? 'required') === ($expected['mode'] ?? 'required')
                && ($condition['target'] ?? null) === ($objects[$expected['target'] ?? 0] ?? null)
                && ($condition['other'] ?? null) === ($objects[$expected['other'] ?? 0] ?? null)
                && self::conditionText($condition) === self::conditionText($expected));
        });
    }

    private static function name(string $name): string
    {
        return preg_replace('/\A(?:the|a|an) /', '', AssistantConstraintTerms::normalize($name));
    }

    private static function conditionText(array $condition): string
    {
        ['kind' => $kind, 'text' => $text] = $condition;
        $terms = match ($kind) {
            'media' => AssistantConstraintTerms::semanticMedia($text),
            'color', 'background_color' => AssistantConstraintTerms::semanticColor($kind, $text),
            'relation' => AssistantConstraintTerms::forms($kind, self::name($text) === 'by' ? 'beside' : $text),
            default => AssistantConstraintTerms::forms($kind, $text),
        };

        return $terms[0] ?? self::name($text);
    }
}
