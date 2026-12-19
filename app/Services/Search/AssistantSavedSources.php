<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantAnswerComposer;
use App\Services\AiService\AssistantRagContext;
use Illuminate\Support\Collection;

class AssistantSavedSources
{
    public function __construct(private AssistantArtworkSearch $search, private AssistantRagContext $context) {}

    public static function reference(Artwork $artwork, array $snapshot, string $fact, ?string $match = null, bool $verifySnapshot = false,
        ?array $qualification = null): array
    {
        return [
            'artwork_id' => $artwork->id,
            'fact_ref' => $fact,
            'revision_hash' => $snapshot['revision'],
            'fact_sha256' => hash('sha256', $snapshot['facts'][$fact]['value']),
            ...($qualification !== null ? [
                'evidence_version' => $qualification['version'],
                'evidence_sha256' => AssistantCanonicalEvidence::compactDigest(AssistantCanonicalEvidence::fingerprint($qualification)),
                'full_fact_sha256' => AssistantCanonicalEvidence::compactDigest(AssistantCanonicalEvidence::factHash($qualification['facts'][$fact])),
            ] : ($verifySnapshot ? ['snapshot_sha256' => self::snapshotHash($snapshot)] : [])),
            ...($match === null ? [] : ['match' => $match]),
        ];
    }

    /**
     * Validate a page or a set of recent turns in one batch. The keys retain the full saved identity.
     *
     * @return array<string, array{reference: array, artwork: Artwork, fact: array}>
     */
    public function resolve(array $references, User $user, ?Collection $visible = null): array
    {
        $references = array_filter($references, fn ($ref) => $this->key($ref) !== null);
        if ($references === []) {
            return [];
        }

        $visible ??= $this->search->visible(collect(array_column($references, 'artwork_id'))->unique(), $user, withMetadata: true);
        $visible = $visible->keyBy('id');
        $catalogMatches = [];
        foreach (collect($references)->filter(fn ($ref) => isset($ref['catalog']))
            ->groupBy(fn ($ref) => json_encode($ref['catalog'], JSON_THROW_ON_ERROR)) as $key => $group) {
            $catalogMatches[$key] = app(AssistantCatalogSearch::class)->currentIds($group->first()['catalog'], $group->pluck('artwork_id'));
        }
        $snapshots = [];
        $qualifications = [];
        $resolved = [];
        foreach ($references as $ref) {
            $id = $ref['artwork_id'];
            $artwork = $visible->get($id);
            if ($artwork === null || (isset($ref['catalog'])
                && ! $catalogMatches[json_encode($ref['catalog'], JSON_THROW_ON_ERROR)]->containsStrict($id))) {
                continue;
            }
            $snapshot = $snapshots[$id] ??= $this->context->snapshot($artwork);
            $fact = $snapshot['facts'][$ref['fact_ref']] ?? null;
            $pinned = isset($ref['snapshot_sha256']);
            $proof = [];
            if (isset($ref['evidence_version'])) {
                $version = $ref['evidence_version'];
                $qualification = $qualifications[$id][$version] ??= AssistantCanonicalEvidence::snapshot($artwork, $snapshot, $version);
                $fullFact = $qualification['facts'][$ref['fact_ref']] ?? null;
                if ($fullFact === null || ! hash_equals(AssistantCanonicalEvidence::compactDigest(
                    AssistantCanonicalEvidence::fingerprint($qualification)), $ref['evidence_sha256'])
                    || ! hash_equals(AssistantCanonicalEvidence::compactDigest(AssistantCanonicalEvidence::factHash($fullFact)), $ref['full_fact_sha256'])) {
                    continue;
                }
                $proof = ['evidence' => AssistantCanonicalEvidence::proof($ref, $qualification)];
            }
            if ($fact !== null && hash_equals($snapshot['revision'], $ref['revision_hash'])
                && hash_equals(hash('sha256', $fact['value']), $ref['fact_sha256'])
                && (! $pinned || hash_equals(self::snapshotHash($snapshot), $ref['snapshot_sha256']))) {
                $reference = self::reference($artwork, $snapshot, $ref['fact_ref'], $ref['match'] ?? null, $pinned,
                    qualification: $proof === [] ? null : $qualification);
                $resolved[$this->key($ref)] = ['reference' => $reference + array_intersect_key($ref, ['catalog' => true]),
                    'artwork' => $artwork, 'fact' => $fact, ...$proof];
            }
        }

        return $resolved;
    }

