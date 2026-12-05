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
$data = json_decode(file_get_contents('/data/inputs.json'), true, flags: JSON_THROW_ON_ERROR);
$cases = array_values(array_filter($data['cases'], fn ($case) => in_array($case['id'], $data['http_cases'], true)));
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
        print(json_encode(['kind' => 'http', 'id' => $case['id'], 'profile' => $name, 'http' => $response->getStatusCode(),
            'status' => $body['status'] ?? null, 'wall_ms' => $wall, 'counts' => $counts, 'shown' => count($body['sources'] ?? []),
            'stages' => array_intersect_key($trace['stages'] ?? [], array_flip(
                ['hybrid','dense','assistant_visibility','attribute_retrieval','semantic_qualification','rag_pack','composer'])),
            'composer_calls' => $trace['rag']['composer_usage']['model_calls'] ?? ($trace['llm_calls']['composer'] ?? null),
            'query_calls' => $trace['query_understanding']['llm_calls'] ?? null,
            'reason' => $trace['rag']['qualification_outcome']['reason'] ?? null], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
print(json_encode(['kind' => 'completed', 'cases' => count($cases)], JSON_THROW_ON_ERROR).PHP_EOL);
