import { read, save, root, digest } from './bridge.mjs'
import { session, resolveLabels, disagreements } from './labels.mjs'
import { score, paired, verification, mean, tagScores } from './metrics.mjs'
import { participants } from './participants.mjs'
import { existsSync } from 'node:fs'

const {run,rows,all,records}=session('A')
const seal=read(root+'/seal.json')
const extra=read(root+'/extra.json')
const resolved=new Map(resolveLabels(records.A,records.B,records.J).map(r=>[r.key,r]))
const labeled=all.map(t=>({...t,grade:resolved.get(t.key)?.grade??null}))
const totals=kind=>labeled.filter(t=>t.kind===kind).length
const checks=[],results=[]
for(const r of rows) {
    const tasks=labeled.filter(t=>t.group===r.group && t.lang===r.lang)
    const pool=new Map(tasks.map(t=>[t.id,t.grade]))
    const unknown=tasks.filter(t=>t.grade==='unsure').length
    const missing=tasks.filter(t=>t.grade===null).length
    const ids=r.hits.map(h=>h.id)
    const duplicates=ids.length-new Set(ids).size
    const metric=r.series==='C' ? {accepted:null,compliance:ids.length && ids.every(id=>Number.isInteger(pool.get(id)))?ids.filter(id=>pool.get(id)===2).length/ids.length:null} :
        r.checksum!==run.checksum?{excluded:'incompatible'}:r.error||r.fallback?{excluded:r.error||r.fallback}:
        duplicates?{excluded:'duplicate'}:!pool.size?{excluded:'empty_pool'}:score(ids,pool)
    results.push({group:r.group,lang:r.lang,sample:r.sample,method:r.method,actual:r.actual,series:r.series||'MS',
        size:r.size,checksum:r.checksum,n:ids.length,duplicates,judged:tasks.length-unknown-missing,missing,unknown,
        pool:pool.size,ms:r.ms,attributeMs:r.attributeMs,first:r.first,...metric})
}
for(const t of labeled.filter(t=>t.kind==='rank')) {
    const key=t.group+'-'+t.lang
    const v=extra.attributes[key]
    checks.push({group:t.group,lang:t.lang,grade:t.grade,state:v.states[t.id]??'unverified',reason:v.reason,checks:v.checks[t.id]})
}
const pairs=[]
for(const sample of ['pilot','extension'])for(const lang of ['all','ru','en']) {
    const part=results.filter(r=>r.sample===sample && ['M0','M3'].includes(r.method))
    pairs.push({sample,lang,...paired(part,lang==='all'?['ru','en']:[lang],run.seed,run.bootstrap,run.minGroups)})
}
const collections=extra.collections.map(c=>({
    group:c.group,size:c.target,available:c.visible,duplicates:c.duplicates,limited:c.limited,
    eligible:c.candidates.filter(r=>r[1]==='confirmed').length,unknown:c.candidates.filter(r=>r[1]==='unknown').length,
    selected:c.first.length,shortfall:c.target-c.first.length,diversity:c.diversity,
    changedSet:c.first.length?c.mmr.filter(id=>!c.first.includes(id)).length:null,ms:c.ms,
    replacements:null,accepted:null
}))
const lakes=labeled.filter(t=>t.kind==='lake')
if(lakes.length && lakes.every(t=>t.grade!==null)){
    const original=read(root+'/lakes.json')
    save(root+'/pilot-comparison.json',lakes.map(t=>({...original.pool.find(x=>x.id===t.id),human:t.grade})))
}
const annotations={total:all.length,byKind:Object.fromEntries(['rank','C','R','lake','V'].map(k=>[k,totals(k)])),
    primary:records.A.length,secondary:records.B.length,adjudicated:records.J.length,
    disagreements:disagreements(records.A,records.B).length,resolved:resolved.size}
const summary=[]
for(const sample of ['pilot','extension','development'])for(const lang of ['all','ru','en']){
    const slice=results.filter(r=>r.series==='MS' && r.sample===sample && (lang==='all'||r.lang===lang))
    for(const method of new Set(slice.map(r=>r.method))){
        const selected=slice.filter(r=>r.method===method)
        const values={}
        for(const key of ['ndcg','hit','mrr','recall10','recall20','precision5']){
            const observed=selected.map(r=>r[key]).filter(Number.isFinite)
            values[key]={n:observed.length,average:mean(observed)}
        }
        summary.push({sample,lang,method,n:selected.length,values,zeroIdcg:selected.filter(r=>r.excluded==='zero_idcg').length})
    }
}
const tags=existsSync(root+'/tags.json')?tagScores(read(root+'/tags.json')):null
const dev=read(root+'/development.json').rows
const diagnostic=dev.flatMap(r=>r.hits.map(h=>({state:h.state,grade:labeled.find(t=>t.group===r.group && t.id===h.id)?.grade})))
const report={participants:participants(run,extra,rows),development:{verification:verification(diagnostic),
    answers:dev.map(r=>({group:r.group,state:r.actual,ms:r.ms,displayed:r.hits.length,overlap:r.overlap}))},version:1,id:run.id,sha:run.searchSha,count:run.count,checksum:run.checksum,at:seal.timestamp,rows:seal.rows,
    split:run.questions.map(({group,type,sample})=>({group,type,sample})),annotations,results,pairs,
    collections,verification:verification(checks),noPlan:checks.filter(c=>c.reason).length,tags,
    availability:results.filter(r=>r.series==='R').map(r=>r.n/20),
    summary,history:'separate',labelsHash:digest(records)}
save(root+'/verification.json',checks)
save(root+'/aggregate.json',report)
console.log(JSON.stringify({annotations,verification:report.verification,run:run.id,digest:digest(report)}))
