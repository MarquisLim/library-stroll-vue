<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\ArtworkIndexingService;
use App\Services\Search\AssistantCanonicalEvidence;
use App\Services\Search\HybridSearchService;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

function naturalWireBoot(string $root): \Illuminate\Foundation\Application
{
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();
    config([
        'database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
        'database.connections.sqlite.database' => $root.'/study.sqlite',
        'filesystems.disks.public.root' => $root.'/files',
        'ai.service_url' => getenv('NATURAL_STUDY_URL') ?: throw new RuntimeException('No isolated planner'),
        'ai.enabled' => true, 'ai.assistant_enabled' => true, 'ai.assistant_history_enabled' => true,
        'ai.assistant_rag_enabled' => true, 'ai.assistant_dialogue_v2_enabled' => true,
        'ai.assistant_context_enabled' => true, 'ai.assistant_debug_enabled' => true,
        'ai.assistant_query_understanding_enabled' => true, 'ai.assistant_query_recovery_enabled' => true,
        'ai.assistant_rag_selection_enabled' => true, 'ai.assistant_rag_semantic_qualification_enabled' => true,
        'ai.assistant_rag_preselection' => 'ranked', 'ai.assistant_rag_partial_policy' => 'strict',
        'ai.assistant_rag_full_evidence' => AssistantCanonicalEvidence::SUMMARY, 'ai.assistant_vision_v1_matching_enabled' => true,
        'ai.assistant_attribute_retrieval_enabled' => true, 'ai.assistant_attribute_fusion' => 'reserve',
        'ai.assistant_attribute_full_summary_enabled' => false, 'ai.assistant_constraint_reranking_enabled' => false,
        'ai.assistant_lexical_metadata_enabled' => false, 'ai.rerank_enabled' => false, 'ai.assistant_colbert_post_rrf_enabled' => false,
        'cache.default' => 'array', 'cache.limiter' => 'array', 'session.driver' => 'array',
        'queue.default' => 'sync',
    ]);
    $app->instance(RateLimiter::class, new RateLimiter($app['cache']->store('array')));

    return $app;
}

if (PHP_SAPI === 'cli-server') {
    $token = getenv('NATURAL_STUDY_GATE');
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ! $token
        || ! hash_equals($token, $_SERVER['HTTP_X_STUDY_GATE'] ?? '')
        || ! preg_match('~\A/assistant/conversations(?:/[a-f0-9-]{36}(?:/turns|/export)?)?\z~', $_SERVER['REQUEST_URI'])) {
        http_response_code(404);
        return;
    }
    $app = naturalWireBoot(getenv('NATURAL_STUDY_ROOT'));
    $mode = $_SERVER['HTTP_X_STUDY_MODE'] ?? 'off';
    config(['ai.assistant_natural_mode' => $mode]);
    $app->instance(HybridSearchService::class, Mockery::mock(HybridSearchService::class)->shouldReceive('search')
        ->andReturnUsing(fn () => ['artworks' => Artwork::publiclyVisible()->orderBy('id')->get(), 'total' => 5])->getMock());
    $offset = ['off' => 0, 'deterministic' => 1, 'planned' => 2, 'adaptive' => 3][$mode] ?? 0;
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $offset = (int) ($_SERVER['HTTP_X_STUDY_OWNER'] ?? 0);
    }
    Auth::guard('web')->setUser(User::query()->orderBy('id')->offset($offset)->firstOrFail());
    $session = $app['session']->driver();
    $session->start();
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $session->token();
    $request = Request::capture();
    $kernel = $app->make(Kernel::class);
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
    return;
}