    public function visible(Collection $ids, User $user): Collection
    {
        return $ids->isEmpty() ? collect() : $this->search->visible($ids->unique()->values(), $user, withMetadata: true)->keyBy('id');
    }

    public function restore(array $references, array $resolved, string $query = '', ?array $displayed = null,
        ?Collection $visible = null, ?array $anchor = null): array
    {
        $answer = [];
        $sources = [];
        $invalidated = [];
        $positions = array_flip(array_values(array_unique(array_column($references, 'artwork_id'))));
        $origin = $anchor ? $visible?->get($anchor['id']) : null;
        if ($origin && ($origin->aiMetadata?->content_hash !== $anchor['revision']
            || $this->context->snapshot($origin)['revision'] !== $anchor['revision'])) {
            $origin = null;
        }
        foreach ($references as $ref) {
            if (is_int($ref['artwork_id'] ?? null) && (isset($ref['snapshot_sha256']) || isset($ref['catalog']) || array_key_exists('evidence_version', $ref))
                && ! isset($resolved[$this->key($ref) ?? ''])) {
                $invalidated[$ref['artwork_id']] = true;
            }
        }
        if ($displayed !== null) {
            foreach ($displayed as $index => $card) {
                $work = $visible?->get($card['id']);
                if ($work !== null && ! isset($invalidated[$work->id])
                    && hash_equals($card['revision'], $this->context->snapshot($work)['revision'])) {
                    $sources[$work->id] = ['source_ref' => $card['ref'] ?? 's'.($index + 1), 'position' => $index + 1,
                        ...array_intersect_key($card, ['match_group' => true]), ...AssistantArtworkSearch::card($work),
                        ...($origin ? ['recommendation' => app(ArtworkEvidence::class)->recommendation($origin, $work, 'vector')] : [])];
                }
            }
        }
        foreach ($references as $ref) {
            $entry = $resolved[$this->key($ref) ?? ''] ?? null;
            if ($entry === null) {
                continue;
            }
            $id = $ref['artwork_id'];
            if ($displayed !== null && ! isset($sources[$id])) {
                continue;
            }
            $match = $ref['match'] ?? null;
            $sources[$id] ??= ['source_ref' => 's'.($positions[$id] + 1),
                ...($positions[$id] !== count($sources) ? ['position' => $positions[$id] + 1] : []), ...AssistantArtworkSearch::card($entry['artwork'])];
            $answer[] = [
                'source_ref' => $sources[$id]['source_ref'],
                'fact_ref' => $ref['fact_ref'],
                'text' => $this->context->render($ref['fact_ref'], $entry['fact']['value'], $match, $query),
                ...($match === null ? [] : ['match' => $match]),
                ...(isset($entry['evidence']) ? ['evidence' => $entry['evidence']] : []),
            ];
        }

        return [
            'answer' => $answer,
            'sources' => array_values($sources),
            'source_status' => match (true) {
                $displayed !== null && $displayed !== [] && $sources === [] => 'unavailable',
                $displayed !== null && (count($sources) < count($displayed) || count($answer) < count($references)) => 'partial',
                $displayed !== null && $sources !== [] => 'available',
                $references === [] => 'none',
                $answer === [] => 'unavailable',
                count($answer) < count($references) => 'partial',
                default => 'available',
            },
        ];
    }

