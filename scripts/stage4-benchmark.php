<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantAdaptiveUnderstanding;
use App\Services\AiService\AssistantQueryRules;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Run via PHP CLI from the application root. Only public aggregate counts are emitted.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::getDriverName() !== 'mysql') {
    throw new \RuntimeException('This diagnostic requires MySQL read-only transaction support.');
}
DB::statement('START TRANSACTION READ ONLY');
$user = new User;
$user->id = 0;
try {

    $query = 'Найди мужчин в кепках';
    $cap = AssistantHeadwear::local($query) + ['precise_headwear' => true];
    $bird = app(AssistantAdaptiveUnderstanding::class)->plan('Воробей на сухом стебле на чистом синем фоне', false, true)['structure'];
    $images = Artwork::publiclyVisible()->where('type', 'image')->count();
    echo json_encode(['images' => $images, 'budget_ms' => 600, 'runs' => 30, 'quantiles' => ['min', 'p50', 'p95', 'max']]).PHP_EOL;
    $sql = 0;
    DB::listen(function ($event) use (&$sql) {
        $sql += $event->time;
    });
    $refined = AssistantHeadwear::refine('Нет, нужны именно кепки, а не шляпы', AssistantSearchTopic::start($query, 1), 2);
    foreach ([
        ['Yellow background', AssistantQueryRules::parse('Yellow background'), false],
        ['Воробей на сухом стебле на чистом синем фоне', $bird, true],
        [$query, $cap, true],
        [$refined['theme']['effective'], $cap, true],
    ] as $idx => [$q, $plan, $adaptive]) {
        $rows = [];
        for ($i = 0; $i <= 30; $i++) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $sql = 0;
            $t = hrtime(true);
            [$ids, $stats] = app(AssistantAttributeRetrieval::class)->rank($q, $plan, fn ($ids) => app(AssistantArtworkSearch::class)->visible($ids, $user, true), 20, adaptive: $adaptive);
            $ms = round((hrtime(true) - $t) / 1e6, 2);
            $row = ['ms' => $ms, 'peak' => memory_get_peak_usage(true), 'sql' => round($sql, 2), 'checked' => $stats['current_vision'], 'fallback' => $stats['fallback'], 'n' => count($ids), 'result' => substr(hash('sha256', json_encode($ids)), 0, 12)] + array_intersect_key($stats, array_flip(['load_ms', 'score_ms', 'visibility_ms']));
            if (! $i) {
                $cold = $row;
            } else {
                $rows[] = $row;
            }
        }
        $out = ['case' => $idx, 'first' => $cold, 'timeouts' => count(array_filter($rows, fn ($r) => $r['fallback'] === 'time_budget')), 'complete' => count(array_filter($rows, fn ($r) => $r['checked'] === $images && $r['fallback'] === null)), 'results' => array_count_values(array_column($rows, 'result'))];
        foreach (['ms', 'checked', 'peak', 'sql', 'load_ms', 'score_ms', 'visibility_ms', 'n'] as $key) {
            $a = array_values(array_filter(array_column($rows, $key), 'is_numeric'));
            sort($a);
            if ($a) {
                $out[$key] = array_map(fn ($v) => round($v, 2), [$a[0], $a[(int) ceil(count($a) * .5) - 1], $a[(int) ceil(count($a) * .95) - 1], end($a)]);
            }
        }
        echo json_encode($out).PHP_EOL;
    }

} finally {
    DB::statement('ROLLBACK');
}
