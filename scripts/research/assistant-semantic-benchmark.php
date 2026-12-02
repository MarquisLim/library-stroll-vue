<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantQueryStructure;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSemanticQualification;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || DB::getDriverName() !== 'mysql') {
    throw new RuntimeException('Expected local MySQL');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
$json = fn (string $value) => json_decode(ltrim($value, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$frozen = $json(file_get_contents('/data/frozen-inputs.json'));
$parsed = array_map($json, file('/data/query-parser.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
if ($parsed[0]['digest'] !== $frozen['chat_digest'] || end($parsed)['completed'] !== count($frozen['cases'])) {
    throw new RuntimeException('Model digest or parser record count differs');
}
$parsed = array_column(array_slice($parsed, 1, -1), null, 'id');
$ids = collect($frozen['cases'])->flatMap(fn ($case) => array_column($case['available'], 'artwork_id'))->unique()->values();
$demo = Artwork::publiclyVisible()->where('is_demo', true)->whereKey($ids->all())->pluck('id');
if ($ids->diff($demo)->isNotEmpty()) {
    throw new RuntimeException('Candidate outside public demo corpus');
}
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$works = app(AssistantArtworkSearch::class)->visible($ids, $user, withMetadata: true)->keyBy('id');
$context = app(AssistantRagContext::class);
$qualification = app(AssistantSemanticQualification::class);
$snapshots = $works->map($context->snapshot(...));
$hashes = $works->map(function ($work) {
    $media = $work->getFirstMedia('artworks');

    return hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot()));
});
$emit = fn (array $row) => print(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
$emit(['kind' => 'manifest', 'frozen_sha256' => hash_file('sha256', '/data/frozen-inputs.json'),
    'parser_sha256' => hash_file('sha256', '/data/query-parser.ndjson'), 'verified_originals' => $hashes->count()]);
foreach ($frozen['cases'] as $case) {
    $sources = [];
    $facts = [];
    foreach ($case['available'] as $row) {
        $id = $row['artwork_id'];
        $work = $works->get($id);
        $snapshot = $snapshots->get($id);
        if ($work === null || $hashes->get($id) !== $row['original_sha256'] || array_keys($snapshot['facts']) !== $row['fact_refs']) {
            throw new RuntimeException('Source facts or original changed');
        }
        foreach (['summary', 'objects', 'styles', 'colors', 'tags_ru', 'tags_en', 'themes', 'vision_model'] as $field) {
            $value = $work->aiMetadata?->$field;
            $safe = fn (?string $input) => AssistantSearchDiagnostics::publicText($input, 12000);
            $observed = in_array($field, ['summary', 'vision_model'], true) ? $safe($value) : array_map($safe, $value ?? []);
            if ($observed !== $row[$field]) {
                throw new RuntimeException('Frozen Vision metadata changed');
            }
        }
        $sources[$row['source_ref']] = $id;
        $facts[$row['source_ref']] = $snapshot;
    }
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
