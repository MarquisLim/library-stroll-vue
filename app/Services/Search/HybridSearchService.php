<?php

namespace App\Services\Search;

use App\Contracts\AiServiceClient;
use App\Models\Artwork;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class HybridSearchService
{
    private const RERANK_LIMIT = 30;

    public function __construct(
        private readonly ReciprocalRankFusion $rrf,
        private readonly MetadataLexicalSearch $metadataLexical,
        private readonly AssistantCandidateReranker $assistantReranker,
    ) {}

    /**
     * Execute hybrid search combining lexical and semantic results.
     *
     * @return array{artworks: Collection, total: int}
     */
    public function search(
        string $query,
        array $filters = [],
        int $page = 1,
        int $perPage = 20,
        ?Closure $assistantVisibility = null,
        ?Closure $assistantDocuments = null,
        ?Closure $assistantConstraintOrder = null,
        ?AssistantSearchExplanation $execution = null,
        bool $allowSemanticRerank = true,
        ?int $semanticCandidateLimit = null,
    ): array {
        $trace = AssistantSearchDiagnostics::current();
        $lexicalLimit = config('ai.search.lexical_limit', 50);
        $semanticLimit = $semanticCandidateLimit === null ? config('ai.search.semantic_limit', 50)
            : max(1, min(100, $semanticCandidateLimit));
        $rrfK = config('ai.search.rrf_k', 60);

        $trace?->used($query);
        $profile = $execution?->options->search;
        $lexicalOnly = $profile === 'lexical';
        $denseOnly = $profile === 'dense';
        $start = $trace || $execution ? hrtime(true) : 0;
        [$lexicalIds, $lexicalRows, $lexicalDetails] = $denseOnly ? [[], [], ['strategy' => 'dense']]
            : $this->lexicalCandidates($query, $filters, $lexicalLimit, $assistantVisibility);
        if (! $denseOnly) {
            $execution?->branch('lexical', $start, fallback: ($lexicalDetails['fallback_reason'] ?? null) === null ? null : 'title_lookup',
                method: $lexicalDetails['strategy']);
        }
        if ($trace) {
            $trace->data['filters'] = ['lexical_and_hybrid' => $filters, 'dense' => null, 'qdrant' => null,
                'assistant_visibility' => ['public', 'policy_view', 'ai_indexing_enabled', 'available_image']];
            if (! $denseOnly) {
                $trace->stage('lexical', $start, count($lexicalIds), ['limit' => $lexicalLimit, ...$lexicalDetails]);
            }
            foreach ($lexicalIds as $rank => $id) {
                $row = $lexicalRows[$rank] ?? null;
                $trace->candidate($id, ['lexical_rank' => $rank + 1,
                    'lexical_score' => $row['score'] ?? null, 'lexical_fields' => $row['fields'] ?? ['title' => 'phrase']]);
            }
        }

        $semanticIds = [];
        if (! $lexicalOnly && config('ai.enabled')) {
            $semanticIds = $this->semanticSearch($query, $filters, $semanticLimit, $execution, $denseOnly);
            if ($allowSemanticRerank && $profile === null && $assistantDocuments === null && config('ai.rerank_enabled') && $semanticIds !== []) {
                $semanticIds = $this->rerankSemanticResults($query, $semanticIds, $execution);
            }
        }

        if ($trace) {
            foreach (array_diff($lexicalIds, $semanticIds) as $id) {
                $trace->candidate($id, ['lexical_only' => true]);
            }
        }

        if (empty($lexicalIds) && empty($semanticIds)) {
            return ['artworks' => collect(), 'total' => 0];
        }

        $rankedLists = [];
        if (! empty($lexicalIds)) {
            $rankedLists[] = array_map(fn ($id) => ['id' => $id], $lexicalIds);
        }
        if (! empty($semanticIds)) {
            $rankedLists[] = array_map(fn ($id) => ['id' => $id], $semanticIds);
        }

        $finalLimit = $lexicalLimit + $semanticLimit;
        $start = $trace ? hrtime(true) : 0;
        $singleBranch = $denseOnly || $lexicalOnly;
        $fused = $singleBranch ? [] : $this->rrf->fuse($rankedLists, $rrfK, $finalLimit);
        if (! $singleBranch) {
            $execution?->fused('base', 'rrf', $rrfK);
        }
        if ($trace && ! $singleBranch) {
            $trace->stage('rrf', $start, count($fused), ['k' => $rrfK, 'limit' => $finalLimit]);
            foreach ($fused as $rank => $row) {
                $trace->candidate($row['id'], ['rrf_score' => $row['score'], 'rrf_rank' => $rank + 1]);
            }
        }
        $fusedIds = match (true) {
            $denseOnly => array_values(array_unique($semanticIds)),
            $lexicalOnly => $lexicalIds,
            default => array_column($fused, 'id'),
        };

        if (empty($fusedIds)) {
            return ['artworks' => collect(), 'total' => 0];
        }

        $baseline = $lexicalDetails['strategy'];
        if ($assistantDocuments !== null) {
            $result = $this->assistantReranker->rerank($query, $fusedIds, $assistantDocuments, config('ai.assistant_colbert_depth'), 'post_rrf');
            $fusedIds = $result['ids'];
            $execution?->legacyReranking('post_rrf', $result['fallback_reason'] === null);
            $trace?->colbert($result);
            if ($result['fallback_reason'] === null) {
                $baseline .= '+colbert_post_rrf';
            }
        }
        if ($assistantConstraintOrder !== null) {
            $fusedIds = $assistantConstraintOrder($fusedIds, $baseline);
        }

        $start = $trace ? hrtime(true) : 0;
        $query_builder = Artwork::publiclyVisible()->whereIn('id', $fusedIds);
        if ($assistantVisibility === null) {
            $query_builder->with(['user', 'media', 'likes', 'tags', 'collections'])->withCount('likes');
        }

        $this->applyFilters($query_builder, $filters);

        $artworks = $query_builder->get();

        $sorted = $artworks->sortBy(function ($artwork) use ($fusedIds) {
            return array_search($artwork->id, $fusedIds);
        })->values();

        $total = $sorted->count();
        $paged = $sorted->forPage($page, $perPage)->values();

        $userId = Auth::id();
        if ($userId && $assistantVisibility === null) {
            foreach ($paged as $a) {
                $a->liked_by_user = $a->likes()->where('user_id', $userId)->exists();
                $a->in_collections = $a->collections()
                    ->where('user_id', $userId)
                    ->pluck('id')
                    ->toArray();
            }
        }

        if ($trace) {
            $trace->stage($singleBranch ? 'ranked_candidates' : 'hybrid', $start, $total,
                ['page_count' => $paged->count(), 'page' => $page, 'page_size' => $perPage]);
            foreach ($sorted as $rank => $work) {
                $trace->candidate($work->id, ['hybrid_rank' => $rank + 1]);
            }
            foreach (array_diff($sorted->pluck('id')->all(), $paged->pluck('id')->all()) as $id) {
                $trace->exclude($id, 'outside_hybrid_page');
            }
            foreach (array_diff($fusedIds, $sorted->pluck('id')->all()) as $id) {
                $trace->exclude($id, 'hybrid_public_scope_or_filters');
            }
        }

        return ['artworks' => $paged, 'total' => $total];
    }

    private function lexicalCandidates(string $query, array $filters, int $limit, ?Closure $assistantVisibility): array
    {
        $details = ['match' => 'title_like', 'strategy' => 'title_like',
            'requested_strategy' => $assistantVisibility === null ? 'title_like' : MetadataLexicalSearch::STRATEGY,
            'terms' => [], 'terms_redacted' => false, 'fallback_reason' => null];
        if ($assistantVisibility !== null) {
            try {
                $scope = Artwork::publiclyVisible();
                $this->applyFilters($scope, $filters);
                $ranked = $this->metadataLexical->rank($query, $scope);
                if ($ranked !== null) {
                    $visibility = hrtime(true);
                    $ids = collect(array_column($ranked['rows'], 'id'));
                    $visible = $ids->isEmpty() ? [] : array_fill_keys($assistantVisibility($ids)->all(), true);
                    $eligible = array_values(array_filter($ranked['rows'], fn ($row) => isset($visible[$row['id']])));
                    $rows = array_slice($eligible, 0, $limit);
                    $redacted = AssistantSearchDiagnostics::publicText($query, 2000) !== $query;

                    return [array_column($rows, 'id'), $rows, [...$details, 'match' => MetadataLexicalSearch::STRATEGY,
                        'strategy' => MetadataLexicalSearch::STRATEGY, 'terms' => $redacted ? [] : $ranked['terms'],
                        'terms_redacted' => $redacted, 'scanned_documents' => $ranked['documents'],
                        'load_ms' => $ranked['load_ms'], 'score_ms' => $ranked['score_ms'], 'visibility_ms' => AssistantSearchDiagnostics::ms($visibility),
                        'excluded_visibility_or_media' => count($ranked['rows']) - count($eligible)]];
                }
                $details['fallback_reason'] = 'corpus_limit';
            } catch (\Throwable $error) {
                $details['fallback_reason'] = 'metadata_lexical_unavailable';
                Log::warning('Metadata lexical search unavailable. Using title lookup.', ['exception_type' => $error::class]);
            }
            AssistantSearchDiagnostics::current()?->error('lexical', $details['fallback_reason']);
        }

        return [$this->lexicalSearch($query, $filters, $limit), [], $details];
    }

    /**
     * @return int[]
     */
    private function lexicalSearch(string $query, array $filters, int $limit): array
    {
        $builder = Artwork::publiclyVisible()
            ->where('title', 'like', "%{$query}%")
            ->withCount('likes');

        $this->applyFilters($builder, $filters);

        return $builder
            ->orderByDesc('likes_count')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /**
     * @return int[]
     */
    private function semanticSearch(string $query, array $filters, int $limit, ?AssistantSearchExplanation $execution, bool $denseOnly): array
    {
        $trace = AssistantSearchDiagnostics::current();
        $start = $trace || $execution ? hrtime(true) : 0;
        try {
            $aiClient = app(AiServiceClient::class);
            $semanticFilters = [];
            foreach (['type' => 'media_type', 'tag' => 'tags', 'author_id' => 'user_id', 'has_ai' => 'has_ai'] as $key => $payloadKey) {
                if (isset($filters[$key])) {
                    $semanticFilters[$payloadKey] = match ($key) {
                        'has_ai' => (bool) $filters[$key],
                        'author_id' => (int) $filters[$key],
                        default => $filters[$key],
                    };
                }
            }
            if ($trace) {
                $trace->data['filters']['dense'] = $semanticFilters;
            }
            $result = $aiClient->search($query, $limit, $semanticFilters);
            $execution?->branch('dense', $start);
            if ($trace) {
                $trace->stage('dense', $start, count($result->results),
                    ['limit' => $limit, 'service_ms' => $result->latencyMs, 'scope' => 'after_fastapi_visibility']);
                $trace->model('dense', $result->model);
                foreach ($result->results as $row) {
                    if (is_int($row['artwork_id'] ?? null)) {
                        $trace->candidate($row['artwork_id'], ['dense_rank' => $row['rank'] ?? null, 'dense_score' => $row['score'] ?? null]);
                    }
                }
            }

            return $result->artworkIds();
        } catch (\Throwable $e) {
            $fallback = $denseOnly ? 'dense_unavailable' : 'lexical_only_fallback';
            $execution?->branch('dense', $start, 'unavailable', $fallback);
            $trace?->stage('dense', $start);
            $trace?->error('dense', $fallback, $e instanceof RequestException ? $e->response->status() : null);
            Log::warning($denseOnly ? 'Semantic search failed.' : 'Semantic search failed, using lexical only.', [
                'exception_type' => $e::class,
            ]);

            return [];
        }
    }

    /**
     * @param  int[]  $denseIds
     * @return int[]
     */
    private function rerankSemanticResults(string $query, array $denseIds, ?AssistantSearchExplanation $execution): array
    {
        $candidates = array_slice($denseIds, 0, self::RERANK_LIMIT);
        $count = count($candidates);

        try {
            $result = app(AiServiceClient::class)->rerank($query, $candidates, $count);
            $rerankedIds = $result->artworkIds();
            $expectedIds = $candidates;
            $returnedIds = $rerankedIds;
            sort($expectedIds);
            sort($returnedIds);

            if (! $result->reranked
                || count($result->results) !== $count
                || array_column($result->results, 'rank') !== range(1, $count)
                || count(array_unique($rerankedIds)) !== $count
                || $expectedIds !== $returnedIds) {
                throw new \UnexpectedValueException('Invalid ColBERT candidate permutation.');
            }
        } catch (\Throwable $e) {
            $execution?->legacyReranking('dense', false);
            Log::warning('ColBERT reranking failed. Using Dense order.', [
                'candidates' => $count,
                'reason' => $e::class,
            ]);

            return $denseIds;
        }

        Log::debug('ColBERT reranking applied.', [
            'candidates' => $count,
            'latency_ms' => $result->latencyMs,
        ]);

        $execution?->legacyReranking('dense', true);
        return [...$rerankedIds, ...array_slice($denseIds, $count)];
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['type']) && in_array($filters['type'], ['image', 'video'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['tag'])) {
            $query->whereHas('tags', fn ($q) => $q->where('name', $filters['tag']));
        }

        if (isset($filters['has_ai'])) {
            $query->where('has_ai', (bool) $filters['has_ai']);
        }

        if (! empty($filters['author_id'])) {
            $query->where('user_id', (int) $filters['author_id']);
        }
    }
}
