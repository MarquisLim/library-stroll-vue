<?php

use App\Models\User;
use App\Services\Search\AssistantSearchDiagnostics;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || DB::getDriverName() !== 'mysql'
    || config('cache.default') !== 'array' || config('session.driver') !== 'array') {
    throw new RuntimeException('Expected isolated read-only HTTP measurement');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
config([
    'ai.enabled' => true, 'ai.assistant_enabled' => true, 'ai.assistant_rag_enabled' => true,
    'ai.assistant_rag_selection_enabled' => true, 'ai.assistant_rag_semantic_qualification_enabled' => true,
    'ai.assistant_query_recovery_enabled' => true, 'ai.assistant_debug_enabled' => true,
    'ai.rerank_enabled' => false, 'ai.assistant_lexical_metadata_enabled' => false,
    'ai.assistant_colbert_post_rrf_enabled' => false, 'ai.assistant_constraint_reranking_enabled' => false,
]);
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
Auth::guard('web')->setUser($user);
$session = app('session')->driver();
$session->start();
$kernel = app(Kernel::class);
$data = json_decode(ltrim(file_get_contents('/data/inputs.json'), "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$fusion = isset($argv[1]) && str_starts_with($argv[1], '--fusion=') ? substr($argv[1], 9) : null;
$visionR3A = in_array($fusion, ['R3A_A', 'R3A_B'], true);
$httpCases = $fusion === null ? $data['http_cases'] : ['D02', 'D07', 'C10', 'N24', 'N20', 'N21'];
if ($visionR3A) {
    $controls = json_decode(file_get_contents(__DIR__.'/assistant-vision-r3a-controls.json'), true, flags: JSON_THROW_ON_ERROR);
    array_push($data['cases'], ...$controls['live']);
    $httpCases = ['D03', 'D08', 'C10', 'N20', ...array_column($controls['live'], 'id')];
}
$cases = array_column($data['cases'], null, 'id');
$cases = array_values(array_intersect_key($cases, array_fill_keys($httpCases, true)));
$counts = [];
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
$profiles = ['B_ranked' => [false,'ranked'], 'E_ranked' => [true,'ranked'], 'E_composer' => [true,'composer']];
if ($fusion !== null) {
    if ((! $visionR3A && ! in_array($fusion, ['A', 'B', 'C', 'C_D2'], true)) || count($cases) !== count($httpCases)) {
        throw new RuntimeException('Unexpected HTTP measurement profile or cases');
    }
    config(['ai.assistant_rag_full_evidence' => 'vision-summary-v2', 'ai.assistant_rag_partial_policy' => 'strict',
        'ai.assistant_attribute_fusion' => in_array($fusion, ['C', 'C_D2'], true) ? 'rrf' : 'reserve',
        'ai.assistant_attribute_full_summary_enabled' => $fusion === 'C_D2',
        'ai.assistant_vision_v1_matching_enabled' => $fusion === 'R3A_B',
        'ai.assistant_query_understanding_enabled' => true, 'ai.assistant_history_enabled' => false,
        'ai.assistant_dialogue_v2_enabled' => false, 'ai.assistant_context_enabled' => false]);
    $profiles = [$fusion => [$fusion !== 'A', 'ranked']];
    $cases = isset($wireCase) ? array_values(array_filter($cases, fn ($case) => $case['id'] === $wireCase)) : [...$cases, ...$cases];
}
foreach ($cases as $index => $case) {
    $first = $index % count($profiles);
    $ordered = array_slice($profiles, $first, preserve_keys: true) + array_slice($profiles, 0, $first, true);
    foreach ($ordered as $name => [$enabled, $profile]) {
        Cache::store('array')->flush();
        config(['ai.assistant_attribute_retrieval_enabled' => $enabled, 'ai.assistant_rag_preselection' => $profile]);
        $request = Request::create('/assistant/answer', 'POST', cookies: [$session->getName() => $session->getId()], server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $session->token(), 'HTTP_X_ASSISTANT_DEBUG' => '1',
        ], content: json_encode(['query' => $case['query'], 'limit' => 5], JSON_THROW_ON_ERROR));
        $counts = array_fill_keys(['mysql','qdrant','ollama','visibility','ai_http'], 0);
        $started = hrtime(true);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $wall = AssistantSearchDiagnostics::ms($started);
        $body = json_decode($response->getContent(), true);
        $trace = $body['diagnostics'] ?? [];
        $identity = [];
        if ($visionR3A) {
            $retrieved = array_values(array_filter($trace['candidates'] ?? [], fn ($row) => $row['retrieved']));
            usort($retrieved, fn ($a, $b) => ($a['attribute_merged_rank'] ?? PHP_INT_MAX) <=> ($b['attribute_merged_rank'] ?? PHP_INT_MAX));
            $digest = fn ($rows) => hash('sha256', json_encode(array_column($rows, 'artwork_id'), JSON_THROW_ON_ERROR));
            $identity = ['retrieved_count' => count($retrieved), 'retrieved_digest' => $digest($retrieved),
                'shown_digest' => $digest($body['sources'] ?? []), 'vision_v1_matching' => $trace['rag']['vision_v1_matching'] ?? null];
        }
        print(json_encode(['kind' => 'http', 'id' => $case['id'], 'profile' => $name, 'http' => $response->getStatusCode(),
            'status' => $body['status'] ?? null, 'wall_ms' => $wall, 'counts' => $counts, 'shown' => count($body['sources'] ?? []),
            'temperature' => $fusion === null ? null : ($index === 0 ? 'first_kernel_request' : 'subsequent'),
            'stages' => array_intersect_key($trace['stages'] ?? [], array_flip(
                ['query_understanding','hybrid','dense','assistant_visibility','attribute_retrieval','attribute_fusion','semantic_qualification','source_selection','rag_pack','composer','rag_recheck'])),
            'composer_calls' => $trace['rag']['composer_usage']['model_calls'] ?? ($trace['llm_calls']['composer'] ?? null),
            'query_calls' => $trace['query_understanding']['llm_calls'] ?? null,
            'reason' => $trace['rag']['qualification_outcome']['reason'] ?? null, ...$identity], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
print(json_encode(['kind' => 'completed', 'cases' => count($cases)], JSON_THROW_ON_ERROR).PHP_EOL);
