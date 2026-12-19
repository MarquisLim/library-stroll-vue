<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use App\Services\AiService\AssistantQueryCoverage;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantRagContext;
use Closure;

final class AssistantAttributeRetrieval
{
    private const MAX_CANDIDATES = 50;

    private const BUDGET_MS = 600;

    private const BASELINE_PREFIX = 6;

    private const RESERVED_SLOTS = 4;

    public function __construct(
        private MetadataLexicalSearch $metadata,
        private AssistantRagContext $context,
        private AssistantSemanticQualification $qualification,
        private ReciprocalRankFusion $fusion,
    ) {}

    public function rank(string $query, ?array $structure, Closure $visible, int $limit, array $excludedIds = [], bool $fullSummary = false,
        bool $adaptive = false): array
    {
        $started = hrtime(true);
        $deadline = $started + self::BUDGET_MS * 1_000_000;
        $limit = min(max($limit, 1), self::MAX_CANDIDATES);
        $stats = ['documents' => 0, 'current_vision' => 0, 'states' => [], 'evidence' => $fullSummary ? AssistantCanonicalEvidence::SUMMARY : 'short', 'evidence_bytes' => 0, 'load_ms' => null,
            'score_ms' => null, 'visibility_ms' => null, 'budget_ms' => self::BUDGET_MS, 'fallback' => null];
        $validated = $structure === null || $adaptive ? $structure : AssistantQueryStructure::decode(json_encode($structure, JSON_THROW_ON_ERROR), $query);
        $coverage = $validated === null ? 'structure_unavailable' : ($adaptive ? 'complete' : AssistantQueryCoverage::inspect($query, $validated));
        if ($coverage !== 'complete' || ($validated['objects'] === [] && $validated['conditions'] === [])) {
            return [[], [...$stats, 'fallback' => $coverage === 'complete' ? 'no_visual_target' : $coverage]];
        }

        $scope = Artwork::publiclyVisible()->where('type', 'image')->whereHas('aiMetadata',
            fn ($builder) => $builder->where('status', ArtworkAiMetadata::STATUS_INDEXED)->whereNotNull('vision_model'));
        $loading = hrtime(true);
        $stats['load_ms'] = 0.0;
        $stats['score_ms'] = 0.0;
        $supported = [];
        $excluded = array_fill_keys($excludedIds, true);
        foreach ($this->metadata->batches($scope) as $works) {
            $stats['load_ms'] += AssistantSearchDiagnostics::ms($loading);
            $stats['documents'] += $works->count();
            $scoring = hrtime(true);
            foreach ($works->chunk(32) as $batch) {
                if (hrtime(true) >= $deadline) {
                    return [[], [...$stats, 'fallback' => 'time_budget', 'score_ms' => $stats['score_ms'] + AssistantSearchDiagnostics::ms($scoring)]];
                }
                $snapshots = $batch->mapWithKeys(fn (Artwork $work) => [$work->id => $this->snapshot($work, $fullSummary)])
                    ->filter(fn ($snapshot) => $snapshot['vision'])->all();
                $stats['current_vision'] += count($snapshots);
                foreach ($snapshots as $snapshot) {
                    foreach ($snapshot['facts'] as $fact) {
                        $stats['evidence_bytes'] += isset($fact['units']) ? array_sum(array_map(strlen(...), $fact['units'])) : strlen($fact['value']);
                    }
                }
                $decisions = $this->qualification->inspect($query, $validated, $snapshots, [], recoveryCoverage: true, adaptive: $adaptive);
                foreach ($decisions as $id => $decision) {
                    $state = $decision['state'];
                    $stats['states'][$state] = ($stats['states'][$state] ?? 0) + 1;
                    if ($state === 'supported' && $decision['citation'] !== null && ! isset($excluded[$id])) {
                        $summary = count(array_filter($decision['conditions'], fn ($condition) => in_array('f3', array_column($condition['evidence'], 'fact_ref'), true)));
                        $supported[$id] = ['summary' => $summary, 'snapshot' => $snapshots[$id]];
                    }
                }
            }
            // Only these candidates can reach the final visibility check.
            if (count($supported) > 2 * $limit) {
                $supported = $this->bestCandidates($supported, $limit);
            }
            $stats['score_ms'] += AssistantSearchDiagnostics::ms($scoring);
            $loading = hrtime(true);
            if ($loading >= $deadline) {
                return [[], [...$stats, 'fallback' => 'time_budget']];
            }
        }
        if (hrtime(true) >= $deadline) {
            return [[], [...$stats, 'fallback' => 'time_budget']];
        }
        if ($supported === []) {
            return [[], $stats];
        }

        // Prefer a direct visual description to an isolated list term when both are supported.
        $supported = $this->bestCandidates($supported, $limit);
        $verify = hrtime(true);
        $visibleWorks = $visible(collect(array_keys($supported)));
        $ids = [];
        foreach ($visibleWorks as $work) {
            if ($this->snapshot($work, $fullSummary) === $supported[$work->id]['snapshot']) {
                $ids[] = $work->id;
            }
            if (count($ids) === $limit) {
                break;
            }
        }
        $stats['visibility_ms'] = AssistantSearchDiagnostics::ms($verify);

        return hrtime(true) >= $deadline ? [[], [...$stats, 'fallback' => 'time_budget']] : [$ids, $stats];
    }

    private function bestCandidates(array $supported, int $limit): array
    {
        uksort($supported, fn ($left, $right) => ($supported[$right]['summary'] <=> $supported[$left]['summary']) ?: ($left <=> $right));

        return array_slice($supported, 0, 2 * $limit, true);
    }

    private function snapshot(Artwork $work, bool $fullSummary): array
    {
        $display = $this->context->visualSnapshot($work);

        return $fullSummary ? AssistantCanonicalEvidence::snapshot($work, $display, AssistantCanonicalEvidence::SUMMARY) : $display;
    }

    /** Fuse the Hybrid output and Attributes as two lists, preserving Hybrid order on ties. */
    public function merge(array $baseline, array $attribute, int $limit, string $mode): array
    {
        if ($mode !== 'rrf') {
            return $this->reserve($baseline, $attribute, $limit);
        }

        return array_column($this->fusion->fuse([
            array_values(array_unique($baseline)), array_values(array_unique($attribute)),
        ], k: (int) config('ai.search.rrf_k'), limit: $limit), 'id');
    }

    /** Keep the baseline prefix and give at most four places to newly eligible sources. */
    public function reserve(array $baseline, array $attribute, int $limit): array
    {
        $baseline = array_values(array_unique($baseline));
        $attribute = array_values(array_unique($attribute));
        $protected = self::BASELINE_PREFIX + self::RESERVED_SLOTS;
        $added = array_slice(array_values(array_diff($attribute, array_slice($baseline, 0, $protected))), 0, self::RESERVED_SLOTS);

        return array_slice(array_values(array_unique([
            ...array_slice($baseline, 0, self::BASELINE_PREFIX), ...$added, ...array_slice($baseline, self::BASELINE_PREFIX),
        ])), 0, $limit);
    }
}
