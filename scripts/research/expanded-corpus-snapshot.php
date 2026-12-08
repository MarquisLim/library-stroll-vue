<?php

use App\Models\Artwork;
use App\Services\DemoContent\Manifest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('local') || ! isset($argv[1], $argv[2]) || is_file($argv[1])) {
    throw new RuntimeException('Use a new output path on the local research stack.');
}

$collection = rawurlencode('librarystroll_artworks');
$qdrant = Http::baseUrl('http://qdrant:6333')->timeout(20)->withoutRedirecting();
$info = $qdrant->get("/collections/$collection")->throw()->json('result');
$catalog = [];
foreach (Artwork::publiclyVisible()->with(['media', 'aiMetadata', 'provenance'])->orderBy('id')->lazy(100) as $work) {
    $media = $work->getFirstMedia('artworks');
    $original = $media && is_file($path = $media->getPath()) ? hash_file('sha256', $path) : null;
    $meta = $work->aiMetadata;
    $catalog[$work->id] = ['id' => $work->id, 'type' => $work->type, 'original_sha256' => $original,
        'revision' => hash('sha256', json_encode([$work->title, $work->description, $work->user_id], JSON_THROW_ON_ERROR)),
        'metadata' => $meta?->only(['status', 'content_hash', 'qdrant_point_id', 'metadata_schema_version', 'prompt_version',
            'vision_model', 'embedding_model', 'source_media_uuid']),
        'theme' => $work->provenance?->primary_category, 'source' => $work->provenance?->source,
        'license' => $work->provenance?->license];
}
$vectors = [];
$offset = null;
do {
    $body = ['limit' => 64, 'with_vector' => true, 'with_payload' => ['artwork_id', 'content_hash']];
    if ($offset !== null) {
        $body['offset'] = $offset;
    }
    $page = $qdrant->post("/collections/$collection/points/scroll", $body)->throw()->json('result');
    foreach ($page['points'] as $point) {
        if (isset($catalog[$point['payload']['artwork_id'] ?? 0])) {
            $vectors[(string) $point['id']] = $point;
        }
    }
    $offset = $page['next_page_offset'];
} while ($offset !== null);
ksort($vectors, SORT_STRING);

$balanced = app(Manifest::class)->path(42, 'balanced');
$archives = [];
foreach (['5.4-2d-1/frozen-final.ndjson', '5.4-2d-3/frozen.sha256.json', '5.4-2d-3/catalog-before.json',
    '5.4-2d-3/vector-before.json'] as $artifact) {
    $source = rtrim($argv[2], '/').'/'.$artifact;
    $archives[$artifact] = is_file($source) ? hash_file('sha256', $source) : null;
}
$snapshot = [
    'version' => 1, 'git_sha' => $argv[3] ?? null, 'captured_at' => now()->toIso8601String(),
    'works' => array_values($catalog), 'vectors' => array_values($vectors),
    'collection' => ['points_count' => $info['points_count'], 'parameters' => $info['config']['params']],
    'balanced_42' => is_file($balanced) ? ['sha256' => hash_file('sha256', $balanced),
        'document' => json_decode(file_get_contents($balanced), true, flags: JSON_THROW_ON_ERROR)] : null,
    'archive_sha256' => $archives,
];
app(Manifest::class)->save($argv[1], $snapshot);
echo json_encode(['works' => count($catalog), 'types' => array_count_values(array_column($catalog, 'type')),
    'missing_originals' => count(array_filter($catalog, fn ($row) => ! $row['original_sha256'])),
    'vectors' => count($vectors), 'qdrant_points' => $info['points_count'],
    'balanced_42_sha256' => $snapshot['balanced_42']['sha256'] ?? null, 'archive_sha256' => $archives,
    'sha256' => hash_file('sha256', $argv[1])], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
