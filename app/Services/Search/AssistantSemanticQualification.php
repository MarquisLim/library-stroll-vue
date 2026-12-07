<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantQueryCoverage;

final class AssistantSemanticQualification
{
    public const PRESELECT_COMPOSER = 'composer';

    public const PRESELECT_RANKED = 'ranked';

    public function __construct(private AssistantConstraintEvidence $evidence) {}

    public function inspect(string $query, array $structure, array $snapshots, array $packed, bool $comparePacking = false, bool $recoveryCoverage = false,
        bool $visionV1Matching = false, array $typedEvidence = [], array $typedBlocks = [], bool $adaptive = false): array
    {
        $conditions = array_filter($this->evidence->conditions($structure, semantic: true),
            fn ($condition) => ! str_contains($condition['mode'], 'preferred'));
        $primary = array_keys(array_filter($conditions, fn ($condition) => $condition['weight'] === 'primary'));
        if ($primary === [] && $conditions !== []) {
            $background = array_filter($conditions, fn ($condition) => $condition['kind'] === 'background_color');
            $primary = [array_key_first($background ?: $conditions)];
        }
        $coverage = $adaptive ? 'complete' : ($recoveryCoverage ? AssistantQueryCoverage::inspect($query, $structure)
            : ($this->coversQuery($query, $structure) ? 'complete' : 'unresolved_query_terms'));
        $excerpts = [];
        foreach ($packed as $fact) {
            $excerpts[$fact['source_ref']][$fact['fact_ref']] = $fact['value'];
        }

        $decisions = [];
        foreach ($snapshots as $source => $snapshot) {
            $full = $this->evaluate($snapshot, $conditions, $primary, $coverage, visionV1Matching: $visionV1Matching,
                typedEvidence: $typedEvidence[$source] ?? null, typedBlocks: $typedBlocks);
            $packedDecision = $comparePacking
                ? $this->evaluate($snapshot, $conditions, $primary, $coverage, $excerpts[$source] ?? [], $visionV1Matching)
                : null;
            $losses = [];
            foreach ($full['conditions'] as $key => $condition) {
                $packedState = $packedDecision['conditions'][$key]['state'] ?? $condition['state'];
                if ($packedState !== $condition['state']) {
                    $losses[$key] = ['canonical' => $condition['state'], 'packed' => $packedState];
                }
            }
            $decisions[$source] = [...$full, 'revision' => $snapshot['revision'],
                'packed_state' => $packedDecision['state'] ?? null, 'packing_losses' => $losses];
        }

        return $decisions;
    }

    public function select(array $selections, array $decisions, int $limit, bool $packed = false): array
    {
        $eligible = [];
        foreach ($selections as $selection) {
            $source = $selection['source_ref'];
            $decision = $decisions[$source] ?? [];
            $state = $decision[$packed ? 'packed_state' : 'state'] ?? null;
            if (in_array($state, ['supported', 'partial'], true)) {
                $eligible[] = [...$selection, 'match' => $state,
                    'fact_ref' => ($packed ? null : $decision['citation']) ?? $selection['fact_ref']];
            }
        }

        return array_slice($eligible, 0, $limit);
    }

    /** Keep original source references and rank within each qualification group. */
    public function admitted(array $decisions, ?array $display = null): array
    {
        $groups = ['supported' => [], 'partial' => []];
        foreach ($decisions as $source => $decision) {
            $state = $decision['state'];
            $citation = $decision['citation'];
            if (isset($groups[$state]) && $citation !== null && ! in_array($citation, ['f7', 'f8'], true)
                && ($display === null || isset($display[$source]['facts'][$citation]))) {
                $groups[$state][$source] = ['source_ref' => $source, 'fact_ref' => $citation, 'match' => $state];
            }
        }

        return $groups['supported'] + $groups['partial'];
    }

    public static function eligibleForPolicy(array $selections, string $policy): array
    {
        return $policy === 'strict' ? array_filter($selections, fn ($selection) => $selection['match'] === 'supported') : $selections;
    }

    public static function output(array $selections, string $policy, int $limit): array
    {
        return array_slice(array_values(self::eligibleForPolicy($selections, $policy)), 0, min($limit, 5));
    }

    public static function groups(array $selections, array $decisions): array
    {
        $groups = ['supported' => [], 'partial' => []];
        foreach ($selections as $selection) {
            $source = $selection['source_ref'];
            $group = $selection['match'];
            $unverified = $group === 'partial' ? array_filter($decisions[$source]['conditions'],
                fn ($condition) => $condition['state'] === 'unknown') : [];
            $groups[$group][] = ['source_ref' => $source, 'unverified' => array_map(
                fn ($key, $condition) => ['condition_ref' => $key, 'kind' => $condition['kind'], 'reason' => $condition['reason']],
                array_keys($unverified), $unverified)];
        }

        return $groups;
    }

