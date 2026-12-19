import { catalog, root, directory, save, read, git } from './bridge.mjs'
import { existsSync } from 'node:fs'

directory(root)
const path = root + '/lakes.json'
const select = String.raw`
$criteria = CollectionCriteria::parse(['topic'=>'Собери 10 разных горных озёр без людей']);
$pool = app(CollectionCandidatePool::class);
$batch = $input ? $pool->snapshot(collect($input), $user, 50) : $pool->retrieve($criteria['search'], $user, 50, true);
$out = ['pool'=>[], 'digest'=>hash('sha256', json_encode(array_column($batch['candidates'],'artwork_id')))];
foreach ($batch['candidates'] as $row) {
    $check = CollectionCriteria::check($criteria, $row['evidence']);
    $out['pool'][] = ['id'=>$row['artwork_id'], 'revision'=>$row['artwork_revision'], 'media'=>$row['source_media_uuid'],
        'before'=>array_column($check['checks'],'state'), 'summary'=>$row['evidence']['facts']['f3']['units'],
        'model'=>$row['vision_model'], 'prompt'=>$row['vision_prompt_version']];
}`
const before = existsSync(path) ? read(path) : catalog(select, [], true)
const expected = read('docs/ru/stage-4-metrics.json').collections.after.at(-1).ordered_ids_sha256
if (before.digest !== expected) throw Error('The ordered pool has changed. Do not substitute new examples.')
const after = catalog(select, before.pool.map(r=>r.id))
if (after.digest !== expected) throw Error('Missing or revoked work')
for (const [i, row] of before.pool.entries()) {
    const current = after.pool[i]
    if (current.media !== row.media || current.revision !== row.revision) throw Error('Revision mismatch')
    row.after = current.before
}
before.started ??= new Date().toISOString()
before.baseline = git('rev-parse', '2542e6b')
before.rules = 4
const pilot = before.pool.filter(row=>row.before.join('/') === 'confirmed/unknown')
if (pilot.length !== 7) throw Error('Original diagnostic sample unavailable')
save(path, before)
for (const row of pilot) {
    if (row.repeat) continue
    row.repeat = catalog(String.raw`
        $w = app(AssistantArtworkSearch::class)->visible(collect([$input['id']]), $user, true)->firstOrFail();
        $media = $w->getFirstMedia('artworks');
        $revision = app(\App\Services\AiService\AssistantRagContext::class)->visualSnapshot($w)['revision'];
        if ($media->uuid !== $input['media'] || $revision !== $input['revision']) exit(3);
        $start = hrtime(true);
        try {
            $r = app(\App\Contracts\AiServiceClient::class)->analyzeArtwork($w->id, imagePath:$media->getPath());
            $valid = $r->visionModel && $r->summary && !in_array($r->analysisSource, ['text','text_only']);
            $check = CollectionCriteria::check(CollectionCriteria::parse(['topic'=>'горные озера без людей']),
                AssistantCanonicalEvidence::units('f3', $r->summary, false));
            $out = ['model'=>$r->visionModel,'source'=>$r->analysisSource,'summary'=>$valid ? $r->summary : null,
                'status'=>$valid ? $check['checks'][1]['state'] : 'unavailable'];
        } catch (\Throwable) {
            $out = ['model'=>null, 'status'=>'unavailable'];
        }
        $out['ms'] = round((hrtime(true)-$start)/1e6, 2);
    `, row)
    save(path, before)
    console.log('Recorded original', pilot.indexOf(row)+1, '/', pilot.length)
}
console.log('Pilot ready. Human labels are pending.')
