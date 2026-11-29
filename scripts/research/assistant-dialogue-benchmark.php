<?php

use App\Http\Controllers\AssistantConversationController;
use App\Http\Controllers\AssistantTurnController;
use App\Http\Requests\AssistantArtworkRequest;
use App\Models\User;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantConversationHistory;
use App\Services\Search\AssistantSavedSources;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSearchTopic;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$phase = ($argv[1] ?? null) === 'development' ? 'development' : 'evaluation';
$dataset = __DIR__.'/assistant-dialogue-cases.json';
$hash = hash_file('sha256', $dataset);
if (! hash_equals(trim(file_get_contents(__DIR__.'/assistant-dialogue-cases.sha256')), $hash)) {
    throw new RuntimeException('The frozen dialogue data changed');
}
$data = json_decode(file_get_contents($dataset), true, flags: JSON_THROW_ON_ERROR);
$user = User::query()->where('is_blocked', false)->orderBy('id')->firstOrFail();
if (! AssistantSearchDiagnostics::allowed($user) || ! config('ai.enabled') || DB::getDriverName() !== 'mysql'
    || DB::connection()->getPdo() !== DB::connection()->getReadPdo()) {
    throw new RuntimeException('The isolated benchmark requires MySQL with one connection and enabled diagnostics');
}
foreach (['rerank_enabled', 'colbert_sync.enabled', 'colbert_sync.auto_enabled', 'assistant_lexical_metadata_enabled',
    'assistant_constraint_reranking_enabled', 'assistant_colbert_post_rrf_enabled', 'assistant_query_understanding_enabled'] as $flag) {
    if (config('ai.'.$flag)) {
        throw new RuntimeException('An unrelated research mode is active: '.$flag);
    }
}
Auth::setUser($user);
foreach (['assistant_conversations', 'assistant_turns'] as $table) {
    $definition = array_values((array) DB::selectOne("SHOW CREATE TABLE {$table}"))[1];
    $temporary = preg_replace('/\ACREATE TABLE /', 'CREATE TEMPORARY TABLE ', $definition);
    $temporary = preg_replace('/^ *CONSTRAINT [^\r\n]*\R/m', '', $temporary);
    DB::statement(preg_replace('/,\R\)/', "\n)", $temporary));
    $definition = array_values((array) DB::selectOne("SHOW CREATE TABLE {$table}"))[1];
    if (! str_starts_with($definition, 'CREATE TEMPORARY TABLE')) {
        throw new RuntimeException('History is not isolated');
    }
}
foreach (['reply_code', 'context_state'] as $column) {
    if (DB::selectOne("SHOW COLUMNS FROM assistant_turns LIKE '{$column}'") === null) {
        DB::statement("ALTER TABLE assistant_turns ADD COLUMN {$column} LONGTEXT NULL");
    }
}
$history = $app->make(AssistantConversationHistory::class);
$facts = $app->make(AssistantRagContext::class);
$works = $app->make(AssistantSavedSources::class)->visible(collect([284, 286, 76]), $user);
$fixed = [];
foreach ($works as $id => $work) {
    $snapshot = $facts->snapshot($work);
    $fixed[] = ['id' => $id, 'revision' => $snapshot['revision'], 'reference' => AssistantSavedSources::reference($work, $snapshot, 'f1')];
}
if (count($fixed) !== 3) {
    throw new RuntimeException('Fixed comparison sources unavailable');
}
$config = static function (string $mode): void {
    config(['ai.assistant_intent_routing_enabled' => false, 'ai.assistant_dialogue_v2_enabled' => $mode !== 'A',
        'ai.assistant_rag_selection_enabled' => $mode === 'C10', 'ai.assistant_rag_evidence_enabled' => false,
        'ai.assistant_rag_strategy' => 'legacy']);
};
$invoke = static function (string $id, string $query) use ($app, $user): array {
    $request = AssistantArtworkRequest::create('/assistant/conversations/'.$id.'/turns', 'POST', server: [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_ASSISTANT_DEBUG' => '1',
    ], content: json_encode(['query' => $query, 'limit' => 10], JSON_THROW_ON_ERROR));
    $route = clone $app['router']->getRoutes()->getByName('assistant.conversations.turns.store');
    $route->bind($request);
    $request->setRouteResolver(fn () => $route);
    $app->instance('request', $request);
    $request->setContainer($app)->setRedirector($app['redirect'])->setUserResolver(fn () => $user);
    $start = hrtime(true);
    $request->validateResolved();
    $response = $app->call([$app->make(AssistantTurnController::class), '__invoke'], ['request' => $request, 'conversation' => $id]);

    return ['status_code' => $response->getStatusCode(), 'server_ms' => AssistantSearchDiagnostics::ms($start), ...$response->getData(true)];
};
$read = static function (string $id, string $method) use ($app, $user): mixed {
    $request = Request::create('/assistant/conversations/'.$id.($method === 'export' ? '/export?debug=1' : ''));
    $request->setUserResolver(fn () => $user);
    $app->instance('request', $request);

    return $app->call([$app->make(AssistantConversationController::class), $method], ['request' => $request, 'conversation' => $id]);
};
$run = static function (array $case, string $mode, string $scope) use ($app, $user, $history, $config, $invoke, $read, $fixed): array {
    $config($mode);
    $id = $user->assistantConversations()->create()->id;
    $rows = [];
    if ($scope === 'fixed') {
        $seed = $case['steps'][0][0];
        $slots = array_map(fn ($row) => ['id' => $row['id'], 'revision' => $row['revision']], $fixed);
        $refs = array_column($fixed, 'reference');
        $unavailable = $case['unavailable'] ?? null;
        if ($unavailable !== null) {
            $slots[$unavailable - 1]['revision'] = str_repeat('0', 64);
            $refs[$unavailable - 1]['revision_hash'] = str_repeat('0', 64);
        }
        $history->appendTurn($user, $id, $seed, 'ok', 10, $refs, verify: fn () => $slots,
            contextState: $mode === 'A' ? null : ['theme' => AssistantSearchTopic::start($seed, 1), 'anchor' => null, 'searched' => true]);
    }
    foreach ($case['steps'] as $index => $step) {
        if ($scope === 'fixed' && $index === 0) {
            continue;
        }
        $reload = null;
        if ($index > 0 && ($case['reload'] ?? false)) {
            $response = $read($id, 'show');
            $reload = ['code' => $response->getStatusCode(), 'turns' => array_map(
                fn ($turn) => ['sequence' => $turn['sequence'], 'cards' => array_map(fn ($card, $i) => [$card['position'] ?? $i + 1, $card['artwork_id']],
                    $turn['sources'], array_keys($turn['sources']))], $response->getData(true)['turns'] ?? [])];
        }
        $result = $invoke($id, $step[0]);
        $sequence = $index + 1;
        $turn = $history->findTurnAt($user, $id, $sequence);
        $cards = $result['sources'] ?? [];
        $citations = $turn?->citations() ?? [];
        $answers = $result['answer'] ?? [];
        $sources = $app->make(AssistantSavedSources::class);
        $resolved = $sources->resolve($citations, $user);
        $byRef = array_column($cards, 'artwork_id', 'source_ref');
        $valid = count($answers) === count($citations) && count($resolved) === count($citations);
        foreach ($answers as $i => &$answer) {
            $valid = $valid && ($byRef[$answer['source_ref']] ?? null) === $citations[$i]['artwork_id']
                && $answer['fact_ref'] === $citations[$i]['fact_ref'];
            $answer['text'] = $answer['fact_ref'] === 'f7' ? '[атрибуция скрыта]' : AssistantSearchDiagnostics::publicText($answer['text'], 500);
        }
        unset($answer);
        $trace = $result['diagnostics'] ?? [];
        $anchor = $turn?->context_state['anchor'] ?? null;
        $rows[] = ['expected' => $step, 'sequence' => $sequence, 'status' => $result['status'] ?? null,
            'code' => $result['status_code'], 'server_ms' => $result['server_ms'], 'reload_before' => $reload,
            'intent' => $trace['intent'] ?? null, 'dialogue' => $trace['dialogue'] ?? null, 'query' => $trace['query'] ?? null,
            'execution' => $trace['execution'] ?? null, 'llm_calls' => $trace['llm_calls'] ?? [], 'errors' => $trace['errors'] ?? [],
            'composer' => $trace['rag']['composer_strategy'] ?? null, 'citations_valid' => $valid, 'answer' => $answers,
            'cards' => array_map(fn ($card) => ['artwork_id' => $card['artwork_id'], 'source_ref' => $card['source_ref'],
                'position' => $card['position'] ?? null], $cards),
            'candidate_ids' => array_values(array_column(array_filter($trace['candidates'] ?? [], fn ($row) => $row['retrieved']), 'artwork_id')),
            'notice' => $result['context_notice'] ?? null, 'anchor' => $anchor === null ? null : $anchor['sequence']];
    }
    if (($case['reload'] ?? false) && $scope === 'catalog' && $mode !== 'C10') {
        $response = $read($id, 'export');
        ob_start();
        $response->sendContent();
        file_put_contents('/output/export-'.$mode.'-'.$case['id'].'.json', ob_get_clean());
    }

    return ['id' => $case['id'], 'lang' => $case['lang'], 'scope' => $scope,
        'mode' => $mode, 'seed' => $scope === 'fixed' ? array_column($fixed, 'id') : null, 'rows' => $rows];
};

