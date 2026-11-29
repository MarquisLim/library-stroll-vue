<?php

use App\Http\Controllers\AssistantAnswerController;
use App\Http\Requests\AssistantArtworkRequest;
use App\Models\User;
use App\Services\AiService\AssistantAnswerComposer;
use App\Services\AiService\AssistantRagContext;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantRagAnswer;
use App\Services\Search\AssistantSearchDiagnostics;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');

$read = fn (string $path) => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$write = function (string $path, array $data): void {
    $file = '/output/'.$path.'.json';
    $bytes = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($file, $bytes, LOCK_EX) !== strlen($bytes)) {
        throw new RuntimeException('Cannot save '.$path);
    }
};
$casesFile = __DIR__.'/assistant-rag-recovery-cases.json';
$casesHash = hash_file('sha256', $casesFile);
foreach (['development', 'independent'] as $phase) {
    $gate = $read('/output/gate-'.$phase.'.json');
    if ($gate['phase'] !== $phase || $gate['cases_sha256'] !== $casesHash || $gate['basic_pass'] !== true
        || ($phase === 'development' && $gate['pass'] !== true)) {
        throw new RuntimeException('Synthetic gate has not passed: '.$phase);
    }
}
foreach (['rerank_enabled', 'colbert_sync.enabled', 'colbert_sync.auto_enabled', 'assistant_lexical_metadata_enabled',
    'assistant_colbert_post_rrf_enabled', 'assistant_constraint_reranking_enabled', 'assistant_llm_enabled',
    'assistant_query_understanding_enabled', 'assistant_intent_routing_enabled', 'assistant_rag_evidence_enabled', 'assistant_rag_selection_enabled'] as $flag) {
    if (config('ai.'.$flag)) {
        throw new RuntimeException('Unexpected experimental flag '.$flag);
    }
}

$search = $app->make(AssistantArtworkSearch::class);
$user = User::query()->where('is_blocked', false)->orderBy('id')->firstOrFail();
Auth::setUser($user);
if (! AssistantSearchDiagnostics::allowed($user)) {
    throw new RuntimeException('Research diagnostics unavailable');
}
$pastPath = '/past/frozen-inputs.json';
$past = $read($pastPath);
$lock = ['protocol_sha256' => $casesHash, 'historical_sha256' => hash_file('sha256', $pastPath)];
$variants = [
    'A' => [AssistantRagContext::LEGACY, AssistantAnswerComposer::LEGACY, 5],
    'B' => [AssistantRagContext::LEGACY, AssistantAnswerComposer::SELECTION, 5],
    'C5' => [AssistantRagContext::COMPACT, AssistantAnswerComposer::SELECTION, 5],
    'C10' => [AssistantRagContext::COMPACT, AssistantAnswerComposer::SELECTION, 10],
    'C20' => [AssistantRagContext::COMPACT, AssistantAnswerComposer::SELECTION, 20],
];
$depthSample = ['P01', 'P03', 'P04', 'P06', 'P11', 'P12', 'P13', 'P17', 'P19', 'R03', 'R04', 'E04'];
$frozenFile = '/output/frozen-inputs.json';
if (! is_file($frozenFile)) {
    $cases = $past['queries'];
    foreach ($read($casesFile)['new_catalog_queries'] as [$id, $language, $query]) {
        $cases[] = ['id' => $id, 'language' => $language, 'query' => $query, 'cohort' => 'new',
            'criterion' => 'Verify visible main subject and stated details. A missing detail is partial; unrelated subjects are irrelevant.'];
    }
    $digests = [];
    $frozen = [];
    foreach ($cases as $case) {
        $app->instance('request', AssistantArtworkRequest::create('/assistant/answer'));
        $works = $search->retrieve($case['query'], $user, withMetadata: true);
        $ids = $works->pluck('id')->all();
        if (isset($case['ids']) && $ids !== $case['ids']) {
            throw new RuntimeException('Historic ordered candidates changed: '.$case['id']);
        }
        $images = [];
        foreach ($works as $work) {
            if (! isset($digests[$work->id])) {
                $media = $work->getFirstMedia('artworks');
                $digests[$work->id] = hash('sha256', Storage::disk($media->disk)->get($media->getPathRelativeToRoot()));
            }
            if (isset($case['images'][$work->id]) && $case['images'][$work->id]['original'] !== $digests[$work->id]) {
                throw new RuntimeException('Historic image changed: '.$work->id);
            }
            $images[$work->id] = $digests[$work->id];
        }
        $frozen[] = [...array_intersect_key($case, array_flip(['id', 'language', 'query', 'criterion', 'cohort'])),
            'ids' => $ids, 'images' => $images];
        fwrite(STDERR, 'freeze '.$case['id']."\n");
    }
    $write('frozen-inputs', [...$lock, 'depth_sample' => $depthSample, 'queries' => $frozen]);
}
$frozen = $read($frozenFile);
if (array_intersect_key($frozen, $lock) !== $lock || $frozen['depth_sample'] !== $depthSample) {
    throw new RuntimeException('Research protocol differs from the frozen one');
}

