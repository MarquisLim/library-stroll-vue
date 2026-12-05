<?php

use App\Services\AiService\AssistantQueryStructure;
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
$frozen = $json(file_get_contents('/data/frozen-inputs.json'));
$parsed = array_map($json, file('/data/query-parser.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
if ($parsed[0]['digest'] !== $frozen['chat_digest'] || end($parsed)['completed'] !== count($frozen['cases'])) {
    throw new RuntimeException('Model digest or parser record count differs');
}
$parsed = array_column(array_slice($parsed, 1, -1), null, 'id');
$catalog = assistantResearchCatalog($frozen);
$qualification = app(AssistantSemanticQualification::class);
$emit = fn (array $row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
$emit(['kind' => 'manifest', 'frozen_sha256' => hash_file('sha256', '/data/frozen-inputs.json'),
    'parser_sha256' => hash_file('sha256', '/data/query-parser.ndjson'), 'verified_originals' => $catalog['hashes']->count()]);
foreach ($frozen['cases'] as $case) {
    ['sources' => $sources, 'facts' => $facts] = assistantResearchSources($case, $catalog);
    $parser = $parsed[$case['id']];
    $oracle = AssistantQueryStructure::decode(json_encode($case['oracle'], JSON_THROW_ON_ERROR), $case['query']);
    if ($oracle === null) {
        throw new RuntimeException('Invalid Oracle structure');
    }
    $live = AssistantQueryStructure::decode(json_encode($parser['structure'], JSON_THROW_ON_ERROR), $case['query']);
    $results = [];
    foreach (['oracle' => $oracle, 'live_parser' => $live] as $mode => $structure) {
        if ($structure === null) {
            $results[$mode] = ['full' => [], 'packed' => [], 'decisions' => [], 'status' => 'qualification_unavailable', 'elapsed_ms' => 0];
            continue;
        }
        $start = hrtime(true);
        $full = $qualification->inspect($case['query'], $structure, $facts, $case['packed']);
        $ms = AssistantSearchDiagnostics::ms($start);
        $decisions = $qualification->inspect($case['query'], $structure, $facts, $case['packed'], comparePacking: true);
        $qualified = $qualification->select($case['selection'], $full, 5);
        $packed = $qualification->select($case['selection'], $decisions, 5, packed: true);
        $selected = fn (array $picks) => array_map(fn ($pick) => ['id' => $sources[$pick['source_ref']], 'match' => $pick['match']], $picks);
        $results[$mode] = ['full' => $selected($qualified), 'packed' => $selected($packed), 'decisions' => $decisions,
            'status' => $qualified === [] ? $qualification->emptyStatus($full) : 'ok',
            'packed_status' => $packed === [] ? $qualification->emptyStatus($decisions, packed: true) : 'ok', 'elapsed_ms' => $ms];
    }
    $emit(['kind' => 'result', 'case' => $case['id'], 'sources' => $sources, 'parser_ms' => $parser['elapsed_ms'],
        'parser_llm_calls' => $parser['llm_calls'], 'results' => $results]);
}
$emit(['kind' => 'completed', 'cases' => count($frozen['cases'])]);
