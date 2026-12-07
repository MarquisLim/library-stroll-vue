<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantAdaptiveUnderstanding;

final class AssistantAdaptiveEvidence
{
    private const KINDS = ['object', 'attribute', 'color', 'relation'];

    public function __construct(private AssistantAdaptiveUnderstanding $service) {}

    /** One check can complete a candidate from the existing qualification window. */
    public function inspect(string $query, array $structure, array $snapshots, array $decisions, ?AssistantSearchExplanation $execution): array
    {
        $started = hrtime(true);
        $trace = AssistantSearchDiagnostics::current();
        if (AssistantAdaptiveUnderstanding::hasExclusion($query)
            || in_array('supported', array_column($decisions, 'state'), true)) {
            $trace?->stage('adaptive_evidence_gate', $started, 0, ['reason' => 'excluded_query_or_full_match']);

            return $decisions;
        }
        $oneGap = 0;
        foreach ($decisions as $source => $decision) {
            $fact = $snapshots[$source]['facts']['f3'] ?? null;
            $pending = array_filter($decision['conditions'], fn ($condition) => $condition['state'] !== 'supported');
            if ($fact === null || count($pending) !== 1) {
                continue;
            }
            $key = array_key_first($pending);
            $gap = $pending[$key];
            if ($gap['state'] !== 'unknown' || $gap['mode'] !== 'required' || ! in_array($gap['kind'], self::KINDS, true)
                || ! in_array($gap['reason'], ['no_explicit_evidence', 'unsupported_binding'], true)) {
                continue;
            }
            $oneGap++;
            [$type, $position] = explode(':', $key, 2);
            $condition = $type === 'object' ? null : $structure['conditions'][(int) $position - 1];
            $target = $structure['objects'][($condition['target'] ?? (int) $position) - 1];
            $other = isset($condition['other']) ? $structure['objects'][$condition['other'] - 1] : null;
            $anchor = self::anchor($target, $condition, $other);
            foreach ($fact['units'] as $unit) {
                if (strlen($unit) > 370 || ! $anchor($unit) || ! self::positiveAssertion($unit)) {
                    continue;
                }

                $trace?->stage('adaptive_evidence_gate', $started, $oneGap, ['reason' => 'anchored_fact', 'kind' => $gap['kind']]);
                $patch = $this->check($query, $gap['kind'], $target, $condition, $other, $unit, $anchor, $fact, $execution);
                if ($patch !== null) {
                    $decision['conditions'][$key] = [...$gap, ...$patch];
                    $decisions[$source] = AssistantSemanticQualification::fromChecks($decision['conditions'], $decision['primary'], 'complete') + $decision;
                }

                return $decisions;
            }
        }
        $trace?->stage('adaptive_evidence_gate', $started, $oneGap, ['reason' => $oneGap ? 'no_anchored_fact' : 'no_single_positive_gap']);

        return $decisions;
    }

    private static function anchor(array $target, ?array $condition, ?array $other): \Closure
    {
        $subject = AssistantConstraintTerms::openObjects($target['name'], $target['concept'] ?? null);
        if ($other !== null) {
            $second = AssistantConstraintTerms::openObjects($other['name'], $other['concept'] ?? null);
            $links = AssistantConstraintTerms::forms('relation', $condition['text'])
                ?: AssistantConstraintTerms::forms('relation', $condition['concept'] ?? '');

            return static function (string $text) use ($subject, $second, $links): bool {
                // Use the same argument order in both the source and returned quote.
                return $links !== [] && $subject !== [] && $second !== [] && (bool) preg_match(
                    '~\b'.AssistantConstraintTerms::pattern($subject).'\b.{1,110}\b'.AssistantConstraintTerms::pattern($links)
                    .'\b.{1,80}\b'.AssistantConstraintTerms::pattern($second).'\b~u', $text
                );
            };
        }
        $anchors = [$subject];
        if ($condition !== null) {
            $concept = AssistantConstraintTerms::normalize($condition['concept'] ?? $condition['text']);
            foreach (explode(' ', $concept) as $word) {
                $anchors[] = $word === '' ? [] : [$word, $word.'s', $word.'es', $word.'ed'];
            }
        }

        return static fn (string $text) => array_all($anchors, fn ($terms) => $terms !== []
            && (bool) preg_match('~\b'.AssistantConstraintTerms::pattern($terms).'\b~u', $text));
    }

    private static function positiveAssertion(string $text): bool
    {
        return ! AssistantAdaptiveUnderstanding::hasExclusion($text)
            && ! preg_match('~\b(?:possibly|perhaps|maybe|suggests?|seems?|appears?|unclear|likely|возможно|вероятно|предположительно)\b~iu', $text);
    }

    private function check(string $query, string $kind, array $target, ?array $condition, ?array $other, string $unit,
        \Closure $anchor, array $fact, ?AssistantSearchExplanation $execution): ?array
    {
        $started = hrtime(true);
        [$wire, $calls] = $this->service->verify([
            'query' => mb_strcut($query, 0, 240, 'UTF-8'),
            'kind' => $kind,
            'target' => $target['name'],
            'condition' => $condition['text'] ?? $target['name'],
            'other' => $other['name'] ?? null,
            'fact' => $unit,
        ]);
        $quote = $wire['quote'] ?? null;
        $accepted = ($wire['state'] ?? null) === 'supported' && is_string($quote) && $quote !== ''
            && str_contains($unit, $quote) && $anchor($quote);
        $state = $accepted ? 'supported' : 'unknown';
        $execution?->adaptiveEvidence($calls, $state, AssistantSearchDiagnostics::ms($started));
        AssistantSearchDiagnostics::current()?->stage('adaptive_metadata_check', $started, $calls, ['state' => $state, 'kind' => $kind]);

        return $accepted ? ['state' => $state, 'reason' => 'adaptive_exact_excerpt',
            'evidence' => [['fact_ref' => 'f3', 'origin' => $fact['origin'], 'fact_sha256' => AssistantCanonicalEvidence::factHash($fact)]]] : null;
    }
}
