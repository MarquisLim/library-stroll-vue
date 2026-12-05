<?php

use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantSearchDiagnostics as Trace;
use App\Services\Search\AssistantSemanticQualification as Qualification;
use App\Services\Search\AssistantTypedVisualEvidence as Typed;
use Illuminate\Support\Collection;

function typedStudyJson(string $bytes): array
{
    return json_decode(ltrim($bytes, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
}

function typedStudyRows(string $path): array
{
    return array_map(typedStudyJson(...), file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
}

function typedStudyInputs(): array
{
    $path = '/study/inputs.json';
    $inputs = typedStudyJson(file_get_contents($path));
    $rows = typedStudyRows('/study/vision.ndjson');
    $first = array_shift($rows);
    $last = array_pop($rows);
    $rows = array_values(array_filter($rows, fn (array $row) => $row['kind'] === 'analysis'));
    if (count($inputs['images']) !== 47 || $inputs['holdout_executed'] || ($last['analyses'] ?? null) !== 94 || count($rows) !== 94
        || $first['inputs_sha256'] !== hash_file('sha256', $path) || $inputs['vision_digest'] !== $first['digest'] || $last['digest'] !== $first['digest']) {
        throw new RuntimeException('Incomplete or different Vision run');
    }
    $indexed = array_column($inputs['images'], null, 'artwork_id');
    $records = [];
    $observed = [];
    foreach ($rows as $row) {
        $id = $row['artwork_id'];
        $variant = $row['variant'];
        $item = $indexed[$id] ?? null;
        if ($item === null || $row['alias'] !== $item['alias'] || ! in_array($variant, ['C', 'D'], true) || isset($observed[$variant][$id])) {
            throw new RuntimeException('Duplicate or invalid Vision analysis');
        }
        $observed[$variant][$id] = true;
        if ($row['record'] !== null) {
            $records[$variant][$id] = $row['record'];
        }
    }
    if (count($observed['C']) !== 47 || count($observed['D']) !== 47) {
        throw new RuntimeException('Incomplete paired analyses');
    }

    return ['inputs' => $inputs, 'indexed' => $indexed, 'records' => $records, 'model' => $first['model'], 'digest' => $first['digest']];
}

function typedStudyBundle(Collection $works, array $identity, array $hashes): array
{
    $context = app(AssistantRagContext::class);
    $display = $full = $verified = [];
    foreach ($works as $work) {
        $id = $work->id;
        $display[$id] = $context->snapshot($work);
        $full[$id] = Canonical::snapshot($work, $display[$id], Canonical::SUMMARY);
        foreach (['C', 'D'] as $variant) {
            if (isset($identity['records'][$variant][$id], $hashes[$id])) {
                $value = Typed::verify($identity['records'][$variant][$id], $full[$id], $hashes[$id], $identity['model'], $identity['digest']);
                if ($value !== null) {
                    $verified[$variant][$id] = $value;
                }
            }
        }
    }

    return compact('display', 'full', 'verified');
}

function typedStudyInspect(string $query, ?array $structure, array $ids, array $bundle, string $variant, array $blocks, bool $short = false): array
{
    $plan = $structure === null ? null : AssistantQueryStructure::decode(json_encode($structure, JSON_THROW_ON_ERROR), $query);
    if ($plan === null || $ids === []) {
        return ['shown' => [], 'states' => [], 'decisions' => [], 'ms' => null, 'reason' => $plan === null ? 'invalid_structure' : 'no_candidates'];
    }
    $evidence = $display = $typed = [];
    foreach ($ids as $ref => $id) {
        $display[$ref] = $bundle['display'][$id];
        $evidence[$ref] = $short ? $display[$ref] : $bundle['full'][$id];
        if ($blocks !== [] && isset($bundle['verified'][$variant][$id])) {
            $typed[$ref] = $bundle['verified'][$variant][$id];
            foreach (['t1', 't2', 't3'] as $typedRef) {
                // The isolated selection can cite a verified typed fact. These placeholders never enter saved-source references.
                $display[$ref]['facts'][$typedRef] = true;
            }
        }
    }
    $judge = app(Qualification::class);
    $started = hrtime(true);
    $decisions = $judge->inspect($query, $plan, $evidence, [], recoveryCoverage: true, visionV1Matching: ! $short && $variant !== 'A',
        typedEvidence: $typed, typedBlocks: $blocks);
    $elapsed = Trace::ms($started);
    $selected = Qualification::output($judge->admitted($decisions, $display), 'strict', 5);
    $shown = array_map(fn ($row) => ['id' => $ids[$row['source_ref']], 'match' => $row['match']], $selected);
    $proofs = [];
    foreach ($selected as $row) {
        $ref = $row['source_ref'];
        foreach ($decisions[$ref]['conditions'] as $key => $check) {
            if ($check['state'] !== 'supported') {
                continue;
            }
            foreach ($check['evidence'] as $fact) {
                if (isset($fact['typed_key'])) {
                    $proofs[$ref][$key] = [...$fact, 'identity' => $typed[$ref]->identity()];
                }
            }
        }
    }

    return ['shown' => $shown, 'states' => array_count_values(array_column($decisions, 'state')), 'decisions' => $decisions, 'proofs' => $proofs,
        'ms' => $elapsed, 'reason' => $shown === [] ? $judge->emptyStatus($decisions) : 'qualified_sources'];
}
