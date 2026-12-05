<?php

use App\Models\User;
use App\Services\AiService\AssistantAnswerComposer;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSemanticQualification;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$json = fn (string $bytes) => json_decode(ltrim($bytes, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$input = $json(file_get_contents('/data/inputs.json'));
$prior = $json(file_get_contents('/r2c1/frozen-inputs.json'));
if (hash_file('sha256', '/r2c1/frozen-inputs.json') !== $input['prior_sha256'] || $input['holdout_executed']) {
    throw new RuntimeException('Prior inputs changed');
}
$verified = assistantResearchCatalog(['cases' => [...$prior['cases'], ...$prior['controls']]]);
config(['ai.assistant_debug_enabled' => true]);
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$artworks = app(AssistantArtworkSearch::class);
$context = app(AssistantRagContext::class);
$judge = app(AssistantSemanticQualification::class);
$composer = app(AssistantAnswerComposer::class);
$emit = fn (array $row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
$readRows = fn (string $name) => array_map($json, file($name, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$rankings = array_column(array_filter($readRows('/data/retrieval.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
$old = $readRows('/r2c1/benchmark.ndjson');
$old = array_column(array_filter($old, fn ($row) => $row['kind'] === 'comparison' && $row['depth'] === 10), null, 'id');
$result = fn (array $items, array $ids) => array_values(array_map(fn ($item) => [
    'id' => $ids[$item['source_ref']], 'match' => $item['match'], 'fact_ref' => $item['fact_ref'],
], $items));
$check = function (string $query, ?array $structure, array $data, bool $send) use ($user, $judge, $context, $composer, $result): array {
    ['sources' => $ids, 'facts' => $snapshots, 'vision' => $full] = $data;
    if ($structure === null) {
        return ['status' => 'qualification_unavailable', 'reason' => 'structure_unavailable', 'ranked' => [],
            'grouped' => ['supported' => [], 'partial' => []], 'strict' => [], 'composer' => [], 'composer_fallback' => false,
            'composer_ms' => null, 'composer_calls' => 0, 'bytes' => 0, 'qualification_ms' => null,
            'states' => [], 'coverage' => [], 'full_facts' => []];
    }
    $started = hrtime(true);
    $f1 = $judge->inspect($query, $structure, $snapshots, [], recoveryCoverage: true);
    $admitted = $judge->admitted($f1);
    $qualifyMs = AssistantSearchDiagnostics::ms($started);
    $ranked = array_slice($admitted, 0, 5);
    $supported = array_filter($admitted, fn ($item) => $item['match'] === 'supported');
    $strict = array_slice($supported, 0, 5);
    $grouped = array_map(fn ($match) => $result(array_filter($ranked, fn ($item) => $item['match'] === $match), $ids), ['supported', 'partial']);
    $packed = $context->packCompact($query, array_replace($admitted, array_intersect_key($snapshots, $admitted)));
    $f2 = $judge->inspect($query, $structure, $full, [], recoveryCoverage: true);
    $f3 = $judge->inspect($query, $structure, $snapshots, $packed, comparePacking: true, recoveryCoverage: true);
    $fullFacts = [];
    $conditions = [];
    foreach ($f1 as $ref => $decision) {
        $value = $full[$ref]['facts']['f3']['value'] ?? null;
        if ($value !== null && $value !== ($snapshots[$ref]['facts']['f3']['value'] ?? null)) {
            $fullFacts[$ref] = ['version' => 'vision_raw_v1', 'fact_ref' => 'f3', 'value' => $value,
                'sha256' => hash('sha256', $value), 'revision' => $full[$ref]['revision']];
        }
        $conditions[$ref] = ['id' => $ids[$ref], 'F1' => $decision, 'F2' => $f2[$ref], 'F3' => [
            'state' => $f3[$ref]['packed_state'], 'losses' => $f3[$ref]['packing_losses'],
        ]];
    }
    $selected = [];
    $bytes = $packed === [] ? 0 : AssistantRagContext::inputBytes($query, $packed, AssistantRagContext::COMPACT);
    $calls = 0;
    $composeMs = null;
    $fallback = false;
    $action = null;
    if ($send && $admitted !== []) {
        $request = Request::create('/assistant/answer', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);
        $trace = AssistantSearchDiagnostics::begin($request, $query);
        $trace->facts($packed, collect($ids), $snapshots, AssistantRagContext::COMPACT, $bytes);
        $started = hrtime(true);
        $plan = $packed === [] ? null : $composer->compose($query, $packed, AssistantRagContext::COMPACT, AssistantAnswerComposer::SELECTION);
        $composeMs = AssistantSearchDiagnostics::ms($started);
        $action = $plan['action'] ?? null;
        $selected = array_intersect_key($admitted, array_fill_keys(array_column($plan['selections'] ?? [], 'source_ref'), true));
        $fallback = $plan === null;
        $calls = $trace->data['rag']['composer_usage']['model_calls'] ?? $trace->data['llm_calls']['composer'];
    }
    $stateCounts = fn (array $items, string $key = 'state') => array_count_values(array_column($items, $key));

    return ['status' => $ranked === [] ? ($ids === [] ? 'no_results' : $judge->emptyStatus($f1)) : 'ok',
        'ranked' => $result($ranked, $ids), 'strict' => $result($strict, $ids),
        'grouped' => array_combine(['supported', 'partial'], $grouped),
        'composer' => $result($selected, $ids), 'composer_action' => $action, 'composer_fallback' => $fallback,
        'composer_ms' => $composeMs, 'composer_calls' => $calls, 'bytes' => $bytes, 'qualification_ms' => $qualifyMs,
        'states' => ['F1' => $stateCounts($f1), 'F2' => $stateCounts($f2), 'F3' => $stateCounts($f3, 'packed_state')],
        'packed_sources' => array_values(array_unique(array_column($packed, 'source_ref'))),
        'coverage' => $conditions, 'full_facts' => $fullFacts];
};
$emit(['kind' => 'manifest', 'verified_r2c1_originals' => $verified['hashes']->count(),
    'retrieval_sha256' => hash_file('sha256', '/data/retrieval.ndjson')]);
foreach ($prior['cases'] as $case) {
    $copy = $case;
    $copy['available'] = array_slice($copy['available'], 0, $copy['depth']);
    $data = assistantResearchSources($copy, $verified);
    $replayed = $check($case['query'], $case['structure'], $data, false);
    $identity = fn ($row) => ['id' => $row['id'], 'match' => $row['match']];
    if (array_map($identity, $replayed['ranked']) !== array_map($identity, $old[$case['id']]['results']['C']['shown'])) {
        throw new RuntimeException('R2C-1 ranked result changed: '.$case['id']);
    }
    $emit(['kind' => 'r2c1', 'id' => $case['id'], 'ranked' => $replayed['ranked'], 'status' => $replayed['status']]);
}
foreach ($prior['controls'] as $case) {
    $data = assistantResearchSources($case, $verified);
    $emit(['kind' => 'constructed', 'id' => $case['id'],
        'result' => $check($case['query'], AssistantQueryRules::parse($case['query']), $data, false)]);
}
foreach ($rankings as $case) {
    $id = $case['id'];
    $query = $case['query'];
    $profiles = [];
    foreach (['B', 'E'] as $variant) {
        $ids = collect(array_slice($case['rankings'][$variant], 0, $input['rag_window']));
        $works = $artworks->visible($ids, $user, withMetadata: true);
        if ($works->pluck('id')->all() !== $ids->all()) {
            throw new RuntimeException('Frozen candidate visibility changed');
        }
        $data = ['sources' => [], 'facts' => [], 'vision' => []];
        foreach ($works as $index => $work) {
            $ref = 's'.($index + 1);
            $data['sources'][$ref] = $work->id;
            $canonical = $context->snapshot($work);
            $data['facts'][$ref] = $canonical;
            if ($canonical['vision'] && isset($canonical['facts']['f3']) && is_string($work->aiMetadata->summary)) {
                $canonical['facts']['f3']['value'] = $work->aiMetadata->summary;
            }
            $data['vision'][$ref] = $canonical;
        }
        $profiles[$variant] = $check($query, $case['structure'], $data, true);
    }
    $emit(['kind' => 'case', 'id' => $id, 'profiles' => $profiles]);
}
$emit(['kind' => 'completed', 'cases' => count($rankings)]);
