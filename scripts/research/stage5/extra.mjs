import { catalog, read, root, save, digest } from './bridge.mjs'
import { existsSync } from 'node:fs'

const run=read(root+'/run.json'), works=read(root+'/works.json')
if(digest(works)!==run.checksum || existsSync(root+'/extra.json')) throw Error('Missing or already measured input')
const input={revision:Object.fromEntries(works.map(w=>[w.id,w.revision])),questions:run.questions}
const result=catalog(String.raw`
$out=['attributes'=>[],'collections'=>[]];
$search=app(AssistantArtworkSearch::class);
$snapshots=[];
foreach(array_chunk(array_keys($input['revision']),100) as $ids){
    foreach($search->visible(collect($ids),$user,true) as $work){
        $snapshot=app(\App\Services\AiService\AssistantRagContext::class)->visualSnapshot($work);
        if(!$snapshot['vision'] || $snapshot['revision']!==$input['revision'][$work->id]) exit(3);
        $snapshots[$work->id]=$snapshot;
    }
}
if(count($snapshots)!==count($input['revision'])) exit(4);
foreach($input['questions'] as $q) {
    if ($q['type']==='collection') {
        $criteria=CollectionCriteria::parse(['topic'=>$q['ru']]);
        foreach ([10,20,50] as $size) {
            $t=hrtime(true);
            $batch=app(CollectionCandidatePool::class)->retrieve($criteria['search'],$user,$size,true);
            $cards=[];
            foreach($batch['candidates'] as $card){
                if(($input['revision'][$card['artwork_id']]??null)!==$card['artwork_revision'])exit(5);
                $cards[]=$card+CollectionCriteria::check($criteria,$card['evidence']);
            }
            unset($batch['candidates']);
            $orders=ProposalRanking::compare($cards,$size);
            $out['collections'][]=$batch+$orders+['group'=>$q['group'],'ms'=>(hrtime(true)-$t)/1e6,
                'candidates'=>array_map(fn($c)=>[$c['artwork_id'],$c['state'],array_column($c['checks'],'state')],$cards)];
        }
        continue;
    }
    if ($q['type']==='dialogue') continue;
    foreach (['ru','en'] as $lang) {
        $text=$q[$lang];
        $start=hrtime(true);
        $plan=\App\Services\AiService\AssistantAdaptiveUnderstanding::local($text,true);
        $states=$checks=$rank=[];
        if($plan) {
            foreach(array_chunk($snapshots,32,true) as $part){
                foreach(app(AssistantSemanticQualification::class)->inspect($text,$plan,$part,[],adaptive:true) as $id=>$r){
                    $states[$id]=$r['state'];
                    $checks[$id]=array_column($r['conditions'],'state');
                    if($r['state']==='supported' && $r['citation']!==null){
                        $rank[$id]=count(array_filter($r['conditions'],fn($c)=>in_array('f3',array_column($c['evidence'],'fact_ref'),true)));
                    }
                }
            }
            arsort($rank);
        }
        $out['attributes'][$q['group'].'-'.$lang]=['states'=>$states,'checks'=>$checks,
            'ids'=>array_slice(array_keys($rank),0,20),'reason'=>$plan?null:'no_local_plan','ms'=>(hrtime(true)-$start)/1e6];
    }
}`,input)
save(root+'/extra.json',result)
console.log('Collection runs',result.collections.length,'local attribute checks',Object.keys(result.attributes).length)
