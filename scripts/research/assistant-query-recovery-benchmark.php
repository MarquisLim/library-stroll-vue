<?php

use App\Models\AssistantTurn;
use App\Services\AiService\AssistantQueryCoverage;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\Search\AssistantDialogue;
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

$json = fn (string $value) => json_decode(ltrim($value, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$emit = fn (array $row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
$protocol = $json(file_get_contents(__DIR__.'/assistant-query-recovery-cases.json'));
$frozenPath = '/r2a/frozen-inputs.json';
$frozen = $json(file_get_contents($frozenPath));
$archived = $json(file_get_contents('/r2a/manifest.json'));
$parser = array_map($json, file('/data/parsers.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$cases = [...$frozen['cases'], ...$protocol['parser_controls']];
if ($parser[0]['digest'] !== $frozen['chat_digest'] || end($parser)['completed'] !== count($cases)
    || hash_file('sha256', $frozenPath) !== $archived['sha256']['frozen-inputs.json'] || $archived['holdout_executed']
    || array_column($frozen['cases'], 'id') !== $protocol['frozen_r2a_cases']
    || hash_file('sha256', __DIR__.'/assistant-query-recovery-cases.json') !== trim(file_get_contents('/data/development.sha256'))) {
    throw new RuntimeException('Model digest, protocol or R2A archive differs');
}
$baselinePath = '/r2a/query-parser.ndjson';
if (hash_file('sha256', $baselinePath) !== $archived['sha256']['query-parser.ndjson']) {
    throw new RuntimeException('Archived parser output differs');
}
$prior = array_column(array_slice(array_map($json, file($baselinePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)), 1, -1), null, 'id');
$online = [];
foreach (array_slice($parser, 1, -1) as $row) {
    $online[$row['id']][$row['profile']] = $row;
}
$catalog = assistantResearchCatalog($frozen);
$judge = app(AssistantSemanticQualification::class);
$emit(['kind' => 'manifest', 'frozen_sha256' => hash_file('sha256', $frozenPath),
    'parser_sha256' => hash_file('sha256', '/data/parsers.ndjson'), 'verified_originals' => $catalog['hashes']->count()]);

$judgements = function (array $case, ?array $structure, array $sources, bool $strict) use ($judge): array {
    if ($structure === null) {
        return array_fill_keys(['canonical', 'packed', 'vision'], ['status' => 'qualification_unavailable', 'shown' => [], 'states' => [], 'ms' => 0]);
    }
    $variants = [];
    foreach (['canonical' => 'facts', 'packed' => 'facts', 'vision' => 'vision'] as $name => $input) {
        $packed = $name === 'packed';
        $start = hrtime(true);
        $decisions = $judge->inspect($case['query'], $structure, $sources[$input], $case['packed'], $packed, $strict);
        $selection = $judge->select($case['selection'], $decisions, 5, $packed);
        $variants[$name] = ['status' => $selection === [] ? $judge->emptyStatus($decisions, $packed) : 'ok',
            'shown' => array_map(fn ($item) => ['id' => $sources['sources'][$item['source_ref']], 'match' => $item['match']], $selection),
            'states' => array_count_values(array_column($decisions, $packed ? 'packed_state' : 'state')),
            'ms' => AssistantSearchDiagnostics::ms($start)];
    }

    return $variants;
};

foreach ($cases as $case) {
    $id = $case['id'];
    $query = $case['query'];
    $gold = $case['oracle'] ?? $case['structure'];
    $source = isset($case['available']) ? assistantResearchSources($case, $catalog) : null;
    $started = hrtime(true);
    $local = AssistantQueryRules::parse($query);
    $ruleMs = AssistantSearchDiagnostics::ms($started);
    $oracle = ['structure' => $gold, 'elapsed_ms' => 0, 'llm_calls' => 0, 'error' => null];
    $profiles = ['A' => $online[$id]['baseline'], 'B' => $online[$id]['recovery'],
        'C' => $local === null ? $online[$id]['recovery'] : [...$oracle, 'structure' => $local], 'Oracle' => $oracle];
    if ($source !== null) {
        $profiles['R2A'] = $prior[$id];
    }
    $results = [];
    foreach ($profiles as $name => $row) {
        $structure = AssistantQueryStructure::decode(json_encode($row['structure'], JSON_THROW_ON_ERROR), $query);
        if ($name === 'Oracle' && $structure === null) {
            throw new RuntimeException('Invalid Oracle structure');
        }
        $results[$name] = ['structure' => $structure, 'coverage' => $structure === null ? null : AssistantQueryCoverage::inspect($query, $structure),
            'method' => $name === 'C' && $local !== null ? 'rules' : ($name === 'Oracle' ? 'oracle' : 'llm'),
            'llm_calls' => $row['llm_calls'], 'model_ms' => $row['elapsed_ms'], 'rules_ms' => $name === 'C' ? $ruleMs : 0,
            'model_error' => $row['error'], 'qualification' => $source === null ? null : $judgements($case, $structure, $source, $name !== 'R2A')];
    }
    $visionExpanded = $source === null ? 0 : count(array_filter(array_keys($source['facts']),
        fn ($key) => ($source['facts'][$key]['facts']['f3']['value'] ?? null) !== ($source['vision'][$key]['facts']['f3']['value'] ?? null)));
    $emit(['kind' => 'parser', 'id' => $id, 'query' => $query, 'gold' => $gold, 'results' => $results, 'vision_expanded' => $visionExpanded]);
}

$dialogue = app(AssistantDialogue::class);
foreach ($protocol['dialogue'] as $case) {
    foreach ([false, true] as $enabled) {
        config(['ai.assistant_query_recovery_enabled' => $enabled]);
        $recent = collect();
        foreach ($case['turns'] as $index => $turn) {
            [$query, $expected] = $turn;
            $started = hrtime(true);
            $plan = $dialogue->plan($query, $recent, $index + 1);
            $ms = AssistantSearchDiagnostics::ms($started);
            $theme = $plan['theme'];
            $effective = in_array($plan['action'], ['new_search', 'refine_search', 'continue_search'], true) ? $theme['effective'] : null;
            $matches = $expected === $plan['action'] && ($turn[2] ?? null) === ($plan['reply'] ?? null);
            if ($matches && $expected === 'new_search') {
                $matches = $effective === $query;
            } elseif ($matches && $expected === 'continue_search') {
                $matches = $effective === $recent->first()?->context_state['theme']['effective'];
            } elseif ($matches && $expected === 'refine_search') {
                $matches = str_starts_with($effective, $theme['subject']) && str_contains($effective, $plan['edit']['value']);
            }
            $emit(['kind' => 'dialogue', 'id' => $case['id'], 'turn' => $index + 1, 'profile' => $enabled ? 'C' : 'A',
                'query' => $query, 'expected' => $expected, 'action' => $plan['action'], 'effective' => $effective,
                'reply' => $plan['reply'] ?? null, 'correct' => $matches, 'ms' => $ms, 'llm_calls' => $plan['classification']['llm_calls'] ?? 0]);
            if ($effective !== null) {
                $theme['last'] = $index + 1;
            }
            $recent->prepend(new AssistantTurn(['sequence' => $index + 1, 'context_state' => ['theme' => $theme, 'anchor' => null]]));
            $recent = $recent->take(4);
        }
    }
}
$emit(['kind' => 'completed', 'parser_cases' => count($cases), 'dialogue_cases' => count($protocol['dialogue'])]);
