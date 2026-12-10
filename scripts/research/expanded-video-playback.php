<?php

use App\Models\ArtworkImport;
use App\Services\DemoContent\ExpandedCorpusManifest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local') || count($argv) !== 3) {
    throw new InvalidArgumentException('Use on the local stack: video-review-manifest approved-sha256');
}

$entries = app(ExpandedCorpusManifest::class)->approved($argv[1], $argv[2], ExpandedCorpusManifest::VIDEO);
$verified = [];
foreach ($entries as $key => $entry) {
    $record = ArtworkImport::with(['artwork.media', 'artwork.aiMetadata'])
        ->where('source', $entry['item']['source'])->where('external_id', $entry['item']['external_id'])
        ->firstOrFail();
    $work = $record->artwork;
    $original = $work?->getFirstMedia('artworks');
    $preview = $work?->getFirstMedia('preview');
    if (! $original || ! $preview || ! is_file($original->getPath())
        || ! hash_equals($entry['sha256'], hash_file('sha256', $original->getPath()))
        || (string) $preview->getCustomProperty('source_media_id') !== (string) $original->getKey()
        || $work->indexingEnabled() || $work->aiMetadata !== null) {
        throw new RuntimeException("Video original, preview or indexing state could not be verified [$key].");
    }

    $probe = new Process([config('media-library.ffprobe_path'), '-v', 'error', '-show_format',
        '-show_streams', '-of', 'json', $preview->getPath()], timeout: 30);
    $previewInfo = json_decode($probe->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    if (! in_array('video', array_column($previewInfo['streams'], 'codec_type'), true)) {
        throw new RuntimeException("Preview has no video stream [$key].");
    }
    $ranges = [];
    foreach (['original' => $original, 'preview' => $preview] as $role => $media) {
        $path = parse_url($media->getUrl(), PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/storage/')) {
            throw new RuntimeException("Unexpected video media route [$key].");
        }
        $response = Http::timeout(15)->withoutRedirecting()->withHeaders(['Range' => 'bytes=0-4095'])
            ->get('http://web'.$path);
        if ($response->status() !== 206 || strlen($response->body()) !== 4096
            || $response->body() !== file_get_contents($media->getPath(), length: 4096)) {
            throw new RuntimeException("Video range request failed [$key, $role].");
        }
        $ranges[$role] = $response->status();
    }
    $decode = new Process([config('media-library.ffmpeg_path'), '-v', 'error', '-xerror', '-i',
        $preview->getPath(), '-map', '0:v:0', '-f', 'null', '-'], timeout: 45);
    $decode->mustRun();
    $verified[$key] = ['artwork_id' => $work->id, 'sha256' => $entry['sha256'],
        'duration_seconds' => $original->getCustomProperty('duration'),
        'preview_seconds' => (float) $previewInfo['format']['duration'],
        'http_range' => $ranges, 'decoded' => true, 'image_indexing_enabled' => false];
}
echo json_encode($verified, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
