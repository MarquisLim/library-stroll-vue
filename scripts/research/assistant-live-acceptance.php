<?php

use App\Models\User;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantCanonicalEvidence;
use App\Services\Search\AssistantProfileOptions;
use App\Services\Search\AssistantRagAnswer;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSearchExplanation;
use App\Services\Search\AssistantSemanticQualification;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (DB::getDriverName() !== 'mysql' || ! $app->environment('local')
    || ! config('ai.assistant_debug_enabled') || config('ai.assistant_preset.id') !== 'grounded-v1') {
    throw new RuntimeException('Use the local grounded-v1 catalog with diagnostics enabled.');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$mode = $argv[1] ?? '';
if (! in_array($mode, ['old', 'corrected'], true)) {
    throw new RuntimeException('Select old or corrected rules.');
}
$export = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
$turn = array_find($export['messages'], fn ($message) => ($message['query'] ?? null) === 'найди птицу в желтом фоне');
$query = $turn['query'];
$structure = $mode === 'old' ? $export['diagnostics'][$turn['turn_id']]['query_understanding']['structure']
    : (AssistantQueryRules::parse($query) ?? throw new RuntimeException('Local structure unavailable.'));
$id = 292;
$context = app(AssistantRagContext::class);
$search = app(AssistantArtworkSearch::class);
$qualification = app(AssistantSemanticQualification::class);
$work = $search->visible(collect([$id]), $user, withMetadata: true)->firstOrFail();
if (! $work->is_demo) {
    throw new RuntimeException('Expected a visible demo original.');
}
$checks = static fn ($decision) => $decision === null ? null : [
    'state' => $decision['state'], 'reason' => $decision['reason'],
    'conditions' => array_map(fn ($term) => array_intersect_key($term, array_flip(['kind', 'state', 'reason'])), $decision['conditions']),
];
$summary = AssistantCanonicalEvidence::snapshot($work, $context->snapshot($work), AssistantCanonicalEvidence::SUMMARY);
$d1 = $qualification->inspect($query, $structure, [$id => $context->visualSnapshot($work)], [], recoveryCoverage: true);
$f2 = $qualification->inspect($query, $structure, [$id => $summary], [], recoveryCoverage: true, visionV1Matching: true);
$runs = [['intelligent', 10], ['intelligent', 20]];
if ($mode === 'corrected') {
    $runs = [...$runs, ['intelligent', null], ['dense', 10], ['dense', 20], ['dense', null]];
}
foreach ($runs as [$profile, $window]) {
    $request = Request::create('/assistant/conversations/test/turns', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
    $app->instance('request', $request);
    $request->setUserResolver(fn () => $user);
    $trace = AssistantSearchDiagnostics::begin($request, $query) ?? throw new RuntimeException('Diagnostics unavailable.');
    $execution = new AssistantSearchExplanation(new AssistantProfileOptions($profile, 'deterministic'));
    $started = hrtime(true);
    $answer = $app->makeWith(AssistantRagAnswer::class, ['sourceWindow' => $window])
        ->search($query, 10, $user, $structure, structureAttempted: true, execution: $execution);
    $elapsed = AssistantSearchDiagnostics::ms($started);
    $report = $execution->finish('new_search', $answer);
    $stage = $trace->data['stages'];
    $decision = array_find($trace->data['rag']['qualifications'] ?? [], fn ($row) => $row['artwork_id'] === $id);
    $debug = $trace->finish($user, $answer['status'], $answer['sources'], $search);
    $candidate = array_find($debug['candidates'], fn ($row) => $row['artwork_id'] === $id) ?? [];
    echo json_encode([
        'mode' => $mode, 'window' => $window, 'status' => $answer['status'], 'elapsed_ms' => $elapsed,
        'cards' => array_column($answer['sources'], 'artwork_id'), 'profile' => $report['search']['effective_profile'],
        'checked_count' => $report['search']['qualification']['evaluated'] ?? null,
        'ranks' => array_intersect_key($candidate, array_flip(['dense_rank', 'hybrid_rank', 'attribute_rank', 'attribute_merged_rank'])),
        'actual' => $checks($decision), 'd1' => $checks($d1[$id]), 'f2' => $checks($f2[$id]),
        'metrics' => array_intersect_key($stage, array_flip(['dense', 'hybrid', 'assistant_visibility', 'attribute_retrieval',
            'semantic_qualification', 'qualification_window', 'qualification_window_expansion', 'rag_recheck', 'rag_proof_recheck', 'rag_pack'])),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
}

if ($mode === 'corrected') {
    foreach ([$query => [281, 292, 294], 'Найди изображения птиц у воды' => [284, 289, 294],
        'картины фиолетовый фон' => [292, 294], 'изображение фиолетовых цветов' => [475]] as $control => $ids) {
        $plan = AssistantQueryRules::parse($control) ?? throw new RuntimeException('Control structure unavailable.');
        $works = $search->visible(collect($ids), $user, withMetadata: true);
        if ($works->count() !== count($ids) || ! $works->every(fn ($artwork) => $artwork->is_demo)) {
            throw new RuntimeException('Expected all visible demo controls.');
        }
        foreach ($works as $artwork) {
            $canonical = AssistantCanonicalEvidence::snapshot($artwork, $context->snapshot($artwork), AssistantCanonicalEvidence::SUMMARY);
            $decision = $qualification->inspect($control, $plan, [$canonical], [], recoveryCoverage: true, visionV1Matching: true);
            echo json_encode(['artwork_id' => $artwork->id, 'control' => $control, 'f2' => $checks($decision[0])],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
        }
    }
}
