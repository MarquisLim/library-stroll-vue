<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantRagContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/** Read-only candidate snapshot for collection proposals. A candidate is not a qualified match. */
final class CollectionCandidatePool
{
    public function __construct(
        private HybridSearchService $search,
        private AssistantArtworkSearch $visibility,
        private AssistantRagContext $context,
    ) {}

    public function retrieve(string $query, User $user, int $target, bool $expanded = false): array
    {
        if (! in_array($target, [10, 20, 50], true) || trim($query) === '' || mb_strlen($query) > 500) {
            throw new InvalidArgumentException('Invalid collection candidate request.');
        }
        $budget = $target * 2;
        $options = $expanded && $budget > config('ai.search.semantic_limit', 50) ? ['semanticCandidateLimit' => $budget] : [];
        $execution = $expanded ? new AssistantSearchExplanation(new AssistantProfileOptions) : null;
        $result = $this->search->search($query, ['type' => 'image'], ...[
            'perPage' => $budget, 'execution' => $execution, 'allowSemanticRerank' => false, ...$options,
        ]);
        $ranked = $result['artworks']->pluck('id');
        return $this->snapshot($ranked, $user, $target) + [
            'limited' => ! config('ai.enabled') || $execution?->denseUnavailable(),
        ];
    }

    public function snapshot(\Illuminate\Support\Collection $ranked, User $user, int $target): array
    {
        $budget = $target * 2;
        $visible = $this->visibility->visible($ranked->unique()->values(), $user);
        (new Collection($visible->all()))->load([
            'aiMetadata' => fn ($query) => $query->useWritePdo(),
            'provenance' => fn ($query) => $query->useWritePdo(),
            'tags' => fn ($query) => $query->useWritePdo()->orderBy('name'),
        ]);
        $keys = [];
        $candidates = [];
        $stale = 0;
        $duplicates = $ranked->count() - $ranked->unique()->count();
        foreach ($visible as $work) {
            $display = $this->context->visualSnapshot($work);
            $media = $work->getFirstMedia('artworks');
            if (! $display['vision'] || $work->aiMetadata->metadata_schema_version !== 1 || ! isset($display['facts']['f3'])) {
                $stale++;
                continue;
            }
            $canonical = AssistantCanonicalEvidence::snapshot($work, $display, AssistantCanonicalEvidence::EXPANDED);
            $summary = $canonical['facts']['f3'] ?? null;
            if ($summary === null) {
                $stale++;
                continue;
            }
            $provenance = $work->provenance;
            $identities = ['work:'.$work->id, 'media:'.$media->uuid];
            foreach ([$provenance?->media_sha256, $provenance?->image_sha256] as $sha) {
                if (is_string($sha) && preg_match('/\A[a-f0-9]{64}\z/i', $sha)) {
                    $identities[] = 'sha:'.strtolower($sha);
                }
            }
            if ($provenance?->source && $provenance->external_id) {
                $identities[] = 'source:'.json_encode([$provenance->source, $provenance->external_id], JSON_THROW_ON_ERROR);
            }
            $identities = array_fill_keys($identities, true);
            $duplicate = array_intersect_key($keys, $identities) !== [];
            $keys += $identities;
            if ($duplicate) {
                $duplicates++;
                continue;
            }
            $candidates[] = [...AssistantArtworkSearch::card($work),
                'rank' => $ranked->search($work->id) + 1,
                'artwork_revision' => $display['revision'],
                'source_media_uuid' => $media->uuid,
                'metadata_schema_version' => $canonical['metadata_schema'],
                'vision_prompt_version' => $canonical['prompt_version'],
                'vision_model' => $canonical['vision_model'],
                'identities' => array_keys($identities),
                'fingerprint' => AssistantCanonicalEvidence::fingerprint($canonical),
                'evidence' => $canonical,
                'facts' => array_merge(...array_values(array_column($canonical['facts'], 'units'))),
                'summary' => mb_substr(AssistantRagContext::plainText($work->aiMetadata->summary), 0, 240),
                'image' => $work->thumb_url,
                // Legacy clients labelled the Vision summary f2. It has always been f3.
                'f3_summary_hash' => AssistantCanonicalEvidence::factHash($summary),
                'f2_summary_hash' => AssistantCanonicalEvidence::factHash($summary),
            ];
        }

        return ['target' => $target, 'budget' => $budget, 'ranked' => $ranked->count(), 'visible' => $visible->count(),
            'stale_or_unavailable' => $stale, 'duplicates' => $duplicates, 'candidates' => $candidates];
    }
}
