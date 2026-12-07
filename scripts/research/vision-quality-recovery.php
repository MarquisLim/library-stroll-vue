<?php

use App\Jobs\AnalyzeAndIndexArtworkJob;
use App\Jobs\Middleware\ArtworkAiJobLock;
use App\Models\AiProcessingRun;
use App\Models\Artwork;
use App\Services\AiService\ArtworkIndexingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== '/tmp/vision-queue-lab.sqlite') {
    throw new RuntimeException('Expected isolated SQLite database.');
}
config([
    'ai.enabled' => true, 'ai.service_url' => 'http://vision-audit.invalid', 'ai.retry_times' => 0,
    'ai.colbert_sync.auto_enabled' => false, 'queue.default' => 'database',
    'queue.connections.database.retry_after' => 3, 'cache.default' => 'file',
    'cache.stores.file.path' => '/tmp/vision-audit-cache', 'cache.stores.file.lock_path' => '/tmp/vision-audit-cache',
    'filesystems.disks.public.root' => '/tmp/vision-audit-media',
    'media-library.queue_conversions_by_default' => false,
    'broadcasting.default' => 'null',
    'broadcasting.connections.reverb' => ['driver' => 'null'],
]);
$point = '/tmp/vision-audit-point.json';
$attempt = '/tmp/vision-audit-analysis-count';
if (isset($argv[1])) {
    Http::preventStrayRequests();
    Http::fake([
        '*/artworks/analyze' => function () use ($attempt) {
            file_put_contents($attempt, 'x', FILE_APPEND);

            return Http::response(['artwork_id' => Artwork::query()->sole()->id, 'summary' => 'An image of a cup.',
                'analysis_source' => 'vision', 'objects' => ['cup'],
                'vision_model' => 'mock-vision', 'embedding_model' => 'mock-embedding']);
        },
        '*/artworks/index' => function ($request) use ($point, $argv) {
            // Simulate a durable upsert for the same artwork before MySQL receives the response.
            file_put_contents($point, json_encode(['id' => 'mock-point', 'content_hash' => $request['content_hash']], JSON_THROW_ON_ERROR));
            if ($argv[1] === '--interrupted-worker') {
                sleep(40);
            }

            return Http::response(['qdrant_point_id' => 'mock-point', 'embedding_dimension' => 1024]);
        },
    ]);
    exit(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'ai', '--once' => true, '--sleep' => 0, '--timeout' => 0]));
}

if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Cannot initialize isolated ledger.');
}
$work = Artwork::factory()->create(['title' => 'Fixture', 'description' => 'Test cup', 'is_published' => true, 'is_private' => false]);
$work->addMedia(base_path('public/images/favicons/apple.png'))->preservingOriginal()->toMediaCollection('artworks');
$hash = app(ArtworkIndexingService::class)->contentHash($work);
$dispatch = fn () => Queue::connection('database')->push(new AnalyzeAndIndexArtworkJob($work->id, $hash, force: false), queue: 'ai');
$workerLog = '/tmp/vision-worker-lab.stdout';
$launch = fn ($mode) => proc_open([PHP_BINARY, __FILE__, $mode],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $workerLog, 'a'], 2 => ['file', '/tmp/vision-worker-lab.stderr', 'a']], $pipes);
$dispatch();
$worker = $launch('--interrupted-worker');
for ($i = 0; $i < 50 && ! is_file($point); $i++) {
    usleep(100000);
}
if (! is_file($point)) {
    proc_terminate($worker, 9);
    proc_close($worker);
    fwrite(STDERR, substr(file_get_contents($workerLog), -2400).PHP_EOL);
    fwrite(STDERR, substr(file_get_contents('/tmp/vision-worker-lab.stderr'), 0, 2200).PHP_EOL);
    throw new RuntimeException('Worker did not reach simulated upsert.');
}
proc_terminate($worker, 9);
proc_close($worker);
$afterKill = $work->aiMetadata()->value('status');
$lockWasHeld = ! Cache::lock(ArtworkAiJobLock::key($work->id), 1)->get();
$recorded = DB::table('jobs')->sole();
DB::table('jobs')->where('id', $recorded->id)->update(['reserved_at' => time() - 4]);
$blocked = $launch('--retry-worker');
$blockedExit = proc_close($blocked);
$afterLockedAttempt = strlen(file_get_contents($attempt));

// Simulate expiration of the 660-second shared lock and the 30-second release delay.
Cache::lock(ArtworkAiJobLock::key($work->id))->forceRelease();
$released = DB::table('jobs')->where('queue', 'ai')->sole();
DB::table('jobs')->where('id', $released->id)->update(['reserved_at' => null, 'available_at' => time()]);
$restarted = $launch('--retry-worker');
$restartExit = proc_close($restarted);
$afterRestart = $work->aiMetadata()->firstOrFail();
$dispatch();
$duplicate = $launch('--retry-worker');
$duplicateExit = proc_close($duplicate);
$afterDuplicate = strlen(file_get_contents($attempt));
echo json_encode([
    'status_after_kill' => $afterKill, 'shared_lock_survived_kill' => $lockWasHeld,
    'analysis_calls_after_locked_retry' => $afterLockedAttempt, 'worker_exit_codes' => [$blockedExit, $restartExit, $duplicateExit],
    'sqlite_status_after_recovery' => $afterRestart->status, 'same_point_and_content_hash' => $afterRestart->qdrant_point_id === 'mock-point'
        && $afterRestart->content_hash === $hash && json_decode(file_get_contents($point), true)['content_hash'] === $hash,
    'analysis_calls_after_duplicate' => $afterDuplicate, 'remaining_jobs' => DB::table('jobs')->count(),
    'run_statuses' => AiProcessingRun::orderBy('id')->pluck('status'),
    'upsert_storage' => 'simulated', 'time_advanced_in_isolated_ledger' => true,
], JSON_THROW_ON_ERROR).PHP_EOL;
if ($afterKill !== 'processing' || ! $lockWasHeld || $afterLockedAttempt !== 1
    || $afterRestart->status !== 'indexed' || $afterDuplicate !== 2 || DB::table('jobs')->count() !== 0) {
    exit(1);
}
