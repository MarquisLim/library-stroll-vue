<?php

use App\Models\AssistantTurn;
use App\Models\User;
use App\Services\AiService\AssistantQueryRules;
use App\Services\Search\AssistantDialogue;
use App\Services\Search\AssistantRagAnswer;
use App\Services\Search\AssistantSearchDiagnostics;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();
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
$data = json_decode(file_get_contents('/data/frozen-inputs.json'), true, flags: JSON_THROW_ON_ERROR);
$cases = in_array('--dialogue-only', $argv, true) ? [] :
    array_values(array_filter($data['cases'], fn ($case) => in_array($case['id'], ['D02', 'D03', 'C10'], true)));
foreach ($cases as $index => $case) {
    $order = array_keys(['off' => 'A_live', 'composer' => 'B', 'ranked' => 'C']);
    $order = [...array_slice($order, $index), ...array_slice($order, 0, $index)];
    foreach ($order as $profile) {
        config(['ai.assistant_rag_preselection' => $profile]);
        $request = Request::create('/assistant/answer', 'POST', cookies: [$session->getName() => $session->getId()], server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $session->token(), 'HTTP_X_ASSISTANT_DEBUG' => '1',
        ], content: json_encode(['query' => $case['query'], 'limit' => 5], JSON_THROW_ON_ERROR));
        $started = hrtime(true);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $wall = AssistantSearchDiagnostics::ms($started);
        $body = json_decode($response->getContent(), true);
        $trace = $body['diagnostics'] ?? [];
        $rows = array_filter($trace['candidates'] ?? [], fn ($candidate) => $candidate['retrieved']);
        usort($rows, fn ($left, $right) => $left['hybrid_rank'] <=> $right['hybrid_rank']);
        $ids = array_column($rows, 'artwork_id');
        print(json_encode(['id' => $case['id'], 'profile' => ['off' => 'A_live', 'composer' => 'B', 'ranked' => 'C'][$profile],
            'http' => $response->getStatusCode(), 'wall_ms' => $wall, 'status' => $body['status'] ?? null,
            'archived_retrieval_equal' => $ids === $case['archived_retrieval_ids'], 'retrieval_sha256' => hash('sha256', implode(',', $ids)),
            'retrieved_count' => count($ids), 'shown_count' => count($body['sources'] ?? []), 'stages' => $trace['stages'] ?? null,
            'composer_calls' => $trace['rag']['composer_usage']['model_calls'] ?? ($trace['llm_calls']['composer'] ?? null),
            'parser_calls' => $trace['query_understanding']['llm_calls'] ?? null, 'composer_context_bytes' => $trace['rag']['context_bytes'] ?? null,
            'reason' => $trace['rag']['qualification_outcome']['reason'] ?? null], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}

// Run the dialogue regression route and the actual search pipeline without creating turns.
config(['ai.assistant_rag_preselection' => 'ranked']);
$dialogue = app(AssistantDialogue::class);
$rag = app(AssistantRagAnswer::class);
$protocol = json_decode(file_get_contents(__DIR__.'/assistant-preselection-cases.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($protocol['dialogue'] as $case) {
    $recent = collect();
    foreach ($case['turns'] as $index => [$query, $expected, $effective]) {
        $plan = $dialogue->plan($query, $recent, $index + 1);
        $theme = $plan['theme'];
        $search = in_array($plan['action'], ['new_search', 'refine_search', 'continue_search'], true);
        $actual = $search ? $theme['effective'] : null;
        $seen = $plan['action'] === 'continue_search' ? $theme['seen'] : [];
        $request = Request::create('/assistant/answer', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);
        $trace = AssistantSearchDiagnostics::begin($request, $query);
        $result = $search ? $rag->search($actual, 5, $user, excludedIds: $seen) : null;
        $returned = array_column($result['sources'] ?? [], 'artwork_id');
        if ($search) {
            $theme['last'] = $index + 1;
            $theme['seen'] = array_values(array_unique([...$theme['seen'], ...$returned]));
        }
        $recent->prepend(new AssistantTurn(['sequence' => $index + 1, 'context_state' => ['theme' => $theme, 'anchor' => null]]));
        $recent = $recent->take(4);
        $structure = $trace->data['query_understanding']['structure'] ?? ($actual === null ? null : AssistantQueryRules::parse($actual));
        print(json_encode(['kind' => 'dialogue_retrieval', 'id' => $case['id'], 'turn' => $index + 1,
            'action' => $plan['action'], 'effective' => $actual, 'structure' => $structure, 'searched' => $search,
            'retrieval' => $trace->data['stages']['hybrid'], 'visible' => $trace->data['stages']['assistant_visibility']['count'] ?? null,
            'status' => $result['status'] ?? null, 'excluded_repeats' => $trace->data['dialogue']['excluded_repeats'] ?? 0,
            'shown' => count($returned), 'correct' => $plan['action'] === $expected && $actual === $effective
                && ($search === ($trace->data['stages']['hybrid'] !== null)) && array_intersect($seen, $returned) === [],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
