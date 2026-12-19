<?php

namespace App\Services\Search;

use App\Models\CollectionProposal;
use App\Models\User;
use Illuminate\Support\Arr;
use Throwable;

final class ProposalService
{
    public function __construct(private CollectionCandidatePool $search) {}

    public function create(User $owner, array $criteria): CollectionProposal
    {
        $start = hrtime(true);
        $size = (int) $criteria['size'];
        try {
            $result = $this->search->retrieve($criteria['search'], $owner, $size, expanded: true);
        } catch (Throwable $e) {
            report($e);
            abort(503, 'Поиск временно недоступен. / Search unavailable.');
        }
        $pool = [];
        $selected = [];
        $rankable = [];
        foreach ($result['candidates'] as $row) {
            $decision = CollectionCriteria::check($criteria, $row['evidence']);
            $rankable[] = $row + $decision;
            $pool[] = Arr::except($row, ['image', 'title', 'url', 'facts', 'summary', 'evidence']) + ['rules' => CollectionCriteria::RULES] + $decision;
            if ($decision['state'] === 'confirmed') {
                $selected[] = $row['artwork_id'];
            }
        }
        $ranking = ProposalRanking::compare($rankable, $size);
        $chosen = $ranking[$criteria['diverse'] ? 'mmr' : 'first'];
        $metrics = Arr::except($result, ['candidates']) + [
            'diversity' => $ranking['diversity'], 'replacements' => 0,
            'confirmed' => count($selected), 'shortfall' => max(0, $size - count($selected)),
            'unknown' => count(array_filter($pool, fn ($item) => $item['state'] === 'unknown')),
            'contradicted' => count(array_filter($pool, fn ($item) => $item['state'] === 'contradicted')),
            'conditions' => count($criteria['must']) + count($criteria['avoid']),
            'elapsed_ms' => round((hrtime(true) - $start) / 1e6, 2),
        ];

        return CollectionProposal::create([
            'user_id' => $owner->id, 'criteria' => $criteria, 'pool' => $pool,
            'selection' => $chosen, 'metrics' => $metrics,
            'editor' => $chosen ? app(ProposalCopy::class)->suggest($criteria, $chosen, false) : null,
            'version' => 1, 'expires_at' => now()->addDay(),
        ]);
    }

    // Re-read rights, source, media and evidence even for a previously valid proposal.
    public function current(CollectionProposal $proposal, User $user): array
    {
        $ids = collect(array_column($proposal->pool, 'artwork_id'));
        $result = $this->search->snapshot($ids, $user, $proposal->criteria['size']);
        $fresh = array_column($result['candidates'], null, 'artwork_id');
        $cards = [];
        foreach ($proposal->pool as $entry) {
            $id = $entry['artwork_id'];
            $row = $fresh[$id] ?? null;
            if ($row && ($entry['rules'] ?? null) === CollectionCriteria::RULES && $row['fingerprint'] === $entry['fingerprint'] && $row['identities'] === $entry['identities']) {
                $cards[$id] = $entry + $row;
            }
        }

        return $cards;
    }

    public function present(CollectionProposal $proposal, User $user): array
    {
        $cards = $this->current($proposal, $user);
        $public = static function ($card) {
            $view = Arr::only($card, ['artwork_id', 'title', 'url', 'image', 'summary', 'checks', 'rank', 'state']);
            foreach ($view['checks'] as &$check) {
                $check['evidence'] = array_map(fn ($e) => Arr::except($e, ['revision']), $check['evidence'] ?? []);
            }

            return $view;
        };
        $selected = array_map(fn ($id) => isset($cards[$id]) ? $public($cards[$id]) : null, $proposal->selection);
        $unused = collect($cards)->except($proposal->selection);

        return $proposal->only(['id', 'version', 'criteria', 'metrics', 'expires_at', 'editor']) + [
            'outdated' => collect($proposal->pool)->contains(fn ($item) => ($item['rules'] ?? null) !== CollectionCriteria::RULES),
            'collections' => \App\Models\Collection::choices(),
            'orders' => ProposalRanking::compare($cards, $proposal->criteria['size']),
            'selected' => $selected,
            'possible' => $unused->where('state', 'unknown')->map($public)->values(),
            'reserve' => $unused->where('state', 'confirmed')->map($public)->values(),
        ];
    }
}
