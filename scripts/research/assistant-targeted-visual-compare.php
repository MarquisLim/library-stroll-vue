<?php

use App\Services\Search\AssistantConstraintEvidence as Constraint;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantSemanticQualification as Qualification;
use App\Services\Search\AssistantTargetedVisualEvidence as Targeted;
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
$read = fn ($file) => typedStudyJson(file_get_contents('/r4/'.$file));
$plan = $read('plan.json');
$before = $read('gate-before.json');
$after = $read('gate-after.json');
$sha = hash_file('sha256', '/r4/plan.json');
$vision = typedStudyRows('/r4/vision.ndjson');
$first = array_shift($vision);
$last = array_pop($vision);
$src = typedStudyInputs();
if ($before['plan_sha256'] !== $sha || $after['plan_sha256'] !== $sha || $first['plan_sha256'] !== $sha
    || $plan['holdout_executed'] || $plan['holdout_sha256'] !== $src['inputs']['holdout_sha256'] || $plan['model_digest'] !== $src['digest']
    || $plan['r3b_sha256'] !== hash_file('sha256', '/study/vision.ndjson') || $plan['protocol_sha256'] !== hash_file('sha256', __DIR__.'/assistant-targeted-visual-protocol.json')
    || $last['analyses'] !== count($plan['tasks']) * 2 || $first['model_digest'] !== $last['digest']) {
    throw new RuntimeException('Frozen R4 inputs differ');
}
$ids = array_values(array_unique(array_merge(array_column(array_column($plan['tasks'], 'identity'), 'artwork_id'),
    ...array_map(fn ($row) => array_values($row['window']), $plan['cases']))));
$catalog = assistantResearchCatalog(['cases' => [['available' => array_map(fn ($id) => ['artwork_id' => $id], $ids)]]]);
$bundle = typedStudyBundle($catalog['works'], $src, $catalog['hashes']->all());
$tasks = array_column($plan['tasks'], null, 'id');
$answers = $proofs = [];
foreach (array_filter($vision, fn ($row) => $row['kind'] === 'analysis') as $analysis) {
    $id = $analysis['id'];
    $mode = $analysis['variant'];
    if (isset($answers[$mode][$id]) || ! isset($tasks[$id])) {
        throw new RuntimeException('Duplicate target observation');
    }
    $task = $tasks[$id];
    $work = $task['identity']['artwork_id'];
    $snapshot = $bundle['full'][$work] ?? null;
    $current = $snapshot !== null && $catalog['hashes']->get($work) === $task['identity']['original_sha256']
        && $snapshot['media_uuid'] === $task['identity']['media_uuid'] && $snapshot['revision'] === $task['identity']['revision']
        && Canonical::fingerprint($snapshot) === $task['identity']['v1_sha256']
        && (($bundle['verified']['D'][$work] ?? null)?->identity()['result_sha256'] ?? null) === $task['identity']['v2_sha256'];
    $evidence = $analysis['record'] === null || ! $current ? null : Targeted::verify($analysis['record'], $task,
        $before['approved'][$id] ?? null, $after['approved'][$id] ?? null, $src['digest'], $mode);
    $answers[$mode][$id] = ['row' => $analysis, 'evidence' => $evidence];
    $proofs[$mode][$id] = $evidence?->state() ?? 'unknown';
}
$emit(['kind' => 'manifest', 'plan_sha256' => $sha, 'vision_sha256' => hash_file('sha256', '/r4/vision.ndjson'),
    'holdout_sha256' => $plan['holdout_sha256'], 'verified_originals' => $catalog['works']->count(), 'gated' => count($after['approved'])]);
