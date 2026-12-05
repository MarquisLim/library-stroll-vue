import assert from 'node:assert/strict'
import {copyFileSync, mkdirSync, readFileSync, writeFileSync} from 'node:fs'
import {join} from 'node:path'
import {jsonBytes, readJson, sha256} from './relevance-review/unified-data.mjs'

const [base, output] = process.argv.slice(2)
if (!output) throw Error('Pass the local stage directory and a new R4 directory')
const a = join(base,'5.4-2c-r3a'), b = join(base,'5.4-2c-r3b'), r2 = join(base,'5.4-2c-r2c-2')
const protocolBytes = readFileSync(new URL('assistant-targeted-visual-protocol.json',import.meta.url))
const protocol = JSON.parse(protocolBytes)
const pin = (dir,file) => {
    const bytes=readFileSync(join(dir,file))
    assert.equal(sha256(bytes),readJson(join(dir,'manifest.json')).sha256[file],file)
    return bytes
}
const rows = bytes=>bytes.toString().replace(/^\uFEFF/,'').trim().split(/\r?\n/).map(JSON.parse)
const parse = bytes=>JSON.parse(bytes.toString().replace(/^\uFEFF/,''))
const source = parse(pin(b,'inputs.json'))
const refs = parse(pin(b,'reference.local.json'))
const rb = rows(pin(b,'factors.ndjson'))
const extracted = rows(pin(b,'vision.ndjson'))
const legacy = rows(pin(r2,'retrieval.ndjson')).filter(r=>r.kind==='case')
const r3a = readJson(join(a,'manifest.json'))
const queue = pin(a,'review/packet/queue.json')
assert.equal(source.queue_sha256,sha256(queue))
assert.equal(source.holdout_executed,false)
assert.equal(source.holdout_sha256,sha256(readFileSync(join(base,'5.4-2c-r1','protocol.json'))))
assert.equal(extracted.at(-1).analyses,94)
const panel = new Map(source.images.map(row=>[row.artwork_id,row]))
const current = new Map(extracted.filter(row=>row.kind==='analysis'&&row.variant==='D'&&row.record).map(row=>[row.artwork_id,row.record]))
const cases=[]
const tasks=[]
const f = new Map(legacy.map(row=>[row.id,row]))
const inputs=parse(pin(r2,'inputs.json'))
const grades=new Map(inputs.cases.map(row=>[row.id,new Map(Object.entries(row.extended_labels??row.labels??{}).map(([id,grade])=>[Number(id),grade]))]))
const key=parse(pin(r2,'visual/key.local.json')).key
const opinions=parse(pin(r2,'visual/ratings.local.json'))
for(const [alias,rating] of Object.entries(opinions.ratings)) grades.get(key[alias].case).set(key[alias].artwork,rating.label)
for(const row of opinions.catalog_checks??[]) grades.get(row.case).set(key[row.original_pair].artwork,row.label)
const echo = row=>({artwork_id:row.artwork_id,media_uuid:row.media_uuid,revision:row.revision,original_sha256:row.original_sha256,
    v1_sha256:row.v1_sha256,v2_sha256:current.get(row.artwork_id)?.result_sha256??null})
