<?php

use App\Services\AiService\AssistantQueryStructure;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantSearchDiagnostics as Trace;
use App\Services\Search\AssistantSemanticQualification as Qualification;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$json = fn ($bytes) => json_decode(ltrim($bytes, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$load = fn ($path) => $json(file_get_contents($path));
$emit = fn ($row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
$rows = fn ($path) => array_map($json, file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$frozen = $load('/r3a/frozen.json');
$manifest = $load('/r2c2/manifest.json');
$prior = $load('/r2c2f/manifest.json');
$r1 = $load('/r1/manifest.json');
if ($frozen['holdout_executed'] || $prior['holdout_executed'] || $manifest['holdout_executed'] || $r1['holdout_run']
    || hash_file('sha256', '/r1/protocol.json') !== $frozen['holdout_sha256'] || $frozen['holdout_sha256'] !== $prior['holdout_sha256']
    || hash_file('sha256', '/r2c2/retrieval.ndjson') !== $manifest['sha256']['retrieval.ndjson']
    || hash_file('sha256', '/r2c2/inputs.json') !== $manifest['sha256']['inputs.json']
    || hash_file('sha256', '/r1/catalog.ndjson') !== $r1['sha256']['catalog.ndjson']
    || hash_file('sha256', '/r2c2f/factors.ndjson') !== $prior['sha256']['factors.ndjson']
    || $frozen['factors_sha256'] !== $prior['sha256']['factors.ndjson']
    || $frozen['controls_sha256'] !== hash_file('sha256', __DIR__.'/assistant-vision-r3a-controls.json')) {
    throw new RuntimeException('Frozen protocols have changed');
}
$priorCases = array_column(array_filter($rows('/r2c2f/factors.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
$retrieval = array_column(array_filter($rows('/r2c2/retrieval.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
$regression = $load('/r2c2/inputs.json');
$wanted = array_column($frozen['samples'], 'id');
foreach ($priorCases as $id => $row) {
    if ($retrieval[$id]['rankings']['E'] !== $row['lists']['B']) {
        throw new RuntimeException('Reserved candidates changed');
    }
    array_push($wanted, ...array_values($row['runs']['B']['window']));
}
$catalog = assistantResearchCatalog(['cases' => [['available' => array_map(fn ($id) => ['artwork_id' => $id], array_unique($wanted))]]]);
$archive = array_column(array_filter($rows('/r1/catalog.ndjson'), fn ($row) => $row['kind'] === 'work'), null, 'id');
$snapshots = [];
$identity = [];
foreach ($catalog['works'] as $id => $work) {
    $metadata = $work->aiMetadata;
    if ($catalog['hashes']->get($id) !== $regression['originals'][$id]) {
        throw new RuntimeException('An original changed');
    }
    foreach (['summary','objects','themes','colors','styles','tags_ru','tags_en','vision_model'] as $field) {
        $value = $metadata?->$field;
        $safe = fn ($text) => Trace::publicText($text, 12000);
        if ((is_array($value) ? array_map($safe, $value) : $safe($value)) !== $archive[$id][$field]) {
            throw new RuntimeException('Archived fields changed');
        }
    }
    $display = $catalog['snapshots']->get($id);
    $full = Canonical::snapshot($work, $display, Canonical::SUMMARY);
    $snapshots[$id] = ['F1' => $display, 'F2' => $full];
    $identity[$id] = ['original_sha256' => $catalog['hashes']->get($id), 'metadata_schema' => $full['metadata_schema'],
        'prompt_version' => $full['prompt_version'], 'vision_model' => $full['vision_model'], 'media_uuid' => $full['media_uuid'],
        'revision' => $full['revision'], 'vision' => $full['vision'], 'canonical_sha256' => Canonical::fingerprint($full),
        'canonical_facts' => array_map(Canonical::factHash(...), $full['facts'])];
}
if (count($identity) !== count(array_unique($wanted)) || count($priorCases) !== 20) {
    throw new RuntimeException('Incomplete visible cohort');
}
if (in_array('--snapshot', $argv, true)) {
    $emit(['kind' => 'metadata', 'frozen_sha256' => hash_file('sha256', '/r3a/frozen.json'), 'identity' => $identity]);
    $emit(['kind' => 'completed', 'works' => count($identity)]);
    exit(0);
}
$fixed = $rows('/r3a/metadata.ndjson')[0];
if ($fixed['identity'] !== $identity || $fixed['frozen_sha256'] !== hash_file('sha256', '/r3a/frozen.json')) {
    throw new RuntimeException('Source contract changed between freeze and comparison');
}
$emit(['kind' => 'manifest', 'frozen_sha256' => $fixed['frozen_sha256'], 'metadata_sha256' => hash_file('sha256', '/r3a/metadata.ndjson'),
    'holdout_sha256' => $frozen['holdout_sha256'], 'works' => count($identity), 'panel' => count($frozen['samples'])]);

$judge = app(Qualification::class);
$evaluate = function ($query, $structure, $ids, $improved, $version = 'F2') use ($judge, $snapshots) {
    $plan = AssistantQueryStructure::decode(json_encode($structure, JSON_THROW_ON_ERROR), $query);
    if ($plan === null) {
        return ['shown' => [], 'states' => [], 'decisions' => [], 'ms' => null, 'valid_structure' => false];
    }
    $basis = array_map(fn ($id) => $snapshots[$id][$version], $ids);
    $display = array_map(fn ($id) => $snapshots[$id]['F1'], $ids);
    $start = hrtime(true);
    $decisions = $judge->inspect($query, $plan, $basis, [], recoveryCoverage: true, visionV1Matching: $improved);
    $wall = Trace::ms($start);
    $selected = Qualification::output($judge->admitted($decisions, $display), 'strict', 5);

    return ['shown' => array_map(fn ($row) => ['id' => $ids[$row['source_ref']], 'match' => $row['match']], $selected),
        'states' => array_count_values(array_column($decisions, 'state')), 'decisions' => $decisions, 'ms' => $wall, 'valid_structure' => true];
};
$index = 0;
foreach ($priorCases as $id => $row) {
    $case = $retrieval[$id];
    $ids = $row['runs']['B']['window'];
    $run = [];
    foreach ($index++ % 2 === 0 ? ['A' => false, 'B' => true] : ['B' => true, 'A' => false] as $mode => $improved) {
        $run[$mode] = $evaluate($case['query'], $case['structure'], $ids, $improved);
    }
    if ($run['A']['shown'] !== $row['runs']['B']['strict']['shown']) {
        throw new RuntimeException('Strict baseline differs from the archive');
    }
    $emit(['kind' => 'regression', 'id' => $id, 'window' => $ids, 'runs' => $run]);
}

$media = ['photo' => 'photo', 'painting' => 'painting', 'drawing' => 'drawing', 'engraving' => 'engraving',
    'illustration' => 'illustration', 'render' => 'digital rendering'];
$constraint = app(AssistantConstraintEvidence::class);
foreach ($frozen['samples'] as $row) {
    $id = $row['id'];
    $formats = ['A' => [], 'B' => [], 'B_short' => []];
    foreach ($media as $key => $word) {
        $condition = $constraint->conditions(['objects' => [], 'conditions' => [['kind' => 'media', 'text' => $word]]], semantic: true);
        foreach (['A' => ['F2', false], 'B' => ['F2', true], 'B_short' => ['F1', true]] as $mode => [$version, $improved]) {
            $formats[$mode][$key] = $constraint->evaluateFacts($snapshots[$id][$version], $condition, visionV1Matching: $improved)['condition:1'];
        }
    }
    $emit(['kind' => 'media', 'id' => $id, 'stratum' => $row['stratum'], 'formats' => $formats]);
}
foreach ($frozen['controls'] as $row) {
    $ids = ['s1' => $row['artwork']];
    $emit(['kind' => 'feature', 'id' => $row['id'], 'feature' => $row['kind'], 'work' => $row['artwork'],
        'A' => $evaluate($row['query'], $row['structure'], $ids, false), 'B' => $evaluate($row['query'], $row['structure'], $ids, true),
        'B_short' => $evaluate($row['query'], $row['structure'], $ids, true, 'F1')]);
}
$emit(['kind' => 'completed', 'regressions' => count($priorCases), 'panel' => count($frozen['samples']), 'controls' => count($frozen['controls'])]);
