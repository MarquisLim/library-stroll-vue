<?php

namespace App\Services\Search;

/** Compare both orders on exactly the same eligible set. No embedding export required. */
final class ProposalRanking
{
    public static function compare(array $cards, int $target): array
    {
        $eligible = collect($cards)->where('state', 'confirmed')->sortBy([['rank', 'asc'], ['artwork_id', 'asc']]);
        $remaining = $eligible->pluck('artwork_id')->all();
        $first = array_slice($remaining, 0, $target);
        $terms = [];
        $ranks = [];
        foreach ($eligible as $card) {
            $id = $card['artwork_id'];
            $ranks[$id] = $card['rank'];
            $terms[$id] = array_fill_keys(preg_split('/\s+/u', implode(' ', $card['facts']), -1, PREG_SPLIT_NO_EMPTY), true);
        }
        $max = $ranks ? max($ranks) : 1;
        $similarity = static function ($a, $b) use ($terms): float {
            return count(array_intersect_key($terms[$a], $terms[$b])) / max(1, count($terms[$a] + $terms[$b]));
        };
        $mmr = $nearest = [];
        while ($remaining && count($mmr) < $target) {
            $best = -INF;
            foreach ($remaining as $key => $id) {
                $relevance = 1 - ($ranks[$id] - 1) / max(1, $max - 1);
                $score = 0.65 * $relevance - 0.35 * ($nearest[$id] ?? 0);
                if ($score > $best) {
                    $best = $score;
                    $chosen = $key;
                }
            }
            $winner = $remaining[$chosen];
            $mmr[] = $winner;
            unset($remaining[$chosen]);
            foreach ($remaining as $id) {
                $nearest[$id] = max($nearest[$id] ?? 0, $similarity($id, $winner));
            }
        }
        $diversity = static function (array $order) use ($similarity): ?float {
            $distances = [];
            foreach ($order as $i => $id) {
                foreach (array_slice($order, 0, $i) as $other) {
                    $distances[] = 1 - $similarity($id, $other);
                }
            }

            return $distances ? round(array_sum($distances) / count($distances), 4) : null;
        };

        return ['first' => $first, 'mmr' => $mmr, 'diversity' => ['first' => $diversity($first), 'mmr' => $diversity($mmr)]];
    }
}
