<?php

use App\Models\Artwork;
use App\Models\ArtworkImport;
use App\Models\Collection;
use App\Models\User;
use App\Services\Search\CollectionCandidatePool;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$user = User::query()->where('is_blocked', false)->whereDoesntHave('roles',
    fn ($roles) => $roles->whereIn('name', ['Admin', 'SuperAdmin']))->firstOrFail();
$pool = app(CollectionCandidatePool::class);
$manifest = config('demo_content.root').'/manifests/balanced-42.json';
$state = is_file($manifest) ? json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR) : [];
$collectionCounts = fn () => ['collections' => Collection::query()->count(), 'pivot' => DB::table('artwork_collection')->count()];
$before = $collectionCounts();
echo json_encode(['catalog' => [
    'manifest_sha256' => $state === [] ? null : hash_file('sha256', $manifest),
    'manifest_counts' => $state['counts'] ?? null,
    'public_images' => Artwork::publiclyVisible()->where('type', 'image')->count(),
    'ai_allowed' => Artwork::publiclyVisible()->where('type', 'image')->where('ai_indexing_enabled', true)->count(),
    'public_demo_images' => Artwork::publiclyVisible()->where('type', 'image')->where('is_demo', true)->count(),
    'import_records' => ArtworkImport::query()->count(),
]], JSON_THROW_ON_ERROR).PHP_EOL;

foreach (['mountain landscapes', 'Portrait photography', 'historic vehicles'] as $query) {
    foreach ([10, 20, 50] as $target) {
        $started = hrtime(true);
        $expanded = in_array('--expanded', $argv, true);
        $snapshot = $pool->retrieve($query, $user, $target, $expanded);
        $pages = array_chunk(array_column($snapshot['candidates'], 'artwork_id'), 10);
        echo json_encode(['query' => $query, 'ms' => round((hrtime(true) - $started) / 1e6, 3),
            ...$snapshot, 'expanded' => $expanded, 'page_sizes' => array_map(count(...), $pages),
            'page_ids_distinct' => count(array_unique(array_merge(...$pages))) === count($snapshot['candidates']),
        ], JSON_THROW_ON_ERROR).PHP_EOL;
    }
}

echo json_encode(['collections_and_pivot_unchanged' => $before === $collectionCounts()], JSON_THROW_ON_ERROR).PHP_EOL;
