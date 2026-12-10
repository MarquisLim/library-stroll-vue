<?php

namespace App\Services\DemoContent;

use App\Models\Artwork;
use App\Models\ArtworkImport;
use App\Services\AiService\VisionImageInput;
use App\Services\ArtworkImport\ArtworkImageDownloader;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Symfony\Component\Process\Process;
use Throwable;

final class ExpandedCorpusManifest
{
    public const IMAGE = 'expanded-multimodal-v1';

    public const VIDEO = 'expanded-video-v1';

    public const SEED = 20261208;

    private const PILOT_SHA256 = '3ea4cca7a17e78e9961a316c7d04adfb1c053779e225a9a2c67a2149bd743cec';

    private const PILOT_PORTRAITS = [
        'commons:467113' => 'birds', 'commons:492389' => 'men', 'commons:12436872' => 'men',
        'commons:77746150' => 'women', 'met:376108' => 'men', 'met:250141' => 'men',
        'met:247990' => 'men', 'met:437874' => 'men', 'met:905500' => 'men', 'met:437400' => 'men',
    ];

    public function __construct(private Manifest $manifests, private SourceRegistry $registry,
        private SourceHttp $http, private CandidateRelevanceEvaluator $evaluator,
        private ArtworkImageDownloader $downloader, private VisionImageInput $vision) {}

    public static function supports(string $preset): bool
    {
        return in_array($preset, [self::IMAGE, self::VIDEO], true);
    }

