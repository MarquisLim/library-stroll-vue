<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantAnswerComposer;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantAttributeRetrieval;
use App\Services\Search\AssistantCanonicalEvidence;
use App\Services\Search\AssistantSearchDiagnostics as Trace;
use App\Services\Search\AssistantSemanticQualification as Qualification;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$json = fn ($bytes) => json_decode(ltrim($bytes, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$read = fn ($path) => $json(file_get_contents($path));
$rows = fn ($path) => array_map($json, file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$emit = fn ($row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
$archive = $read('/data/manifest.json');
$prior = $read('/r2c2r/manifest.json');
$r1 = $read('/r1/manifest.json');
foreach (['/data' => [$archive, ['inputs.json', 'retrieval.ndjson']], '/r2c2r' => [$prior, ['factors.ndjson', 'review/status.json']],
    '/r1' => [$r1, ['catalog.ndjson']]] as $mount => [$manifest, $files]) {
    foreach ($files as $file) {
        if (hash_file('sha256', "$mount/$file") !== $manifest['sha256'][$file]) {
            throw new RuntimeException('Frozen artifacts changed');
        }
    }
}
$input = $read('/data/inputs.json');
$cases = array_column(array_filter($rows('/data/retrieval.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
$r2c2r = array_column(array_filter($rows('/r2c2r/factors.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
if ($input['holdout_executed'] || $prior['holdout_executed'] || $archive['holdout_executed'] || $r1['holdout_run']
    || hash_file('sha256', '/r1/protocol.json') !== $input['holdout_sha256'] || $input['holdout_sha256'] !== $prior['holdout_sha256']
    || hash_file('sha256', '/data/manifest.json') !== $prior['source_r2c_2_sha256'] || $input['rag_window'] !== 10
    || $input['budget'] !== 50 || count($cases) !== 20 || array_keys($cases) !== array_keys($r2c2r)) {
    throw new RuntimeException('Unexpected development protocol');
}

$attribute = app(AssistantAttributeRetrieval::class);
$context = app(AssistantRagContext::class);
$judge = app(Qualification::class);
$search = app(AssistantArtworkSearch::class);
$composer = app(AssistantAnswerComposer::class);
$makeLists = fn ($h, $a, $limit) => ['A' => $h, 'B' => $attribute->merge($h, $a, $limit, 'reserve'),
    'C' => $attribute->merge($h, $a, $limit, 'rrf')];
$allWindows = [];
foreach ($cases as $id => &$case) {
    ['B' => $hybrid, 'D' => $attr, 'E' => $reserve, 'E_RRF' => $rrf] = $case['rankings'];
    $case['lists'] = $makeLists($hybrid, $attr, $input['budget']);
    $case['live_depth_lists'] = $makeLists(array_slice($hybrid, 0, 20), array_slice($attr, 0, 20), 20);
    if ($case['lists']['B'] !== $reserve || $case['lists']['C'] !== $rrf) {
        throw new RuntimeException('Frozen fusion ranking changed');
    }
    array_push($allWindows, ...array_map(fn ($list) => ['available' => array_map(fn ($id) => ['artwork_id' => $id],
        array_slice($list, 0, $input['rag_window']))], [...array_values($case['lists']), ...array_values($case['live_depth_lists'])]));
}
unset($case);
$allWindows[] = ['available' => [['artwork_id' => 288]]];
$catalog = assistantResearchCatalog(['cases' => $allWindows]);
$archived = array_column(array_filter($rows('/r1/catalog.ndjson'), fn ($row) => $row['kind'] === 'work'), null, 'id');
foreach ($catalog['works'] as $id => $work) {
    if ($catalog['hashes']->get($id) !== $input['originals'][$id]) {
        throw new RuntimeException('A frozen original changed');
    }
    foreach (['summary', 'objects', 'themes', 'colors', 'styles', 'tags_ru', 'tags_en'] as $field) {
        $value = $work->aiMetadata?->$field;
        $safe = fn ($text) => Trace::publicText($text, 12000);
        if (($field === 'summary' ? $safe($value) : array_map($safe, $value ?? [])) !== $archived[$id][$field]) {
            throw new RuntimeException('Frozen metadata changed');
        }
    }
}
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$visibleDemo = fn (Collection $ids) => $search->visible($ids, $user, withMetadata: true)->filter(fn (Artwork $work) => $work->is_demo)->values();
$sql = 0;
DB::listen(static function () use (&$sql): void { $sql++; });
config(['ai.assistant_debug_enabled' => true]);
$emit(['kind' => 'manifest', 'r2c2_manifest_sha256' => hash_file('sha256', '/data/manifest.json'),
    'r2c2r_manifest_sha256' => hash_file('sha256', '/r2c2r/manifest.json'), 'retrieval_sha256' => $archive['sha256']['retrieval.ndjson'],
    'holdout_sha256' => $input['holdout_sha256'], 'verified_window_originals' => $catalog['works']->count(), 'rrf_k' => config('ai.search.rrf_k')]);

$offline = function (array $case, array $list, bool $send) use ($catalog, $judge, $context, $composer, $user): array {
    $sourceIds = $display = $full = [];
    $start = hrtime(true);
    foreach (array_slice($list, 0, 10) as $index => $id) {
        $ref = 's'.($index + 1);
        $sourceIds[$ref] = $id;
        $display[$ref] = $catalog['snapshots']->get($id);
        $full[$ref] = AssistantCanonicalEvidence::snapshot($catalog['works']->get($id), $display[$ref], AssistantCanonicalEvidence::SUMMARY);
    }
    $query = $case['query'];
    $decisions = $judge->inspect($query, $case['structure'], $full, [], recoveryCoverage: true);
    $admitted = $judge->admitted($decisions, $display);
    $qualificationMs = Trace::ms($start);
    $toCards = fn ($rows) => array_values(array_map(fn ($row) => ['id' => $sourceIds[$row['source_ref']], 'match' => $row['match']], $rows));
    $start = hrtime(true);
    $mixed = Qualification::output($admitted, 'mixed', 5);
    $strict = Qualification::output($admitted, 'strict', 5);
    $selectionMs = Trace::ms($start);
    $status = fn ($shown) => $shown !== [] ? 'ok' : ($admitted !== [] ? 'insufficient_evidence' : $judge->emptyStatus($decisions));
    $diagnostic = ['shown' => [], 'status' => $status($strict), 'calls' => 0, 'bytes' => 0, 'ms' => null, 'reason' => null];
    if ($send && $strict !== []) {
        $eligible = Qualification::eligibleForPolicy($admitted, 'strict');
        $facts = $context->packCompact($query, array_replace($eligible, array_intersect_key($display, $eligible)));
        $bytes = AssistantRagContext::inputBytes($query, $facts, AssistantRagContext::COMPACT);
        $request = Request::create('/assistant/answer', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);
        $trace = Trace::begin($request, $query);
        $trace->facts($facts, collect($sourceIds), $display, AssistantRagContext::COMPACT, $bytes);
        $start = hrtime(true);
        $plan = $facts === [] ? null : $composer->compose($query, $facts, AssistantRagContext::COMPACT, AssistantAnswerComposer::SELECTION);
        $chosen = array_intersect_key($eligible, array_fill_keys(array_column($plan['selections'] ?? [], 'source_ref'), true));
        $diagnostic = ['shown' => $toCards(Qualification::output($chosen, 'strict', 5)),
            'status' => $plan === null ? 'qualification_unavailable' : $status($chosen), 'ms' => Trace::ms($start), 'bytes' => $bytes,
            'reason' => $plan['action'] ?? ($facts === [] ? 'no_packed_evidence' : 'composer_failed'),
            'calls' => $trace->data['rag']['composer_usage']['model_calls'] ?? $trace->data['llm_calls']['composer']];
    }

    return ['window' => $sourceIds, 'states' => array_count_values(array_column($decisions, 'state')),
        'admitted' => $toCards($admitted), 'strict' => ['shown' => $toCards($strict), 'status' => $status($strict)],
        'mixed' => ['shown' => $toCards($mixed), 'status' => $status($mixed)], 'composer' => $diagnostic,
        'qualification_ms' => $qualificationMs, 'source_selection_ms' => $selectionMs];
};

foreach ($cases as $id => $case) {
    $runs = [];
    $depth20 = [];
    foreach ($case['lists'] as $label => $list) {
        $runs[$label] = $offline($case, $list, $label === 'C');
        $depth20[$label] = $offline($case, $case['live_depth_lists'][$label], false)['strict'];
    }
    if ($runs['B']['strict']['shown'] !== $r2c2r[$id]['run']['F2']['policies']['P2']['shown']) {
        throw new RuntimeException('F2 Strict baseline did not reproduce');
    }
    $emit(['kind' => 'case', 'id' => $id, 'lists' => $case['lists'], 'runs' => $runs, 'depth20_strict' => $depth20]);
}

foreach (array_values($cases) as $index => $case) {
    $measured = [];
    foreach ($index % 2 ? [true, false] : [false, true] as $fullSummary) {
        $sql = 0;
        $start = hrtime(true);
        [$ids, $stats] = $attribute->rank($case['query'], $case['structure'], $visibleDemo, 50, fullSummary: $fullSummary);
        $measured[$fullSummary ? 'D2' : 'D1'] = ['ids' => $ids, 'ms' => Trace::ms($start), 'mysql' => $sql, 'stats' => $stats];
    }
    $changed = array_merge(array_diff($measured['D1']['ids'], $measured['D2']['ids']), array_diff($measured['D2']['ids'], $measured['D1']['ids']));
    $evidence = [];
    foreach ($visibleDemo(collect($changed)) as $work) {
        $short = $context->visualSnapshot($work);
        $canonical = AssistantCanonicalEvidence::snapshot($work, $short, AssistantCanonicalEvidence::SUMMARY);
        $decisions = $judge->inspect($case['query'], $case['structure'], ['D1' => $short, 'D2' => $canonical], [], recoveryCoverage: true);
        $evidence[$work->id] = ['version' => $canonical['version'], 'media_uuid' => $canonical['media_uuid'],
            'revision' => $canonical['revision'], 'bundle_sha256' => AssistantCanonicalEvidence::fingerprint($canonical),
            'facts_sha256' => array_map(AssistantCanonicalEvidence::factHash(...), $canonical['facts']), 'decisions' => $decisions];
    }
    $emit(['kind' => 'attribute', 'id' => $case['id'], 'measured' => $measured, 'changed_evidence' => $evidence]);
}
$work = $catalog['works']->get(288);
$format = ['objects' => [], 'conditions' => [['kind' => 'media', 'text' => 'photos']], 'ambiguities' => []];
$f1 = $catalog['snapshots']->get(288);
$f2 = AssistantCanonicalEvidence::snapshot($work, $f1, AssistantCanonicalEvidence::SUMMARY);
$formatStates = $judge->inspect('Show photos', $format, ['F1' => $f1, 'F2' => $f2], [], recoveryCoverage: true);
$emit(['kind' => 'format', 'id' => 288, 'direct_photo_phrase' => str_contains($work->aiMetadata->summary, 'A close-up photograph of a starling'),
    'phrase_in_excerpt' => str_contains($f1['facts']['f3']['value'], 'A close-up photograph of a starling'),
    'states' => array_column($formatStates, 'state'), 'decisions' => $formatStates]);
$emit(['kind' => 'completed', 'cases' => count($cases)]);
