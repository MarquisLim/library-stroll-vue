<?php

namespace App\Console\Commands;

use App\Services\DemoContent\VisionPilotManifest;
use Illuminate\Console\Command;

class DemoVisionPilotManifestCommand extends Command
{
    protected $signature = 'demo:vision-manifest {path}';

    protected $description = 'Discover and deduplicate candidates for the Vision pilot without importing them';

    public function handle(VisionPilotManifest $manifest): int
    {
        if (! app()->environment(['local', 'testing'])) {
            return self::FAILURE;
        }

        $path = $this->argument('path');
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