    /**
     * Run under the short append transaction, after locking the conversation.
     */
    public function confirm(array $result, User $owner, bool $remember = false): array
    {
        $ids = collect(array_column($result['sources'], 'artwork_id'));
        if ($ids->isEmpty()) {
            return [];
        }

        $anchor = $result['similar_anchor'] ?? null;
        $checkedIds = $anchor === null ? $ids : $ids->concat([$anchor['id']])->unique()->values();
        $locked = Artwork::withoutGlobalScopes()->whereKey($checkedIds->all())->orderBy('id')->lockForUpdate()->get(['id', 'user_id']);
        User::withoutGlobalScopes()->whereKey($locked->pluck('user_id')->unique()->all())
            ->orderBy('id')->lockForUpdate()->get(['id']);
        $visible = $this->search->visible($checkedIds, $owner, withMetadata: true)->keyBy('id');
        if ($anchor !== null) {
            $work = $visible->get($anchor['id']);
            abort_if($work === null || ! $work->aiMetadata?->isIndexed() || $work->aiMetadata->content_hash !== $anchor['revision']
                || ! hash_equals($anchor['revision'], $this->context->snapshot($work)['revision']), 409, 'Sources changed during processing.');
        }

        foreach ($result['sources'] as $source) {
            $artwork = $visible->get($source['artwork_id']);
            abort_if($artwork === null || $source['title'] !== $artwork->title, 409, 'Sources changed during processing.');
        }
        $references = $result['references'];
        $scope = $result['scope'];
        $resolved = $this->resolve([...$references, ...$scope], $owner, $visible);
        foreach ($references as $ref) {
            abort_unless(isset($resolved[$this->key($ref)]), 409, 'Sources changed during processing.');
        }

        // Restricted card-only results must still have a verified reference from that same scope.
        $scopedIds = [];
        foreach ($scope as $ref) {
            if (isset($resolved[$this->key($ref)])) {
                $scopedIds[$ref['artwork_id']] = true;
            }
        }
        foreach (array_column($scope, 'artwork_id') as $id) {
            abort_unless(isset($scopedIds[$id]), 409, 'Sources changed during processing.');
        }

        $pinned = collect($references)->filter(fn ($ref) => isset($ref['evidence_version']) || isset($ref['catalog']))->keyBy('artwork_id');

        return $remember ? array_map(fn ($source) => [
            'id' => $source['artwork_id'],
            'revision' => $this->context->snapshot($visible->get($source['artwork_id']))['revision'],
            'ref' => $source['source_ref'],
            ...array_intersect_key($source, ['match_group' => true]),
            ...array_intersect_key($pinned->get($source['artwork_id'], []),
                ['evidence_version' => true, 'evidence_sha256' => true, 'fact_ref' => true, 'fact_sha256' => true, 'catalog' => true]),
        ], $result['sources']) : [];
    }

    private function key(mixed $ref): ?string
    {
        if (! is_array($ref) || ! is_int($ref['artwork_id'] ?? null) || $ref['artwork_id'] < 1
            || ! is_string($ref['fact_ref'] ?? null) || ! preg_match(AssistantRagContext::FACT_REF_PATTERN, $ref['fact_ref'])
            || ! is_string($ref['revision_hash'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $ref['revision_hash'])
            || ! is_string($ref['fact_sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $ref['fact_sha256'])
            || (array_key_exists('snapshot_sha256', $ref)
                && (! is_string($ref['snapshot_sha256']) || ! preg_match('/\A[a-f0-9]{64}\z/', $ref['snapshot_sha256'])))
            || (array_key_exists('match', $ref) && (! in_array($ref['match'], AssistantAnswerComposer::MATCHES, true)
                || in_array($ref['fact_ref'], ['f7', 'f8'], true)))) {
            return null;
        }

        $versioned = array_intersect_key($ref, ['evidence_version' => true, 'evidence_sha256' => true, 'full_fact_sha256' => true]);
        if ($versioned !== [] && (! AssistantCanonicalEvidence::version($ref['evidence_version'] ?? null) || isset($ref['snapshot_sha256'])
            || ! isset($ref['match']) || ! in_array($ref['fact_ref'], AssistantConstraintEvidence::VISION_FACTS, true)
            || ! array_all(['evidence_sha256', 'full_fact_sha256'], fn ($key) => AssistantCanonicalEvidence::validCompactDigest($ref[$key] ?? null)))) {
            return null;
        }
        if (isset($ref['catalog']) && (! is_array($ref['catalog'])
            || ! in_array($ref['catalog']['kind'] ?? null, AssistantCatalogSearch::FIELDS, true)
            || (! is_string($ref['catalog']['value'] ?? null) && ! is_int($ref['catalog']['value'] ?? null)))) {
            return null;
        }

        return implode(':', [$ref['artwork_id'], $ref['fact_ref'], $ref['revision_hash'], $ref['fact_sha256'], $ref['snapshot_sha256'] ?? '',
            $ref['evidence_version'] ?? '', $ref['evidence_sha256'] ?? '', $ref['full_fact_sha256'] ?? '',
            isset($ref['catalog']) ? json_encode($ref['catalog'], JSON_THROW_ON_ERROR) : '']);
    }

    private static function snapshotHash(array $snapshot): string
    {
        return hash('sha256', AssistantRagContext::inputJson($snapshot));
    }
}
