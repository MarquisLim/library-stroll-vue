<?php

// Run from the Laravel root. Qdrant scroll reads payloads without vectors.
use App\Models\Artwork;
use App\Models\ArtworkAiMetadata;
use App\Services\AiService\ArtworkIndexingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
DB::statement('START TRANSACTION READ ONLY');
try {
    $points = [];
    $offset = null;
    $errors = [];
    do {
        $result = Http::timeout(15)->post('http://qdrant:6333/collections/librarystroll_artworks/points/scroll', [
            'limit' => 256, 'offset' => $offset, 'with_vector' => false,
            'with_payload' => ['artwork_id', 'content_hash', 'schema_version', 'prompt_version',
                'is_published', 'is_private', 'is_blocked'],
        ])->throw()->json('result');
        foreach ($result['points'] as $point) {
            $id = $point['payload']['artwork_id'];
            if (isset($points[$id])) {
                $errors['duplicate'][] = $id;
            }
            $points[$id] = $point;
        }
        $offset = $result['next_page_offset'] ?? null;
    } while ($offset !== null);

    $counts = ['unique_points' => count($points), 'metadata' => ArtworkAiMetadata::count()];
    $indexer = app(ArtworkIndexingService::class);
    foreach (Artwork::publiclyVisible()->with(['media', 'aiMetadata', 'tags' => fn ($q) => $q->orderBy('name')])->lazyById(128) as $work) {
        $id = $work->id;
        $metadata = $work->aiMetadata;
        $key = $work->type.'/'.($metadata?->status ?? 'missing');
        $counts[$key] = ($counts[$key] ?? 0) + 1;
        if ($metadata?->status !== 'indexed') {
            $errors[$key][] = $id;
            continue;
        }
        $point = $points[$id] ?? null;
        if (! $point) {
            $errors['missing_point'][] = $id;
            continue;
        }
        unset($points[$id]);
        $payload = $point['payload'];
        $hash = $indexer->contentHash($work, sortedTagNames: $work->tags->pluck('name')->all());
        foreach ([
            'media' => $work->getFirstMedia('artworks')?->uuid !== $metadata->source_media_uuid,
            'hash' => $hash !== $metadata->content_hash,
            'point_hash' => $hash !== ($payload['content_hash'] ?? null),
            'point_id' => (string) $metadata->qdrant_point_id !== (string) $point['id'],
            'schema' => $metadata->metadata_schema_version !== ($payload['schema_version'] ?? null),
            'prompt' => $metadata->prompt_version !== ($payload['prompt_version'] ?? null),
            'visibility' => ! $payload['is_published'] || $payload['is_private'] || $payload['is_blocked'],
        ] as $name => $mismatch) {
            if ($mismatch) {
                $errors[$name][] = $id;
            }
        }
    }
    $errors['unexpected_points'] = array_keys($points);
    echo json_encode([$counts, array_map('count', $errors), array_map(fn ($ids) => array_slice($ids, 0, 5), $errors)]).PHP_EOL;
} finally {
    DB::statement('ROLLBACK');
}