$output = fopen('/output/'.$phase.'.ndjson', 'wb');
$write = static function (array $row) use ($output): void {
    fwrite($output, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    fflush($output);
};
foreach ($data[$phase] as $index => $case) {
    foreach ($index % 2 === 0 ? ['A', 'B'] : ['B', 'A'] as $mode) {
        $write($run($case, $mode, 'catalog'));
        if ($phase === 'evaluation' && in_array($case['id'], ['RU05', 'RU06', 'RU07', 'RU11', 'EN05', 'EN06', 'EN07', 'EN11'], true)) {
            $write($run($case, $mode, 'fixed'));
        }
        if ($phase === 'evaluation' && $mode === 'B' && in_array($case['id'], $data['fixed_unavailable'], true)) {
            $position = $case['steps'][1][2][0];
            $case['id'] .= '-stale';
            $case['unavailable'] = $position;
            $case['steps'][1] = [$case['steps'][1][0], 'clarify'];
            $write($run($case, $mode, 'fixed'));
        }
    }
    if ($phase === 'evaluation' && in_array($case['id'], $data['c10'], true)) {
        $write($run($case, 'C10', 'catalog'));
    }
    fwrite(STDERR, ($index + 1).'/'.count($data[$phase]).' '.$case['id']."\n");
}
fclose($output);
file_put_contents('/output/'.$phase.'-manifest.json', json_encode(['data_sha256' => $hash, 'phase' => $phase, 'time' => now()->toISOString(),
    'fixed' => $fixed, 'cases' => count($data[$phase]), 'baseline_router' => false, 'limit' => 10], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
