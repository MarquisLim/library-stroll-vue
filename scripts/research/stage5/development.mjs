import { catalog,root,read,save,digest } from './bridge.mjs'
import {existsSync} from 'node:fs'

const path=root+'/development.json'
if(existsSync(path))throw Error('Development series already recorded')
const queries=['Воробей на сухом стебле на чистом синем фоне','Птица на жёлтом фоне','Человек с кольцом на руке',
    'Два человека без очков','Найди мужчин в кепках','Покажи горы']
const run=read(root+'/run.json')
const rows=catalog(String.raw`
$out=[];
$seen=[];
$rag=app(AssistantRagAnswer::class);
$topic=AssistantSearchTopic::start(end($input),1);
$input[]=AssistantSearchTopic::apply($topic,AssistantSearchTopic::edit('Теперь только фотографии. Покажи ещё'),2)['effective'];
foreach($input as $i=>$q){
    $t=hrtime(true);
    $opts=new AssistantProfileOptions('intelligent','deterministic',auto:true);
    $execution=new AssistantSearchExplanation($opts);
    $r=$rag->search($q,10,$user,excludedIds:$i===6?$seen:[],execution:$execution);
    $states=collect($r['references'])->pluck('match','artwork_id');
    $hits=[];
    foreach(app(AssistantArtworkSearch::class)->visible(collect(array_column($r['sources'],'artwork_id')),$user,true) as $work){
        $hits[]=['id'=>$work->id,'revision'=>app(\App\Services\AiService\AssistantRagContext::class)->visualSnapshot($work)['revision'],
            'media'=>$work->getFirstMedia('artworks')->uuid,'state'=>$states[$work->id]??'unverified'];
    }
    $ids=array_column($hits,'id');
    $out[]=['group'=>'regression-'.$i,'series'=>'V','method'=>'auto','actual'=>$r['status'],'lang'=>'ru','query'=>$q,
        'sample'=>'development','hits'=>$hits,'ms'=>(hrtime(true)-$t)/1e6,'overlap'=>$i===6?count(array_intersect($seen,$ids)):null];
    $seen=$ids;
}`,queries)
save(path,{run:run.id,rows,digest:digest(rows)})
console.log(rows.map(r=>[r.actual,r.hits.length,r.hits.filter(h=>h.state==='supported').length,r.overlap,Math.round(r.ms)]))
