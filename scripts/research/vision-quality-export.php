<?php

use App\Models\AiProcessingRun;
use App\Models\Artwork;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = '/study';
$previous = json_decode(file_get_contents('/previous/inputs.json'), true, flags: JSON_THROW_ON_ERROR);
$originals = array_column($previous['images'], null, 'artwork_id');
$models = Artwork::withoutGlobalScopes()->with(['aiMetadata', 'provenance', 'tags', 'media'])->orderBy('id')->get();
$runs = AiProcessingRun::query()->where('operation', 'analyze_and_index')->where('status', 'success')
    ->orderBy('id')->get(['artwork_id', 'parameters', 'finished_at', 'latency_ms']);
$latest = $runs->keyBy('artwork_id');
$fields = ['summary', 'objects', 'themes', 'styles', 'mood', 'colors', 'tags_ru', 'tags_en', 'confidence'];
$eligible = [];
$audit = [];
foreach ($models as $work) {
    $metadata = $work->aiMetadata;
    $provenance = $work->provenance;
    $media = $work->getFirstMedia('artworks');
    $public = $work->is_published && ! $work->is_private && ! $work->is_blocked;
    $description = trim((string) $work->description);
    $title = trim((string) $work->title);
    $technical = (bool) preg_match('~\.(?:jpg|jpeg|png|webp|tiff?|gif|mp4|webm)$|^(?:IMG|DSC|PXL|DCIM|file|image)[_ -]*\d|^\d{5,}$|^[a-f0-9]{24,}$~iu', $title);
    $generic = (bool) preg_match('~^(?:untitled|без названия|image|image file|photo|фото|photograph|picture|unknown|unknown title)[.! ]*$~iu', $title);
    $run = $latest->get($work->id);
    $analysisSource = ($run?->finished_at && $metadata?->indexed_at && abs($run->finished_at->diffInSeconds($metadata->indexed_at)) < 15
        && ($run->parameters['hash'] ?? $run->parameters['content_hash'] ?? $metadata->content_hash) === $metadata->content_hash)
        ? ($run->parameters['analysis_source'] ?? null) : null;
    $audit[] = [
        'id' => $work->id, 'public' => $public, 'type' => $work->type, 'demo' => (bool) $work->is_demo,
        'ai_allowed' => $work->indexingEnabled(), 'status' => $metadata?->status,
        'content_hash' => $metadata?->content_hash, 'point' => $metadata?->qdrant_point_id,
        'title_hash' => hash('sha256', $title), 'description_hash' => hash('sha256', $description),
        'category' => $provenance?->primary_category, 'source' => $provenance?->source, 'license' => $provenance?->license,
        'vision_model' => $metadata?->vision_model, 'chat_model' => $metadata?->chat_model,
        'embedding_model' => $metadata?->embedding_model, 'embedding_dimension' => $metadata?->embedding_dimension,
        'schema_version' => $metadata?->metadata_schema_version, 'prompt_version' => $metadata?->prompt_version,
        'metadata' => $metadata?->only($fields), 'analysis_source' => $analysisSource, 'job_ms' => $run?->latency_ms,
        'attempts' => $analysisSource ? ($run->parameters['vision_attempts'] ?? []) : [],
        'title_technical' => $technical, 'title_generic' => $generic, 'title_empty' => $title === '',
        'title_equals_filename' => $media && mb_strtolower($title) === mb_strtolower($media->file_name),
        'description_chars' => mb_strlen($description), 'description_url' => (bool) preg_match('~https?://~i', $description),
        'description_template' => (bool) preg_match('~^\s*(?:Автор оригинала|Источник|Лицензия|Предметы и классификация):~miu', $description),
        'description_mixed_script' => (bool) preg_match('/\p{Cyrillic}/u', $description) && (bool) preg_match('/\p{Latin}/u', $description),
        'tags' => $work->tags->pluck('name')->all(),
    ];
    if (! $public || $work->type !== 'image' || ! $media || ! is_file($media->getPath())) {
        continue;
    }
    $eligible[$work->id] = [
        'id' => $work->id, 'title' => $title, 'description' => $description, 'media_uuid' => $media->uuid,
        'path' => $media->getPath(), 'tags' => $work->tags->pluck('name')->all(),
        'metadata' => $metadata?->only($fields), 'category' => $provenance?->primary_category,
        'provenance' => $provenance?->only(['source', 'external_id', 'creator_name', 'source_url', 'license', 'license_url',
            'attribution_text', 'original_date', 'original_medium', 'original_description']),
        'title_technical' => $technical || $generic,
    ];
}
$points = [];
$offset = null;
do {
    $payload = ['limit' => 256, 'with_vector' => false, 'with_payload' => ['artwork_id', 'content_hash', 'schema_version', 'prompt_version']];
    if ($offset !== null) {
        $payload['offset'] = $offset;
    }
    $page = Http::timeout(10)->post('http://qdrant:6333/collections/librarystroll_artworks/points/scroll', $payload)->throw()->json('result');
    array_push($points, ...$page['points']);
    $offset = $page['next_page_offset'];
} while ($offset !== null);

