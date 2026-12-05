<?php

use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantCanonicalEvidence;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSemanticQualification;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$read = fn ($bytes) => json_decode(ltrim($bytes, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$rows = fn ($name) => array_map($read, file($name, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$input = $read(file_get_contents('/r2c2/inputs.json'));
$prior = $read(file_get_contents('/r2c2/manifest.json'));
$older = $read(file_get_contents('/r2c1/manifest.json'));
foreach (['inputs.json','retrieval.ndjson','answers.ndjson'] as $file) {
    if (hash_file('sha256', '/r2c2/'.$file) !== $prior['sha256'][$file]) {
        throw new RuntimeException('Frozen inputs changed');
    }
}
$r2c1Path = '/r2c1/frozen-inputs.json';
if ($input['holdout_executed'] || $prior['holdout_executed'] || $older['holdout_executed']
    || hash_file('sha256', '/r1/protocol.json') !== $input['holdout_sha256']
    || hash_file('sha256', $r2c1Path) !== $input['prior_sha256']) {
    throw new RuntimeException('Prior protocol changed');
}
$retrieval = $rows('/r2c2/retrieval.ndjson');
$answers = array_column(array_filter($rows('/r2c2/answers.ndjson'), fn ($row) => $row['kind'] === 'case'), null, 'id');
$queries = array_column($input['cases'], null, 'id');
$windows = [];
foreach (array_filter($retrieval, fn ($row) => $row['kind'] === 'case') as $row) {
    $ids = array_slice($row['rankings']['E'], 0, $input['rag_window']);
    $windows[] = ['id' => $row['id'], 'query' => $row['query'], 'structure' => $row['structure'], 'frozen' => isset($queries[$row['id']]['baseline']),
        'available' => array_map(fn ($id, $index) => ['artwork_id' => $id, 'source_ref' => 's'.($index + 1)], $ids, array_keys($ids))];
}
$controls = $read(file_get_contents($r2c1Path))['controls'];
$formats = $read(file_get_contents(__DIR__.'/assistant-full-evidence-formats.json'));
$catalog = assistantResearchCatalog(['cases' => [...$windows, ...$controls, ['available' =>
    array_map(fn ($row) => ['artwork_id' => $row['artwork']], $formats)]]]);
foreach ($catalog['hashes'] as $id => $hash) {
    if ($input['originals'][$id] !== $hash) {
        throw new RuntimeException('Verified demo original changed');
    }
}
$r1Manifest = $read(file_get_contents('/r1/manifest.json'));
if (hash_file('sha256', '/r1/catalog.ndjson') !== $r1Manifest['sha256']['catalog.ndjson']) {
    throw new RuntimeException('Stored list evidence changed');
}
$r1Catalog = array_column(array_filter($rows('/r1/catalog.ndjson'), fn ($row) => $row['kind'] === 'work'), null, 'id');
$safe = fn (?string $value) => AssistantSearchDiagnostics::publicText($value, 12000);
$listChecks = 0;
foreach ($catalog['works'] as $id => $work) {
    foreach (['objects','themes','colors','styles','tags_ru','tags_en'] as $field) {
        if (array_map($safe, $work->aiMetadata?->$field ?? []) !== $r1Catalog[$id][$field]) {
            throw new RuntimeException('V1 lists differ from the archived catalog');
        }
        $listChecks++;
    }
}
$summaryChecks = 0;
foreach ($windows as $case) {
    $ids = array_column($case['available'], 'artwork_id', 'source_ref');
    foreach ($answers[$case['id']]['profiles']['E']['full_facts'] as $ref => $record) {
        if (hash('sha256', $catalog['works']->get($ids[$ref])->aiMetadata->summary) !== $record['sha256']) {
            throw new RuntimeException('Full summary differs from R2C-2');
        }
        $summaryChecks++;
    }
}
$inputCheck = ['verified_originals' => $catalog['hashes']->count(), 'archived_full_summary_checks' => $summaryChecks,
    'archived_list_checks' => $listChecks];
if (in_array('--verify-only', $argv, true)) {
    print(json_encode($inputCheck, JSON_THROW_ON_ERROR).PHP_EOL);
    exit(0);
}
$context = app(AssistantRagContext::class);
$judge = app(AssistantSemanticQualification::class);
$emit = fn ($row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
$emit(['kind' => 'manifest', 'upstream_sha256' => hash_file('sha256', '/r2c2/manifest.json'),
    'retrieval_sha256' => $prior['sha256']['retrieval.ndjson'], ...$inputCheck]);
$inspect = function (array $case, bool $diagnostic) use ($catalog, $judge, $context, $answers): array {
    $query = $case['query'];
    $structure = AssistantQueryStructure::decode(json_encode($case['structure'], JSON_THROW_ON_ERROR), $query)
        ?? throw new RuntimeException('Invalid frozen structure');
    $sourceIds = array_column($case['available'], 'artwork_id', 'source_ref');
    $works = array_map(fn ($id) => $catalog['works']->get($id), $sourceIds);
    $display = array_map(fn ($id) => $catalog['snapshots']->get($id), $sourceIds);
    $run = [];
    $packing = null;
    $packedBySource = [];
    foreach (['F1' => null, 'F2' => AssistantCanonicalEvidence::SUMMARY, 'F2+' => AssistantCanonicalEvidence::EXPANDED, 'F3' => null] as $factor => $version) {
        $started = hrtime(true);
        $snapshots = $version === null ? $display : array_combine(array_keys($works),
            array_map(fn ($work, $excerpt) => AssistantCanonicalEvidence::snapshot($work, $excerpt, $version), $works, $display));
        if ($factor === 'F3') {
            foreach ($snapshots as $ref => &$snapshot) {
                $snapshot['facts'] = $packedBySource[$ref] ?? [];
            }
            unset($snapshot);
        }
        $preparedMs = AssistantSearchDiagnostics::ms($started);
        $started = hrtime(true);
        $decisions = $judge->inspect($query, $structure, $snapshots, [], recoveryCoverage: true);
        $qualificationMs = AssistantSearchDiagnostics::ms($started);
        $admitted = $judge->admitted($decisions, $display);
        if ($factor === 'F1') {
            $packing = $context->packCompact($query, array_replace($admitted, array_intersect_key($display, $admitted)));
            foreach ($packing as $fact) {
                $packedBySource[$fact['source_ref']][$fact['fact_ref']] = $fact;
            }
        }
        $policies = [];
        foreach (['P1' => 'mixed', 'P2' => 'strict', 'P3' => 'grouped'] as $label => $policy) {
            $selected = AssistantSemanticQualification::output($admitted, $policy, 5);
            $shown = array_map(fn ($row) => ['id' => $sourceIds[$row['source_ref']], 'match' => $row['match']], $selected);
            if ($factor === 'F1' && $label === 'P1' && ! $diagnostic) {
                $identity = fn ($row) => array_intersect_key($row, ['id' => true, 'match' => true]);
                if ($shown !== array_map($identity, $answers[$case['id']]['profiles']['E']['ranked'])) {
                    throw new RuntimeException('R2C-2 ranked identities changed');
                }
            }
            $policies[$label] = ['shown' => $shown, 'groups' => $label === 'P3'
                ? AssistantSemanticQualification::groups($selected, $decisions) : null,
                'status' => $shown !== [] ? 'ok' : ($admitted !== [] ? 'insufficient_evidence' : $judge->emptyStatus($decisions))];
        }
        $evidenceBytes = 0;
        foreach ($snapshots as $snapshot) {
            foreach (AssistantConstraintEvidence::VISION_FACTS as $factRef) {
                $fact = $snapshot['facts'][$factRef] ?? [];
                if ($fact === []) {
                    continue;
                }
                $units = $fact['units'] ?? AssistantCanonicalEvidence::units($factRef, $fact['value'], clipped: str_ends_with($fact['value'], '…'));
                $evidenceBytes += strlen(AssistantRagContext::inputJson($units));
            }
        }
        $contextBytes = $packing === [] ? 0 : AssistantRagContext::inputBytes($query, $packing, AssistantRagContext::COMPACT);
        if (! $diagnostic && $contextBytes !== $answers[$case['id']]['profiles']['E']['bytes']) {
            throw new RuntimeException('R2C-2 composer context size changed');
        }
        $run[$factor] = ['preparation_ms' => $preparedMs, 'qualification_ms' => $qualificationMs, 'evidence_bytes' => $evidenceBytes,
            'composer_bytes' => $contextBytes, 'composer_calls' => 0,
            'omitted_fields' => array_sum(array_map(fn ($snapshot) => count($snapshot['omitted'] ?? []), $snapshots)),
            'decisions' => $decisions, 'policies' => $policies];
    }

    return ['id' => $case['id'], 'source_ids' => $sourceIds, 'run' => $run];
};
foreach ($windows as $case) {
    $emit(['kind' => 'case', 'frozen' => $case['frozen'], ...$inspect($case, false)]);
}
foreach ($controls as $case) {
    $case['structure'] = AssistantQueryRules::parse($case['query']);
    $emit(['kind' => 'diagnostic', ...$inspect($case, true)]);
}
$formatQuery = 'Show photos';
$structure = ['objects' => [], 'conditions' => [['kind' => 'media', 'text' => 'photos']], 'ambiguities' => []];
foreach ($formats as $spec) {
    $work = $catalog['works']->get($spec['artwork']);
    $display = $catalog['snapshots']->get($work->id);
    $variants = ['F1' => $display, 'F2' => AssistantCanonicalEvidence::snapshot($work, $display, AssistantCanonicalEvidence::SUMMARY),
        'F2+' => AssistantCanonicalEvidence::snapshot($work, $display, AssistantCanonicalEvidence::EXPANDED)];
    $observed = array_map(fn ($snapshot) => $judge->inspect($formatQuery, $structure, ['s1' => $snapshot], [], recoveryCoverage: true)['s1'], $variants);
    $emit(['kind' => 'format', 'id' => $spec['artwork'], 'visual' => $spec['visual'], 'observed' => $observed]);
}
$emit(['kind' => 'completed', 'cases' => count($windows)]);
