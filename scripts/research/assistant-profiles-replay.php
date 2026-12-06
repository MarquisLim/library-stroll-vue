<?php

use App\Contracts\AiServiceClient;
use App\DTOs\AiSearchResult;
use App\Models\User;
use App\Services\Search\AssistantCanonicalEvidence;
use App\Services\Search\AssistantNaturalAnswer;
use App\Services\Search\AssistantPreset;
use App\Services\Search\AssistantProfileOptions;
use App\Services\Search\AssistantProfiles;
use App\Services\Search\AssistantRagAnswer;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSearchExplanation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
require __DIR__.'/assistant-typed-visual-study.php';

$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});

$directory = $argv[1] ?? null;
$acceptanceCorrection = ($argv[2] ?? null) === '--acceptance-correction';
$comparePreset = ($argv[2] ?? null) === '--compare-preset' || $acceptanceCorrection;
if ($directory === null) {
    throw new RuntimeException('Provide the archived development study directory.');
}
$prior = typedStudyRows($directory.'/5.4-2d-1/frozen-final.ndjson');
$planPath = $directory.'/5.4-2c-r4/plan.json';
$plan = typedStudyJson(file_get_contents($planPath));
$retrievalPath = $directory.'/5.4-2c-r2c-2/retrieval.ndjson';
$retrievalManifest = typedStudyJson(file_get_contents($directory.'/5.4-2c-r2c-2/manifest.json'));
if ($plan['holdout_executed'] || $retrievalManifest['holdout_executed']
    || hash_file('sha256', $planPath) !== $prior[0]['plan_sha256']
    || hash_file('sha256', $retrievalPath) !== $retrievalManifest['sha256']['retrieval.ndjson']) {
    throw new RuntimeException('Unexpected development archives.');
}
$baseline = array_column(array_filter($prior, fn ($row) => $row['kind'] === 'case'), null, 'id');
$frozen = array_column(array_filter(typedStudyRows($retrievalPath), fn ($row) => $row['kind'] === 'case'), null, 'id');
if (count($baseline) !== 20 || array_keys($baseline) !== array_keys($frozen)) {
    throw new RuntimeException('Unexpected development case set.');
}

config(['ai.enabled' => true, 'ai.assistant_enabled' => true, 'ai.assistant_rag_enabled' => true,
    'ai.assistant_preset' => null, 'ai.assistant_history_enabled' => true, 'ai.assistant_context_enabled' => true,
    'ai.assistant_dialogue_v2_enabled' => true, 'ai.assistant_natural_mode' => 'deterministic',
    'ai.assistant_rag_selection_enabled' => true, 'ai.assistant_rag_semantic_qualification_enabled' => true,
    'ai.assistant_rag_preselection' => 'ranked', 'ai.assistant_rag_partial_policy' => 'strict',
    'ai.assistant_rag_full_evidence' => AssistantCanonicalEvidence::SUMMARY, 'ai.assistant_vision_v1_matching_enabled' => true,
    'ai.assistant_attribute_retrieval_enabled' => true, 'ai.assistant_attribute_rrf_profile_enabled' => true,
    'ai.assistant_attribute_fusion' => 'reserve',
    'ai.assistant_attribute_full_summary_enabled' => false, 'ai.assistant_constraint_reranking_enabled' => false,
    'ai.assistant_lexical_metadata_enabled' => false, 'ai.rerank_enabled' => false, 'ai.assistant_colbert_post_rrf_enabled' => false,
    'ai.assistant_query_recovery_enabled' => true, 'ai.search.semantic_limit' => 50, 'ai.search.lexical_limit' => 50, 'ai.search.rrf_k' => 60,
    'ai.api_key' => 'frozen-development']);
$legacy = config('ai');
$grounded = $comparePreset ? AssistantPreset::apply($legacy, 'grounded-v1',
    fn ($key) => $key === 'AI_SERVICE_ENABLED' ? 'true' : null) : null;
if ($comparePreset) {
    // Keep the configuration-only comparison independent of the live-acceptance window policy.
    if ($acceptanceCorrection) {
        $legacy['assistant_preset'] = array_replace($grounded['assistant_preset'], ['version' => '1']);
    } else {
        $grounded['assistant_preset']['version'] = '1';
    }
}
Http::preventStrayRequests();
$catalog = assistantResearchCatalog(['cases' => array_map(fn ($case) => [
    'available' => array_map(fn ($id) => ['artwork_id' => $id], $case['rankings']['A']),
], $frozen)]);
$inputs = typedStudyJson(file_get_contents($directory.'/5.4-2c-r2c-2/inputs.json'));
foreach ($catalog['hashes'] as $id => $hash) {
    if (($inputs['originals'][$id] ?? null) !== $hash) {
        throw new RuntimeException('A frozen original changed.');
    }
}