$fingerprint = hash('sha256', json_encode([array_map(fn ($row) => array_intersect_key($row, array_flip([
    'id', 'title_hash', 'description_hash', 'content_hash', 'point', 'status', 'license', 'source',
])), $audit), $points], JSON_THROW_ON_ERROR));
$encoded = fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
if (in_array('--fingerprint', $argv, true)) {
    echo $encoded(['fingerprint' => $fingerprint, 'points' => count($points), 'works' => count($audit)]).PHP_EOL;
    exit;
}
if (in_array('--title-review', $argv, true)) {
    $review = [];
    foreach ($audit as $entry) {
        $row = $eligible[$entry['id']] ?? null;
        if ($row === null || ! ($entry['title_technical'] || $entry['title_generic'])) {
            continue;
        }
        $file = 'originals/title-'.$row['id'].'.image';
        if (! copy($row['path'], $root.'/'.$file)) {
            throw new RuntimeException('Could not stage the title review original.');
        }
        unset($row['path']);
        $review[] = [...$row, 'file' => $file];
    }
    file_put_contents($root.'/title-review.json', $encoded($review));
    exit;
}
file_put_contents($root.'/catalog.json', $encoded(['works' => $audit, 'points' => $points, 'fingerprint' => $fingerprint,
    'run_counts' => $runs->countBy(fn ($run) => $run->parameters['analysis_source'] ?? 'unknown')->all()]));
$groups = [];
foreach (array_diff_key($eligible, $originals) as $id => $row) {
    $groups[$row['category'] ?? 'uncategorized'][$id] = hash('sha256', 'vision-v1-panel:'.$id);
}
ksort($groups);
foreach ($groups as &$group) {
    asort($group);
}
unset($group);
$extra = [];
while (count($extra) < 40 && $groups !== []) {
    foreach ($groups as $category => &$group) {
        if (count($extra) === 40) {
            break;
        }
        $extra[] = array_key_first($group);
        unset($group[array_key_first($group)]);
        if ($group === []) {
            unset($groups[$category]);
        }
    }
    unset($group);
}
if (! is_dir($root.'/originals')) {
    mkdir($root.'/originals', 0775, true);
}
$panel = [];
foreach ([...array_keys($originals), ...$extra] as $id) {
    $row = $eligible[$id] ?? throw new RuntimeException('Previously archived original is no longer public and available.');
    $hash = hash_file('sha256', $row['path']);
    if (isset($originals[$id]) && ($originals[$id]['original_sha256'] !== $hash || $originals[$id]['media_uuid'] !== $row['media_uuid'])) {
        throw new RuntimeException('Archived original differs from the current public original.');
    }
    $file = 'originals/'.$id.'.image';
    if (! copy($row['path'], $root.'/'.$file)) {
        throw new RuntimeException('Could not stage the public original.');
    }
    unset($row['path']);
    $panel[] = [...$row, 'file' => $file, 'sha256' => $hash, 'archived' => isset($originals[$id])];
}
file_put_contents($root.'/panel.json', $encoded(['vision_digest' => $previous['vision_digest'], 'images' => $panel]));
echo $encoded(['works' => count($audit), 'points' => count($points), 'panel' => count($panel), 'fingerprint' => $fingerprint]).PHP_EOL;