    public function emptyStatus(array $decisions, bool $packed = false): string
    {
        return $decisions === [] || in_array('unknown', array_column($decisions, $packed ? 'packed_state' : 'state'), true)
            ? 'insufficient_evidence' : 'no_confirmed_matches';
    }

    private function evaluate(array $snapshot, array $conditions, array $primary, string $coverage, ?array $excerpts = null,
        bool $visionV1Matching = false, ?AssistantTypedVisualEvidence $typedEvidence = null, array $typedBlocks = []): array
    {
        $checks = $this->evidence->evaluateFacts($snapshot, $conditions, $excerpts, $visionV1Matching);
        if ($typedEvidence !== null) {
            foreach ($checks as $key => $check) {
                $checks[$key] = $typedEvidence->compare($conditions[$key], $check, $typedBlocks);
            }
        }
        foreach ($checks as $key => &$check) {
            $check['kind'] = $conditions[$key]['kind'];
            $check['mode'] = $conditions[$key]['mode'];
            $check['state'] = match ($check['state']) {
                AssistantConstraintEvidence::UNKNOWN => 'unknown',
                'confirmed' => 'supported',
                default => $check['state'],
            };
        }
        unset($check);

        return self::fromChecks($checks, $primary, $coverage);
    }

    public static function fromChecks(array $checks, array $primary, string $coverage): array
    {
        $grounded = $coverage === 'complete';
        $states = array_column($checks, 'state');
        $main = array_intersect_key($checks, array_fill_keys($primary, true));
        $mainStates = array_column($main, 'state');
        $mainState = match (true) {
            in_array('irrelevant', $mainStates, true) => 'irrelevant',
            in_array('contradicted', $mainStates, true) => 'contradicted',
            $mainStates === [] || array_diff($mainStates, ['supported']) !== [] => 'unknown',
            default => 'supported',
        };
        $unsupportedRelation = array_any($checks, fn ($check) => $check['kind'] === 'relation'
            && $check['reason'] === 'unsupported_binding');
        $state = match (true) {
            ! $grounded || $primary === [] => 'unknown',
            in_array('contradicted', $states, true) => 'contradicted',
            $mainState === 'irrelevant' => 'irrelevant',
            $mainState === 'unknown' || $unsupportedRelation => 'unknown',
            in_array('unknown', $states, true) => 'partial',
            default => 'supported',
        };
        $refs = [];
        foreach ($checks as $check) {
            if ($check['state'] === 'supported') {
                array_push($refs, ...array_column($check['evidence'], 'fact_ref'));
            }
        }

        return [
            'state' => $state, 'primary_state' => $grounded ? $mainState : 'unknown', 'primary' => $primary,
            'conditions' => $checks,
            'reason' => match (true) {
                ! $grounded => $coverage,
                $primary === [] => 'missing_target',
                $state === 'unknown' && $unsupportedRelation => 'unsupported_relation',
                $state === 'unknown' => 'target_unverified',
                $state === 'partial' => 'condition_unverified',
                $state === 'contradicted' => 'explicit_contradiction',
                $state === 'irrelevant' => 'different_depicted_subject',
                default => 'required_evidence_confirmed',
            },
            'citation' => in_array('f3', $refs, true) ? 'f3' : ($refs[0] ?? null),
        ];
    }

    private function coversQuery(string $query, array $structure): bool
    {
        if ($structure['ambiguities'] !== []) {
            return false;
        }
        $spans = [];
        foreach ($structure['objects'] as $object) {
            array_push($spans, $object['name'], $object['count']['text'] ?? '', $object['cue'] ?? '');
        }
        foreach ($structure['conditions'] as $condition) {
            array_push($spans, $condition['text'], $condition['cue'] ?? '');
            if ($condition['kind'] === 'background_color') {
                array_push($spans, 'background', 'backdrop', 'фон', 'фоне');
            }
        }
        // Generic request words carry no visual constraint. Quantifiers, negation and media terms stay significant.
        $generic = 'find show search look for me want i would like to see can you please an a the of with and on in at is are '
            .'image images picture pictures найди найдите покажи покажите подбери ищу хочу увидеть мне нужен нужна нужно нужны пожалуйста '
            .'просто изображение изображения изображений картинку картинки картинок с на в и';
        $remaining = ' '.AssistantConstraintTerms::normalize($query).' ';
        usort($spans, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($spans as $span) {
            $span = AssistantConstraintTerms::normalize($span);
            if ($span !== '') {
                $remaining = preg_replace('~(?<!\S)'.preg_quote($span, '~').'(?!\S)~u', ' ', $remaining);
            }
        }

        return array_diff(explode(' ', trim($remaining)), ['', ...explode(' ', $generic)]) === [];
    }
}