$vectors = array_column($frozen, 'rankings', 'query');
$client = Mockery::mock(AiServiceClient::class);
$client->shouldReceive('search')->andReturnUsing(fn ($query, $limit) => new AiSearchResult(
    array_map(fn ($id) => ['artwork_id' => $id], array_slice($vectors[$query]['A'], 0, $limit)), 'frozen', 0));
$app->instance(AiServiceClient::class, $client);
$registry = app(AssistantProfiles::class);
$rag = app(AssistantRagAnswer::class);
$natural = app(AssistantNaturalAnswer::class);
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
if ($comparePreset) {
    $request = Request::create('/assistant/conversations/frozen/turns', 'POST', server: ['HTTP_X_ASSISTANT_DEBUG' => '1']);
    $app->instance('request', $request);
    $request->setUserResolver(fn () => $user);
}
$elapsed = $preserved = $methods = $mismatches = $archivedStatuses = $changes = [];
$qualifiedCases = 0;
foreach (array_values($frozen) as $index => $case) {
    ['id' => $id, 'query' => $query, 'structure' => $structure] = $case;
    $expected = array_column($baseline[$id]['cards'], 'artwork_id');
    if ($query !== $baseline[$id]['query']) {
        throw new RuntimeException('Frozen query changed.');
    }
    $pair = [];
    $budget = 5;
    foreach ($index % 2 === 0 ? [false, true] : [true, false] as $explicit) {
        $started = hrtime(true);
        $trace = null;
        if ($comparePreset) {
            config(['ai' => $explicit ? $grounded : $legacy, 'ai.assistant_debug_enabled' => true]);
            $trace = AssistantSearchDiagnostics::begin($request, $query) ?? throw new RuntimeException('Qualification trace unavailable.');
        }
        if ($explicit && (! in_array('intelligent', $registry->availableIds('search'), true)
            || ! in_array('deterministic', $registry->availableIds('answer'), true))) {
            throw new RuntimeException('Recommended profile is unavailable.');
        }
        $execution = match (true) {
            $comparePreset => new AssistantSearchExplanation(new AssistantProfileOptions),
            $explicit => new AssistantSearchExplanation(new AssistantProfileOptions('intelligent', 'deterministic')),
            default => null,
        };
        $result = $rag->search($query, $budget, $user, $structure, structureAttempted: true, execution: $execution);
        $answerStarted = hrtime(true);
        [$plan, $metrics] = $natural->plan($result, $query, $query, 'new_search', null, null, config('ai.assistant_natural_mode'));
        if ($execution !== null) {
            $metrics['ms'] = (hrtime(true) - $answerStarted) / 1e6;
            $explanation = $execution->finish('new_search', $result, $metrics);
            json_encode($explanation, JSON_THROW_ON_ERROR);
            $methods[$id] = $explanation['search']['effective_profile'];
        }
        $pair[(int) $explicit] = ['ms' => (hrtime(true) - $started) / 1e6,
            'cards' => array_column($result['sources'], 'artwork_id'), 'status' => $result['status']];
        if ($comparePreset) {
            $pair[(int) $explicit] += ['decisions' => $trace->data['rag']['qualifications'] ?? [],
                'outcome' => $trace->data['rag']['qualification_outcome'] ?? null,
                'references' => $result['references'], 'plan' => $plan];
            $request->attributes->remove(AssistantSearchDiagnostics::class);
        }
    }
    if ($acceptanceCorrection) {
        $extra = array_values(array_diff($pair[1]['cards'], $expected));
        if ($extra !== [] || $pair[0]['status'] !== $pair[1]['status'] || count($pair[0]['decisions']) !== count($pair[1]['decisions'])) {
            $changes[$id] = ['query' => $query, 'cards_before' => $pair[0]['cards'], 'cards_after' => $pair[1]['cards'],
                'new_cards' => $extra, 'status_before' => $pair[0]['status'], 'status_after' => $pair[1]['status'],
                'checked_before' => count($pair[0]['decisions']), 'checked_after' => count($pair[1]['decisions'])];
        }
        if ($pair[0]['cards'] !== $expected || array_values(array_intersect($pair[1]['cards'], $expected)) !== $expected) {
            $mismatches[] = $id;
        }
        if ($pair[0]['decisions'] !== array_slice($pair[1]['decisions'], 0, count($pair[0]['decisions']))) {
            $mismatches[] = $id.':initial_qualification';
        }
    } elseif ($pair[0]['cards'] !== $pair[1]['cards'] || $pair[0]['status'] !== $pair[1]['status'] || $pair[1]['cards'] !== $expected) {
        $mismatches[] = $id;
    }
    if ($comparePreset) {
        $checks = array_fill_keys(['decisions', 'outcome', 'references', 'plan'], true);
        if (! $acceptanceCorrection && array_intersect_key($pair[0], $checks) !== array_intersect_key($pair[1], $checks)) {
            $mismatches[] = $id.':qualification_or_answer';
        }
        if ($pair[1]['decisions'] !== []) {
            $qualifiedCases++;
        }
    }
    if ($pair[1]['status'] !== $baseline[$id]['status']) {
        $archivedStatuses[] = ['case' => $id, 'expected_count' => count($expected), 'found_count' => count($pair[1]['cards']),
            'status' => $pair[1]['status'], 'baseline_status' => $baseline[$id]['status']];
    }
    $preserved[] = count(array_intersect($expected, $pair[1]['cards']));
    $elapsed[] = $pair[1]['ms'] - $pair[0]['ms'];
}
if ($comparePreset) {
    echo json_encode([
        'server_preset' => $grounded['assistant_preset'], 'cases' => count($frozen),
        'cases_with_qualification_decisions' => $qualifiedCases, 'full_pairs' => array_sum($preserved),
        'mismatches' => $mismatches, ...($acceptanceCorrection ? ['changes' => $changes] : []),
        'archived_status_differences' => $archivedStatuses, 'final_holdout_executed' => false,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    exit($mismatches === [] && array_sum($preserved) === 21 ? 0 : 1);
}
sort($elapsed);
$percentile = fn (array $samples, float $p) => round($samples[(int) ceil(count($samples) * $p) - 1], 3);

$alternatives = [];
foreach (['dense' => ['dense'], 'lexical' => ['lexical'], 'hybrid' => ['lexical', 'dense'],
    'attribute_rrf' => ['lexical', 'dense', 'attribute']] as $profile => $expectedBranches) {
    foreach ($frozen as $case) {
        $execution = new AssistantSearchExplanation(new AssistantProfileOptions($profile, 'deterministic'));
        $result = $rag->search($case['query'], 5, $user, $case['structure'], structureAttempted: true, execution: $execution);
        $measured = $execution->finish('new_search', $result)['search'];
        if (array_column($measured['branches'], 'id') !== $expectedBranches) {
            throw new RuntimeException('Unexpected alternative branch execution.');
        }
        $effective = $measured['effective_profile'];
        $alternatives[$profile][$effective] = ($alternatives[$profile][$effective] ?? 0) + 1;
    }
}

$cost = [];
for ($i = 0; $i < 1000; $i++) {
    $started = hrtime(true);
    $registry->availableIds('search');
    $registry->availableIds('answer');
    $execution = new AssistantSearchExplanation(new AssistantProfileOptions('intelligent', 'deterministic'));
    $execution->branch('lexical', $started, method: 'title_like');
    $execution->branch('dense', $started);
    $execution->fused('base', 'rrf', 60);
    $execution->candidates(10);
    $execution->qualified(array_fill(0, 10, ['conditions' => [['state' => 'unknown']]]), [], 'vision-summary-v2', 'strict', 'ranked', true);
    json_encode($execution->finish('new_search', ['status' => 'insufficient_evidence']), JSON_THROW_ON_ERROR);
    $cost[] = (hrtime(true) - $started) / 1e6;
}
sort($cost);
echo json_encode(['cases' => count($methods), 'full_pairs' => array_sum($preserved), 'effective_profiles' => array_count_values($methods),
    'alternative_execution' => $alternatives,
    'paired_ms' => ['p50' => $percentile($elapsed, 0.5), 'p95' => $percentile($elapsed, 0.95)],
    'instrumentation_ms' => ['p50' => $percentile($cost, 0.5), 'p95' => $percentile($cost, 0.95)],
    'mismatches' => $mismatches, 'archived_status_differences' => $archivedStatuses, 'final_holdout_executed' => false],
    JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
exit($mismatches === [] && array_sum($preserved) === 21 ? 0 : 1);
