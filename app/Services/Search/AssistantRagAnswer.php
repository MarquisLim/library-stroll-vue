<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantAdaptiveUnderstanding;
use App\Services\AiService\AssistantAnswerComposer;
use App\Services\AiService\AssistantQueryUnderstanding;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantRagContext;
use App\Services\AiService\AssistantRagEvidence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AssistantRagAnswer
{
    public function __construct(
        private AssistantArtworkSearch $search,
        private AssistantRagContext $context,
        private AssistantAnswerComposer $composer,
        private AssistantSavedSources $saved,
        private AssistantPreviousDates $dates,
        private AssistantSemanticQualification $qualification,
        private AssistantQueryUnderstanding $understanding,
        private ?string $packing = null,
        private ?string $composition = null,
        private ?int $sourceWindow = null,
    ) {}

    public function search(string $query, int $limit, User $user, ?array $structure = null, array $excludedIds = [],
        bool $structureAttempted = false, ?AssistantSearchExplanation $execution = null): array
    {
        $baselineStructure = $structure;
        $parseFailure = null;
        $options = $execution?->options ?? new AssistantProfileOptions;
        $adaptivePlan = null;
        if ($execution?->options->openSemantics) {
            $adaptivePlan = $this->openPlan($query, $execution);
            $structure = $adaptivePlan['structure'];
            $structureAttempted = true;
        }
        $fusion = $options->attributeFusion;
        $attribute = $fusion !== null
            && ($this->composition ?? AssistantAnswerComposer::SELECTION) === AssistantAnswerComposer::SELECTION
            && ($this->packing ?? AssistantRagContext::COMPACT) === AssistantRagContext::COMPACT
            && config('ai.assistant_rag_selection_enabled') && config('ai.assistant_rag_semantic_qualification_enabled')
            && in_array(config('ai.assistant_rag_preselection'), [AssistantSemanticQualification::PRESELECT_COMPOSER,
                AssistantSemanticQualification::PRESELECT_RANKED], true);
        if ($attribute && $adaptivePlan === null) {
            [$structure, $parseFailure] = $this->structure($query, $structure, $structureAttempted, $execution);
            $structureAttempted = true;
            if ($parseFailure === 'structure_ambiguous_query') {
                return $this->semanticEmpty('clarification_required', $parseFailure) + ['retrieval_skipped' => true];
            }
        }
        $candidates = $this->search->retrieve($query, $user, withMetadata: true, structure: $baselineStructure,
            excludedIds: $excludedIds, execution: $execution);
        if ($options->search === 'dense' && $execution?->denseUnavailable()) {
            return $this->semanticEmpty('qualification_unavailable', 'dense_unavailable');
        }
        $canonical = $adaptivePlan['canonical'] ?? null;
        if ($canonical !== null && $options->search !== 'lexical' && ! $execution?->denseUnavailable()
            && AssistantConstraintTerms::normalize(AssistantQueryRules::content($query)) !== AssistantConstraintTerms::normalize($canonical)) {
            $candidates = $this->search->normalized($canonical, $candidates, $user, $excludedIds, $execution);
        }
        if ($attribute && ($adaptivePlan === null || $structure !== null)) {
            $candidates = $this->search->augment($query, $structure, $candidates, $user, $excludedIds, $fusion, $execution);
        }
        $execution?->candidates($candidates->count());
        if ($adaptivePlan !== null && $structure === null) {
            $trace = AssistantSearchDiagnostics::current();
            $trace?->retainMetadata($candidates);
            if (! AssistantAdaptiveUnderstanding::hasExclusion($query) && $options->search !== 'lexical'
                && ! $execution?->denseUnavailable() && $candidates->isNotEmpty()) {
                $suggestions = $candidates->take(min($limit, 3))->mapWithKeys(fn (Artwork $work, $index) => ['s'.($index + 1) => $work]);

                return $this->result('search_fallback', [], $suggestions, [], []) + ['adaptive_unverified' => true];
            }

            $status = in_array($adaptivePlan['issue'], ['timeout', 'service_unavailable'], true)
                ? 'query_processing_unavailable' : 'query_processing_failed';

            return $this->semanticEmpty($status, 'structure_'.$adaptivePlan['issue']);
        }

        return $this->compose($query, $limit, $user, $candidates, structure: $structure, structureAttempted: $structureAttempted,
            parseFailure: $parseFailure, execution: $execution);
    }

    private function openPlan(string $query, AssistantSearchExplanation $execution): array
    {
        $started = hrtime(true);
        $options = $execution->options;
        $plan = app(AssistantAdaptiveUnderstanding::class)->plan($query,
            $options->auto || $options->naturalMode !== 'deterministic', precise: $options->auto);
        $execution->adaptivePlan($plan, AssistantSearchDiagnostics::ms($started));
        $execution->parsed($plan['structure'], $plan['method']);
        AssistantSearchDiagnostics::current()?->queryUnderstanding($query, ['method' => $plan['method'],
            'validation' => $plan['structure'] === null ? 'rejected' : 'valid', 'structure' => $plan['structure'], 'llm_calls' => $plan['calls'],
            'fallback_reason' => $plan['issue'], 'attempts' => $plan['attempts'],
            'canonical' => AssistantSearchDiagnostics::publicText($plan['canonical'], 160)], $started);

        return $plan;
    }

    public function previous(string $query, int $limit, User $user, array $scope): array
    {
        $trace = AssistantSearchDiagnostics::current();
        $started = $trace ? hrtime(true) : 0;
        $entries = $this->saved->resolve($scope, $user);
        $trace?->stage('previous_sources', $started, count($entries), ['reference_count' => count($scope)]);
        if ($entries === []) {
            return ['status' => 'clarification_required', 'answer' => [], 'sources' => [], 'references' => [], 'scope' => []];
        }

        $candidates = collect(array_column($entries, 'artwork'))->unique('id')->values();
        $evidence = collect($this->dates->evidence($query, $entries))->groupBy('reference.artwork_id');
        if ($evidence->isNotEmpty()) {
            // When the question has a supported period constraint, only matches enter composition.
            if ($trace) {
                foreach ($candidates->pluck('id')->diff($evidence->keys()) as $id) {
                    $trace->exclude($id, 'outside_previous_date_scope');
                }
            }
            $candidates = $candidates->filter(fn (Artwork $work) => $evidence->has($work->id))->values();
        }

        return $this->compose($query, $limit, $user, $candidates, array_column($entries, 'reference'), $evidence);
    }

    public function namedQuery(string $query, User $user): ?array
    {
        $text = AssistantQueryRules::content($query);
        $visual = null;
        if (preg_match('~\A(?:titled\s+|с названием\s+)?[«“"](?<title>[^»”"]{1,160})[»”"](?:[,\s]+(?<visual>.+))?\z~iu', $text, $match)) {
            $text = $match['title'];
            $visual = $match['visual'] ?? null;
        } elseif (mb_strlen($text) > 160 || AssistantQueryRules::parse($query) !== null) {
            return null;
        }
        $structure = $visual === null ? null : AssistantQueryRules::parse($visual);
        if ($text === '' || ($visual !== null && $structure === null)) {
            return null;
        }
        $started = hrtime(true);
        $works = $this->search->exactTitle($text, $user);

        return $works->isEmpty() ? null : compact('works', 'visual', 'structure', 'started');
    }

    public function title(array $named, int $limit, User $user, AssistantSearchExplanation $execution, bool $recordBranch = true): array
    {
        ['works' => $works, 'visual' => $visual, 'structure' => $structure, 'started' => $started] = $named;
        $trace = AssistantSearchDiagnostics::current();
        if ($recordBranch) {
            $execution->branch('exact_title', $started);
            $execution->candidates($works->count());
            $trace?->stage('exact_title', $started, $works->count());
        }
        if ($visual !== null) {
            $execution->parsed($structure, 'rules');

            return $this->compose($visual, $limit, $user, $works, structure: $structure, structureAttempted: true, execution: $execution);
        }
        $refs = $answers = $claims = [];
        $cards = $works->take(min($limit, 5))->mapWithKeys(fn (Artwork $work, int $i) => ['s'.($i + 1) => $work]);
        foreach ($cards as $source => $work) {
            $snapshot = $this->context->snapshot($work);
            $reference = AssistantSavedSources::reference($work, $snapshot, 'f1', 'supported', verifySnapshot: true);
            $refs[] = $reference;
            $answers[] = ['source_ref' => $source, 'fact_ref' => 'f1', 'match' => 'supported',
                'text' => $this->context->render('f1', $snapshot['facts']['f1']['value'], 'supported', $work->title)];
            $claims[] = ['kind' => 'title', 'values' => [], 'sources' => [$source], 'refs' => [$reference]];
        }

        return $this->result('ok', $answers, $cards, $refs, []) + ['natural_claims' => $claims];
    }

    public function catalog(array $filter, int $limit, User $user, array $excluded, AssistantSearchExplanation $execution): array
    {
        $started = hrtime(true);
        $candidate = app(AssistantCatalogSearch::class)->candidates($filter, $user, $excluded);
        $works = $candidate['works'];
        $execution->branch('catalog', $started, method: $filter['kind']);
        $execution->candidates($works->count());
        AssistantSearchDiagnostics::current()?->stage('catalog', $started, $works->count(), ['field' => $filter['kind']]);
        if ($works->isEmpty()) {
            return $this->result($candidate['ambiguous'] ? 'clarification_required' : 'no_results',
                [], collect(), [], [], keepEmptyStatus: true) + ['catalog_ambiguous' => $candidate['ambiguous']];
        }
        if ($filter['visual'] === '') {
            $result = $this->title(['works' => $works, 'visual' => null, 'structure' => null, 'started' => $started],
                $limit, $user, $execution, recordBranch: false);
            if ($filter['kind'] !== 'title') {
                unset($result['natural_claims']); // A title identifies the cited card. It is not the matching predicate.
            }
        } else {
            $parse = $this->openPlan($filter['visual'], $execution);
            if ($parse['structure'] === null) {
                $unavailable = in_array($parse['issue'], ['timeout', 'service_unavailable', 'transport_failure'], true);

                return $this->semanticEmpty($unavailable ? 'query_processing_unavailable' : 'query_processing_failed',
                    'structure_'.$parse['issue']);
            }
            $result = $this->compose($filter['visual'], $limit, $user, $works,
                structure: $parse['structure'], structureAttempted: true, execution: $execution);
        }
        $pin = fn (array $ref) => [...$ref, 'catalog' => $candidate['filter']];
        $result['references'] = array_map($pin, $result['references']);
        $result['scope'] = array_map($pin, $result['scope']);
        foreach ($result['natural_claims'] ?? [] as $index => $claim) {
            $result['natural_claims'][$index]['refs'] = array_map($pin, $claim['refs']);
        }

        return $this->fitCatalogReferences($result) + ['catalog_identity' => $candidate['filter']['value']];
    }

    private function fitCatalogReferences(array $result): array
    {
        $budget = (int) config('ai.assistant_history.max_reference_bytes');
        $references = $result['references'];
        while (strlen(json_encode($references, JSON_THROW_ON_ERROR)) > $budget && $references !== []) {
            array_pop($references);
        }
        if ($references === $result['references']) {
            return $result;
        }
        $ids = array_column($references, 'artwork_id');
        $sources = array_values(array_filter($result['sources'], fn ($source) => in_array($source['artwork_id'], $ids, true)));
        $kept = array_column($sources, 'source_ref');
        AssistantSearchDiagnostics::current()?->stage('catalog_reference_budget', hrtime(true), count($kept));

        return [...$result, 'references' => $references, 'sources' => $sources,
            'answer' => array_values(array_filter($result['answer'], fn ($answer) => in_array($answer['source_ref'], $kept, true))),
            'scope' => array_values(array_filter($result['scope'], fn ($ref) => in_array($ref['artwork_id'], $ids, true))),
            'natural_claims' => array_values(array_filter($result['natural_claims'] ?? [],
                fn ($claim) => array_diff($claim['sources'], $kept) === [])),
        ];
    }

    public static function payload(array $result): array
    {
        return ['status' => $result['status'], 'answer' => $result['answer'], 'sources' => $result['sources'],
            ...array_intersect_key($result, ['result_groups' => true])];
    }

    private function compose(string $query, int $limit, User $user, Collection $candidates, ?array $scope = null, ?Collection $evidence = null,
        ?array $structure = null, bool $structureAttempted = false, ?string $parseFailure = null,
        ?AssistantSearchExplanation $execution = null): array
    {
        $trace = AssistantSearchDiagnostics::current();
        $packing = $trace ? hrtime(true) : 0;
        // Previous-source questions keep their established context and composer.
        $mode = $scope === null ? ($this->composition ?? match (true) {
            config('ai.assistant_rag_selection_enabled') => AssistantAnswerComposer::SELECTION,
            config('ai.assistant_rag_evidence_enabled') => AssistantAnswerComposer::EVIDENCE,
            default => AssistantAnswerComposer::LEGACY,
        }) : AssistantAnswerComposer::LEGACY;
        $improved = $mode !== AssistantAnswerComposer::LEGACY;
        $strategy = $evidence === null ? ($this->packing ?? match ($mode) {
            AssistantAnswerComposer::SELECTION => AssistantRagContext::COMPACT,
            AssistantAnswerComposer::EVIDENCE => AssistantRagContext::BALANCED,
            default => AssistantRagContext::LEGACY,
        }) : AssistantRagContext::LEGACY;
        $semantic = $mode === AssistantAnswerComposer::SELECTION && $strategy === AssistantRagContext::COMPACT
            && config('ai.assistant_rag_semantic_qualification_enabled');
        $profile = config('ai.assistant_rag_preselection');
        $preselect = $semantic && in_array($profile, [AssistantSemanticQualification::PRESELECT_COMPOSER,
            AssistantSemanticQualification::PRESELECT_RANKED], true);
        $configuredEvidence = config('ai.assistant_rag_full_evidence');
        $version = $preselect && AssistantCanonicalEvidence::version($configuredEvidence) ? $configuredEvidence : null;
        $visionV1Matching = $version === AssistantCanonicalEvidence::SUMMARY && config('ai.assistant_vision_v1_matching_enabled');
        $configuredPolicy = config('ai.assistant_rag_partial_policy');
        $policy = $preselect && in_array($configuredPolicy, ['strict', 'grouped'], true) ? $configuredPolicy : 'mixed';
        $qualificationSnapshots = [];
        $decisions = $admitted = $eligible = [];
        $initial = $candidates->mapWithKeys(fn (Artwork $artwork, int $index) => ['s'.($index + 1) => $artwork]);
        $refs = $initial->map(fn (Artwork $artwork) => $artwork->id);
        if ($evidence === null) {
            $input = $strategy === AssistantRagContext::COMPACT ? $candidates : $candidates->take($limit);
            $window = $this->sourceWindow ?? ($mode === AssistantAnswerComposer::SELECTION ? 10 : AssistantRagContext::SOURCE_LIMIT);
            if ($preselect) {
                $windowStarted = hrtime(true);
                $snapshots = $this->context->windowSnapshots($input, $strategy, $window);
                $trace?->stage('qualification_window', $windowStarted, count($snapshots));
                if ($snapshots !== [] && $parseFailure === null) {
                    [$structure, $parseFailure] = $this->structure($query, $structure, $structureAttempted, $execution);
                }
                if ($structure !== null && $snapshots !== []) {
                    $started = hrtime(true);
                    $adaptive = $execution?->options->openSemantics ?? false;
                    [$decisions, $qualificationSnapshots] = $this->qualify($query, $structure, $snapshots, $initial, $version, $visionV1Matching, $adaptive);
                    $admitted = $this->qualification->admitted($decisions, $version === null ? null : $snapshots);
                    if ($this->sourceWindow === null && $window === 10 && $input->count() > $window
                        && $policy === 'strict' && $profile === AssistantSemanticQualification::PRESELECT_RANKED
                        && $version === AssistantCanonicalEvidence::SUMMARY
                        && ($execution?->options ?? new AssistantProfileOptions)->usesGroundedVersion('1.1')
                        && ! in_array('supported', array_column($admitted, 'match'), true)) {
                        $expanding = hrtime(true);
                        $extra = $this->context->windowSnapshots($input, $strategy, 20, offset: $window);
                        [$extraDecisions, $extraSnapshots] = $this->qualify($query, $structure, $extra, $initial, $version, $visionV1Matching, $adaptive);
                        $snapshots += $extra;
                        $qualificationSnapshots += $extraSnapshots;
                        $decisions += $extraDecisions;
                        $admitted = $this->qualification->admitted($decisions, $snapshots);
                        $trace?->stage('qualification_window_expansion', $expanding, count($extra));
                    }
                    $trace?->stage('semantic_qualification', $started, count($decisions), ['admitted_count' => count($admitted)]);
                    if ($adaptive && ($execution->options->auto || $execution->options->naturalMode === 'planned')
                        && $version === AssistantCanonicalEvidence::SUMMARY
                        && (! $execution->options->auto || AssistantHeadwear::kind($query) === null)) {
                        $decisions = app(AssistantAdaptiveEvidence::class)->inspect($query, $structure, $qualificationSnapshots, $decisions, $execution);
                        $admitted = $this->qualification->admitted($decisions, $snapshots);
                    }
                    if ($adaptive && $policy === 'strict' && $admitted !== []
                        && ! in_array('supported', array_column($admitted, 'match'), true)
                        && ! AssistantAdaptiveUnderstanding::hasExclusion($query)) {
                        $policy = 'grouped';
                    }
                }
                $eligible = AssistantSemanticQualification::eligibleForPolicy($admitted, $policy);
                if ($decisions !== []) {
                    $execution?->qualified($decisions, $eligible, $version, $policy, $profile, $visionV1Matching);
                }
                $packing = $trace ? hrtime(true) : 0;
                $facts = $profile === AssistantSemanticQualification::PRESELECT_COMPOSER
                    ? $this->context->packCompact($query, array_replace($eligible, array_intersect_key($snapshots, $eligible)))
                    : [];
            } else {
                [$facts, $snapshots] = $this->context->prepare($query, $input, $strategy, $window);
            }
        } else {
            $snapshots = [];
            foreach ($initial->take(min($limit, AssistantRagContext::SOURCE_LIMIT)) as $source => $artwork) {
                $entries = $evidence->get($artwork->id, collect());
                $snapshots[$source] = [
                    'revision' => $entries->first()['reference']['revision_hash'] ?? null,
                    'facts' => $entries->mapWithKeys(fn ($entry) => [$entry['reference']['fact_ref'] => $entry['fact']])->all(),
                ];
            }
            $facts = $this->context->packFacts($query, $snapshots, savedFacts: true);
        }
        if ($trace) {
            $trace->retainMetadata($candidates);
            $sent = array_column($facts, 'source_ref');
            $trace->facts($facts, $refs, $snapshots, $strategy, $preselect && $facts === [] ? 0
                : AssistantRagContext::inputBytes($query, $facts, $strategy));
            $trace->data['rag']['composer_strategy'] = $preselect && $profile === AssistantSemanticQualification::PRESELECT_RANKED ? null : $mode;
            $trace->data['rag']['preselection_profile'] = $preselect ? $profile : null;
            if ($preselect) {
                $trace->data['rag']['evidence_version'] = $version;
                $trace->data['rag']['vision_v1_matching'] = $visionV1Matching;
                $trace->data['rag']['partial_policy'] = $policy;
            }
            $trace->stage('rag_pack', $packing, count(array_unique($sent)), [
                'input_count' => $initial->count(), 'snapshot_count' => count($snapshots), 'fact_count' => count($facts),
                'snapshot_fact_count' => array_sum(array_map(fn ($snapshot) => count($snapshot['facts']), $snapshots)),
            ]);
            foreach ($refs as $ref => $id) {
                $trace->candidate($id, ['retrieved' => true]);
                if (! isset($snapshots[$ref])) {
                    $trace->exclude($id, 'outside_rag_source_limit');
                } elseif (! $preselect && ! in_array($ref, $sent, true)) {
                    $trace->exclude($id, 'no_fact_packed');
                }
            }
        }
        if ($preselect && $snapshots !== [] && $parseFailure !== null) {
            return $this->parseFailure($parseFailure, $execution);
        }
        if ($preselect && $parseFailure !== null && $execution?->options->usesGroundedVersion('1.2')) {
            return $this->parseFailure($parseFailure, $execution);
        }
        if ($preselect && $eligible !== [] && $profile === AssistantSemanticQualification::PRESELECT_COMPOSER && $facts === []) {
            $trace?->qualifications($decisions, $initial, [], 'no_fact_packed', $policy);

            return $this->semanticEmpty('qualification_unavailable', 'no_packed_evidence');
        }
        if (! $preselect && $facts === []) {
            $trace?->ragEvidence($initial->isEmpty() ? 'no_candidates' : 'no_packed_evidence');
            if ($semantic && $initial->isEmpty()) {
                return $this->semanticEmpty('no_results', 'no_candidates');
            }
            if ($improved && $initial->isNotEmpty()) {
                $visible = $this->search->visible($candidates->pluck('id'), $user);
                if ($semantic) {
                    return $visible->isEmpty() ? $this->semanticEmpty('no_results', 'no_candidates')
                        : $this->semanticEmpty('insufficient_evidence', 'no_packed_evidence');
                }

                return $this->result($visible->isEmpty() ? 'no_results' : 'insufficient_evidence', [], collect(), [], [], keepEmptyStatus: true);
            }

            return $this->result('insufficient_evidence', [], $initial->take($limit), [], $scope ?? []);
        }

        $runComposer = ! $preselect || ($profile === AssistantSemanticQualification::PRESELECT_COMPOSER && $eligible !== []);
        $started = hrtime(true);
        $plan = match (true) {
            ! $runComposer => ['action' => $admitted === [] ? 'insufficient_evidence' : 'compose',
                'selections' => AssistantSemanticQualification::output($admitted, $policy, $limit)],
            $improved => $this->composer->compose($query, $facts, $strategy, $mode),
            default => $this->composer->compose($query, $facts, $strategy),
        };
        if ($preselect && ! $runComposer) {
            $trace?->stage('source_selection', $started, count($plan['selections']));
        }
        if ($improved && ! $semantic && ($plan['action'] ?? null) === 'compose') {
            if ($mode === AssistantAnswerComposer::SELECTION) {
                $plan['selections'] = array_map(fn ($selection) => $selection + ['match' => 'supported'], array_slice($plan['selections'], 0, $limit));
            }
            $plan['selections'] = AssistantRagEvidence::qualify($query, $plan['selections'], $facts, $snapshots);
        }
        if ($runComposer) {
            $trace?->stage('composer', $started, $plan === null ? null : count($plan['selections']));
            Log::debug('Assistant composition completed.', ['elapsed_ms' => (hrtime(true) - $started) / 1e6, 'valid_plan' => $plan !== null]);
        }
        if ($trace && $runComposer) {
            $trace->plan($plan, $refs);
            if ($plan === null) {
                $trace->error('composer', 'search_fallback');
                $trace->ragEvidence('composer_failed');
            } elseif ($plan['action'] === 'compose') {
                foreach (array_diff(array_unique($sent), array_column($plan['selections'], 'source_ref')) as $ref) {
                    $trace->exclude($refs[$ref], 'not_selected_by_composer');
                }
            }
        }
        if ($semantic) {
            if ($plan === null) {
                if ($preselect) {
                    $trace?->qualifications($decisions, $initial, [], 'composer_failed', $policy);
                }
                return $this->semanticEmpty('qualification_unavailable', 'composer_failed');
            }
            if ($preselect) {
                if ($runComposer) {
                    $selecting = hrtime(true);
                    $selected = array_fill_keys(array_column($plan['selections'], 'source_ref'), true);
                    $plan['selections'] = AssistantSemanticQualification::output(array_intersect_key($admitted, $selected), $policy, $limit);
                    $trace?->stage('source_selection', $selecting, count($plan['selections']));
                }
                $trace?->qualifications($decisions, $initial, array_column($plan['selections'], 'source_ref'), match (true) {
                    ! $runComposer => 'outside_ranked_limit',
                    $plan['action'] !== 'compose' => 'composer_abstained',
                    default => 'not_selected_by_composer',
                }, $policy);
            } else {
                [$structure, $parseFailure] = $this->structure($query, $structure, $structureAttempted, $execution);
                if ($structure === null) {
                    return $this->semanticEmpty('qualification_unavailable', $parseFailure);
                }
                $started = hrtime(true);
                $decisions = $this->qualification->inspect($query, $structure, $snapshots, $facts, comparePacking: $trace !== null,
                    recoveryCoverage: (bool) config('ai.assistant_query_recovery_enabled'));
                $plan['selections'] = $this->qualification->select($plan['selections'], $decisions, $limit);
                $trace?->qualifications($decisions, $initial, array_column($plan['selections'], 'source_ref'));
                $trace?->stage('semantic_qualification', $started, count($decisions));
            }
        }
        $checking = $trace ? hrtime(true) : 0;
        $current = $this->search->visible($candidates->pluck('id'), $user, withMetadata: true)->keyBy('id');
        if ($scope !== null) {
            $scope = array_column($this->saved->resolve($scope, $user, $current), 'reference');
            $current = $current->only(array_column($scope, 'artwork_id'));
        }
        $sources = $initial->map(fn (Artwork $artwork) => $current->get($artwork->id))->filter();
        if ($trace) {
            $trace->stage('rag_recheck', $checking, $sources->count(), ['input_count' => $initial->count()]);
            foreach ($refs->diff($sources->pluck('id')) as $id) {
                $trace->exclude($id, 'failed_rag_source_recheck');
            }
        }
        if ($semantic && $plan['selections'] === []) {
            if ($sources->isEmpty()) {
                return $this->semanticEmpty('no_results', 'no_candidates');
            }
            $visibleAdmitted = array_intersect_key($admitted, $sources->all());
            $visibleDecisions = array_intersect_key($decisions, $sources->all());
            if ($policy === 'strict' && $visibleAdmitted !== [] && ! in_array('supported', array_column($visibleAdmitted, 'match'), true)) {
                return $this->semanticEmpty('insufficient_evidence', 'only_partial_matches', $visibleDecisions);
            }
            if ($preselect && $runComposer && $plan['action'] === 'insufficient_evidence'
                && $visibleAdmitted !== []) {
                return $this->semanticEmpty('insufficient_evidence', in_array('supported', array_column($visibleAdmitted, 'match'), true)
                    ? 'composer_abstained_with_supported' : 'composer_abstained_with_partial', $visibleDecisions);
            }
            $status = $this->qualification->emptyStatus($visibleDecisions);

            return $this->semanticEmpty($status, $status === 'insufficient_evidence' ? 'insufficient_metadata'
                : ($preselect || $plan['action'] === 'compose' ? 'semantic_rejection' : 'composer_abstained'), $visibleDecisions);
        }
        if (($plan['action'] ?? null) !== 'compose') {
            if ($plan !== null) {
                $trace?->ragEvidence($sources->isEmpty() ? 'no_candidates' : 'insufficient_evidence');
                if ($improved && $sources->isNotEmpty()) {
                    return $this->result('insufficient_evidence', [], collect(), [], [], keepEmptyStatus: true);
                }
            }

            return $this->result($plan['action'] ?? 'search_fallback', [], $sources->take($limit), [], $scope ?? []);
        }

        $answer = [];
        $references = [];
        $checked = [];
        $proofStarted = $trace && $semantic ? hrtime(true) : null;
        foreach ($plan['selections'] as $selection) {
            ['source_ref' => $source, 'fact_ref' => $ref] = $selection;
            $match = $selection['match'] ?? null;
            $artwork = $sources->get($source);
            if ($artwork === null) {
                $trace?->error('rag_recheck', 'selected_source_unavailable');
                $trace?->ragFallback('selected_source_unavailable');
                $trace?->ragEvidence('source_changed');
                if ($semantic) {
                    return $this->semanticEmpty('qualification_unavailable', 'selected_source_unavailable');
                }
                return $this->result('search_fallback', [], $sources->take($limit), [], $scope ?? []);
            }
            $actual = $checked[$source] ??= $this->context->snapshot($artwork);
            $old = $snapshots[$source];
            $matches = $evidence === null
                ? $this->context->sameSnapshot($actual, $old, $strategy)
                : ($actual['revision'] === $old['revision'] && ($actual['facts'][$ref] ?? null) === $old['facts'][$ref]);
            $actualQualification = $version === null ? null : AssistantCanonicalEvidence::snapshot($artwork, $actual, $version);
            $matches = $matches && ($version === null || $actualQualification === $qualificationSnapshots[$source]);
            if (! $matches) {
                $trace?->exclude($artwork->id, 'revision_or_fact_changed');
                $trace?->error('rag_recheck', 'revision_or_fact_changed');
                $trace?->ragFallback('revision_or_fact_changed');
                $trace?->ragEvidence('source_changed');
                if ($semantic) {
                    return $this->semanticEmpty('qualification_unavailable', 'revision_or_fact_changed');
                }
                return $this->result('search_fallback', [], $sources->take($limit), [], $scope ?? []);
            }

            $reference = AssistantSavedSources::reference($artwork, $actual, $ref, $match, verifySnapshot: $semantic, qualification: $actualQualification);
            $answer[] = [
                'source_ref' => $source,
                'fact_ref' => $ref,
                'text' => $this->context->render($ref, $actual['facts'][$ref]['value'], $match, $query),
                ...($match === null ? [] : ['match' => $match]),
                ...($actualQualification === null ? [] : ['evidence' => AssistantCanonicalEvidence::proof($reference, $actualQualification)]),
            ];
            $references[] = $reference;
        }
        if ($proofStarted !== null) {
            $trace->stage('rag_proof_recheck', $proofStarted, count($checked));
        }

        $trace?->ragEvidence(match (true) {
            ! $improved => 'selected_metadata',
            in_array('supported', array_column($answer, 'match'), true) => 'supported_metadata',
            default => 'partial',
        }, $answer, $refs);
        if ($semantic && $trace) {
            $trace->data['rag']['qualification_outcome'] = ['status' => 'ok', 'reason' => 'qualified_sources'];
        }

        $selected = array_column($answer, 'source_ref');
        $cards = $preselect ? collect($selected)->mapWithKeys(fn ($ref) => [$ref => $sources->get($ref)]) : $sources->only($selected);

        $claims = [];
        if ($version === AssistantCanonicalEvidence::SUMMARY && AssistantNaturalClaims::enabled($execution?->options->naturalMode) && $structure !== null) {
            $conditions = app(AssistantConstraintEvidence::class)->conditions($structure, semantic: true);
            $referenceById = array_column($references, null, 'artwork_id');
            foreach ($cards as $source => $artwork) {
                $offers = AssistantNaturalClaims::search($source, $referenceById[$artwork->id], $decisions[$source] ?? [], $conditions);
                foreach ($offers as $i => $offer) {
                    $claims[$i][] = $offer;
                }
            }
            ksort($claims);
        }

        return $this->result('ok', $answer, $cards, $references, $scope ?? [])
            + ($claims === [] ? [] : ['natural_claims' => array_merge(...$claims)])
            + ($policy === 'grouped' && $execution?->options->openSemantics
                ? ['adaptive_unconfirmed' => self::unconfirmed($structure, $plan['selections'], $decisions)] : [])
            + ($policy === 'grouped' ? ['result_groups' => AssistantSemanticQualification::groups($plan['selections'], $decisions)] : []);
    }

    private function structure(string $query, ?array $structure, bool $attempted, ?AssistantSearchExplanation $execution): array
    {
        if ($structure !== null || $attempted) {
            return [$structure, $structure === null ? 'structure_previous_attempt_failed' : null];
        }

        $started = hrtime(true);
        $options = $execution?->options ?? new AssistantProfileOptions;
        $parsed = $this->understanding->extract($query, recovery: (bool) config('ai.assistant_query_recovery_enabled'),
            reliable: $options->usesGroundedVersion('1.2'));
        if ($options->usesGroundedVersion('1.2') && $parsed['would_clarify']) {
            $parsed['structure'] = null;
            $parsed['fallback_reason'] = 'ambiguous_query';
        }
        $execution?->parsed($parsed['structure'], $parsed['method'], $parsed['fallback_reason'] === 'ambiguous_query');
        AssistantSearchDiagnostics::current()?->queryUnderstanding($query, $parsed, $started);

        return [$parsed['structure'], $parsed['structure'] === null ? 'structure_'.$parsed['fallback_reason'] : null];
    }

    private function parseFailure(string $reason, ?AssistantSearchExplanation $execution): array
    {
        $status = match (true) {
            $reason === 'structure_ambiguous_query' => 'clarification_required',
            ! $execution?->options->usesGroundedVersion('1.2') => 'qualification_unavailable',
            in_array($reason, ['structure_invalid_result', 'structure_semantic_conflict', 'structure_context_budget'], true) => 'query_processing_failed',
            default => 'query_processing_unavailable',
        };

        return $this->semanticEmpty($status, $reason);
    }

    private function qualify(string $query, array $structure, array $snapshots, Collection $initial, ?string $version, bool $visionV1Matching,
        bool $adaptive = false): array
    {
        $canonical = [];
        if ($version !== null) {
            foreach ($snapshots as $source => $snapshot) {
                $canonical[$source] = AssistantCanonicalEvidence::snapshot($initial->get($source), $snapshot, $version);
            }
        }
        $decisions = $this->qualification->inspect($query, $structure, $version === null ? $snapshots : $canonical, [],
            recoveryCoverage: (bool) config('ai.assistant_query_recovery_enabled'), visionV1Matching: $visionV1Matching, adaptive: $adaptive);

        return [$decisions, $canonical];
    }

    private static function unconfirmed(array $structure, array $selections, array $decisions): array
    {
        $phrases = [];
        foreach ($selections as $selection) {
            foreach ($decisions[$selection['source_ref']]['conditions'] as $key => $check) {
                if ($check['state'] !== 'unknown') {
                    continue;
                }
                [$kind, $index] = explode(':', $key, 2);
                $phrase = match ($kind) {
                    'condition' => $structure['conditions'][(int) $index - 1]['text'] ?? null,
                    'object' => $structure['objects'][(int) $index - 1]['name'] ?? null,
                    'count' => $structure['objects'][(int) $index - 1]['count']['text'] ?? null,
                    default => null,
                };
                if ($phrase !== null) {
                    $phrases[] = AssistantSearchDiagnostics::publicText($phrase, 96);
                }
            }
        }

        return array_slice(array_values(array_unique($phrases)), 0, 4);
    }

    private function semanticEmpty(string $status, string $reason, array $decisions = []): array
    {
        $trace = AssistantSearchDiagnostics::current();
        if ($trace) {
            $trace->data['rag']['qualification_outcome'] = ['status' => $status, 'reason' => $reason];
            if ($status === 'qualification_unavailable' && ! isset($trace->data['rag']['fallback_reason'])) {
                $trace->ragFallback($reason);
            }
            $trace->ragEvidence($reason);
        }

        $result = $this->result($status, [], collect(), [], [], keepEmptyStatus: true);
        if ($status === 'insufficient_evidence' && $decisions !== []) {
            $isolated = [];
            foreach ($decisions as $decision) {
                $unverified = array_filter($decision['conditions'], fn ($check) => $check['state'] !== 'supported');
                if (count($unverified) === 1) {
                    $isolated[] = reset($unverified)['kind'];
                }
            }
            $kinds = array_unique($isolated);
            $result['search_gap'] = ['condition' => count($kinds) === 1 ? reset($kinds) : null];
        }

        return $result;
    }

    private function result(string $status, array $answer, Collection $sources, array $references, array $scope, bool $keepEmptyStatus = false): array
    {
        $ids = $sources->pluck('id')->all();

        return [
            'status' => $sources->isEmpty() && ! $keepEmptyStatus ? 'no_results' : $status,
            'answer' => $answer,
            'sources' => $sources->map(fn (Artwork $artwork, string $ref) => [
                'source_ref' => $ref,
                ...AssistantArtworkSearch::card($artwork),
            ])->values()->all(),
            'references' => $references,
            'scope' => array_values(array_filter($scope, fn ($ref) => in_array($ref['artwork_id'], $ids, true))),
        ];
    }
}