$judge = app(Constraint::class);
foreach ($tasks as $id => $task) {
    $condition = $task['condition'];
    $work = $task['identity']['artwork_id'];
    $typed = $bundle['verified']['D'][$work] ?? null;
    $text = match ($condition['target']) {'photograph' => 'photo', 'digital_illustration' => 'illustration', 'rendering' => 'digital rendering',
        default => $condition['target']};
    $legacy = match ($condition['kind']) {'format' => 'media', 'background' => 'background_color', 'presence' => 'presence', 'role' => 'object'};
    $conditions = $legacy === 'object' ? $judge->conditions(['objects' => [['name' => $text]], 'conditions' => []], semantic: true)
        : $judge->conditions(['objects' => [], 'conditions' => [['kind' => $legacy, 'text' => $text]]], semantic: true);
    $firstKey = array_key_first($conditions);
    $a = $judge->evaluateFacts($bundle['full'][$work], $conditions, visionV1Matching: true)[$firstKey];
    $b = $typed?->compare($conditions[$firstKey], $a, ['visual_type']) ?? $a;
    $c = $typed?->compare($conditions[$firstKey], $a, Typed::BLOCKS) ?? $a;
    $outcome = fn ($value) => match ($value['state']) {'confirmed' => 'supported', 'contradicted', 'irrelevant' => 'contradicted', default => 'unknown'};
    $emit(['kind' => 'task', 'id' => $id, 'case' => $task['case_id'], 'feature' => $condition['kind'], 'reason' => $task['reason'],
        'expected' => $task['expected'], 'decisions' => ['A' => $outcome($a), 'B' => $outcome($b), 'C' => $outcome($c),
            'D' => $proofs['D'][$id], 'E' => $proofs['E'][$id], 'Oracle' => $task['expected']],
        'verified' => ['D' => $answers['D'][$id]['evidence'] !== null, 'E' => $answers['E'][$id]['evidence'] !== null]]);
}
$archive = array_column(array_filter(typedStudyRows('/study/factors.ndjson'), fn ($row) => $row['kind'] === 'regression'), null, 'id');
$branch = array_column(array_filter(typedStudyRows('/study/factors.ndjson'), fn ($row) => $row['kind'] === 'attribute' && $row['variant'] === 'D'), null, 'id');
$select = function ($decisions, $window) {
    $judge = app(Qualification::class);
    $selected = Qualification::output($judge->admitted($decisions), 'strict', 5);
    $facts = [];
    foreach ($selected as $selection) {
        $ref = $selection['source_ref'];
        $facts[$ref] = array_map(fn ($check) => $check['evidence'], $decisions[$ref]['conditions']);
    }

    return ['shown' => array_map(fn ($card) => $window[$card['source_ref']], $selected), 'dependencies' => $facts,
        'unknown' => count(array_filter($decisions, fn ($decision) => in_array($decision['state'], ['unknown','partial'], true)))];
};
foreach ($plan['cases'] as $case) {
    $runs = [];
    foreach (['A' => [], 'B' => ['visual_type'], 'C' => Typed::BLOCKS] as $mode => $blocks) {
        $run = typedStudyInspect($case['query'], $case['structure'], $case['window'], $bundle, $mode === 'A' ? 'B' : 'D', $blocks);
        $runs[$mode] = $select($run['decisions'], $case['window']);
        if (($case['id'] === $case['query_id'] && $runs[$mode]['shown'] !== array_column($archive[$case['id']]['runs'][
            ['A' => 'B','B' => 'D_type','C' => 'D_all'][$mode]]['shown'], 'id'))
            || ($case['id'] !== $case['query_id'] && $mode === 'C' && $runs[$mode]['shown'] !== array_column($branch[$case['query_id']]['selected'], 'id'))) {
            throw new RuntimeException('Frozen retrieval baseline no longer reproduces');
        }
    }
    $base = $run['decisions'];
    $applied = [];
    foreach (['D','E'] as $mode) {
        foreach ($plan['protocol']['budgets'] as $budget) {
            foreach ($plan['protocol']['policies'] as $policy) {
                foreach ([false, true] as $presence) {
                    $decisions = $base;
                    $elapsed = $calls = 0;
                    $resolved = [];
                    foreach (array_slice($case['chosen'], 0, $budget) as $id) {
                        $entry = $answers[$mode][$id];
                        if ($elapsed + $entry['row']['elapsed_ms'] > $plan['protocol']['timeout_ms_per_request']) {
                            break;
                        }
                        $elapsed += $entry['row']['elapsed_ms'];
                        $calls += count($entry['row']['attempts']);
                        $task = $tasks[$id];
                        $ref = array_search($task['identity']['artwork_id'], $case['window'], true);
                        if ($ref !== false && isset($decisions[$ref]) && $entry['evidence'] !== null) {
                            $previous = $decisions[$ref];
                            $decisions[$ref] = $entry['evidence']->apply($previous, $task['condition_key'], $policy, $presence);
                            if ($previous !== $decisions[$ref]) {
                                $resolved[] = ['task' => $id, 'artwork' => $task['identity']['artwork_id'], 'before' => $previous['conditions'][$task['condition_key']]['reason'],
                                    'after' => $decisions[$ref]['conditions'][$task['condition_key']]['state']];
                            }
                        }
                    }
                    $applied[$mode][$budget][$policy][$presence ? 'presence' : 'primary'] = [...$select($decisions, $case['window']),
                        'calls' => $calls, 'elapsed_ms' => $elapsed, 'resolved' => $resolved];
                }
            }
        }
    }
    $emit(['kind' => 'query', 'id' => $case['id'], 'query_id' => $case['query_id'], 'window' => $case['window'], 'chosen' => $case['chosen'],
        'structural' => $case['structural'] ?? 0, 'already_enough' => $case['already_enough'], 'baseline' => $runs, 'r4' => $applied]);
}
$emit(['kind' => 'completed', 'queries' => count($plan['cases']), 'tasks' => count($tasks)]);
