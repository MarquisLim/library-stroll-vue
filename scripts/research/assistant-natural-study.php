<?php

use App\Models\User;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantConstraintEvidence;
use App\Services\Search\AssistantNaturalAnswer;
use App\Services\Search\AssistantNaturalClaims;
use App\Services\Search\AssistantSavedSources;
use App\Services\Search\AssistantSemanticQualification as Qualification;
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
$protocol = __DIR__.'/assistant-natural-protocol.json';
$plan = typedStudyJson(file_get_contents('/r4/plan.json'));
$cases = array_values(array_filter($plan['cases'], fn ($row) => $row['id'] === $row['query_id']));
$archive = array_column(array_filter(typedStudyRows('/r4/factors.ndjson'), fn ($row) => $row['kind'] === 'query'), null, 'id');
if (count($cases) !== 20 || $plan['holdout_executed'] || $plan['holdout_sha256'] !== hash_file('sha256', '/r1/protocol.json')) {
    throw new RuntimeException('Unexpected development inputs');
}
$ids = array_values(array_unique(array_merge(...array_map(fn ($row) => array_values($row['window']), $cases))));
$catalog = assistantResearchCatalog(['cases' => [['available' => array_map(fn ($id) => ['artwork_id' => $id], $ids)]]]);
$bundle = typedStudyBundle($catalog['works'], ['records' => []], $catalog['hashes']->all());
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$context = app(AssistantRagContext::class);
$judge = app(Qualification::class);
$natural = app(AssistantNaturalAnswer::class);
config(['ai.service_url' => getenv('NATURAL_STUDY_URL') ?: throw new RuntimeException('No isolated planner')]);
$emit(['kind' => 'manifest', 'protocol_sha256' => hash_file('sha256', $protocol), 'holdout_sha256' => $plan['holdout_sha256'],
    'plan_sha256' => hash_file('sha256', '/r4/plan.json'), 'archive_sha256' => hash_file('sha256', '/r4/factors.ndjson')]);
foreach ($cases as $case) {
    $query = $case['query'];
    $structure = $case['structure'] === null ? null : AssistantQueryStructure::decode(json_encode($case['structure'], JSON_THROW_ON_ERROR), $query);
    $run = typedStudyInspect($query, $case['structure'], $case['window'], $bundle, 'B', []);
    $shown = array_column($run['shown'], 'id');
    if ($shown !== $archive[$case['id']]['baseline']['A']['shown']) {
        throw new RuntimeException('Frozen ordered selection changed');
    }
    $refs = $cards = $legacy = $offered = [];
    $conditions = $structure === null ? [] : app(AssistantConstraintEvidence::class)->conditions($structure, semantic: true);
    $display = array_map(fn ($id) => $bundle['display'][$id], $case['window']);
    foreach (Qualification::output($judge->admitted($run['decisions'], $display), 'strict', 5) as $selection) {
        ['source_ref' => $source, 'fact_ref' => $fact] = $selection;
        $id = $case['window'][$source];
        $work = $catalog['works']->get($id);
        $refs[] = $ref = AssistantSavedSources::reference($work, $bundle['display'][$id], $fact, 'supported', qualification: $bundle['full'][$id]);
        $cards[] = ['source_ref' => $source, 'artwork_id' => $id];
        $legacy[] = ['source_ref' => $source, 'match' => 'supported', 'text' => $context->render($fact, $bundle['display'][$id]['facts'][$fact]['value'], 'supported', $query)];
        foreach (AssistantNaturalClaims::search($source, $ref, $run['decisions'][$source], $conditions) as $i => $claim) {
            $offered[$i][] = $claim;
        }
    }
    if (array_column($cards, 'artwork_id') !== $shown) {
        throw new RuntimeException('Selection order changed during preparation');
    }
    ksort($offered);
    $resolved = app(AssistantSavedSources::class)->resolve($refs, $user, $catalog['works']);
    if (count($resolved) !== count($refs)) {
        throw new RuntimeException('A frozen source no longer resolves');
    }
    $status = $shown !== [] ? 'ok' : match ($run['reason']) {
        'invalid_structure' => 'qualification_unavailable',
        default => $run['reason'],
    };
    $result = ['status' => $status, 'sources' => $cards, 'answer' => $legacy, 'natural_claims' => array_merge([], ...$offered)];
    $ru = preg_match('/\p{Cyrillic}/u', $query) === 1;
    $legacyIntro = match ($status) {
        'ok' => $ru ? 'В источниках ниже указано, чем найденные работы подходят запросу.' : 'The cited metadata describes why these results may match.',
        'no_confirmed_matches' => $ru ? 'В текущей выдаче не удалось подтвердить ни одного совпадения.' : 'I could not confirm a match in the results.',
        'insufficient_evidence' => $ru ? 'Сведений о найденных работах недостаточно для ответа. Попробуйте уточнить визуальную деталь.'
            : 'The available results lack enough evidence to answer. Try adding or changing a visual detail.',
        'no_results' => $ru ? 'Поиск не вернул доступных изображений. Попробуйте переформулировать запрос.' : 'Search returned no accessible images. Try rephrasing your query.',
        default => $ru ? 'Проверить найденные работы не удалось. Попробуйте ещё раз.' : 'I could not verify the results. Try again.',
    };
    $modes = ['A' => ['text' => implode(' ', [$legacyIntro, ...array_column($legacy, 'text')]), 'claims' => count($legacy),
        'model_calls' => 0, 'fallback' => null, 'component_ms' => null]];
    foreach (['B' => 'deterministic', 'C' => 'planned', 'D' => 'adaptive'] as $variant => $mode) {
        $start = hrtime(true);
        [$answer, $metrics] = $natural->plan($result, $query, $query, 'new_search', null, null, $mode);
        $rendered = AssistantNaturalAnswer::render($answer, $result, $resolved)['natural_answer'];
        $modes[$variant] = [
            'text' => trim(implode(' ', [$rendered['intro'], ...array_column($rendered['claims'], 'text'), $rendered['limitation']])),
            'claims' => count($rendered['claims']), 'sources' => array_column($rendered['claims'], 'sources'),
            'component_ms' => round((hrtime(true) - $start) / 1e6, 3), ...$metrics,
        ];
    }
    $emit(['kind' => 'case', 'id' => $case['id'], 'query' => $query, 'status' => $status, 'cards' => $cards, 'modes' => $modes]);
}
$emit(['kind' => 'completed', 'cases' => count($cases)]);
