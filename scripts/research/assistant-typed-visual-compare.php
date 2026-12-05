<?php

use App\Services\AiService\AssistantQueryRules;
use App\Services\Search\AssistantAttributeRetrieval;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantConstraintTerms;
use App\Services\Search\AssistantSearchDiagnostics as Trace;
use App\Services\Search\AssistantTypedVisualEvidence as Typed;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
require __DIR__.'/assistant-typed-visual-study.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$emit = fn ($row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
$src = typedStudyInputs();
$planBytes = file_get_contents(__DIR__.'/assistant-typed-visual-protocol.json');
$protocol = typedStudyJson($planBytes);
$r3a = typedStudyJson(file_get_contents('/r3a/manifest.json'));
$r2c2 = typedStudyJson(file_get_contents('/r2c2/manifest.json'));
foreach (['/r3a' => [$r3a, ['factors.ndjson','frozen.json','metadata.ndjson','development-reference.local.json']],
    '/r2c2' => [$r2c2, ['retrieval.ndjson','inputs.json']]] as $dir => [$manifest, $paths]) {
    foreach ($paths as $file) {
        if (hash_file('sha256', "$dir/$file") !== $manifest['sha256'][$file] || $manifest['holdout_executed']) {
            throw new RuntimeException('Archive changed');
        }
    }
}
$reference = typedStudyJson(file_get_contents('/study/reference.local.json'));
if ($reference['independent_human'] || count($reference['cases']) !== 47 || $reference['panel_sha256'] !== $src['inputs']['panel_sha256']
    || $reference['queue_sha256'] !== $src['inputs']['queue_sha256'] || $r3a['holdout_sha256'] !== $src['inputs']['holdout_sha256']) {
    throw new RuntimeException('Frozen reference differs from the panel');
}
$prior = array_column(array_filter(typedStudyRows('/r3a/factors.ndjson'), fn ($row) => $row['kind'] === 'regression'), null, 'id');
$base = typedStudyJson(file_get_contents('/r2c2/inputs.json'));
$retrieval = array_column(array_filter(typedStudyRows('/r2c2/retrieval.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
$ids = array_keys($src['indexed']);
array_push($ids, ...array_merge(...array_map(fn ($row) => array_values($row['window']), array_values($prior))));
foreach ($retrieval as $row) {
    // Re-check all possible new F2 windows after the bounded panel branch is merged.
    array_push($ids, ...array_slice($row['rankings']['B'], 0, 10), ...array_slice($row['rankings']['E'], 0, 10), ...array_slice($row['rankings']['D'], 0, 8));
}
$catalog = assistantResearchCatalog(['cases' => [['available' => array_map(fn ($id) => ['artwork_id' => $id], array_unique($ids))]]]);
foreach ($catalog['hashes'] as $id => $sha) {
    if ($sha !== $base['originals'][$id]) {
        throw new RuntimeException('A permitted original changed');
    }
}
$bundle = typedStudyBundle($catalog['works'], $src, $catalog['hashes']->all());
foreach ($src['records'] as $variant => $results) {
    if (count($results) !== count($bundle['verified'][$variant] ?? [])) {
        throw new RuntimeException('A Vision record did not pass the Laravel contract');
    }
}
$manifestRow = ['kind' => 'manifest', 'verified_originals' => $catalog['works']->count(), 'input_sha256' => hash_file('sha256', '/study/inputs.json'),
    'vision_sha256' => hash_file('sha256', '/study/vision.ndjson'), 'reference_sha256' => hash_file('sha256', '/study/reference.local.json'),
    'protocol_sha256' => hash('sha256', $planBytes), 'holdout_sha256' => $src['inputs']['holdout_sha256'],
    'verified' => array_map('count', $bundle['verified'])];
$emit($manifestRow);
$refs = fn (array $ids) => array_combine(array_map(fn ($i) => 's'.($i + 1), array_keys($ids)), $ids);
$factors = ['type' => ['visual_type'], 'type_background' => ['visual_type','background'], 'all' => Typed::BLOCKS];
$compare = function ($query, $structure, $window) use ($bundle, $factors): array {
    $run = [];
    foreach (['A','B'] as $before) {
        $run[$before] = typedStudyInspect($query, $structure, $window, $bundle, $before, []);
    }
    foreach (['C','D'] as $variant) {
        foreach ($factors as $factor => $blocks) {
            $run[$variant.'_'.$factor] = typedStudyInspect($query, $structure, $window, $bundle, $variant, $blocks);
        }
    }

    return $run;
};
$attribute = app(AssistantAttributeRetrieval::class);
$panel = $refs(array_keys($src['indexed']));
foreach ($prior as $id => $archive) {
    $case = $retrieval[$id];
    $runs = $compare($case['query'], $case['structure'], $archive['window']);
    foreach (['A','B'] as $old) {
        if ($runs[$old]['shown'] !== $archive['runs'][$old]['shown']) {
            throw new RuntimeException('R3A baseline changed');
        }
    }
    $emit(['kind' => 'regression', 'id' => $id, 'window' => $archive['window'], 'runs' => $runs]);
    foreach (['C','D'] as $variant) {
        $started = hrtime(true);
        $result = typedStudyInspect($case['query'], $case['structure'], $panel, $bundle, $variant, Typed::BLOCKS, short: true);
        $typedSupported = [];
        foreach ($result['decisions'] as $ref => $decision) {
            $typedSupport = array_any($decision['conditions'], fn ($check) => $check['state'] === 'supported'
                && array_any($check['evidence'], fn ($proof) => isset($proof['typed_key'])));
            if ($decision['state'] === 'supported' && $typedSupport && ! in_array($panel[$ref], $case['rankings']['D'], true)) {
                $typedSupported[] = $panel[$ref];
            }
        }
        sort($typedSupported, SORT_NUMERIC);
        $added = array_slice($typedSupported, 0, 4);
        $extended = array_slice([...$case['rankings']['D'], ...$added], 0, $base['budget']);
        $merged = $attribute->reserve($case['rankings']['B'], $extended, $base['budget']);
        $branchMs = Trace::ms($started);
        $window = $refs(array_slice($merged, 0, 10));
        $selected = typedStudyInspect($case['query'], $case['structure'], $window, $bundle, $variant, Typed::BLOCKS);
        $emit(['kind' => 'attribute', 'variant' => $variant, 'id' => $id, 'panel_candidates' => $typedSupported, 'added_to_branch' => $added,
            'archived' => $case['rankings']['E'], 'merged' => $merged, 'elapsed_ms' => $branchMs, 'selected' => $selected['shown']]);
    }
}
foreach ($protocol['controls'] as $row) {
    $structure = AssistantQueryRules::parse($row['query']);
    if ($row['id'] === 'T05' && $structure === null) {
        // Frozen structure for this constructed control; the 20 historical structures stay identical.
        $structure = ['objects' => [['name' => 'man'], ['name' => 'costume', 'role' => 'additional']],
            'conditions' => [['kind' => 'relation', 'text' => 'wearing', 'target' => 1, 'other' => 2]], 'ambiguities' => []];
    }
    $emit(['kind' => 'control', 'id' => $row['id'], 'window' => $refs($row['ids']), 'known_full' => $row['known_full'], 'judged' => $row['judged'],
        'runs' => $compare($row['query'], $structure, $refs($row['ids']))]);
}
$judge = app(AssistantConstraintEvidence::class);
$formatRows = array_column(array_filter(typedStudyRows('/r3a/factors.ndjson'), fn ($row) => $row['kind'] === 'media'), null, 'id');
$condition = fn ($kind, $text) => $judge->conditions(['objects' => [], 'conditions' => [compact('kind', 'text')]], semantic: true);
foreach ($src['indexed'] as $id => $row) {
    $snapshot = $bundle['full'][$id];
    $formats = $formatRows[$id]['formats'];
    $ref = $reference['cases'][$row['alias']];
    $observed = [];
    foreach (['A','B'] as $variant) {
        $type = array_keys(array_filter($formats[$variant], fn ($x) => $x['state'] === 'confirmed'));
        $bg = array_keys(array_filter(array_combine(Typed::COLORS, array_map(fn ($color) => $judge->evaluateFacts($snapshot,
            $condition('background_color', $color), visionV1Matching: $variant === 'B')['condition:1']['state'], Typed::COLORS)), fn ($x) => $x === 'confirmed'));
        $subjects = [];
        foreach ($ref['subjects'] as $named) {
            $checks = $judge->conditions(['objects' => [['name' => $named['name']]], 'conditions' => []], semantic: true);
            $subjects[$named['name']] = match ($judge->evaluateFacts($snapshot, $checks, visionV1Matching: $variant === 'B')['object:1']['state']) {
                'confirmed' => 'primary',
                default => 'unknown',
            };
        }
        $observed[$variant] = ['type' => count($type) === 1 ? $type[0] : 'unknown',
            'background' => ['state' => $bg === [] ? 'unknown' : 'known', 'colors' => $bg], 'subjects' => $subjects, 'valid' => true];
    }
    foreach (['C','D'] as $variant) {
        $facts = ($bundle['verified'][$variant][$id] ?? null)?->facts();
        $subjects = [];
        foreach ($ref['subjects'] as $named) {
            $name = AssistantConstraintTerms::semanticObjects($named['name']);
            $label = array_find($facts['subjects'] ?? [], fn ($subject) =>
                Typed::matchesSubject($subject['name'], $name));
            $subjects[$named['name']] = $label['role'] ?? 'unknown';
        }
        $observed[$variant] = ['type' => $facts['visual_type'] ?? 'unknown',
            'background' => $facts['background'] ?? ['state' => 'unknown', 'colors' => []], 'subjects' => $subjects, 'valid' => $facts !== null];
    }
    $emit(['kind' => 'panel', 'id' => $id, 'alias' => $row['alias'], 'observed' => $observed]);
}
$emit(['kind' => 'completed', 'regressions' => count($prior), 'controls' => count($protocol['controls']), 'panel' => count($panel)]);
