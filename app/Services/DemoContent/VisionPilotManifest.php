<?php

namespace App\Services\DemoContent;

use App\Models\Artwork;
use App\Models\ArtworkImport;
use App\Services\AiService\VisionImageInput;
use App\Services\ArtworkImport\ArtworkImageDownloader;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Throwable;

final class VisionPilotManifest
{
    public const PRESET = 'vision-quality';
    public const SEED = 20261207;
    public const NEAR_DISTANCE = 6;

    public function capture(string $path): array
    {
        $themes = config('demo_content.presets.'.self::PRESET);
        $state = ['version' => 1, 'preset' => self::PRESET, 'seed' => self::SEED, 'approval' => 'pending',
            'targets' => array_fill_keys(array_keys($themes), 10), 'entries' => [], 'rejected' => [], 'source_errors' => []];
        if (is_file($path)) {
            $saved = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if ($saved['preset'] !== self::PRESET || $saved['seed'] !== self::SEED || $saved['approval'] !== 'pending') {
                throw new InvalidArgumentException('Unexpected discovery manifest');
            }
            $state = $saved;
        }
        $http = app(SourceHttp::class);
        $http->reset();
        $hashes = [];
        foreach (ArtworkImport::select(['source', 'external_id', 'media_sha256', 'image_sha256'])->cursor() as $entry) {
            $http->known[$entry->source.':'.$entry->external_id] = true;
            foreach (array_filter([$entry->media_sha256, $entry->image_sha256]) as $hash) {
                $hashes[$hash] = true;
            }
        }
        $fingerprints = [];
        foreach (Artwork::publiclyVisible()->where('type', 'image')->with('media')->lazyById(100) as $work) {
            $media = $work->getFirstMedia('artworks');
            if ($media !== null && is_file($thumb = $media->getPath('thumb'))) {
                $fingerprint = self::fingerprint(file_get_contents($thumb));
                if ($fingerprint !== null) {
                    $fingerprints['artwork:'.$work->id] = $fingerprint;
                }
            }
            if ($media !== null && is_file($media->getPath())) {
                $hashes[hash_file('sha256', $media->getPath())] = true;
            }
        }
        $state['dedup_scope'] = ['exact_hashes' => count($hashes), 'existing_thumb_fingerprints' => count($fingerprints),
            'method' => 'sha256+dhash64', 'hamming_max_inclusive' => self::NEAR_DISTANCE];
        $registry = app(SourceRegistry::class);
        $evaluator = app(CandidateRelevanceEvaluator::class);
        $queryCounts = [];
        foreach ($state['entries'] as $key => $entry) {
            $category = $entry['category'];
            $query = $entry['query'];
            $theme = $themes[$category];
            $count = $queryCounts[$category][$query] ?? 0;
            $item = new ContentItem(...$entry['item']);
            if (! $evaluator->evaluate($item, $category, $theme)['accepted'] || $count >= ($theme['max_per_query'] ?? 10)) {
                $state['rejected'][$key] = ['category' => $category, 'reason' => 'theme_review'];
                unset($state['entries'][$key]);
                continue;
            }
            $queryCounts[$category][$query] = $count + 1;
            $http->known[$key] = true;
            $hashes[$entry['sha256']] = true;
            $fingerprints[$key] = $entry['dhash'];
        }
        foreach ($themes as $category => $theme) {
            $needed = 10 - count(array_filter($state['entries'], fn ($entry) => $entry['category'] === $category));
            foreach ($theme['sources'] as $source) {
                if (! config("demo_content.sources.$source.enabled")) {
                    continue;
                }
                foreach ($theme['queries_by_source'][$source] ?? $theme['queries'] as $query) {
                    if ($needed <= 0) {
                        break 2;
                    }
                    $queryLimit = $theme['max_per_query'] ?? 10;
                    if (($queryCounts[$category][$query] ?? 0) >= $queryLimit) {
                        continue;
                    }
                    try {
                        foreach ($registry->get($source)->candidates($query, 'image') as $item) {
                            $key = $item->source.':'.$item->external_id;
                            if (isset($http->known[$key]) || isset($state['rejected'][$key])) {
                                continue;
                            }
                            $evaluation = $evaluator->evaluate($item, $category, $theme);
                            $reason = match (true) {
                                ! $registry->allowed($item) => 'license',
                                ! $evaluation['accepted'] => 'theme',
                                ! $item->original_title || ! $item->original_tags
                                    || ! self::https($item->source_url) || ! self::https($item->license_url) => 'metadata',
                                default => null,
                            };
                            $started = hrtime(true);
                            $tmp = null;
                            if ($reason === null) {
                                try {
                                    $tmp = app(ArtworkImageDownloader::class)->download($item->media_url, $item->source);
                                    $downloadMs = (hrtime(true) - $started) / 1e6;
                                    $prepared = app(VisionImageInput::class)->prepare($tmp);
                                    $hash = $prepared['original_sha256'];
                                    $dhash = self::fingerprint($prepared['bytes']);
                                    $nearest = self::near($dhash, $fingerprints);
                                    $reason = isset($hashes[$hash]) ? 'exact_duplicate' : ($nearest !== null ? 'near_duplicate' : null);
                                    if ($reason === null) {
                                        $entry = ['category' => $category, 'query' => $query, 'item' => (array) $item,
                                            'category_match' => $evaluation, 'sha256' => $hash, 'dhash' => $dhash,
                                            'dimensions' => $prepared['original_dimensions'], 'original_mime' => $prepared['original_mime'],
                                            'download_ms' => round($downloadMs, 2), 'indexing_permission' => 'pending', 'checked_at' => now()->toIso8601String()];
                                        $state['entries'][$key] = $entry;
                                        $hashes[$hash] = true;
                                        $fingerprints[$key] = $dhash;
                                        $http->known[$key] = true;
                                        $needed--;
                                        $queryCounts[$category][$query] = ($queryCounts[$category][$query] ?? 0) + 1;
                                        app(Manifest::class)->save($path, $state);
                                        if ($needed === 0 || $queryCounts[$category][$query] >= $queryLimit) {
                                            break;
                                        }
                                    }
                                } catch (RequestException $error) {
                                    $reason = 'media_http_'.$error->response->status();
                                    if ($error->response->status() === 429) {
                                        $state['source_errors'][] = ['source' => $source, 'category' => $category, 'class' => 'media_rate_limited'];
                                        app(Manifest::class)->save($path, $state);
                                        break 2;
                                    }
                                } catch (Throwable $error) {
                                    if ($error->getMessage() === 'Media source paused for Retry-After') {
                                        $state['source_errors'][] = ['source' => $source, 'category' => $category, 'class' => 'media_rate_limited'];
                                        app(Manifest::class)->save($path, $state);
                                        break 2;
                                    }
                                    $reason = 'media_unavailable';
                                } finally {
                                    if ($tmp !== null) {
                                        @unlink($tmp);
                                    }
                                }
                            }
                            if ($reason !== null) {
                                $state['rejected'][$key] = ['category' => $category, 'reason' => $reason];
                            }
                        }
                    } catch (Throwable $error) {
                        $state['source_errors'][] = ['source' => $source, 'category' => $category, 'class' => $error::class];
                    }
                    app(Manifest::class)->save($path, $state);
                }
            }
        }
        app(Manifest::class)->save($path, $state);

        return $state;
    }