    public function discover(string $path, string $preset, ?string $pilot, int $seconds, int $addPerCategory,
        ?array $sources = null, bool $refreshDeferred = false, ?array $categories = null, array $holds = []): array
    {
        File::ensureDirectoryExists(dirname($path));
        $lock = fopen($path.'.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new InvalidArgumentException('Discovery manifest is in use.');
        }
        try {
            return $this->capture($path, $preset, $pilot, $seconds, $addPerCategory, $sources, $refreshDeferred, $categories, $holds);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function capture(string $path, string $preset, ?string $pilot, int $seconds, int $addPerCategory,
        ?array $sources, bool $refreshDeferred, ?array $categories, array $holds): array
    {
        if (! self::supports($preset) || ($pilot !== null && $preset !== self::IMAGE)) {
            throw new InvalidArgumentException('Unknown expansion preset or pilot for this media type.');
        }
        $themes = config('demo_content.presets.'.$preset);
        $targets = array_column($themes, 'quota');
        $target = array_combine(array_keys($themes), $targets);
        $type = $preset === self::VIDEO ? 'video' : 'image';
        $state = is_file($path) ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)
            : ['version' => 2, 'preset' => $preset, 'seed' => self::SEED, 'approval' => 'pending',
                'media_type' => $type, 'targets' => $target, 'entries' => [], 'rejected' => [], 'deferred' => [], 'completed_searches' => []];
        if ([$state['version'], $state['preset'], $state['seed'], $state['approval'], $state['targets']] !== [2, $preset, self::SEED, 'pending', $target]) {
            throw new InvalidArgumentException('Discovery checkpoint does not match the corpus definition.');
        }
        if ($refreshDeferred) {
            $state['deferred'] = $sources === null ? [] : array_filter($state['deferred'],
                fn ($entry) => ! in_array($entry['source'] ?? null, $sources, true));
        }
        $this->http->reset();
        config(['demo_content.expanded_capture' => true]);
        [$hashes, $fingerprints] = $this->catalogFingerprints($type);
        $state['dedup_scope'] = ['stored_sha256' => count($hashes), 'current_dhash' => count($fingerprints),
            'max_hamming_distance' => VisionPilotManifest::NEAR_DISTANCE];
        $counts = array_fill_keys(array_keys($themes), 0);
        $sourceCounts = $creatorCounts = $queryCounts = [];
        if ($pilot !== null) {
            $this->loadPilot($state, $pilot, $themes);
        }
        foreach ($holds as $key => $hold) {
            $entry = $state['entries'][$key] ?? null;
            if ($entry && $entry['sha256'] === ($hold['sha256'] ?? null) && self::cached($path, $entry['sha256']) === null) {
                $state['held_entries'][$key] = ['entry' => $entry, 'reason' => $hold['reason'] ?? 'original_not_verified'];
                unset($state['entries'][$key]);
            }
        }
        foreach (array_keys($state['held_entries'] ?? []) as $key) {
            $this->http->known[$key] = true;
        }
        foreach ($state['entries'] as $key => $entry) {
            if ($type === 'video' && ! $this->evaluator->evaluate(new ContentItem(...$entry['item']), $entry['category'], $themes[$entry['category']])['accepted']) {
                $state['rejected'][$entry['category'].':'.$key] = 'theme_review';
                unset($state['entries'][$key]);
                continue;
            }
            $sha = $entry['sha256'];
            $hashes[$sha] = true;
            if ($entry['dhash'] !== null) {
                $fingerprints[$key] = $entry['dhash'];
            }
            $this->http->known[$key] = true;
            $this->count($entry, $counts, $sourceCounts, $creatorCounts, $queryCounts);
        }
        $this->manifests->save($path, $state);
        $deadline = microtime(true) + $seconds;
        $stoppedSources = [];
        $state['source_pauses'] = array_filter($state['source_pauses'] ?? [], fn ($pause) => $pause['retry_at'] > time());
        foreach ($state['source_pauses'] as $source => $pause) {
            $stoppedSources[$source] = $pause['channel'].'_http_'.$pause['status'];
        }
        $order = $categories ?? array_keys($themes);
        usort($order, fn ($left, $right) => $counts[$left] <=> $counts[$right]);
        foreach ($order as $category) {
            $theme = $themes[$category];
            $ceiling = min($theme['quota'], $counts[$category] + $addPerCategory);
            $jobs = $this->queries($theme, $category, $state, $sources);
            foreach ($jobs as [$source, $query, $job]) {
                if (microtime(true) >= $deadline || $counts[$category] >= $ceiling) {
                    break;
                }
                if (isset($stoppedSources[$source]) || isset($state['completed_searches'][$job])
                    || ($sourceCounts[$category][$source] ?? 0) >= (int) ceil($theme['quota'] * .65)
                    || ($queryCounts[$category][$query] ?? 0) >= $theme['max_per_query']) {
                    continue;
                }
                $seen = 0;
                $exhausted = true;
                try {
                    foreach ($this->registry->get($source)->candidates($query, $type) as $item) {
                        if (microtime(true) >= $deadline || $counts[$category] >= $ceiling
                            || ($queryCounts[$category][$query] ?? 0) >= $theme['max_per_query']) {
                            $exhausted = false;
                            break;
                        }
                        $key = $item->source.':'.$item->external_id;
                        if (isset($this->http->known[$key]) || isset($state['deferred'][$key]) || isset($state['rejected'][$category.':'.$key])) {
                            continue;
                        }
                        if (++$seen > 75) {
                            $exhausted = false;
                            break;
                        }
                        if (($sourceCounts[$category][$source] ?? 0) >= (int) ceil($theme['quota'] * .65)) {
                            $exhausted = false;
                            break;
                        }
                        $creator = $this->creatorKey($item);
                        if ($creator !== '' && ($creatorCounts[$category][$creator] ?? 0) >= (int) ceil($theme['quota'] * .25)) {
                            $state['rejected'][$category.':'.$key] = 'creator_share';
                            continue;
                        }
                        $match = $this->evaluator->evaluate($item, $category, $theme);
                        $reason = $this->rejection($item, $match);
                        if ($reason !== null) {
                            $state['rejected'][$category.':'.$key] = $reason;
                            continue;
                        }
                        try {
                            $entry = $this->checkMedia($path, $item, $category, $query, $match, $hashes, $fingerprints);
                        } catch (SourceRateLimited $error) {
                            $this->pause($state, $stoppedSources, $source, $error);
                            $exhausted = false;
                            break;
                        } catch (Throwable $error) {
                            $paused = $error->getMessage() === 'Media source paused for Retry-After';
                            $reason = $error instanceof RequestException ? 'http_'.$error->response->status()
                                : ($paused ? 'retry_after' : 'download_or_validation');
                            $state['deferred'][$key] = ['source' => $source, 'category' => $category, 'reason' => $reason];
                            if (in_array($reason, ['http_403', 'http_429', 'retry_after'], true)) {
                                $stoppedSources[$source] = $reason;
                                $exhausted = false;
                                break;
                            }
                            continue;
                        }
                        if (is_string($entry)) {
                            $state['rejected'][$category.':'.$key] = $entry;
                            $this->http->known[$key] = true;
                            continue;
                        }
                        $state['entries'][$key] = $entry;
                        $hashes[$entry['sha256']] = true;
                        if ($entry['dhash'] !== null) {
                            $fingerprints[$key] = $entry['dhash'];
                        }
                        $this->http->known[$key] = true;
                        $this->count($entry, $counts, $sourceCounts, $creatorCounts, $queryCounts);
                        $this->manifests->save($path, $state);
                    }
                } catch (SourceRateLimited $error) {
                    $this->pause($state, $stoppedSources, $source, $error);
                    $exhausted = false;
                } catch (Throwable $error) {
                    $stoppedSources[$source] = $error instanceof RequestException ? 'api_http_'.$error->response->status() : 'api_unavailable';
                    $exhausted = false;
                }
                if ($exhausted) {
                    $state['completed_searches'][$job] = $seen;
                }
                $this->manifests->save($path, $state);
            }
        }
        $state['counts'] = $counts;
        $state['shortfall'] = array_map(fn ($quota, $count) => max(0, $quota - $count), $target, $counts);
        $state['shortfall'] = array_combine(array_keys($target), $state['shortfall']);
        $state['source_counts'] = array_count_values(array_map(fn ($entry) => $entry['item']['source'], $state['entries']));
        $state['last_run'] = ['stopped_sources' => $stoppedSources, 'http_metrics' => $this->http->metrics,
            'budget_reached' => microtime(true) >= $deadline];
        $this->manifests->save($path, $state);

        return $state;
    }

    private function pause(array &$state, array &$stopped, string $source, SourceRateLimited $error): void
    {
        $state['source_pauses'][$source] = ['retry_at' => $error->retryAt, 'status' => $error->status, 'channel' => $error->channel];
        $stopped[$source] = $error->channel.'_http_'.$error->status;
    }

    private function queries(array $theme, string $category, array $state, ?array $sources): array
    {
        $jobs = [];
        foreach ($theme['sources'] as $source) {
            if (($sources === null || in_array($source, $sources, true)) && config("demo_content.sources.$source.enabled")
                && in_array($state['media_type'], config("demo_content.sources.$source.supported_media_types"), true)) {
                foreach ($theme['queries_by_source'][$source] ?? $theme['queries'] as $position => $query) {
                    $jobs[$position][] = [$source, $query, "$category:$source:$query"];
                }
            }
        }
        ksort($jobs);

        return array_merge(...$jobs);
    }

    private function catalogFingerprints(string $type): array
    {
        $hashes = $fingerprints = [];
        foreach (ArtworkImport::select(['source', 'external_id', 'media_sha256', 'image_sha256'])->cursor() as $entry) {
            $this->http->known[$entry->source.':'.$entry->external_id] = true;
            foreach (array_filter([$entry->media_sha256, $entry->image_sha256]) as $hash) {
                $hashes[$hash] = true;
            }
        }
        foreach (Artwork::publiclyVisible()->where('type', $type)->with('media')->lazyById(100) as $work) {
            $media = $work->getFirstMedia('artworks');
            if ($media && is_file($original = $media->getPath())) {
                $hashes[hash_file('sha256', $original)] = true;
            }
            if ($media && is_file($thumb = $media->getPath('thumb'))
                && ($hash = VisionPilotManifest::fingerprint(file_get_contents($thumb))) !== null) {
                $fingerprints['artwork:'.$work->id] = $hash;
            }
        }

        return [$hashes, $fingerprints];
    }

    private function loadPilot(array &$state, string $path, array $themes): void
    {
        $sha = hash_file('sha256', $path);
        if ($sha !== self::PILOT_SHA256) {
            throw new InvalidArgumentException('Vision-quality archive does not match the frozen pilot.');
        }
        if (isset($state['pilot_sha256'])) {
            if ($state['pilot_sha256'] !== $sha) {
                throw new InvalidArgumentException('Pilot manifest changed after selection.');
            }
            return;
        }
        $entries = app(VisionPilotManifest::class)->approved($path, $sha);
        foreach ($entries as $key => $entry) {
            $category = self::PILOT_PORTRAITS[$key] ?? $entry['category'];
            if (! isset($themes[$category]) || isset($state['entries'][$key])) {
                throw new InvalidArgumentException('Pilot category or source identity conflicts with the expansion.');
            }
            $state['entries'][$key] = [...$entry, 'category' => $category, 'source_of_selection' => 'vision-quality',
                'previous_category' => $entry['category'], 'original_available' => true, 'bytes_state' => 'previously_verified',
                'duplicate_review' => 'vision-quality', 'description_available' => null, 'indexing_permission' => 'pending'];
        }
        $state['pilot_sha256'] = $sha;
    }

    private function rejection(ContentItem $item, array $match): ?string
    {
        return match (true) {
            ! $this->registry->allowed($item) => 'license',
            ! $match['accepted'] => 'theme',
            $item->external_id === '' || $item->media_url === '' || $item->original_title === '' || $item->original_tags === []
                || parse_url($item->source_url, PHP_URL_SCHEME) !== 'https'
                || parse_url($item->license_url ?? '', PHP_URL_SCHEME) !== 'https' => 'metadata',
            default => null,
        };
    }

    private function creatorKey(ContentItem $item): string
    {
        return mb_strtolower(trim($this->registry->creator($item) ?? ''));
    }

    private function count(array $entry, array &$counts, array &$sources, array &$creators, array &$queries): void
    {
        $category = $entry['category'];
        $source = $entry['item']['source'];
        $creator = $this->creatorKey(new ContentItem(...$entry['item']));
        $query = $entry['query'];
        $counts[$category]++;
        $sources[$category][$source] = ($sources[$category][$source] ?? 0) + 1;
        $creators[$category][$creator] = ($creators[$category][$creator] ?? 0) + 1;
        $queries[$category][$query] = ($queries[$category][$query] ?? 0) + 1;
    }

    private function checkMedia(string $manifest, ContentItem $item, string $category, string $query, array $match,
        array $hashes, array $fingerprints): array|string
    {
        $start = hrtime(true);
        $file = $this->downloader->download($item->media_url, $item->source, $item->media_type);
        $downloadMs = round((hrtime(true) - $start) / 1e6, 3);
        try {
            $sha = hash_file('sha256', $file);
            if (isset($hashes[$sha])) {
                return 'exact_duplicate';
            }
            $probe = $item->media_type === 'image' ? $this->image($file) : $this->video($file);
            if ($item->media_type === 'video' && ($probe['duration_s'] < 10 || $probe['duration_s'] > 30)) {
                return 'outside_video_duration';
            }
            if ($probe['dhash'] !== null && ($duplicate = VisionPilotManifest::near($probe['dhash'], $fingerprints)) !== null) {
                return 'near_duplicate:'.$duplicate;
            }
            $this->cache($manifest, $sha, $file);

            return ['category' => $category, 'query' => $query, 'item' => (array) $item, 'sha256' => $sha, ...$probe,
                'download_ms' => $downloadMs, 'bytes' => filesize($file), 'category_match' => $match,
                'original_available' => true, 'bytes_state' => 'cached', 'duplicate_review' => 'sha256+dhash64',
                'description_available' => $item->original_metadata['description_provenance']['available'] ?? null,
                'indexing_permission' => 'pending', 'checked_at' => now()->toIso8601String()];
        } finally {
            @unlink($file);
        }
    }

    private function image(string $file): array
    {
        $image = $this->vision->prepare($file);

        return ['dhash' => VisionPilotManifest::fingerprint($image['bytes']), 'dimensions' => $image['original_dimensions'],
            'original_mime' => $image['original_mime'], 'vision_input_sha256' => $image['input_sha256']];
    }

    private function video(string $file): array
    {
        $meta = new Process([config('media-library.ffprobe_path'), '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'format=duration:stream=width,height', '-of', 'json', $file], timeout: 30);
        $meta->mustRun();
        $info = json_decode($meta->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $frame = new Process([config('media-library.ffmpeg_path'), '-hide_banner', '-loglevel', 'error',
            '-ss', '1', '-i', $file, '-frames:v', '1', '-vf', 'scale=320:-2', '-c:v', 'mjpeg', '-f', 'image2pipe', 'pipe:1'], timeout: 30);
        $frame->mustRun();

        return ['dhash' => VisionPilotManifest::fingerprint($frame->getOutput()),
            'duration_s' => (float) $info['format']['duration'],
            'dimensions' => [(int) $info['streams'][0]['width'], (int) $info['streams'][0]['height']],
            'original_mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($file)];
    }

    public static function cached(string $manifest, string $digest): ?string
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
            return null;
        }
        $file = dirname($manifest).'/media/'.$digest;

        return is_file($file) && ! is_link($file) && hash_equals($digest, hash_file('sha256', $file)) ? $file : null;
    }

    public function cache(string $manifest, string $sha, string $file): void
    {
        if (self::cached($manifest, $sha) !== null) {
            return;
        }
        $dir = dirname($manifest).'/media';
        File::ensureDirectoryExists($dir);
        if (is_link($dir.'/'.$sha)) {
            throw new InvalidArgumentException('Unexpected cache symlink.');
        }
        $tmp = tempnam($dir, '.part-');
        if (! $tmp || ! copy($file, $tmp) || ! hash_equals($sha, hash_file('sha256', $tmp)) || ! rename($tmp, $dir.'/'.$sha)) {
            if ($tmp) {
                @unlink($tmp);
            }
            throw new InvalidArgumentException('Could not preserve the verified original.');
        }
    }

    public function approved(string $path, string $sha, string $preset): array
    {
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if (! self::supports($preset) || $bytes === false || ! hash_equals(hash('sha256', $bytes), $sha)) {
            throw new InvalidArgumentException('Approved manifest SHA-256 does not match.');
        }
        $state = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $themes = config('demo_content.presets.'.$preset);
        $type = $preset === self::VIDEO ? 'video' : 'image';
        if (($state['version'] ?? null) !== 2 || ($state['preset'] ?? null) !== $preset || ($state['seed'] ?? null) !== self::SEED
            || ($state['approval'] ?? null) !== 'pending' || ($state['media_type'] ?? null) !== $type || empty($state['entries'])) {
            throw new InvalidArgumentException('Invalid or empty expansion manifest.');
        }
        $counts = $hashes = $fingerprints = [];
        foreach ($state['entries'] as $key => $entry) {
            $item = new ContentItem(...$entry['item']);
            $category = $entry['category'];
            $theme = $themes[$category] ?? null;
            $digest = $entry['sha256'];
            $dhash = $entry['dhash'] ?? null;
            $pilot = $type === 'image' && ($entry['source_of_selection'] ?? null) === 'vision-quality'
                && ($state['pilot_sha256'] ?? null) === self::PILOT_SHA256
                && ($category === (self::PILOT_PORTRAITS[$key] ?? ($entry['previous_category'] ?? null)));
            $match = $pilot ? ['accepted' => true] : ($theme ? $this->evaluator->evaluate($item, $category, $theme) : ['accepted' => false]);
            $counts[$category] = ($counts[$category] ?? 0) + 1;
            if ($theme === null || $counts[$category] > $theme['quota'] || $key !== $item->source.':'.$item->external_id
                || $item->media_type !== $type || ! in_array($item->source, $theme['sources'], true)
                || ! config("demo_content.sources.{$item->source}.enabled") || $this->rejection($item, $match) !== null
                || ($entry['indexing_permission'] ?? null) !== 'pending' || ($entry['original_available'] ?? null) !== true
                || ! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest) || isset($hashes[$digest])
                || ! is_string($dhash) || ! preg_match('/\A[a-f0-9]{16}\z/', $dhash) || VisionPilotManifest::near($dhash, $fingerprints) !== null
                || ($type === 'video' && (! is_numeric($entry['duration_s'] ?? null) || $entry['duration_s'] < 10 || $entry['duration_s'] > 30))) {
                throw new InvalidArgumentException('Expansion entry violates the approved corpus contract.');
            }
            $hashes[$digest] = true;
            $fingerprints[$key] = $dhash;
        }

        return $state['entries'];
    }
}
