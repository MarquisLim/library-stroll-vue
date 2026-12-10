<?php

use App\Models\AiProcessingRun;
use App\Models\ArtworkImport;
use App\Services\DemoContent\ExpandedCorpusManifest;
use App\Services\DemoContent\Manifest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('local') || count($argv) !== 5) {
    throw new InvalidArgumentException('Use on the local stack: manifest approved-sha256 start take');
}
$start = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$take = filter_var($argv[4], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
if ($start === false || $take === false) {
    throw new InvalidArgumentException('Invalid batch range.');
}
$entries = app(ExpandedCorpusManifest::class)->approved($argv[1], $argv[2], ExpandedCorpusManifest::IMAGE);
$batch = array_slice($entries, $start, $take, preserve_keys: true);
if (count($batch) !== $take) {
    throw new InvalidArgumentException('Batch extends beyond the reviewed records.');
}
$file = app(Manifest::class)->path(ExpandedCorpusManifest::SEED, ExpandedCorpusManifest::IMAGE);
$checkpoint = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;
if ($checkpoint !== null && ($checkpoint['approved_sha256'] ?? null) !== $argv[2]) {
    throw new InvalidArgumentException('Importer checkpoint refers to a different review.');
}

$rows = [];
$statuses = [];
$bytes = 0;
foreach ($batch as $key => $entry) {
    $saved = $checkpoint['entries'][$key] ?? null;
    $state = $saved['status'] ?? 'not_imported';
    if ($state !== 'imported') {
        $statuses[$state] = ($statuses[$state] ?? 0) + 1;
        continue;
    }
    $id = $saved['artwork_id'];
    $record = ArtworkImport::with(['artwork.aiMetadata', 'artwork.media'])
        ->where('source', $entry['item']['source'])->where('external_id', $entry['item']['external_id'])
        ->where('artwork_id', $id)->first();
    $original = $record?->artwork?->getFirstMedia('artworks');
    if (! $original || ! is_file($original->getPath()) || $record->media_sha256 !== $entry['sha256']
        || ! hash_equals($entry['sha256'], hash_file('sha256', $original->getPath()))) {
        $statuses['invalid_original'] = ($statuses['invalid_original'] ?? 0) + 1;
        continue;
    }
    $meta = $record->artwork->aiMetadata;
    $rows[$id] = ['source_id' => $key, 'artwork_id' => $id,
        'status' => $meta?->status ?? 'not_queued', 'indexing_enabled' => $record->artwork->indexingEnabled(),
        'source_media_current' => $meta === null ? null : $meta->source_media_uuid === $original->uuid,
        'qdrant_point_id' => $meta?->qdrant_point_id, 'schema_version' => $meta?->metadata_schema_version,
        'prompt_version' => $meta?->prompt_version];
    $bytes += filesize($original->getPath());
}

$runs = AiProcessingRun::query()->whereIn('artwork_id', array_keys($rows))
    ->where('operation', 'analyze_and_index')->orderByDesc('id')->get();
$latestSuccess = $runs->where('status', 'success')->unique('artwork_id');
$elapsed = $latestSuccess->pluck('latency_ms')->filter(fn ($value) => $value !== null)->sort()->values();
foreach ($latestSuccess as $run) {
    $rows[$run->artwork_id]['job_latency_ms'] = $run->latency_ms;
    $rows[$run->artwork_id]['analysis_source'] = $run->parameters['analysis_source'] ?? 'unknown';
    $rows[$run->artwork_id]['vision_attempts'] = array_map(
        fn (array $attempt): array => array_intersect_key($attempt, array_flip(['outcome', 'elapsed_ms', 'retry_reason'])),
        $run->parameters['vision_attempts'] ?? [],
    );
}
$percentile = fn (float $p) => $elapsed->isEmpty() ? null : $elapsed[(int) ceil($p * $elapsed->count()) - 1];
$queue = config('ai.queue', 'ai');
echo json_encode([
    'manifest_sha256' => $argv[2], 'start' => $start, 'take' => $take,
    'captured_at' => now()->toIso8601String(), 'imported_and_verified' => count($rows), 'other_import_statuses' => $statuses,
    'metadata_statuses' => (object) array_count_values(array_column($rows, 'status')), 'original_bytes' => $bytes,
    'journal_statuses' => $runs->countBy('status'), 'successful_job_sample' => $elapsed->count(),
    'successful_job_p50_ms' => $percentile(.5), 'successful_job_p95_ms' => $percentile(.95),
    'analysis_sources' => $latestSuccess->countBy(fn (AiProcessingRun $run) => $run->parameters['analysis_source'] ?? 'unknown'),
    'redis_queue' => config('queue.default') === 'redis' ? ['name' => $queue, 'global_size' => Queue::size($queue)] : null,
    'works' => array_values($rows),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
