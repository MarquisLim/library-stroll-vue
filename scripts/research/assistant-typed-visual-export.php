<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use App\Services\Search\AssistantCanonicalEvidence as Canonical;
use App\Services\Search\AssistantSearchDiagnostics as Trace;

require 'vendor/autoload.php';
require __DIR__.'/assistant-semantic-catalog.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$decode = fn ($value) => json_decode(ltrim($value, "\xEF\xBB\xBF"), true, flags: JSON_THROW_ON_ERROR);
$manifest = $decode(file_get_contents('/r3a/manifest.json'));
foreach (['frozen.json','metadata.ndjson','development-reference.local.json','review/packet/queue.json','wire-integrity-after.json'] as $file) {
    if (hash_file('sha256', '/r3a/'.$file) !== $manifest['sha256'][$file]) {
        throw new RuntimeException('R3A input has changed');
    }
}
$frozen = $decode(file_get_contents('/r3a/frozen.json'));
$frozenMetadata = $decode(file('/r3a/metadata.ndjson', FILE_IGNORE_NEW_LINES)[0])['identity'];
if ($manifest['holdout_executed'] || $frozen['holdout_executed'] || count($frozen['samples']) !== 47) {
    throw new RuntimeException('Unexpected research panel');
}
$catalog = assistantResearchCatalog(['cases' => [['available' => array_map(fn ($row) => ['artwork_id' => $row['id']], $frozen['samples'])]]]);
$rows = [];
foreach ($frozen['samples'] as $row) {
    $work = $catalog['works']->get($row['id']);
    $media = $work?->getFirstMedia('artworks');
    $old = $frozenMetadata[$row['id']];
    $current = Canonical::snapshot($work, $catalog['snapshots']->get($row['id']), Canonical::SUMMARY);
    if ($media === null || ! $current['vision'] || $current['media_uuid'] !== $old['media_uuid'] || $current['revision'] !== $old['revision']
        || Canonical::fingerprint($current) !== $old['canonical_sha256'] || ! preg_match('/^[a-f0-9]{12}$/D', $row['alias'])) {
        throw new RuntimeException('Current metadata differs from R3A');
    }
    $bytes = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
    if (hash('sha256', $bytes) !== $row['original_sha256'] || strlen($bytes) > 25_000_000 || ! getimagesizefromstring($bytes)) {
        throw new RuntimeException('Unknown or changed public image');
    }
    $isolated = '/study/originals/'.$row['alias'].'.image';
    if (is_file($isolated)) {
        if (hash_file('sha256', $isolated) !== $row['original_sha256']) {
            throw new RuntimeException('An existing isolated original differs');
        }
    } else {
        $fp = fopen($isolated, 'xb');
        if ($fp === false || fwrite($fp, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not export the isolated original');
        }
        fclose($fp);
    }
    $metadata = $work->aiMetadata;
    $safe = fn ($text) => Trace::publicText($text, 256);
    $hints = ['summary' => Trace::publicText($metadata->summary, 1000)];
    foreach (['objects','colors','styles'] as $field) {
        $hints[$field] = array_map($safe, array_slice($metadata->$field ?? [], 0, 8));
    }
    $rows[] = ['alias' => $row['alias'], 'artwork_id' => $work->id, 'media_uuid' => $media->uuid, 'revision' => $current['revision'],
        'original_sha256' => $row['original_sha256'], 'v1_sha256' => $old['canonical_sha256'], 'v1_schema' => $current['metadata_schema'],
        'v1_prompt' => $current['prompt_version'], 'bytes' => strlen($bytes), 'hints' => $hints];
}
print(json_encode(['panel_sha256' => $manifest['sha256']['frozen.json'], 'metadata_sha256' => $manifest['sha256']['metadata.ndjson'],
    'queue_sha256' => $manifest['sha256']['review/packet/queue.json'], 'holdout_sha256' => $frozen['holdout_sha256'],
    'holdout_executed' => false, 'vision_digest' => $decode(file_get_contents('/r3a/wire-integrity-after.json'))['models']['vision'],
    'images' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