$run = function (string $query, string $variant) use ($app, $user, $search, $variants): array {
    $request = AssistantArtworkRequest::create('/assistant/answer', 'POST', server: [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_ASSISTANT_DEBUG' => '1',
    ], content: json_encode(['query' => $query, 'limit' => 10], JSON_THROW_ON_ERROR));
    $app->instance('request', $request);
    $request->setContainer($app)->setUserResolver(fn () => $user);
    $started = hrtime(true);
    $request->validateResolved();
    [$packing, $composition, $window] = $variants[$variant];
    $rag = $app->makeWith(AssistantRagAnswer::class, ['packing' => $packing, 'composition' => $composition, 'sourceWindow' => $window]);
    $response = $app->make(AssistantAnswerController::class)($request, $rag, $search);
    $result = $response->getData(true);
    $ms = AssistantSearchDiagnostics::ms($started);
    foreach ($result['answer'] ?? [] as $i => $fact) {
        $result['answer'][$i]['text'] = $fact['fact_ref'] === 'f7' ? '[атрибуция скрыта]'
            : AssistantSearchDiagnostics::publicText($fact['text'], 600);
    }
    foreach ($result['sources'] ?? [] as $i => $source) {
        $result['sources'][$i]['title'] = AssistantSearchDiagnostics::publicText($source['title'], 500);
    }

    return ['http' => $response->getStatusCode(), 'response_ms' => $ms, ...$result];
};

foreach (['A', 'B', 'C20'] as $variant) {
    $warm = $run('Найди изображение подсвечника', $variant);
    if ($warm['http'] !== 200 || ! isset($warm['diagnostics']['rag']['composer_usage']['prompt_tokens'])) {
        throw new RuntimeException('Warmup failed: '.$variant.' '.json_encode($warm['diagnostics']['errors'] ?? []));
    }
}
$frozenHash = hash_file('sha256', $frozenFile);
$confirmTen = ($argv[1] ?? null) === 'confirm10';
foreach ($frozen['queries'] as $index => $case) {
    $inDepthSample = in_array($case['id'], $depthSample, true);
    if ($confirmTen && $inDepthSample) {
        continue;
    }
    $modes = $confirmTen ? ['C10'] : ($inDepthSample ? array_keys($variants) : ['A', 'B', 'C20']);
    $offset = $index % count($modes);
    $modes = [...array_slice($modes, $offset), ...array_slice($modes, 0, $offset)];
    $prefix = $confirmTen ? 'confirm-' : 'run-';
    $file = '/output/'.$prefix.$case['id'].'.json';
    if (is_file($file)) {
        $previous = $read($file);
        if ($previous['frozen_sha256'] !== $frozenHash || array_keys($previous['results']) !== $modes) {
            throw new RuntimeException('Previous run is incompatible: '.$case['id']);
        }
        continue;
    }
    $results = [];
    foreach ($modes as $variant) {
        $result = $run($case['query'], $variant);
        $ids = collect($result['diagnostics']['candidates'] ?? [])->where('retrieved', true)->sortBy('hybrid_rank')->pluck('artwork_id')->values()->all();
        if ($result['http'] !== 200 || $ids !== $case['ids']) {
            throw new RuntimeException('Run diverged from frozen input '.$case['id'].' '.$variant);
        }
        $results[$variant] = $result;
    }
    if (! $confirmTen && $results['A']['diagnostics']['rag']['facts'] !== $results['B']['diagnostics']['rag']['facts']) {
        throw new RuntimeException('Legacy facts differ for '.$case['id']);
    }
    $write($prefix.$case['id'], ['id' => $case['id'], 'frozen_sha256' => $frozenHash, 'results' => $results]);
    fwrite(STDERR, $prefix.$case['id']."\n");
}
