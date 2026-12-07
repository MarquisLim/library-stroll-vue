<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantAdaptiveUnderstanding;

final class AssistantAdaptiveEvidence
{
    public function __construct(private AssistantAdaptiveUnderstanding $service) {}

    /** At most one scoped positive-attribute check, against a pinned canonical fact. */
    public function inspect(string $query, array $structure, array $snapshots, array $decisions, ?AssistantSearchExplanation $execution): array
    {
        if (AssistantAdaptiveUnderstanding::hasExclusion($query)
            || in_array('supported', array_column($decisions, 'state'), true)) {
            return $decisions;
        }
        foreach (array_slice($decisions, 0, 6, preserve_keys: true) as $source => $decision) {
            $fact = $snapshots[$source]['facts']['f3'] ?? null;
            if ($decision['state'] !== 'partial' || $fact === null) {
                continue;
            }
            foreach ($structure['conditions'] as $index => $condition) {
                $key = 'condition:'.($index + 1);
                if ($condition['kind'] !== 'attribute' || ($condition['mode'] ?? 'required') !== 'required'
                    || ($decision['conditions'][$key]['state'] ?? null) !== 'unknown'
                    || ($decision['conditions']['object:'.$condition['target']]['state'] ?? null) !== 'supported') {
                    continue;
                }
                $target = $structure['objects'][$condition['target'] - 1];
                $terms = AssistantConstraintTerms::semanticObjects($target['name']);
                if (count($terms) < 2 && isset($target['concept'])) {
                    $terms = array_values(array_unique([...$terms, ...AssistantConstraintTerms::semanticObjects($target['concept'])]));
                }
                $pattern = '~\b'.AssistantConstraintTerms::pattern($terms).'\b~u';
                foreach ($fact['units'] as $unit) {
                    if (preg_match($pattern, $unit) && strlen($unit) <= 370) {
                        return $this->check($query, $source, $key, $target['name'], $condition['text'],
                            $condition['concept'] ?? $condition['text'], $unit, $pattern, $fact, $decisions, $execution);
                    }
                }
            }
        }

        return $decisions;
    }

    private function check(string $query, string $source, string $condition, string $target, string $trait, string $concept, string $unit,
        string $pattern, array $fact, array $decisions, ?AssistantSearchExplanation $execution): array
    {
        $started = hrtime(true);
        [$wire, $calls] = $this->service->verify(['query' => mb_strcut($query, 240, 'UTF-8'),
            'target' => $target, 'condition' => $trait, 'fact' => $unit]);
        $quote = $wire['quote'] ?? null;
        $state = $wire['state'] ?? null;
        $accepted = false;
        if (in_array($state, ['supported', 'contradicted'], true) && is_string($quote) && $quote !== ''
            && str_contains($unit, $quote) && preg_match($pattern, $quote)) {
            $normalized = AssistantConstraintTerms::normalize($quote);
            $traitWords = explode(' ', AssistantConstraintTerms::normalize($concept));
            $matchingWords = array_filter($traitWords, fn ($word) => preg_match(
                '~\b'.preg_quote($word, '~').'(?:s|es|ed)?\b~u', $normalized
            ));
            $accepted = $traitWords !== [''] && $matchingWords === $traitWords
                && AssistantAdaptiveUnderstanding::hasExclusion($quote) === ($state === 'contradicted');
        }
        $execution?->adaptiveEvidence($calls, $accepted ? $state : 'unknown', AssistantSearchDiagnostics::ms($started));
        AssistantSearchDiagnostics::current()?->stage('adaptive_metadata_check', $started, $calls,
            ['state' => $accepted ? $state : 'unknown', 'condition_ref' => $condition]);
        if ($accepted) {
            $row = $decisions[$source];
            $row['conditions'][$condition] = [...$row['conditions'][$condition], 'state' => $state, 'reason' => 'adaptive_exact_excerpt',
                'evidence' => [['fact_ref' => 'f3', 'origin' => $fact['origin'], 'fact_sha256' => AssistantCanonicalEvidence::factHash($fact)]]];
            $decisions[$source] = AssistantSemanticQualification::fromChecks($row['conditions'], $row['primary'], 'complete') + $row;
        }

        return $decisions;
    }
}