    public function approved(string $path, string $approvalSha): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/i', $approvalSha)) {
            throw new InvalidArgumentException('Expected a manifest SHA-256');
        }
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || ! hash_equals(hash('sha256', $bytes), strtolower($approvalSha))) {
            throw new InvalidArgumentException('Approved manifest SHA-256 does not match');
        }
        $state = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $themes = config('demo_content.presets.'.self::PRESET);
        if (($state['version'] ?? null) !== 1 || ($state['preset'] ?? null) !== self::PRESET
            || ($state['seed'] ?? null) !== self::SEED || count($state['entries'] ?? []) !== 50) {
            throw new InvalidArgumentException('Expected a complete 50-work pilot manifest');
        }
        $counts = array_fill_keys(array_keys($themes), 0);
        $hashes = $fingerprints = $queryCounts = [];
        foreach ($state['entries'] as $key => $entry) {
            if (! is_array($entry['item'] ?? null)
                || array_diff(array_keys($entry['item']), array_keys(get_class_vars(ContentItem::class)))
                || ! isset($entry['category'], $entry['query'], $entry['sha256'], $entry['dhash'])) {
                throw new InvalidArgumentException('Invalid manifest entry shape');
            }
            $item = new ContentItem(...$entry['item']);
            $theme = $entry['category'];
            $query = $entry['query'];
            if (! isset($counts[$theme]) || $key !== $item->source.':'.$item->external_id || $item->media_type !== 'image'
                || ! in_array($item->source, $themes[$theme]['sources'], true) || ! config("demo_content.sources.{$item->source}.enabled")
                || ($queryCounts[$theme][$query] ?? 0) >= ($themes[$theme]['max_per_query'] ?? 10)
                || ! app(CandidateRelevanceEvaluator::class)->evaluate($item, $theme, $themes[$theme])['accepted']
                || ! app(SourceRegistry::class)->allowed($item) || ! self::https($item->source_url) || ! self::https($item->license_url)
                || ! $item->original_title || ! $item->original_tags || ($entry['indexing_permission'] ?? null) !== 'pending'
                || ! preg_match('/\A[a-f0-9]{64}\z/', $entry['sha256']) || ! preg_match('/\A[a-f0-9]{16}\z/', $entry['dhash'])
                || isset($hashes[$entry['sha256']]) || self::near($entry['dhash'], $fingerprints) !== null) {
                throw new InvalidArgumentException('Manifest entry violates pilot constraints');
            }
            $counts[$theme]++;
            $queryCounts[$theme][$query] = ($queryCounts[$theme][$query] ?? 0) + 1;
            $hashes[$entry['sha256']] = true;
            $fingerprints[$key] = $entry['dhash'];
        }
        if (array_unique(array_values($counts)) !== [10]) {
            throw new InvalidArgumentException('Each approved category must contain ten works');
        }

        return $state['entries'];
    }

    public static function fingerprint(string $bytes): ?string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $source, 0, 0, 0, 0, 9, 8, imagesx($source), imagesy($source));
        $hex = '';
        for ($y = 0; $y < 8; $y++) {
            $byte = 0;
            for ($x = 0; $x < 8; $x++) {
                $left = imagecolorsforindex($small, imagecolorat($small, $x, $y));
                $right = imagecolorsforindex($small, imagecolorat($small, $x + 1, $y));
                $gray = fn ($p) => 299 * $p['red'] + 587 * $p['green'] + 114 * $p['blue'];
                $byte = ($byte << 1) | (int) ($gray($left) > $gray($right));
            }
            $hex .= sprintf('%02x', $byte);
        }

        return $hex;
    }

    public static function near(string $hash, array $known): ?string
    {
        foreach ($known as $key => $candidate) {
            $xor = hex2bin($hash) ^ hex2bin($candidate);
            $distance = 0;
            for ($i = 0; $i < strlen($xor) && $distance <= self::NEAR_DISTANCE; $i++) {
                $distance += substr_count(decbin(ord($xor[$i])), '1');
            }
            if ($distance <= self::NEAR_DISTANCE) {
                return $key;
            }
        }

        return null;
    }

    private static function https(?string $value): bool
    {
        return $value !== null && parse_url($value, PHP_URL_SCHEME) === 'https';
    }
}