const seen=new Set()
function addTask(caseId,id,key,kind,target,expected,reason){
    if(!panel.has(id))return
    const hashKey=[caseId,id,key].join('/')
    assert(!seen.has(hashKey));seen.add(hashKey)
    const media=panel.get(id), typed=current.get(id)
    const task={id:`p${String(tasks.length+1).padStart(3,'0')}`,case_id:caseId,alias:media.alias,condition_key:key,
        condition:{condition_id:'c1',kind,target},expected,reason,identity:echo(media),hints:{
            prior_summary:media.hints.summary.slice(0,240),typed:kind==='format'?typed?.facts.visual_type??null:
            kind==='background'?typed?.facts.background??null:typed?.facts.subjects.slice(0,4)??null}}
    tasks.push(task);return task
}
function target(query,key,check){
    const index=Number(key.split(':')[1])-1
    const text=(key.startsWith('object:')?query.structure.objects[index]?.name:query.structure.conditions[index]?.text)?.toLowerCase()
    if(check.kind==='media'&&/^(?:photos?|photographs?|фото|фотограф\p{L}*)$/u.test(text??''))return ['format','photograph']
    if(check.kind==='background_color'){
        const color=Object.entries({yellow:/yellow|ж[её]лт/u,black:/black|ч[её]рн/u,blue:/blue|син/u,green:/green|зелен/u}).find(([,rx])=>rx.test(text??''))?.[0]
        return color?['background',color]:null
    }
    if(check.kind==='object'&&typeof text==='string'&&/^[a-z]+(?: [a-z]+){0,2}$/.test(text))
        return [/(?:outfit|costume|clothing|garment)/.test(text)?'role':'presence',text]
    return null
}
function planned(caseRow){
    const sourceQuery=f.get(caseRow.query_id)
    const chosen=[];let structural=0
    if(caseRow.run.shown.length<protocol.enough_supported){
        for(const [s,id] of Object.entries(caseRow.window)){
            const decision=caseRow.run.decisions[s]
            if(!decision||!panel.has(id)||!['unknown','partial'].includes(decision.state))continue
            if(['ambiguous_query','unresolved_query_terms','missing_query_condition','unsupported_relation','missing_target'].includes(decision.reason)){structural++;continue}
            const unresolved=Object.entries(decision.conditions).filter(([,check])=>check.state!=='supported')
            if(unresolved.length!==1||unresolved[0][1].state!=='unknown')continue
            const [conditionKey,check]=unresolved[0], condition=target(sourceQuery,conditionKey,check)
            if(!condition)continue
            const visual=refs.cases[panel.get(id).alias], expectation=grades.get(caseRow.query_id).get(id)
            let expected='unjudged'
            if(expectation==='full')expected='supported'
            else if(condition[0]==='format'&&visual.type!=='unknown')expected=visual.type==='photo'?'supported':'contradicted'
            else if(condition[0]==='background'&&visual.background?.state==='known'){
                const colors=visual.background.colors.map(x=>x==='gold'?'yellow':x)
                expected=colors.includes(condition[1])?(new Set(colors).size===1?'supported':'unknown'):'contradicted'
            }
            const chosenTask=addTask(caseRow.id,id,conditionKey,...condition,expected,check.reason)
            if(chosenTask)chosen.push(chosenTask.id)
            if(chosen.length===3)break
        }
    }
    return {chosen,structural,already_enough:caseRow.run.shown.length>=protocol.enough_supported}
}
for(const row of rb.filter(row=>row.kind==='regression')){
    const query=f.get(row.id)
    const c={id:row.id,query_id:row.id,query:query.query,structure:query.structure,window:row.window,run:row.runs.D_all}
    cases.push({...c,...planned(c)})
}
for(const id of protocol.augmented){
    const row=rb.find(row=>row.kind==='attribute'&&row.variant==='D'&&row.id===id), query=f.get(id)
    assert(row)
    const window=Object.fromEntries(row.merged.slice(0,10).map((id,i)=>[`s${i+1}`,id]))
    // The current labels are frozen now. PHP computes the decisions for these windows with the existing qualifier.
    cases.push({id:`X-${id}`,query_id:id,query:query.query,structure:query.structure,window,chosen:[],already_enough:row.selected.length>=protocol.enough_supported})
}
for(const group of protocol.diagnostics){
    assert(group.checks.length<=3)
    for(const [id,kind,value,expected] of group.checks)assert(addTask(group.id,id,'control',kind,value,expected,'predeclared_control'))
}
assert(tasks.length&&tasks.length<=protocol.max_panel_calls_per_variant)
const plan={protocol_sha256:sha256(protocolBytes),metadata_sha256:source.metadata_sha256,r3b_sha256:sha256(pin(b,'vision.ndjson')),
    prior_queue_sha256:sha256(queue),holdout_sha256:source.holdout_sha256,holdout_executed:false,model_digest:source.vision_digest,
    reference_sha256:sha256(pin(b,'reference.local.json')),submissions:r3a.independent_review.submissions,protocol,cases,tasks}
mkdirSync(output)
writeFileSync(join(output,'plan.json'),jsonBytes(plan),{flag:'wx'})
const supplement=join(output,'review','supplement');mkdirSync(join(supplement,'images'),{recursive:true})
const extra=tasks.filter(t=>['U01','U02'].includes(t.case_id)).map(t=>({opaque:sha256('r4:'+t.id+':'+t.identity.original_sha256).slice(0,14),
    query:protocol.diagnostics.find(g=>g.id===t.case_id).query.split(' · ')[0], task:t}))
for(const x of extra){
    const img=`review/packet/images/${x.task.alias}.jpg`
    pin(a,img);copyFileSync(join(a,img),join(supplement,'images',x.opaque+'.jpg'))
}
const blind=extra.map(x=>({alias:x.opaque,image:`images/${x.opaque}.jpg`,query:x.query}))
writeFileSync(join(supplement,'queue.json'),jsonBytes(blind),{flag:'wx'})
writeFileSync(join(supplement,'ratings-template.json'),jsonBytes({queue_sha256:sha256(jsonBytes(blind)),reviewer:'',ratings:Object.fromEntries(blind.map(x=>[x.alias,null]))}),{flag:'wx'})
writeFileSync(join(output,'review','key.local.json'),jsonBytes(Object.fromEntries(extra.map(x=>[x.opaque,x.task.id]))),{flag:'wx'})
writeFileSync(join(supplement,'review.html'),`<!doctype html><html lang="ru"><meta charset="utf-8"><title>Оценка фона</title><h1>Оценка фона</h1><p>Заполните отдельную копию ratings-template.json. Оценка full — цвет фона подтверждается, irrelevant — явно другой фон, unjudged — если цвет или граница фона неясны.</p>${blind.map(x=>`<figure><img src="${x.image}" width="320" alt=""><figcaption>${x.query} · ${x.alias}</figcaption></figure>`).join('')}`,{flag:'wx'})
console.log(JSON.stringify({tasks:tasks.length,online:tasks.filter(t=>t.reason!=='predeclared_control').length,windows:cases.length,supplement:extra.length}))
