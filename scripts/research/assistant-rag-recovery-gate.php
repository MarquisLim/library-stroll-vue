<?php

use App\Services\AiService\AssistantRagEvidence;

require __DIR__.'/../../app/Services/AiService/AssistantRagEvidence.php';

$file = __DIR__.'/assistant-rag-recovery-cases.json';
$controls = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
$measurements = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if (hash_file('sha256', $file) !== $measurements['cases_sha256']) {
    throw new RuntimeException('Control cases changed');
}
$cases = array_column($controls[$measurements['phase']], null, 'id');
$out = [];
foreach ($measurements['rows'] as $row) {
    $case = $cases[$row['id']];
    $valid = $case['facts'] === [] ? $row['status'] === 'no_candidates' && $row['calls'] === 0 : ($row['validation'] ?? null) === 'accepted';
    $selections = array_map(fn ($ref) => $ref + ['match' => 'supported'], $row['plan']['selections'] ?? []);
    $facts = $snapshots = [];
    foreach ($case['facts'] as [$source, $ref, $value]) {
        $facts[] = ['source_ref' => 's'.$source, 'fact_ref' => $ref, 'value' => $value];
        $snapshots['s'.$source]['facts'][$ref] = ['value' => $value];
    }
    $qualified = AssistantRagEvidence::qualify($case['query'], $selections, $facts, $snapshots);
    $selected = array_map(fn ($ref) => (int) substr($ref['source_ref'], 1), $qualified);
    $supported = array_map(fn ($ref) => (int) substr($ref['source_ref'], 1), array_filter($qualified, fn ($ref) => $ref['match'] === 'supported'));
    sort($selected);
    sort($supported);
    $basic = $valid && ($case['expected'] === [] || $selected !== []) && array_diff($selected, $case['expected']) === []
        && array_diff($supported, $case['supported']) === [];
    $out[$row['id']] = ['pass' => $valid && $selected === $case['expected'] && $supported === $case['supported'], 'basic_pass' => $basic,
        'valid' => $valid, 'expected' => $case['expected'], 'expected_supported' => $case['supported'],
        'selected' => $selected, 'supported' => $supported];
}
$pass = count($out) === count($cases) && ! in_array(false, array_column($out, 'pass'), true);
$basicPass = count($out) === count($cases) && ! in_array(false, array_column($out, 'basic_pass'), true);
echo json_encode(['phase' => $measurements['phase'], 'cases_sha256' => $measurements['cases_sha256'],
    'pass' => $pass, 'basic_pass' => $basicPass, 'cases' => $out], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
exit($basicPass ? 0 : 1);
