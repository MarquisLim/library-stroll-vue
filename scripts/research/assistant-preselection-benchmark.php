<?php

use App\Models\AssistantTurn;
use App\Models\User;
use App\Services\AiService\AssistantAnswerComposer;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantDialogue;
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

$read = fn (string $path) => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$emit = fn (array $row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
$input = $read('/data/frozen-inputs.json');
$protocolPath = __DIR__.'/assistant-preselection-cases.json';
$protocol = $read($protocolPath);
if ($input['holdout_executed'] || $input['development_sha256'] !== hash_file('sha256', $protocolPath)
    || count($input['cases']) !== 11) {
    throw new RuntimeException('Frozen development inputs differ');
}
$catalog = assistantResearchCatalog(['cases' => [...$input['cases'], ...$input['controls']]]);
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$context = app(AssistantRagContext::class);
$judge = app(AssistantSemanticQualification::class);
$composer = app(AssistantAnswerComposer::class);
config(['ai.assistant_debug_enabled' => true, 'ai.assistant_query_recovery_enabled' => true]);
$emit(['kind' => 'manifest', 'input_sha256' => hash_file('sha256', '/data/frozen-inputs.json'),
    'verified_originals' => $catalog['hashes']->count()]);

$invoke = function (string $query, array $facts, array $snapshots, array $ids) use ($user, $composer): array {
    $request = Request::create('/assistant/answer', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
    app()->instance('request', $request);
    $request->setUserResolver(fn () => $user);
    $trace = AssistantSearchDiagnostics::begin($request, $query);
    $bytes = AssistantRagContext::inputBytes($query, $facts, AssistantRagContext::COMPACT);
    $trace->facts($facts, collect($ids), $snapshots, AssistantRagContext::COMPACT, $bytes);
    $started = hrtime(true);
    $plan = $composer->compose($query, $facts, AssistantRagContext::COMPACT, AssistantAnswerComposer::SELECTION);

    return ['plan' => $plan, 'ms' => AssistantSearchDiagnostics::ms($started), 'bytes' => $bytes,
        'calls' => $trace->data['rag']['composer_usage']['model_calls'] ?? ($plan === null ? null : 1),
        'requests' => $trace->data['llm_calls']['composer'], 'fallback' => $trace->data['rag']['fallback_reason'] ?? null,
        'usage' => $trace->data['rag']['composer_usage']];
};

$evaluate = function (string $query, array $structure, array $snapshots) use ($judge): array {
    $started = hrtime(true);
    $decisions = $judge->inspect($query, $structure, $snapshots, [], recoveryCoverage: true);
    $admitted = $judge->admitted($decisions);

    return [$decisions, $admitted, AssistantSearchDiagnostics::ms($started)];
};
$noCall = ['plan' => null, 'ms' => null, 'bytes' => 0, 'calls' => 0, 'requests' => 0, 'fallback' => null, 'usage' => null];
$runB = function ($query, $snapshots, $ids, $admitted) use ($context, $invoke, $noCall): array {
    if ($admitted === []) {
        return [...$noCall, 'plan' => ['action' => 'insufficient_evidence', 'selections' => []], 'packing_ms' => 0.0, 'sent' => []];
    }
    $started = hrtime(true);
    $snapshots = array_replace($admitted, array_intersect_key($snapshots, $admitted));
    $facts = $context->packCompact($query, $snapshots);
    $ms = AssistantSearchDiagnostics::ms($started);
    if ($facts === []) {
        return [...$noCall, 'fallback' => 'no_packed_evidence', 'packing_ms' => $ms, 'sent' => []];
    }

    return [...$invoke($query, $facts, $snapshots, $ids), 'packing_ms' => $ms, 'sent' => array_values(array_unique(array_column($facts, 'source_ref')))];
};
$result = function (string $name, array $ids, array $decisions, array $admitted, float $ms, array $call, array $selected) use ($judge): array {
    $raw = array_column($call['plan']['selections'] ?? [], 'source_ref');
    $status = match (true) {
        $call['fallback'] !== null || ($call['plan'] === null && $name !== 'C') => 'qualification_unavailable',
        $selected !== [] => 'ok',
        $admitted !== [] && $call['plan']['action'] === 'insufficient_evidence' => 'composer_abstained',
        default => $judge->emptyStatus($decisions),
    };

    return ['status' => $status, 'qualification_ms' => $ms, 'states' => array_count_values(array_column($decisions, 'state')),
        'admitted_ids' => array_map(fn ($source) => $ids[$source], array_keys($admitted)),
        'composer_ids' => array_map(fn ($source) => $ids[$source], $raw),
        'omitted_admitted_ids' => $name === 'B'
            ? array_values(array_map(fn ($source) => $ids[$source], array_diff(array_keys($admitted), $raw))) : [],
        'shown' => array_values(array_map(fn ($item) => ['id' => $ids[$item['source_ref']], ...$item], $selected)),
        'composer' => $call, 'evidence' => $decisions];
};
$decode = function (string $query, array $structure): array {
    return AssistantQueryStructure::decode(json_encode($structure, JSON_THROW_ON_ERROR), $query)
        ?? throw new RuntimeException('Invalid archived structure');
};
foreach ([...$input['cases'], ...$input['controls']] as $index => $case) {
    $query = $case['query'];
    $id = $case['id'];
    $archive = isset($case['baseline']);
    $source = assistantResearchSources($case, $catalog);
    $structure = $archive ? $decode($query, $case['structure']) : AssistantQueryRules::parse($query);
    if ($structure === null) {
        throw new RuntimeException('Control requires a stable structure');
    }
    $ids = $source['sources'];
    $cohort = $archive ? 'frozen' : 'constructed';
    foreach ($archive ? [10, 20] : [10] as $depth) {
        $n = $depth === 10 ? $case['depth'] : count($ids);
        $snapshots = array_slice($source['facts'], 0, $n, true);
        [$decisions, $admitted, $ms] = $evaluate($query, $structure, $snapshots);
        $started = hrtime(true);
        $facts = $context->packCompact($query, $snapshots);
        $packMs = AssistantSearchDiagnostics::ms($started);
        // Interleave paired live calls to reduce a systematic warm-cache advantage.
        $calls = [];
        foreach (($index + ($depth === 20 ? 1 : 0)) % 2 ? ['B', 'A_live'] : ['A_live', 'B'] as $name) {
            $calls[$name] = $name === 'B' ? $runB($query, $snapshots, $ids, $admitted)
                : [...$invoke($query, $facts, $snapshots, $ids), 'packing_ms' => $packMs];
        }
        $selectedB = array_fill_keys(array_column($calls['B']['plan']['selections'] ?? [], 'source_ref'), true);
        $reports = [
            'A_live' => $result('A_live', $ids, $decisions, $admitted, $ms, $calls['A_live'],
                $judge->select($calls['A_live']['plan']['selections'] ?? [], $decisions, 5)),
            'B' => $result('B', $ids, $decisions, $admitted, $ms, $calls['B'], array_intersect_key($admitted, $selectedB)),
            'C' => $result('C', $ids, $decisions, $admitted, $ms, $noCall, array_slice($admitted, 0, 5)),
        ];
        if ($archive && $depth === 10) {
            $old = [...$noCall, 'plan' => ['action' => $case['selection'] === [] ? 'insufficient_evidence' : 'compose',
                'selections' => $case['selection']], 'ms' => $case['archived_composer_ms'], 'calls' => $case['B']['composer_calls'],
                'bytes' => AssistantRagContext::inputBytes($query, $case['packed'], AssistantRagContext::COMPACT)];
            $a = $judge->select($case['selection'], $decisions, 5);
            $states = array_count_values(array_column($decisions, 'state'));
            if (array_map(fn ($item) => ['id' => $ids[$item['source_ref']], 'match' => $item['match']], $a) !== $case['baseline']
                || $states != $case['baseline_states']) {
                throw new RuntimeException('R2B result changed');
            }
            $reports['A'] = $result('A', $ids, $decisions, $admitted, $ms, $old, $a);
            [$oracle, $oracleAdmitted, $oracleMs] = $evaluate($query, $decode($query, $case['oracle']), $snapshots);
            $reports['Oracle_A'] = $result('A', $ids, $oracle, $oracleAdmitted, $oracleMs, $old,
                $judge->select($case['selection'], $oracle, 5));
            $reports['Oracle_C'] = $result('C', $ids, $oracle, $oracleAdmitted, $oracleMs, $noCall, array_slice($oracleAdmitted, 0, 5));
            $vision = array_slice($source['vision'], 0, $n, true);
            [$visionDecisions, $visionAdmitted, $visionMs] = $evaluate($query, $structure, $vision);
            $reports['Vision_A'] = $result('A', $ids, $visionDecisions, $visionAdmitted, $visionMs, $old,
                $judge->select($case['selection'], $visionDecisions, 5));
            $reports['Vision_C'] = $result('C', $ids, $visionDecisions, $visionAdmitted, $visionMs, $noCall,
                array_slice($visionAdmitted, 0, 5));
            $fullFacts = [];
            foreach ($vision as $ref => $snapshot) {
                $value = $snapshot['facts']['f3']['value'] ?? null;
                if ($value !== null && $value !== ($snapshots[$ref]['facts']['f3']['value'] ?? null)) {
                    $fullFacts[$ref] = ['fact_ref' => 'f3', 'sha256' => hash('sha256', $value)];
                }
            }
        }
        $emit(['kind' => 'comparison', 'cohort' => $cohort, 'id' => $id, 'depth' => $depth, 'window' => array_slice($ids, 0, $n, true),
            'labels' => $depth === 20 ? $case['extended_labels'] : $case['labels'],
            'negative' => $depth === 10 && ($case['negative_window'] ?? false) && ! in_array('unjudged', $case['labels'], true),
            'results' => $reports,
            'full_vision_facts' => $depth === 10 ? ($fullFacts ?? []) : [], 'parse_calls' => $case['parse_calls'] ?? 0,
            'parse_ms' => $case['parse_ms'] ?? 0, 'historical_server_ms' => $case['archived_server_ms'] ?? null,
            'historical_composer_ms' => $case['archived_composer_ms'] ?? null,
            'baseline' => $case['baseline'] ?? []]);
        unset($fullFacts);
    }
}

$dialogue = app(AssistantDialogue::class);
foreach ($protocol['dialogue'] as $case) {
    $recent = collect();
    foreach ($case['turns'] as $index => [$query, $action, $effective]) {
        $started = hrtime(true);
        $plan = $dialogue->plan($query, $recent, $index + 1);
        $ms = AssistantSearchDiagnostics::ms($started);
        $theme = $plan['theme'];
        $actual = in_array($plan['action'], ['new_search', 'refine_search', 'continue_search'], true) ? $theme['effective'] : null;
        $structure = $actual === null ? null : AssistantQueryRules::parse($actual);
        $emit(['kind' => 'dialogue', 'id' => $case['id'], 'turn' => $index + 1, 'action' => $plan['action'], 'effective' => $actual,
            'structure' => $structure, 'retrieval' => null, 'ms' => $ms,
            'correct' => $plan['action'] === $action && $actual === $effective && ($actual === null || $structure !== null)]);
        if ($actual !== null) {
            $theme['last'] = $index + 1;
        }
        $recent->prepend(new AssistantTurn(['sequence' => $index + 1, 'context_state' => ['theme' => $theme, 'anchor' => null]]));
        $recent = $recent->take(4);
    }
}
$emit(['kind' => 'completed', 'frozen' => count($input['cases']), 'constructed' => count($input['controls'])]);
