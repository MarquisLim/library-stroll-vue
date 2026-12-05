<?php

use App\Services\Search\AssistantTypedVisualEvidence as Typed;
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
$plan = typedStudyJson(file_get_contents('/r4/plan.json'));
$src = typedStudyInputs();
if ($plan['holdout_executed'] || $plan['holdout_sha256'] !== $src['inputs']['holdout_sha256']
    || $plan['r3b_sha256'] !== hash_file('sha256', '/study/vision.ndjson')
    || $plan['model_digest'] !== $src['digest']
    || $plan['protocol_sha256'] !== hash_file('sha256', __DIR__.'/assistant-targeted-visual-protocol.json')) {
    throw new RuntimeException('Frozen R4 plan changed');
}
$ids = array_unique(array_column(array_column($plan['tasks'], 'identity'), 'artwork_id'));
$catalog = assistantResearchCatalog(['cases' => [['available' => array_map(fn ($id) => ['artwork_id' => $id], $ids)]]]);
$bundle = typedStudyBundle($catalog['works'], $src, $catalog['hashes']->all());
$valid = [];
foreach ($plan['tasks'] as $task) {
    $id = $task['identity']['artwork_id'];
    $row = $src['indexed'][$id] ?? [];
    $canonical = $bundle['full'][$id] ?? null;
    if ($task['alias'] !== ($row['alias'] ?? null) || $canonical === null || $catalog['hashes']->get($id) !== $task['identity']['original_sha256']
        || $canonical['media_uuid'] !== $task['identity']['media_uuid'] || $canonical['revision'] !== $task['identity']['revision']
        || App\Services\Search\AssistantCanonicalEvidence::fingerprint($canonical) !== $task['identity']['v1_sha256']
        || (($bundle['verified']['D'][$id] ?? null)?->identity()['result_sha256'] ?? null) !== $task['identity']['v2_sha256']) {
        continue;
    }
    $valid[$task['id']] = Typed::hash($task['identity']);
}
print(json_encode(['plan_sha256' => hash_file('sha256', '/r4/plan.json'), 'approved' => $valid, 'denied' => count($plan['tasks']) - count($valid)], JSON_THROW_ON_ERROR).PHP_EOL);
