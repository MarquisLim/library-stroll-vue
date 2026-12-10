<?php

namespace App\Console\Commands;

use App\Services\DemoContent\VisionPilotManifest;
use App\Services\DemoContent\ExpandedCorpusManifest;
use Illuminate\Console\Command;

class DemoVisionPilotManifestCommand extends Command
{
    protected $signature = 'demo:vision-manifest {path} {--preset=vision-quality} {--pilot=} {--seconds=300} {--per-theme=50} {--source=} {--category=} {--refresh-deferred} {--held-review=} {--held-review-sha256=}';

    protected $description = 'Discover and deduplicate candidates for the Vision pilot without importing them';

    public function handle(VisionPilotManifest $manifest): int
    {
        if (! app()->environment(['local', 'testing'])) {
            return self::FAILURE;
        }

        $path = $this->argument('path');
        $preset = (string) $this->option('preset');
        if ($preset !== VisionPilotManifest::PRESET) {
            $seconds = filter_var($this->option('seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3600]]);
            $perTheme = filter_var($this->option('per-theme'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
            $sources = $this->option('source') ? explode(',', $this->option('source')) : null;
            $categories = $this->option('category') ? array_unique(explode(',', $this->option('category'))) : null;
            if (! ExpandedCorpusManifest::supports($preset) || $seconds === false || $perTheme === false
                || ($sources !== null && array_diff($sources, array_keys(config('demo_content.sources'))))
                || ($categories !== null && array_diff($categories, array_keys(config("demo_content.presets.$preset"))))) {
                $this->error('Invalid discovery preset, source or budget.');

                return self::INVALID;
            }
            $corpus = app(ExpandedCorpusManifest::class);
            $holds = [];
            if ($this->option('held-review') || $this->option('held-review-sha256')) {
                $review = (string) $this->option('held-review');
                $digest = (string) $this->option('held-review-sha256');
                $bytes = is_file($review) ? file_get_contents($review) : false;
                if ($bytes === false || ! hash_equals($digest, hash('sha256', $bytes))) {
                    $this->error('The reviewed hold receipt has changed.');

                    return self::INVALID;
                }
                $verified = $corpus->approved($review, $digest, $preset);
                $reviewContents = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
                $holds = array_diff_key($reviewContents['held'] ?? [], $verified);
            }
            $state = $corpus->discover($path, $preset, $this->option('pilot'), $seconds, $perTheme,
                $sources, $this->option('refresh-deferred'), $categories, $holds);
            $this->line(json_encode(['counts' => $state['counts'], 'shortfall' => $state['shortfall'],
                'sources' => $state['source_counts'], 'stopped_sources' => $state['last_run']['stopped_sources'],
                'retry_after' => $state['source_pauses'], 'http_metrics' => $state['last_run']['http_metrics'],
                'archived_holds' => count($state['held_entries'] ?? []),
                'sha256' => hash_file('sha256', $path)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $result = $manifest->capture($path);
        $this->line(json_encode([
            'counts' => array_count_values(array_column($result['entries'], 'category')),
            'rejected' => array_count_values(array_column($result['rejected'], 'reason')),
            'source_errors' => count($result['source_errors']),
            'sha256' => hash_file('sha256', $path),
        ], JSON_THROW_ON_ERROR));

        return count($result['entries']) === 50 ? self::SUCCESS : self::FAILURE;
    }
}
