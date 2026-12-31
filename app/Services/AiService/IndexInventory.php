<?php

namespace App\Services\AiService;

use App\Contracts\AiServiceClient;
use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use Illuminate\Support\Str;
use UnexpectedValueException;

final class IndexInventory
{
    public function __construct(
        private AiServiceClient $client,
        private ArtworkIndexInspectionService $inspection,
    ) {}

    public static function validPointId(mixed $value): bool
    {
        return is_string($value) && (Str::isUuid($value)
            || (preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $value)
                && (strlen($value) < 20 || strcmp($value, '18446744073709551615') <= 0)));
    }

    public function fromQdrant(int $limit, ?string $cursor): array
    {
        $page = $this->client->indexInventory($limit, $cursor);
        $points = $page['points'] ?? null;
        $next = $page['next_cursor'] ?? null;
        if (! is_array($points) || ! array_is_list($points) || count($points) > $limit
            || ! array_key_exists('next_cursor', $page)
            || ($next !== null && (! self::validPointId($next) || $next === $cursor || ! $points))) {
            throw new UnexpectedValueException('Invalid inventory page.');
        }
        $seen = [];
        foreach ($points as $point) {
            $id = $point['artwork_id'] ?? null;
            $hash = $point['content_hash'] ?? null;
            if (! self::validPointId($point['id'] ?? null) || isset($seen[$point['id']])
                || ! is_bool($point['public'] ?? null) || ! array_key_exists('artwork_id', $point)
                || ($id !== null && (! is_int($id) || $id < 1))
                || ($hash !== null && (! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/', $hash)))) {
                throw new UnexpectedValueException('Invalid inventory point.');
            }
            $seen[$point['id']] = true;
        }

        $ids = array_filter(array_column($points, 'artwork_id'));
        $existing = Artwork::withoutGlobalScopes()->whereKey($ids)->pluck('id')->flip();
        $eligible = Artwork::publiclyVisible()->where('ai_indexing_enabled', true)->whereKey($ids)->pluck('id')->flip();
        $metadata = ArtworkAiMetadata::whereIn('artwork_id', $ids)
            ->get(['artwork_id', 'status', 'qdrant_point_id', 'content_hash'])->keyBy('artwork_id');
        $rows = [];
        foreach ($points as $point) {
            $id = $point['artwork_id'];
            $meta = $metadata->get($id);
            $state = match (true) {
                $id === null => 'invalid_artwork_id',
                ! $existing->has($id) => 'orphan',
                ! $eligible->has($id) => 'ineligible',
                ! $point['public'] => 'visibility_mismatch',
                ! $meta => 'missing_metadata',
                strtolower((string) $meta->qdrant_point_id) !== strtolower($point['id']) => 'point_mismatch',
                ! $meta->isIndexed() => 'status_mismatch',
                ! $meta->content_hash || ($point['content_hash'] ?? null) !== $meta->content_hash => 'revision_unverified',
                default => 'stored_revision_matches',
            };
            $rows[] = ['point_id' => $point['id'], 'artwork_id' => $id, 'state' => $state];
        }

        return ['rows' => $rows, 'next_cursor' => $next];
    }

    public function fromSql(int $limit, ?string $cursor): array
    {
        $ids = Artwork::publiclyVisible()->where('ai_indexing_enabled', true)
            ->where('id', '>', (int) $cursor)->orderBy('id')->limit($limit + 1)->pluck('id');
        $rows = [];
        $deadline = hrtime(true) + 20_000_000_000;
        foreach ($ids->take($limit) as $id) {
            $result = $this->inspection->inspect($id);
            if (in_array($result['qdrant_status'], ['unavailable', 'collection missing', 'invalid response'], true)) {
                throw new UnexpectedValueException('Could not inspect the index.');
            }
            $rows[] = ['artwork_id' => $id, 'state' => $result['group'],
                'sql' => $result['mysql_status'], 'qdrant' => $result['qdrant_status'], 'reason' => $result['reason']];
            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        $next = $ids->count() > count($rows) ? (string) $rows[array_key_last($rows)]['artwork_id'] : null;

        return ['rows' => $rows, 'next_cursor' => $next];
    }
}
