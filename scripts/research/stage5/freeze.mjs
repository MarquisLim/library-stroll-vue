import { catalog, directory, digest, git, read, root, save } from './bridge.mjs'
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs'
import os from 'node:os'
import { execFileSync } from 'node:child_process'

const path = root + '/run.json'
if (existsSync(path)) throw Error('Snapshot already frozen. Use a new study directory.')
directory(root)
const questions = read('scripts/research/stage5/queries.json')
const normalize = s => s.toLowerCase().replaceAll('ё','е').replace(/[^\p{L}\d]+/gu,' ').trim()
const overlap = Object.fromEntries(questions.filter(q=>q.sample!=='development').map(q=>[q.group,0]))
let examined = 0
for (const folder of ['docs/ru','docs/research','scripts/research','storage/app/ai-stage-04-08','storage/app/ai-stage-05-04']) {
    if (!existsSync(folder)) continue
    for (const name of readdirSync(folder,{recursive:true})) {
        if (!/\.(json|md|jsonl|csv)$/i.test(name) || /stage5|stage-2-queries|stage-5-|holdout/i.test(name)) continue
        if (folder.startsWith('storage') && !/quer|case|protocol|intent/i.test(name)) continue
        const file = folder+'/'+name
        if (statSync(file).size > 12e6) continue
        const text = normalize(readFileSync(file,'utf8'))
        examined++
        for (const q of questions) {
            if (q.group in overlap && [q.ru,q.en].some(s=>(' '+text+' ').includes(' '+normalize(s)+' '))) overlap[q.group]++
        }
    }
}
for (const q of questions) if (overlap[q.group]) q.sample='development'
const works = catalog(String.raw`
$out=[];
$ids=\App\Models\Artwork::publiclyVisible()->where('type','image')->orderBy('id')->pluck('id');
foreach($ids->chunk(100) as $batch){
    $works=app(AssistantArtworkSearch::class)->visible($batch->values(), $user, true);
    (new \Illuminate\Database\Eloquent\Collection($works->all()))->load('provenance');
    foreach($works as $w){
        $p=$w->provenance;
        $m=$w->aiMetadata;
        $snapshot=app(\App\Services\AiService\AssistantRagContext::class)->visualSnapshot($w);
        if(!$snapshot['vision'] || !$p || $m->metadata_schema_version!==1) continue;
        $meta=$p->metadata;
        // Only pre-indexing import fields feed M0. Never use edited descriptions or AI tags.
        $title=$meta['title']??$meta['original']['title']??(isset($meta['dataset_seed'])?$w->title:null);
        if(!is_string($title) || trim($title)==='') continue;
        $media=$w->getFirstMedia('artworks');
        $out[]=['id'=>$w->id,'revision'=>$snapshot['revision'],'media'=>$media->uuid,
            'sha'=>hash_file('sha256',$media->getPath()),'source'=>$p->source,
            'base'=>['title'=>$title,'artist'=>$p->creator_name,'date'=>$p->original_date,
                'medium'=>$p->original_medium,'tags'=>array_values(array_filter($meta['tags']??[], 'is_string'))],
            'vision'=>$m->only(['summary','objects','themes','colors','styles']),
            'model'=>$m->vision_model,'prompt'=>$m->prompt_version,'schema'=>$m->metadata_schema_version];
    }
}`)
const model = 'qwen3-embedding:0.6b'
const tag = (await (await fetch('http://127.0.0.1:11434/api/tags')).json()).models.find(m=>m.name===model)
if (!works.length || !tag) throw Error('No available corpus or model')
const checksum = digest(works)
const run = { version:1, id:'ls5-'+checksum.slice(0,12)+'-'+Date.now(), time:new Date().toISOString(),
    sha:git('rev-parse','HEAD'), searchSha:git('rev-parse','e25fed8'), dirty:!!git('status','--porcelain'),
    seed:5122026, model, modelDigest:tag.digest, dimension:1024, similarity:'cosine', depth:20,
    gain:'2^g-1', threshold:2, k:10, bootstrap:10000, minGroups:10, cutoff:1200, rules:4,
    tie:'score descending, numeric id ascending', prompt:'plain text, no instruction', representation:'import-tfidf-vision-v1',
    metadata:[...new Set(works.map(w=>[w.schema,w.model,w.prompt].join('/')))],
    hardware:{cpu:os.cpus()[0].model,ramGiB:Math.round(os.totalmem()/2**30),platform:os.platform(),
        gpu:(()=>{try{return execFileSync('nvidia-smi',['--query-gpu=name','--format=csv,noheader'],{encoding:'utf8'}).trim()}catch{return null}})()},
    origin:'catalog', count:works.length, checksum, questions, examined, overlap,
    replay:'node scripts/research/stage5/compute.mjs', pilot:digest(read(root+'/lakes.json')) }
if (run.dirty) throw Error('Commit the analysis protocol before freezing')
save(root+'/works.json',works)
save(path,run)
console.log(run.id,run.count,run.examined,run.overlap,run.metadata)
