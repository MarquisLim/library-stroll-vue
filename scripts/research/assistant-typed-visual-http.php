<?php

use App\Models\User;
use App\Services\AiService\AssistantQueryRules;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantSearchDiagnostics as Trace;
use App\Services\Search\AssistantTypedVisualEvidence as Typed;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
require __DIR__.'/assistant-typed-visual-study.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    http_response_code(500);
    exit(1);
});
if (! app()->environment('local') || DB::getDriverName() !== 'mysql' || ! in_array($wireProfile, ['R3B_B','R3B_C','R3B_D'], true)) {
    throw new RuntimeException('Expected isolated read-only HTTP server');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
config(['ai.enabled' => true, 'ai.assistant_enabled' => true, 'ai.assistant_attribute_fusion' => 'reserve',
    'ai.assistant_attribute_full_summary_enabled' => false, 'ai.assistant_rag_full_evidence' => Canonical::SUMMARY,
    'ai.rerank_enabled' => false, 'ai.assistant_lexical_metadata_enabled' => false, 'ai.assistant_colbert_post_rrf_enabled' => false,
    'ai.assistant_constraint_reranking_enabled' => false, 'ai.assistant_debug_enabled' => false]);
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$storagePath = '/data/retrieval.ndjson';
$manifest = typedStudyJson(file_get_contents('/data/manifest.json'));
if ($manifest['holdout_executed'] || hash_file('sha256', $storagePath) !== $manifest['sha256']['retrieval.ndjson']) {
    throw new RuntimeException('Archive changed');
}
$cases = array_column(array_filter(typedStudyRows($storagePath), fn ($row) => $row['kind'] === 'case'), null, 'id');
$controls = typedStudyJson(file_get_contents(__DIR__.'/assistant-vision-r3a-controls.json'))['live'];
foreach ($controls as $control) {
    $cases[$control['id']] = $control + ['structure' => AssistantQueryRules::parse($control['query'])];
}
$allowed = typedStudyJson(file_get_contents(__DIR__.'/assistant-typed-visual-protocol.json'))['live_cases'];
if (! in_array($wireCase, $allowed, true) || ! isset($cases[$wireCase])) {
    throw new RuntimeException('Unsupported development query');
}
$case = $cases[$wireCase];
$request = Request::create('/assistant/answer', 'POST');
$request->setUserResolver(fn () => $user);
$app->instance('request', $request);
$search = app(AssistantArtworkSearch::class);
$started = hrtime(true);
$candidates = $search->retrieve($case['query'], $user, withMetadata: true, structure: $case['structure']);
$hybridMs = Trace::ms($started);
$merging = hrtime(true);
$candidates = $search->augment($case['query'], $case['structure'], $candidates, $user, []);
$attributeMs = Trace::ms($merging);
$window = $candidates->take(10);
$ips = $window->pluck('id')->all();
$refs = array_combine(array_map(fn ($i) => 's'.($i + 1), array_keys($ips)), $ips);
$mode = substr($wireProfile, -1);
$load = hrtime(true);
$panel = typedStudyJson(file_get_contents('/study/inputs.json'));
$interest = array_column($panel['images'], null, 'artwork_id');
$identity = $mode === 'B' ? ['records' => []] : typedStudyInputs();
$hashes = [];
if ($mode !== 'B') {
    foreach ($window as $work) {
        if (isset($interest[$work->id])) {
            $media = $work->getFirstMedia('artworks');
            $hashes[$work->id] = hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot()));
        }
    }
}
$bundle = typedStudyBundle($window, $identity, $hashes);
$loadMs = Trace::ms($load);
$result = typedStudyInspect($case['query'], $case['structure'], $refs, $bundle, $mode, $mode === 'B' ? [] : Typed::BLOCKS);
$checked = $search->visible(collect(array_column($result['shown'], 'id')), $user, withMetadata: true);
$currentHashes = [];
foreach ($checked as $work) {
    if (isset($bundle['verified'][$mode][$work->id])) {
        $media = $work->getFirstMedia('artworks');
        $currentHashes[$work->id] = hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot()));
    }
}
$visible = typedStudyBundle($checked, $identity, $currentHashes);
$selected = [];
foreach ($checked as $work) {
    $id = $work->id;
    if (Canonical::fingerprint($visible['full'][$id]) === Canonical::fingerprint($bundle['full'][$id])
        && ($mode === 'B' || ! isset($bundle['verified'][$mode][$id]) || isset($visible['verified'][$mode][$id]))) {
        $selected[] = $id;
    }
}
$wall = Trace::ms($started);
print(json_encode(['kind' => 'http', 'profile' => $wireProfile, 'id' => $wireCase, 'http' => 200,
    'wall_ms' => $wall, 'hybrid_ms' => $hybridMs, 'attribute_ms' => $attributeMs, 'metadata_ms' => $loadMs, 'qualify_ms' => $result['ms'],
    'window_sha256' => Typed::hash($ips), 'window_panel' => array_values(array_intersect($ips, array_keys($interest))),
    'shown' => count($selected), 'shown_sha256' => Typed::hash($selected), 'shown_panel' => array_values(array_intersect($selected, array_keys($interest))),
    'typed_proofs' => count($result['proofs']), 'reason' => $result['reason']], JSON_THROW_ON_ERROR).PHP_EOL);
print(json_encode(['kind' => 'completed', 'cases' => 1], JSON_THROW_ON_ERROR).PHP_EOL);
