<?php

use App\Models\Artwork;
use App\Services\AiService\AssistantQueryRules;
use App\Services\Search\AssistantAttributeRetrieval;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
DB::statement('START TRANSACTION READ ONLY');
try {
    $query = 'Yellow background';
    $structure = AssistantQueryRules::parse($query);
    $images = Artwork::publiclyVisible()->where('type', 'image')->count();
    $runs = [];
    for ($i = 0; $i <= 30; $i++) {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = hrtime(true);
        [, $stats] = app(AssistantAttributeRetrieval::class)->rank($query, $structure,
            fn ($ids) => Artwork::publiclyVisible()->whereIn('id', $ids)->with(['tags', 'media', 'aiMetadata'])->get(), 20);
        $row = [
            'ms' => round((hrtime(true) - $start) / 1e6, 2),
            'peak_bytes' => memory_get_peak_usage(true),
            'fallback' => $stats['fallback'],
            'checked' => $stats['current_vision'],
            'complete' => $images > 0 && $stats['fallback'] === null && $stats['current_vision'] === $images,
        ];
        if ($i === 0) {
            echo json_encode(['warmup' => $row, 'budget' => $stats['budget_ms'], 'images' => $images]).PHP_EOL;
        } else {
            $runs[] = $row;
        }
    }
    $times = array_column($runs, 'ms');
    sort($times);
    echo json_encode([
        'p50' => $times[14], 'p95' => $times[28], 'peak_bytes' => max(array_column($runs, 'peak_bytes')),
        'time_budget' => count(array_filter($runs, fn ($row) => $row['fallback'] === 'time_budget')),
        'complete' => array_sum(array_column($runs, 'complete')), 'runs' => $runs,
    ]).PHP_EOL;
} finally {
    DB::statement('ROLLBACK');
}
