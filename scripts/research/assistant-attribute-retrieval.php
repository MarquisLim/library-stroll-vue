<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantQueryUnderstanding;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantAttributeRetrieval;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\HybridSearchService;
use App\Services\Search\ReciprocalRankFusion;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || DB::getDriverName() !== 'mysql') {
    throw new RuntimeException('Expected isolated local MySQL');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
config(['ai.enabled' => true, 'ai.assistant_debug_enabled' => true, 'ai.rerank_enabled' => false,
    'ai.assistant_colbert_post_rrf_enabled' => false, 'ai.assistant_constraint_reranking_enabled' => false]);
$input = json_decode(file_get_contents('/data/inputs.json'), true, flags: JSON_THROW_ON_ERROR);
if ($input['holdout_executed'] || $input['budget'] !== 50) {
    throw new RuntimeException('Invalid development protocol');
}
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$demo = array_fill_keys(Artwork::publiclyVisible()->where('is_demo', true)->pluck('id')->all(), true);
$allowed = fn (array $ids) => array_values(array_filter($ids, fn ($id) => isset($demo[$id])));
$artworks = app(AssistantArtworkSearch::class);
$hybrid = app(HybridSearchService::class);
$attribute = app(AssistantAttributeRetrieval::class);
$rrf = app(ReciprocalRankFusion::class);
$understanding = app(AssistantQueryUnderstanding::class);
$budget = $input['budget'];
$counts = [];
$reset = function () use (&$counts): void {
    $counts = array_fill_keys(['mysql', 'qdrant', 'ollama', 'visibility', 'ai_http'], 0);
};
DB::listen(function () use (&$counts) {
    $counts['mysql']++;
});
Event::listen(ResponseReceived::class, function (ResponseReceived $event) use (&$counts) {
    if ($event->response->header('X-Audit-qdrant') !== null) {
        $counts['ai_http']++;
        foreach (['qdrant', 'ollama', 'visibility'] as $key) {
            $counts[$key] += (int) $event->response->header('X-Audit-'.$key);
        }
    }
});
$emit = fn ($row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
$traceFor = function (string $query) use ($user): AssistantSearchDiagnostics {
    $request = Request::create('/assistant/answer', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $user);

    return AssistantSearchDiagnostics::begin($request, $query);
};
$runHybrid = function (string $query, bool $metadata) use ($reset, &$counts, $traceFor, $hybrid, $allowed, $artworks, $user, $budget) {
    $reset();
    $trace = $traceFor($query);
    $start = hrtime(true);
    $result = $hybrid->search($query, ['type' => 'image'], perPage: $budget, assistantVisibility: $metadata
        ? fn (Collection $ids) => $artworks->visible($ids, $user)->pluck('id') : null);
    $filtered = $artworks->visible($result['artworks']->pluck('id'), $user)->pluck('id')->all();
    $wall = AssistantSearchDiagnostics::ms($start);
    $actualCounts = $counts;
    $finished = $trace->finish($user, 'audit', [], $artworks);
    $dense = array_values(array_filter($finished['candidates'], fn ($row) => $row['dense_rank'] !== null));
    usort($dense, fn ($a, $b) => $a['dense_rank'] <=> $b['dense_rank']);
    $denseIds = $allowed(array_column($dense, 'artwork_id'));

    return ['ids' => $allowed($filtered), 'dense' => $denseIds, 'wall_ms' => $wall, 'counts' => $actualCounts,
        'dense_stage' => $trace->data['stages']['dense'], 'lexical' => $trace->data['stages']['lexical'],
        'rrf' => $trace->data['stages']['rrf'], 'error' => $trace->data['errors'],
        'suppressed_non_demo' => count($filtered) - count($allowed($filtered))];
};
$runAttribute = function (string $query, ?array $structure) use ($reset, &$counts, $attribute, $allowed, $artworks, $user, $budget) {
    $reset();
    $start = hrtime(true);
    [$ids, $branch] = $attribute->rank($query, $structure,
        fn (Collection $ids) => $artworks->visible($ids, $user, withMetadata: true), $budget);

    return ['ids' => $allowed($ids), 'wall_ms' => AssistantSearchDiagnostics::ms($start), 'counts' => $counts,
        'branch' => $branch, 'suppressed_non_demo' => count($ids) - count($allowed($ids))];
};
$emit(['kind' => 'manifest', 'public_demo' => count($demo), 'inputs_sha256' => hash_file('sha256', '/data/inputs.json')]);
foreach ($input['cases'] as $index => $case) {
    $query = $case['query'];
    $parse = null;
    if (! array_key_exists('structure', $case)) {
        $reset();
        $traceFor($query);
        $started = hrtime(true);
        $parsed = $understanding->extract($query, recovery: true);
        $parse = ['method' => $parsed['method'], 'fallback' => $parsed['fallback_reason'], 'wall_ms' => AssistantSearchDiagnostics::ms($started),
            'counts' => $counts, 'llm_calls' => $parsed['llm_calls']];
        $case['structure'] = $parsed['structure'];
    }
    $oracle = AssistantQueryStructure::decode(json_encode($case['oracle'], JSON_THROW_ON_ERROR), $query)
        ?? throw new RuntimeException('Oracle rejected: '.$case['id']);
    if ($index % 2 === 0) {
        $b = $runHybrid($query, false);
        $c = $runHybrid($query, true);
    } else {
        $c = $runHybrid($query, true);
        $b = $runHybrid($query, false);
    }
    $d = $runAttribute($query, $case['structure']);
    $o = $runAttribute($query, $oracle);
    $merged = $attribute->reserve($b['ids'], $d['ids'], $budget);
    $fused = array_column($rrf->fuse([$b['ids'], $d['ids']], config('ai.search.rrf_k'), $budget), 'id');
    $emit(['kind' => 'case', 'id' => $case['id'], 'query' => $query, 'structure' => $case['structure'], 'parse' => $parse,
        'dense_equal' => $b['dense'] === $c['dense'], 'rankings' => ['A' => $b['dense'], 'B' => $b['ids'], 'C' => $c['ids'],
            'D' => $d['ids'], 'E' => $merged, 'E_RRF' => $fused, 'Oracle_D' => $o['ids'],
            'Oracle_E' => $attribute->reserve($b['ids'], $o['ids'], $budget)],
        'measurements' => ['B' => $b, 'C' => $c, 'D' => $d, 'Oracle_D' => $o],
    ]);
}
$emit(['kind' => 'completed', 'cases' => count($input['cases'])]);
