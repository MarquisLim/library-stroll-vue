<?php

use App\Services\AiService\VisionImageInput;
use App\Services\ArtworkImport\ArtworkImageDownloader;
use App\Services\DemoContent\ContentItem;
use App\Services\DemoContent\ExpandedCorpusManifest;
use App\Services\DemoContent\Manifest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Http\Client\RequestException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local') || ! isset($argv[1], $argv[2])) {
    throw new RuntimeException('Use the local Docker research environment and its study directory.');
}
$manifestPath = $argv[1];
$root = $argv[2];
$state = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
$entries = app(ExpandedCorpusManifest::class)->approved($manifestPath, hash_file('sha256', $manifestPath), ExpandedCorpusManifest::IMAGE);
$pilot = array_filter($entries, fn ($entry) => ($entry['source_of_selection'] ?? null) === 'vision-quality');
if (count($pilot) !== 50) {
    throw new RuntimeException('Expected the original 50 pilot selections.');
}
File::ensureDirectoryExists($root);
$manifest = app(Manifest::class);
$output = $root.'/inputs.json';
$plan = is_file($output) ? json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR)
    : ['baseline' => $argv[3] ?? null, 'pilot_sha256' => $state['pilot_sha256'], 'holdout_executed' => false,
        'context_ids' => [], 'models' => [], 'variants' => [['A', 'normalized', 'none'], ['B', 'normalized', 'none']],
        'images' => [], 'skipped' => []];
if ($plan['pilot_sha256'] !== $state['pilot_sha256']) {
    throw new RuntimeException('Pilot selections changed.');
}
$finished = array_fill_keys(array_column($plan['images'], 'id'), true);
$blocked = [];
foreach ($pilot as $key => $entry) {
    if (isset($finished[$key])) {
        continue;
    }
    $item = new ContentItem(...$entry['item']);
    if (isset($blocked[$item->source])) {
        $plan['skipped'][$key] = 'source_paused';
        continue;
    }
    $file = null;
    try {
        $start = hrtime(true);
        $cached = ExpandedCorpusManifest::cached($manifestPath, $entry['sha256']);
        $file = $cached ?? app(ArtworkImageDownloader::class)->download($item->media_url, $item->source);
        $downloadMs = $cached ? null : round((hrtime(true) - $start) / 1e6, 3);
        $input = app(VisionImageInput::class)->prepare($file);
        if (! hash_equals($entry['sha256'], $input['original_sha256'])) {
            $plan['skipped'][$key] = 'source_bytes_changed';
            continue;
        }
        app(ExpandedCorpusManifest::class)->cache($manifestPath, $entry['sha256'], $file);
        $name = $entry['sha256'].'-1024.jpg';
        file_put_contents("$root/$name", $input['bytes'], LOCK_EX);
        unset($input['bytes']);
        $plan['images'][] = ['id' => $key, 'category' => $entry['category'], 'title' => $item->original_title,
            'author' => $item->creator_name, 'description' => $item->original_description,
            'source_url' => $item->source_url, 'attribution' => $item->attribution_text, 'license' => $item->license,
            'description_provenance' => $item->original_metadata['description_provenance'] ?? null,
            'tags' => $item->original_tags, 'bytes' => filesize($file), 'download_ms' => $downloadMs, 'receipt' => $input,
            'inputs' => ['normalized' => ['file' => $name, 'sha256' => $input['input_sha256'], 'dimensions' => $input['input_dimensions']]]];
        unset($plan['skipped'][$key]);
        echo $key.' '.($cached ? 'reused' : 'downloaded').PHP_EOL;
    } catch (Throwable $error) {
        $reason = $error instanceof RequestException ? 'http_'.$error->response->status() : $error::class;
        $plan['skipped'][$key] = $reason;
        if (in_array($reason, ['http_429', 'http_403'], true) || $error->getMessage() === 'Media source paused for Retry-After') {
            $blocked[$item->source] = true;
        }
        echo $key.' '.$reason.PHP_EOL;
    } finally {
        if ($file && ($cached ?? null) !== $file) {
            @unlink($file);
        }
        $manifest->save($output, $plan);
    }
}
$manifest->save($output, $plan);
echo json_encode(['ready' => count($plan['images']), 'skipped' => array_count_values($plan['skipped'])], JSON_THROW_ON_ERROR).PHP_EOL;
