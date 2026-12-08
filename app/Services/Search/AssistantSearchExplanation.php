<?php

namespace App\Services\Search;

final class AssistantSearchExplanation
{
    private int $started;

    private array $branches = [];

    private array $fallbacks = [];

    private array $fusion = [];

    private array $qualification = [];

    private ?array $query = null;

    private ?int $candidates = null;

    private ?string $attributeFusion = null;

    private array $legacyReranking = [];

    private array $adaptive = [];

    private ?array $conversation = null;

    public function conversation(array $result, float $ms): void
    {
        $this->conversation = ['origin' => $result['answer']['origin'], 'requests' => $result['requests'],
            'llm_calls' => $result['model_calls'], 'ms' => $ms, 'fallback' => $result['fallback'] ?? null];
    }

    public function adaptivePlan(array $plan, float $ms): void
    {
        $this->adaptive['plan'] = ['method' => $plan['method'], 'calls' => $plan['calls'], 'attempts' => $plan['attempts'],
            'issue' => $plan['issue'], 'ms' => $ms];
    }

    public function adaptiveEvidence(?int $calls, string $state, float $ms): void
    {
        $this->adaptive['metadata'] = compact('calls', 'state', 'ms');
    }

    public function __construct(public readonly AssistantProfileOptions $options)
    {
        $this->started = hrtime(true);
    }

    public function branch(string $id, int $started, string $state = 'completed', ?string $fallback = null, ?string $method = null): void
    {
        $this->branches[$id] = ['id' => $id, 'status' => $state, 'ms' => AssistantSearchDiagnostics::ms($started)];
        if ($method !== null) {
            $this->branches[$id]['method'] = $method;
        }
        if ($fallback !== null) {
            $this->fallbacks[] = $fallback;
        }
    }

    public function denseUnavailable(): bool
    {
        return ($this->branches['dense']['status'] ?? null) === 'unavailable';
    }

    public function fused(string $stage, string $method, ?int $k = null): void
    {
        $this->fusion[] = ['stage' => $stage, 'method' => $method, ...($k === null ? [] : ['k' => $k])];
        if ($stage === 'attribute') {
            $this->attributeFusion = $method;
        }
    }

    public function legacyReranking(string $stage, bool $applied): void
    {
        $this->legacyReranking[$stage] = $applied ? 'completed' : 'unavailable';
        if (! $applied) {
            $this->fallbacks[] = 'legacy_reranking_unavailable';
        }
    }

    public function parsed(?array $structure, string $method, bool $needsClarification = false): void
    {
        $this->query = ['method' => $method, 'status' => match (true) {
            $needsClarification => 'clarification_required',
            $structure === null => 'unavailable',
            default => 'parsed',
        }];
        if ($structure !== null) {
            $this->query += ['objects' => count($structure['objects']), 'conditions' => count($structure['conditions']),
                'condition_kinds' => array_values(array_unique(array_column($structure['conditions'], 'kind')))];
        }
    }

    public function candidates(int $count): void
    {
        $this->candidates = $count;
    }

    public function qualified(array $decisions, array $eligible, ?string $evidence, string $policy, string $selection, bool $visionV1): void
    {
        $unknown = 0;
        foreach ($decisions as $decision) {
            $unknown += count(array_keys(array_column($decision['conditions'], 'state'), 'unknown', true));
        }
        $this->qualification = ['evaluated' => count($decisions), 'admitted' => count($eligible),
            'excluded' => count($decisions) - count($eligible), 'unconfirmed_conditions' => $unknown,
            'evidence' => $evidence, 'policy' => $policy, 'selection' => $selection, 'vision_v1_matching' => $visionV1];
    }

    public function finish(string $action, array $result, ?array $answer = null, ?string $previousProfile = null): array
    {
        $lexical = isset($this->branches['lexical']);
        $dense = isset($this->branches['dense']) && ! $this->denseUnavailable();
        $effective = match (true) {
            isset($this->branches['catalog']) => 'catalog',
            isset($this->branches['exact_title']) => 'exact_title',
            ($this->branches['similar']['status'] ?? null) === 'completed' => 'metadata_similar',
            in_array('completed', $this->legacyReranking, true),
                $this->attributeFusion !== null && ($this->branches['attribute']['method'] ?? null) === AssistantCanonicalEvidence::SUMMARY
                => 'server_default',
            $lexical && $dense => match ($this->attributeFusion) {
                'reserve' => 'intelligent',
                'rrf' => 'attribute_rrf',
                default => 'hybrid',
            },
            $lexical => match ($this->attributeFusion) {
                'reserve' => 'lexical_reserve',
                'rrf' => 'lexical_attribute_rrf',
                default => 'lexical',
            },
            $dense => 'dense',
            default => null,
        };
        $selected = $this->options->search ?? 'server_default';
        $fallbacks = $this->fallbacks;
        if ($result['status'] === 'qualification_unavailable' && ! $this->denseUnavailable() && $action !== 'similar_previous') {
            $fallbacks[] = 'qualification_unavailable';
        } elseif ($result['status'] === 'search_fallback') {
            $fallbacks[] = ! empty($result['adaptive_unverified']) ? 'adaptive_unverified' : 'cited_answer_unavailable';
        }

        return [
            'schema_version' => 1, 'action' => $action, 'ms' => AssistantSearchDiagnostics::ms($this->started),
            ...($this->options->preset === null ? [] : ['server_preset' => $this->options->preset]),
            'search' => [
                'requested_profile' => $this->options->search, 'effective_profile' => $effective,
                'profile_version' => $effective === null && $this->options->search === null ? null : AssistantProfiles::VERSION,
                'branches' => array_values($this->branches), 'fusion' => $this->fusion, 'fallbacks' => $fallbacks,
                ...($this->options->openSemantics ? ['semantic_policy' => $this->options->auto ? 'auto-v1' : 'open-v1', 'adaptive' => $this->adaptive] : []),
                ...($this->legacyReranking === [] ? [] : ['legacy_reranking' => $this->legacyReranking]),
                ...($previousProfile !== null && $previousProfile !== $selected ? ['changed_from' => $previousProfile] : []),
                ...($this->query === null ? [] : ['query_processing' => $this->query]),
                ...($this->candidates === null ? [] : ['candidates' => $this->candidates]),
                ...($this->qualification === [] ? [] : ['qualification' => $this->qualification]),
            ],
            'answer' => [
                'requested_mode' => $this->options->answer,
                'effective_mode' => $this->conversation !== null ? 'conversation' : ($answer['effective_mode'] ?? 'legacy'),
                'mode_version' => $this->options->answer === null && $answer === null ? null : AssistantProfiles::VERSION,
                ...($this->conversation === null ? [] : ['conversation' => $this->conversation]),
                ...($answer === null ? [] : ['planner_requests' => $answer['requests'], 'llm_calls' => $answer['model_calls'],
                    'ms' => $answer['ms'], 'fallback' => $answer['fallback'] === null ? null : 'answer_planner_unavailable']),
            ],
        ];
    }
}
