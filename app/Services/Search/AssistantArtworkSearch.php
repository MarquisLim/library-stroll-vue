<?php

namespace App\Services\Search;

use App\Contracts\AiServiceClient;
use App\Models\Artwork;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AssistantArtworkSearch
{
    private const CANDIDATE_LIMIT = 20;

    public function __construct(
        private HybridSearchService $search,
        private AssistantConstraintReranker $constraints,
        private AssistantAttributeRetrieval $attributes,
    ) {}

    /** @return Collection<int, Artwork> */
    public function retrieve(string $query, User $user, bool $withMetadata = false, ?array $structure = null, array $excludedIds = [],
        ?AssistantSearchExplanation $execution = null): Collection
    {
        $loadMetadata = fn (Collection $ids) => $this->visible($ids, $user, withMetadata: true);
        $ordering = config('ai.assistant_constraint_reranking_enabled')
            ? function (array $ids, string $baseline) use ($query, $structure, $loadMetadata): array {
                $ranked = $this->constraints->rerank($query, $structure, $ids, $loadMetadata,
                    config('ai.assistant_constraint_depth'), config('ai.assistant_constraint_strength'), $baseline);
                AssistantSearchDiagnostics::current()?->constraints($query, $structure, $ranked);

                return $ranked['ids'];
            }
            : null;
        $existingDepth = config('ai.search.lexical_limit', 50) + config('ai.search.semantic_limit', 50);
        $depth = self::CANDIDATE_LIMIT + min(count($excludedIds), max(0, min(100, $existingDepth) - self::CANDIDATE_LIMIT));
        $metadataLexical = config('ai.assistant_lexical_metadata_enabled');
        $visibility = $metadataLexical ? fn (Collection $ids) => $this->visible($ids, $user)->pluck('id') : null;
        $documents = $metadataLexical && $execution?->options->search === null && config('ai.assistant_colbert_post_rrf_enabled')
            ? $loadMetadata : null;
        $options = array_filter(['assistantVisibility' => $visibility, 'assistantDocuments' => $documents,
            'assistantConstraintOrder' => $ordering, 'execution' => $execution]);
        if (($execution ? $execution->options->preset : config('ai.assistant_preset')) !== null) {
            $options['allowSemanticRerank'] = false;
        }
        $candidates = $this->search->search($query, ['type' => 'image'], 1, $depth, ...$options);
        $ranked = $candidates['artworks']->take($depth)->pluck('id')->unique();
        $ids = $ranked->diff($excludedIds)->take(self::CANDIDATE_LIMIT);

        $trace = AssistantSearchDiagnostics::current();
        $started = $trace ? hrtime(true) : 0;
        $visible = $this->visible($ids, $user, $withMetadata);
        if ($trace) {
            if ($excludedIds !== []) {
                $repeats = $ranked->intersect($excludedIds);
                $trace->data['dialogue']['excluded_repeats'] = $repeats->count();
                foreach ($repeats as $id) {
                    $trace->exclude($id, 'already_shown_in_topic');
                }
            }
            $trace->stage('assistant_visibility', $started, $visible->count(), ['input_count' => $ids->count()]);
            foreach ($visible as $work) {
                $trace->candidate($work->id, ['retrieved' => true]);
            }
            foreach ($ids->diff($visible->pluck('id')) as $id) {
                $trace->exclude($id, 'assistant_visibility_or_media');
            }
        }

        return $visible;
    }

    /** @return Collection<int, Artwork> */
    public function augment(string $query, ?array $structure, Collection $baseline, User $user, array $excludedIds,
        ?string $mode = null, ?AssistantSearchExplanation $execution = null): Collection
    {
        $trace = AssistantSearchDiagnostics::current();
        $started = hrtime(true);
        $baseline = $baseline->reject(fn (Artwork $work) => in_array($work->id, $excludedIds, true))->values();
        $baselineIds = $baseline->pluck('id')->all();
        $mode ??= config('ai.assistant_attribute_fusion') === 'rrf' ? 'rrf' : 'reserve';
        $fullSummary = $execution?->options->search === null && config('ai.assistant_attribute_full_summary_enabled')
            && config('ai.assistant_rag_full_evidence') === AssistantCanonicalEvidence::SUMMARY;
        try {
            [$ranked, $metadata] = $this->attributes->rank($query, $structure,
                fn (Collection $ids) => $this->visible($ids, $user, withMetadata: true), self::CANDIDATE_LIMIT, $excludedIds, $fullSummary,
                adaptive: $execution?->options->openSemantics ?? false);
            $proposed = $mode === 'rrf' ? $ranked : $this->attributes->reserve($baselineIds, $ranked, self::CANDIDATE_LIMIT);
            $extra = collect(array_diff($proposed, $baselineIds));
            $extraWorks = $extra->isEmpty() ? collect() : $this->visible($extra->values(), $user, withMetadata: true)->keyBy('id');
            $works = $baseline->keyBy('id')->union($extraWorks);
            $merging = hrtime(true);
            $eligible = array_values(array_intersect($ranked, $works->keys()->all()));
            $merged = $eligible === [] ? array_slice($baselineIds, 0, self::CANDIDATE_LIMIT)
                : $this->attributes->merge($baselineIds, $eligible, self::CANDIDATE_LIMIT, $mode);
            $trace?->stage('attribute_fusion', $merging, count($merged), ['mode' => $mode,
                'hybrid_count' => count($baselineIds), 'attribute_count' => count($ranked)]);
        } catch (Throwable $error) {
            $execution?->branch('attribute', $started, 'unavailable', 'attribute_unavailable');
            $trace?->error('attribute_retrieval', 'branch_unavailable');
            $trace?->stage('attribute_retrieval', $started, 0, ['fallback' => 'branch_unavailable', 'mode' => $mode]);
            Log::warning('Assistant attribute retrieval unavailable.', ['exception_type' => $error::class]);

            return $baseline;
        }

        $fallback = match ($metadata['fallback']) {
            null => null,
            'time_budget', 'corpus_limit' => 'attribute_budget',
            default => 'attribute_query_unsupported',
        };
        $state = match ($fallback) {
            null => 'completed',
            'attribute_budget' => 'unavailable',
            default => 'skipped',
        };
        $execution?->branch('attribute', $started, $state,
            $fallback ?? ($eligible === [] ? 'attribute_no_candidates' : null),
            $fullSummary ? AssistantCanonicalEvidence::SUMMARY : 'short');
        if ($eligible !== []) {
            $execution?->fused('attribute', $mode, $mode === 'rrf' ? (int) config('ai.search.rrf_k') : null);
        }

        $added = array_diff($merged, $baselineIds);
        $trace?->stage('attribute_retrieval', $started, count($ranked), [...$metadata, 'mode' => $mode, 'added' => count($added),
            'displaced' => count(array_diff($baselineIds, $merged))]);
        if ($trace !== null) {
            $positions = array_flip($ranked);
            $hybridPositions = array_flip($baselineIds);
            $trace->retainMetadata($extraWorks);
            foreach ($merged as $rank => $id) {
                $trace->candidate($id, ['retrieved' => true, 'attribute_merged_rank' => $rank + 1,
                    'attribute_hybrid_rank' => isset($hybridPositions[$id]) ? $hybridPositions[$id] + 1 : null,
                    'attribute_rank' => isset($positions[$id]) ? $positions[$id] + 1 : null]);
            }
            foreach (array_diff($baselineIds, $merged) as $id) {
                $trace->candidate($id, ['retrieved' => false]);
                $trace->exclude($id, 'outside_attribute_merged_budget');
            }
        }

        return collect($merged)->map(fn ($id) => $works->get($id));
    }

    public function similar(Artwork $anchor, string $revision, User $user, int $limit, ?AssistantSearchExplanation $execution): array
    {
        $started = hrtime(true);
        $trace = AssistantSearchDiagnostics::current();
        $metadata = $anchor->aiMetadata;
        if (! $metadata?->isIndexed() || $metadata->content_hash !== $revision) {
            $execution?->branch('similar', $started, 'skipped', 'similar_anchor_unindexed');

            return AssistantDialogue::result('qualification_unavailable') + ['retrieval_skipped' => true];
        }
        try {
            $ids = app(AiServiceClient::class)->similar($anchor->id, self::CANDIDATE_LIMIT, ['media_type' => 'image'])->artworkIds();
        } catch (Throwable $error) {
            $execution?->branch('similar', $started, 'unavailable', 'similar_unavailable');
            $trace?->error('similar', 'upstream_unavailable');

            return AssistantDialogue::result('qualification_unavailable');
        }
        $candidates = $this->visible(collect($ids)->unique()->reject(fn ($id) => $id === $anchor->id)->values(), $user, true)
            ->filter(fn ($work) => ! $work->aiMetadata || app(ArtworkEvidence::class)->currentVector($work))->values();
        $execution?->branch('similar', $started, method: 'metadata_vector');
        $execution?->candidates($candidates->count());
        $trace?->stage('similar', $started, $candidates->count());
        foreach ($candidates as $work) {
            $trace?->candidate($work->id, ['retrieved' => true]);
        }
        $sources = $candidates->take(min($limit, 5))->map(fn ($work, $index) => [
            'source_ref' => 's'.($index + 1), 'match_group' => 'unverified', ...self::card($work),
            'recommendation' => app(ArtworkEvidence::class)->recommendation($anchor, $work, 'vector'),
        ])->all();

        return ['sources' => $sources, 'similar_anchor' => ['id' => $anchor->id, 'revision' => $revision]]
            + AssistantDialogue::result($sources === [] ? 'no_results' : 'ok');
    }

    /** @return Collection<int, Artwork> */
    public function visible(Collection $ids, User $user, bool $withMetadata = false): Collection
    {
        $query = Artwork::publiclyVisible()
            ->useWritePdo()
            ->where('type', 'image')
            ->where('ai_indexing_enabled', true)
            ->whereKey($ids->all())
            ->with(['media' => fn ($query) => $query->useWritePdo()->where('collection_name', 'artworks')]);
        if ($withMetadata) {
            $query->with([
                'aiMetadata' => fn ($query) => $query->useWritePdo(),
                'provenance' => fn ($query) => $query->useWritePdo()->select('id', 'artwork_id', 'creator_name'),
                'tags' => fn ($query) => $query->useWritePdo()->orderBy('name'),
            ]);
        }

        $artworks = $query->get()->keyBy('id');
        $gate = Gate::forUser($user);

        return $ids->map(fn ($id) => $artworks->get($id))
            ->filter(function (?Artwork $artwork) use ($gate): bool {
                if ($artwork === null || ! $gate->allows('view', $artwork)) {
                    return false;
                }

                $media = $artwork->getFirstMedia('artworks');

                return $media !== null && str_starts_with((string) $media->mime_type, 'image/')
                    && Storage::disk($media->disk)->fileExists($media->getPathRelativeToRoot());
            })
            ->values();
    }

    public static function card(Artwork $artwork): array
    {
        return [
            'artwork_id' => $artwork->id,
            'title' => $artwork->title,
            'url' => route('artworks.show', ['artwork' => $artwork->id], absolute: false),
        ];
    }

    public function exactTitle(string $title, User $user): Collection
    {
        $ids = Artwork::publiclyVisible()->useWritePdo()->where('type', 'image')->where('title', $title)
            ->orderBy('id')->limit(2 * self::CANDIDATE_LIMIT)->pluck('id');

        return $this->visible($ids, $user, withMetadata: true)
            ->filter(fn (Artwork $work) => mb_strtolower(trim($work->title)) === mb_strtolower($title))
            ->take(self::CANDIDATE_LIMIT)->values();
    }

    public function normalized(string $query, Collection $original, User $user, array $excludedIds, ?AssistantSearchExplanation $execution): Collection
    {
        $started = hrtime(true);
        $trace = AssistantSearchDiagnostics::current();
        $originalDense = $trace?->data['dense_service'] ?? null;
        $originalFilters = $trace?->data['filters']['qdrant'] ?? null;
        try {
            $normalizedIds = collect(app(AiServiceClient::class)->search($query, 12, ['type' => 'image'])->artworkIds())
                ->diff($excludedIds)->unique()->values();
            $extra = $this->visible($normalizedIds, $user, withMetadata: true);
        } catch (Throwable) {
            $execution?->branch('normalized_dense', $started, 'unavailable', 'normalized_search_unavailable');
            $trace?->stage('normalized_dense', $started, null, ['state' => 'unavailable']);

            return $original;
        } finally {
            if ($trace) {
                $trace->data['dense_service'] = $originalDense;
                $trace->data['filters']['qdrant'] = $originalFilters;
            }
        }
        $execution?->branch('normalized_dense', $started);
        $trace?->stage('normalized_dense', $started, $extra->count(), ['limit' => 12, 'new' => $extra->pluck('id')->diff($original->pluck('id'))->count()]);
        foreach ($extra as $work) {
            $trace?->candidate($work->id, ['normalized_dense_rank' => $normalizedIds->search($work->id) + 1]);
        }
        // Retain the first six original positions and give the normalized list at most four new slots.
        $all = $original->keyBy('id')->union($extra->keyBy('id'));
        $merged = $this->attributes->reserve($original->pluck('id')->all(), $extra->pluck('id')->all(), self::CANDIDATE_LIMIT);

        return collect($merged)->map(fn ($id) => $all->get($id))->values();
    }
}
