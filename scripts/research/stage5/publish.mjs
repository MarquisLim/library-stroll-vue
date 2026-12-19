import { read,root,digest } from './bridge.mjs'
import { writeFileSync } from 'node:fs'
import {session} from './labels.mjs'

const {run,rows}=session('A')
const aggregate=read(root+'/aggregate.json')
if(aggregate.id!==run.id||aggregate.rows!==digest(rows)) throw Error('Recompute the summary for this snapshot')
const previous=read('docs/ru/stage-4-metrics.json').attribute
const timings=['before','after','final_check'].flatMap(series=>previous[series].map(r=>({
    series,case:r.case,first:r.first.ms,p50:r.ms[1],p95:r.ms[2],timeouts:r.timeouts,complete:r.complete,n:previous.repeats
})))
const comparisons=[]
for (const q of run.questions.filter(q=>!['dialogue','collection'].includes(q.type))) {
    for(const lang of ['ru','en']) {
        const ranks=rows.filter(r=>r.group===q.group && r.lang===lang)
        const all=[...new Set(ranks.flatMap(r=>r.hits.map(h=>h.id)))].sort((a,b)=>digest([run.seed,a]).localeCompare(digest([run.seed,b])))
        comparisons.push({group:q.group,sample:q.sample,lang,ranking:Object.fromEntries(ranks.map(r=>[r.method,
            r.hits.slice(0,5).map(hit=>all.indexOf(hit.id)+1)]))})
    }
}
const {labelsHash,...allowed}=aggregate
const data={...allowed,comparisons,timings,source:'LS5',depth:run.depth,model:run.model,
    modelDigest:run.modelDigest,metadata:run.metadata,hardware:run.hardware,seed:run.seed,
    snapshot:run.sha,dirty:run.dirty,extractionDirty:read(root+'/seal.json').dirty,
    reserveAudit:{files:run.examined,hits:run.overlap}}
writeFileSync('docs/ru/stage-5-metrics.json',JSON.stringify(data,(k,v)=>typeof v==='number'?+v.toFixed(7):v,2)+'\n')
console.log('Published anonymous numeric rows',aggregate.results.length)
