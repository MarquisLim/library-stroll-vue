<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantProfiles;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('local') || DB::getDriverName() !== 'mysql'
    || config('ai.assistant_preset') !== ['id' => 'grounded-v1', 'version' => '1.2']) {
    throw new RuntimeException('Local MySQL and grounded-v1 1.2 are required.');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
$user = new User(['is_blocked' => false]);
$search = app(AssistantArtworkSearch::class);
$ids = Artwork::publiclyVisible()->where('type', 'image')->where('ai_indexing_enabled', true)->orderBy('id')->pluck('id');
$works = $ids->chunk(100)->flatMap(fn ($chunk) => $search->visible($chunk, $user, withMetadata: true))->keyBy('id');
$roster = $works->map(function (Artwork $work) {
    $media = $work->getFirstMedia('artworks');
    $metadata = $work->aiMetadata;

    return ['id' => $work->id, 'demo' => (bool) $work->is_demo, 'source_uuid' => $media->uuid, 'bytes' => $media->size,
        'status' => $metadata?->status, 'schema' => $metadata?->metadata_schema_version, 'prompt' => $metadata?->prompt_version,
        'vision_model' => $metadata?->vision_model, 'embedding_model' => $metadata?->embedding_model,
        'revision' => hash('sha256', json_encode([$work->updated_at, $media->updated_at, $metadata?->content_hash,
            $metadata?->summary, $metadata?->objects, $metadata?->styles, $metadata?->colors,
            $metadata?->tags_ru, $metadata?->tags_en, $metadata?->themes], JSON_THROW_ON_ERROR))];
})->values();

if (($argv[1] ?? '') === 'copy') {
    $selection = json_decode(file_get_contents('/audit-selection.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest = [];
    foreach ($selection as $id) {
        $work = $works->get($id);
        if ($work === null) {
            continue;
        }
        $media = $work->getFirstMedia('artworks');
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$media->mime_type] ?? null;
        if ($ext === null) {
            continue;
        }
        $input = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
        $sha = hash('sha256', $input);
        $name = $sha.'.'.$ext;
        if (file_put_contents('/audit-images/'.$name, $input) !== strlen($input)) {
            throw new RuntimeException('Could not copy original.');
        }
        $manifest[$id] = ['image' => $name, 'sha256' => $sha, 'bytes' => strlen($input), 'title' => $work->title];
    }
    echo json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

$title = $works->filter(fn (Artwork $work) => $work->is_demo && mb_strlen($work->title) >= 8
    && mb_strlen($work->title) <= 55 && ! preg_match('/[«»“"”\r\n]/u', $work->title))
    ->sortBy(fn (Artwork $work) => hash('sha256', '541203:'.$work->id))->firstOrFail();
$settings = config('ai');
$platform = ['preset' => $settings['assistant_preset'], 'profiles' => app(AssistantProfiles::class)->availableIds('search'),
    'modes' => app(AssistantProfiles::class)->availableIds('answer'), 'retrieval' => $settings['search'],
    'caps' => ['history' => $settings['assistant_history']['max_conversations'], 'context' => $settings['assistant_context_enabled']],
    'schema' => $settings['schema_version'], 'prompt' => $settings['prompt_version'], 'roster' => $roster,
    'roster_sha256' => hash('sha256', json_encode($roster, JSON_THROW_ON_ERROR)),
    'fixed_title_target' => ['id' => $title->id, 'title' => $title->title]];
echo json_encode($platform, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