$temporary = sys_get_temp_dir().'/assistant-natural-'.bin2hex(random_bytes(10));
mkdir($temporary, 0700);
putenv('NATURAL_STUDY_ROOT='.$temporary);
$gate = bin2hex(random_bytes(24));
putenv('NATURAL_STUDY_GATE='.$gate);
$worker = null;
try {
    touch($temporary.'/study.sqlite');
    $app = naturalWireBoot($temporary);
    set_exception_handler(static function (Throwable $error): void {
        fwrite(STDERR, $error->getMessage().PHP_EOL);
        exit(1);
    });
    if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== $temporary.'/study.sqlite') {
        throw new RuntimeException('Unsafe experiment database');
    }
    $app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]);
    Queue::fake();
    User::factory()->count(4)->create();
    $owner = User::factory()->create();
    foreach ([
        ['Bird photograph', 'A photograph of a bird stands by water against a yellow background.', ['bird', 'water']],
        ['Bird painting', 'A painting of a red bird stands by water against a black background.', ['bird', 'water']],
        ['Bird drawing', 'A drawing of a red bird stands by water against a white background.', ['bird', 'water']],
        ['Ceramic plate', 'A drawing of a plate against a white background.', ['plate']],
        ['Yellow abstract', 'An abstract painting against a yellow background.', []],
    ] as [$title, $summary, $objects]) {
        $work = Artwork::factory()->for($owner)->create(['title' => $title, 'description' => null, 'is_demo' => true]);
        $work->addMedia(base_path('public/images/favicons/apple.png'))->preservingOriginal()->toMediaCollection('artworks');
        $work->aiMetadata()->create(['status' => 'indexed', 'metadata_schema_version' => 1,
            'content_hash' => app(ArtworkIndexingService::class)->contentHash($work),
            'source_media_uuid' => $work->getFirstMedia('artworks')->uuid, 'vision_model' => 'fixture',
            'summary' => $summary, 'objects' => $objects]);
    }
    $port = 18924;
    $worker = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $temporary.'/wire.log', 'a']], $pipes);
    if (! is_resource($worker)) {
        throw new RuntimeException('Could not start isolated HTTP worker');
    }
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, timeout: 0.2);
        if ($probe !== false) {
            fclose($probe);
            break;
        }
        usleep(100_000);
    }
    $send = static function (string $mode, string $path, ?array $body, int $expected, int $ownerOffset = 0) use ($port, $gate): array {
        $start = hrtime(true);
        $curl = curl_init('http://127.0.0.1:'.$port.'/assistant/conversations'.$path);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => [
            'Accept: application/json', 'Content-Type: application/json', 'X-Assistant-Debug: 1',
            'X-Study-Gate: '.$gate, 'X-Study-Mode: '.$mode,
            'X-Study-Owner: '.$ownerOffset,
        ]] + ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR)]));
        $content = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status !== $expected || ! is_string($content)) {
            $message = is_string($content) ? (json_decode($content, true)['message'] ?? '') : '';
            throw new RuntimeException('Unexpected HTTP status '.$status.' for '.($body === null ? 'read' : 'write').' '.$message);
        }

        return [json_decode($content, true, flags: JSON_THROW_ON_ERROR), round((hrtime(true) - $start) / 1e6, 3)];
    };
    $protocol = json_decode(file_get_contents(__DIR__.'/assistant-natural-protocol.json'), true, flags: JSON_THROW_ON_ERROR);
    $controls = json_decode(file_get_contents(__DIR__.'/assistant-natural-wire-controls.json'), true, flags: JSON_THROW_ON_ERROR);
    $baseline = [];
    $cycles = 0;
    foreach (['A' => 'off', 'B' => 'deterministic', 'C' => 'planned', 'D' => 'adaptive'] as $profile => $mode) {
        foreach ([...$protocol['dialogues'], ...$controls] as $scenario) {
            [$conversation] = $send($mode, '', [], 201);
            $path = '/'.($conversation['conversation']['id'] ?? $conversation['id']);
            $last = null;
            foreach ($scenario['queries'] as $i => $query) {
                [$turn, $ms] = $send($mode, $path.'/turns', ['query' => $query, 'limit' => 5], 201);
                $trace = $turn['diagnostics'] ?? [];
                $signature = ['status' => $turn['status'], 'cards' => array_column($turn['sources'], 'artwork_id'),
                    'matches' => array_column($turn['answer'], 'match'), 'action' => $trace['dialogue']['action'] ?? null,
                    'retrieval' => $trace['dialogue']['retrieval_started'] ?? null];
                $id = $scenario['name'].'-'.($i + 1);
                if ($profile === 'A') {
                    $baseline[$id] = $signature;
                } elseif ($baseline[$id] !== $signature) {
                    throw new RuntimeException('Presentation mode changed retrieval, cards or action in '.$id);
                }
                $last = $turn;
                $natural = $turn['natural_answer'] ?? null;
                echo json_encode(['kind' => 'turn', 'id' => $id, 'profile' => $profile, 'query' => $query,
                    ...$signature, 'wall_ms' => $ms, 'notice' => $turn['context_notice'] ?? null,
                    'natural' => $natural, 'legacy' => $natural === null ? ($turn['reply']['text'] ?? array_column($turn['answer'], 'text')) : null,
                    'generation' => $trace['stages']['natural_generation'] ?? null,
                    'parse_calls' => $trace['query_understanding']['llm_calls'] ?? 0], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
            }
            $offset = array_search($profile, ['A', 'B', 'C', 'D'], true);
            [$history, $historyMs] = $send('off', $path, null, 200, $offset);
            [$export, $exportMs] = $send('off', $path.'/export', null, 200, $offset);
            $latest = $history['turns'][0];
            $message = end($export['messages']);
            if (count($history['turns']) !== count($scenario['queries'])
                || $latest['sources'] != $last['sources']
                || ($latest['natural_answer'] ?? null) != ($last['natural_answer'] ?? null)
                || ($message['natural_answer'] ?? null) != ($last['natural_answer'] ?? null)) {
                throw new RuntimeException('History or export did not preserve the final turn for '.$profile.' '.$scenario['name']);
            }
            $cycles++;
            echo json_encode(['kind' => 'history', 'profile' => $profile, 'case' => $scenario['name'],
                'history_ms' => $historyMs, 'export_ms' => $exportMs, 'turns' => count($history['turns'])], JSON_THROW_ON_ERROR).PHP_EOL;
        }
    }
    echo json_encode(['kind' => 'completed', 'histories' => $cycles, 'paired_steps' => count($baseline)], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if (is_resource($worker)) {
        proc_terminate($worker);
        proc_close($worker);
    }
    (new Filesystem)->deleteDirectory($temporary);
}
