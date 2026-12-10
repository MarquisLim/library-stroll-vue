<?php

use App\Services\DemoContent\ExpandedCorpusManifest;
use App\Services\DemoContent\Manifest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('local') || ! isset($argv[1], $argv[2])) {
    throw new RuntimeException('Use a video review manifest on the local research stack.');
}
$entries = app(ExpandedCorpusManifest::class)->approved($argv[1], hash_file('sha256', $argv[1]), ExpandedCorpusManifest::VIDEO);
$root = $argv[2];
$limit = filter_var($argv[3] ?? 2, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
if ($limit === false) {
    throw new InvalidArgumentException('Frame pilot size must be from 1 to 20.');
}
File::ensureDirectoryExists($root);
$plan = [];
foreach (array_slice($entries, 0, $limit, preserve_keys: true) as $key => $entry) {
    $file = ExpandedCorpusManifest::cached($argv[1], $entry['sha256']);
    if ($file === null) {
        continue;
    }
    $duration = $entry['duration_s'];
    $ffmpeg = config('media-library.ffmpeg_path');
    $preview = new Process([$ffmpeg, '-hide_banner', '-loglevel', 'error', '-y', '-ss', '1', '-i', $file,
        '-t', '6', '-an', '-c:v', 'libx264', '-preset', 'veryfast', '-vf', 'scale=trunc(iw/2)*2:trunc(ih/2)*2',
        $root.'/'.$entry['sha256'].'-preview.mp4'], timeout: 60);
    $preview->mustRun();
    $scene = new Process([$ffmpeg, '-hide_banner', '-i', $file, '-an',
        '-vf', "scale=320:-2,select='gt(scene,0.30)',showinfo", '-f', 'null', '-'], timeout: 60);
    $scene->mustRun();
    preg_match_all('/\bpts_time:([0-9.]+)/', $scene->getErrorOutput(), $matches);
    $offsets = ['A' => [1.0], 'B' => array_map(fn ($part) => round($duration * $part, 3), [.1, .3, .5, .7, .9]),
        'C' => array_slice(array_values(array_unique(array_map('floatval', $matches[1]))), 0, 6)];
    $frames = [];
    foreach ($offsets as $method => $timestamps) {
        foreach ($timestamps as $order => $timestamp) {
            $name = $entry['sha256']."-$method-$order.jpg";
            $frame = new Process([$ffmpeg, '-hide_banner', '-loglevel', 'error', '-y', '-ss', (string) $timestamp,
                '-i', $file, '-an', '-frames:v', '1', '-vf', 'scale=768:-2', '-q:v', '3', $root.'/'.$name], timeout: 45);
            $frame->mustRun();
            if (is_file($root.'/'.$name)) {
                $frames[$method][] = ['offset_s' => $timestamp, 'sha256' => hash_file('sha256', $root.'/'.$name),
                    'file' => $name, 'source' => $entry['item']['source_url']];
            }
        }
    }
    $plan[$key] = ['source_sha256' => $entry['sha256'], 'duration_s' => $duration,
        'preview' => $entry['sha256'].'-preview.mp4', 'frames' => $frames, 'scene_threshold' => .30, 'audio_analyzed' => false];
}
app(Manifest::class)->save($root.'/frames.json', ['clips' => $plan]);
echo json_encode(array_map(fn ($row) => array_map('count', $row['frames']), $plan), JSON_THROW_ON_ERROR).PHP_EOL;
