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
$phase = $argv[1] ?? null;
if (! in_array($phase, ['freeze', 'run', 'verify-media'], true)) {
    throw new InvalidArgumentException('Pass freeze, run or verify-media');
}

$read = fn (string $path) => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$write = function (string $name, array $data): void {
    $file = '/research/'.$name.'.json';
    $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    file_put_contents($file.'.tmp', $bytes, LOCK_EX);
    // A Windows reader can briefly hold the destination open on the mounted volume.
    for ($attempt = 0; $attempt < 20; $attempt++) {
        if (@rename($file.'.tmp', $file)) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Could not publish '.$name);
};
$casesFile = __DIR__.'/assistant-rag-quality-cases.json';
$evaluationSha = hash_file('sha256', $casesFile);
if ($evaluationSha !== trim(file_get_contents('/research/evaluation-cases.sha256'))) {
    throw new RuntimeException('Evaluation protocol changed');
}

$user = User::query()->where('is_blocked', false)->orderBy('id')->firstOrFail();
Auth::setUser($user);
foreach (['rerank_enabled', 'colbert_sync.enabled', 'colbert_sync.auto_enabled', 'assistant_lexical_metadata_enabled',
    'assistant_colbert_post_rrf_enabled', 'assistant_constraint_reranking_enabled', 'assistant_llm_enabled',
    'assistant_query_understanding_enabled', 'assistant_intent_routing_enabled', 'assistant_rag_evidence_enabled'] as $flag) {
    if (config('ai.'.$flag)) {
        throw new RuntimeException('Unexpected experimental flag '.$flag);
    }
}
if (! AssistantSearchDiagnostics::allowed($user) || config('ai.search.rrf_k') !== 60) {
    throw new RuntimeException('Unexpected benchmark configuration');
}

$search = $app->make(AssistantArtworkSearch::class);
$context = $app->make(AssistantRagContext::class);
$historicalPath = '/previous-rag/controls-A.json';
$historicalSha = hash_file('sha256', $historicalPath);
$imageDigests = [];
$mediaHashes = function ($candidate) use (&$imageDigests): array {
    if (! isset($imageDigests[$candidate->id])) {
        $media = $candidate->getFirstMedia('artworks');
        $disk = Storage::disk($media->disk);
        $original = $disk->get($media->getPathRelativeToRoot());
        $thumbPath = $media->getPathRelativeToRoot('thumb');
        $thumb = $media->hasGeneratedConversion('thumb') && $disk->exists($thumbPath) ? $disk->get($thumbPath) : $original;
        $imageDigests[$candidate->id] = ['original' => hash('sha256', $original), 'thumb' => hash('sha256', $thumb)];
    }

    return $imageDigests[$candidate->id];
};
$makeInputs = function (string $query, $works) use ($context): array {
    $inputs = [];
    foreach ([AssistantRagContext::LEGACY, AssistantRagContext::BALANCED] as $strategy) {
        [$facts, $snapshots] = $context->prepare($query, $works, $strategy);
        $inputs[$strategy] = ['facts_sha256' => hash('sha256', AssistantRagContext::inputJson($facts)),
            'snapshot_sha256' => hash('sha256', AssistantRagContext::inputJson($snapshots)),
            'context_bytes' => AssistantRagContext::inputBytes($query, $facts, $strategy)];
    }

    return $inputs;
};

if ($phase === 'freeze') {
    if (file_exists('/research/frozen-inputs.json')) {
        throw new RuntimeException('Inputs are already frozen; use a fresh output directory');
    }
    $cases = [];
    foreach ($read($historicalPath)['runs'] as $index => $row) {
        $cases[] = ['id' => sprintf('P%02d', $index + 1), 'cohort' => 'regression', 'query' => $row['query'],
            'language' => preg_match('/\p{Cyrillic}/u', $row['query']) ? 'ru' : 'en',
            'criterion' => 'Прежняя разметка 5.4-2A для этой формулировки.',
            'historical_ids' => collect($row['diagnostics']['candidates'])->where('retrieved', true)->sortBy('hybrid_rank')->pluck('artwork_id')->values()->all()];
    }
    foreach ($read($casesFile)['evaluation'] as $row) {
        [$id, $language, $query, $criterion] = $row;
        $cases[] = ['id' => $id, 'cohort' => 'evaluation', 'query' => $query, 'language' => $language,
            'criterion' => $criterion, 'prior' => $row[4] ?? null];
    }
    $queries = [];
    foreach ($cases as $case) {
        $request = AssistantArtworkRequest::create('/assistant/answer');
        $app->instance('request', $request);
        $started = hrtime(true);
        $works = $search->retrieve($case['query'], $user, withMetadata: true);
        $queries[] = [...$case, 'retrieval_ms' => AssistantSearchDiagnostics::ms($started), 'ids' => $works->pluck('id')->all(),
            'images' => $works->mapWithKeys(fn ($work) => [$work->id => $mediaHashes($work)])->all(),
            'inputs' => $makeInputs($case['query'], $works)];
        fwrite(STDERR, 'freeze '.$case['id'].' '.$works->count()."\n");
    }
    $write('frozen-inputs', ['evaluation_sha256' => $evaluationSha, 'historical_sha256' => $historicalSha, 'queries' => $queries]);

    exit;
}

$frozen = $read('/research/frozen-inputs.json');
if ($frozen['evaluation_sha256'] !== $evaluationSha || $frozen['historical_sha256'] !== $historicalSha
    || hash_file('sha256', '/research/frozen-inputs.json') !== trim(file_get_contents('/research/frozen-inputs.sha256'))) {
    throw new RuntimeException('Frozen inputs differ');
}

if ($phase === 'verify-media') {
    // Reproduce the JPEG encoding of the prior human queues before importing their labels.
    $overlap = collect($frozen['queries'])->filter(fn ($case) => ! empty($case['prior']));
    $works = $search->visible($overlap->flatMap(fn ($case) => $case['ids'])->unique()->values(), $user)->keyBy('id');
    $hashes = [];
    foreach ($overlap as $case) {
        foreach ($case['images'] as $id => $frozenImage) {
            $work = $works->get($id) ?? throw new RuntimeException('A frozen image is no longer available');
            $media = $work->getFirstMedia('artworks');
            $original = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
            if (hash('sha256', $original) !== $frozenImage['original']) {
                throw new RuntimeException('Image changed: '.$id);
            }
            if (! isset($hashes[$id])) {
                $image = imagecreatefromstring($original);
                $ratio = min(1, 1000 / max(imagesx($image), imagesy($image)));
                $scaled = imagescale($image, max(1, (int) round(imagesx($image) * $ratio)));
                $buffer = fopen('php://memory', 'w+b');
                imagejpeg($scaled, $buffer, 87);
                rewind($buffer);
                $hashes[$id] = hash('sha256', stream_get_contents($buffer));
                fclose($buffer);
            }
        }
    }
    $write('review-image-sha256', $hashes);

    exit;
}

$variants = [
    'A' => [AssistantRagContext::LEGACY, AssistantAnswerComposer::LEGACY],
    'B' => [AssistantRagContext::LEGACY, AssistantAnswerComposer::EVIDENCE],
    'C' => [AssistantRagContext::BALANCED, AssistantAnswerComposer::EVIDENCE],
];
$run = function (string $query, string $mode) use ($app, $user, $search, $variants): array {
    $request = AssistantArtworkRequest::create('/assistant/answer', 'POST', server: [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_ASSISTANT_DEBUG' => '1',
    ], content: json_encode(['query' => $query, 'limit' => 10], JSON_THROW_ON_ERROR));
    $app->instance('request', $request);
    $request->setContainer($app)->setUserResolver(fn () => $user);
    $started = hrtime(true);
    $request->validateResolved();
    [$packing, $composition] = $variants[$mode];
    $rag = $app->makeWith(AssistantRagAnswer::class, ['packing' => $packing, 'composition' => $composition]);
    $response = $app->make(AssistantAnswerController::class)($request, $rag, $search);
    $result = $response->getData(true);
    $ms = AssistantSearchDiagnostics::ms($started);
    foreach ($result['answer'] ?? [] as $key => $fact) {
        $result['answer'][$key]['text'] = $fact['fact_ref'] === 'f7' ? '[атрибуция скрыта]'
            : AssistantSearchDiagnostics::publicText($fact['text'], 600);
    }
    foreach ($result['sources'] ?? [] as $key => $source) {
        $result['sources'][$key]['title'] = AssistantSearchDiagnostics::publicText($source['title'], 500);
    }

    return ['variant' => $mode, 'response_ms' => $ms, 'http' => $response->getStatusCode(), ...$result];
};

$frozenHash = hash_file('sha256', '/research/frozen-inputs.json');
$runs = [];
if (file_exists('/research/controls.json')) {
    if (! in_array('--resume', $argv, true)) {
        throw new RuntimeException('Use a new directory for a replay or resume an incomplete run explicitly');
    }
    $checkpoint = $read('/research/controls.json');
    $runs = $checkpoint['runs'];
    if ($checkpoint['frozen_sha256'] !== $frozenHash || count($runs) >= count($frozen['queries'])
        || array_column($runs, 'id') !== array_slice(array_column($frozen['queries'], 'id'), 0, count($runs))) {
        throw new RuntimeException('Checkpoint does not match the frozen query sequence');
    }
}
foreach (['A', 'B', 'C'] as $variant) {
    $warm = $run('Найди рисунок фонаря', $variant);
    if ($warm['http'] !== 200 || ! isset($warm['diagnostics']['rag']['composer_usage']['prompt_tokens'])) {
        throw new RuntimeException('Warmup failed for '.$variant.' '.json_encode($warm['diagnostics']['errors'] ?? $warm['status'] ?? null));
    }
}
$orders = [['A', 'B', 'C'], ['B', 'C', 'A'], ['C', 'A', 'B']];
$processed = count($runs);
foreach ($frozen['queries'] as $index => $case) {
    if ($index < $processed) {
        continue;
    }
    $works = $search->visible(collect($case['ids']), $user, withMetadata: true);
    if ($case['inputs'] !== $makeInputs($case['query'], $works)) {
        throw new RuntimeException('Source facts changed for '.$case['id']);
    }
    $results = [];
    foreach ($orders[$index % 3] as $variant) {
        $result = $run($case['query'], $variant);
        $ids = collect($result['diagnostics']['candidates'] ?? [])->where('retrieved', true)->sortBy('hybrid_rank')->pluck('artwork_id')->values()->all();
        if ($result['http'] !== 200 || $ids !== $case['ids'] || ($result['diagnostics']['rag']['context_bytes'] ?? null)
            !== $case['inputs'][$variants[$variant][0]]['context_bytes']) {
            throw new RuntimeException('Run diverged from frozen input '.$case['id'].' '.$variant);
        }
        $results[$variant] = $result;
    }
    if ($results['A']['diagnostics']['rag']['facts'] !== $results['B']['diagnostics']['rag']['facts']) {
        throw new RuntimeException('Legacy facts differ for '.$case['id']);
    }
    $runs[] = ['id' => $case['id'], 'order' => $orders[$index % 3], 'results' => $results];
    $write('controls', ['frozen_sha256' => $frozenHash, 'runs' => $runs]);
    fwrite(STDERR, 'run '.$case['id']."\n");
}
