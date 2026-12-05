import assert from 'node:assert/strict'
import {existsSync,readFileSync,writeFileSync} from 'node:fs'
import {join} from 'node:path'
import {jsonBytes,readJson,sha256} from './relevance-review/unified-data.mjs'

const [base,out] = process.argv.slice(2)
if(!out)throw Error('Pass the stage directory and the R4 output directory')
const r2=join(base,'5.4-2c-r2c-2'), r3a=join(base,'5.4-2c-r3a'),r3b=join(base,'5.4-2c-r3b')
const read=name=>readFileSync(join(out,name))
const parse=bytes=>JSON.parse(bytes.toString().replace(/^\uFEFF/,''))
const rows=bytes=>bytes.toString().replace(/^\uFEFF/,'').trim().split(/\r?\n/).map(JSON.parse)
const plan=parse(read('plan.json')), before=parse(read('gate-before.json')), after=parse(read('gate-after.json'))
const factors=rows(read('factors.ndjson')), vision=rows(read('vision.ndjson'))
const root=readJson(join(r2,'manifest.json'))
const pinned=name=>{
    const bytes=readFileSync(join(r2,name)); assert.equal(sha256(bytes),root.sha256[name]);return parse(bytes)
}
for(const probe of [before,after,factors[0],vision[0]])assert.equal(probe.plan_sha256,sha256(read('plan.json')))
assert.equal(plan.holdout_executed,false)
assert.equal(plan.holdout_sha256,sha256(readFileSync(join(base,'5.4-2c-r1','protocol.json'))))
assert.equal(factors[0].vision_sha256,sha256(read('vision.ndjson')))
assert.equal(plan.r3b_sha256,sha256(readFileSync(join(r3b,'vision.ndjson'))))
assert.equal(plan.prior_queue_sha256,sha256(readFileSync(join(r3a,'review/packet/queue.json'))))
assert.equal(vision.at(-1).analyses,2*plan.tasks.length)
assert.equal(vision[0].model_digest,vision.at(-1).digest)
assert.equal(factors.at(-1).queries,24)
assert.equal(plan.submissions,0)
const integrity=parse(read('integrity.json'))
assert.deepEqual(integrity,readJson(join(r3b,'wire-integrity-after.json')))
const grades=new Map(pinned('inputs.json').cases.map(row=>[row.id,new Map(Object.entries(row.extended_labels??row.labels??{}).map(([id,grade])=>[Number(id),grade]))]))
const key=pinned('visual/key.local.json').key
const ratings=pinned('visual/ratings.local.json')
for(const [alias,rating] of Object.entries(ratings.ratings))grades.get(key[alias].case).set(key[alias].artwork,rating.label)
for(const row of ratings.catalog_checks??[])grades.get(row.case).set(key[row.original_pair].artwork,row.label)
const count=(list,fn)=>list.filter(fn).length
const sum=values=>values.reduce((a,b)=>a+b,0)
const ratio=(numerator,denominator)=>({numerator,denominator})
const labels=values=>Object.fromEntries([...new Set(values)].map(value=>[value,count(values,v=>v===value)]))
const latency=values=>{
    const sorted=values.filter(Number.isFinite).sort((a,b)=>a-b)
    return {n:sorted.length,p50_ms:sorted[Math.ceil(sorted.length*.5)-1]??null,p95_ms:sorted[Math.ceil(sorted.length*.95)-1]??null}
}
const volume=values=>{const x=latency(values);return {n:x.n,p50_bytes:x.p50_ms,p95_bytes:x.p95_ms}}
const tasks=factors.filter(row=>row.kind==='task')
const queries=factors.filter(row=>row.kind==='query')
const analyses=vision.filter(row=>row.kind==='analysis')
const requests=vision.filter(row=>row.kind==='http')
const modes=['A','B','C','D','E','Oracle']
function judgments(rows,mode){
    const known=rows.filter(row=>['supported','contradicted'].includes(row.expected))
    const observed=state=>count(rows,row=>row.decisions[mode]===state)
    return {pairs:rows.length,definite_reference:known.length,
        positives:count(known,row=>row.expected==='supported'),negatives:count(known,row=>row.expected==='contradicted'),
        correct_support:count(known,row=>row.expected==='supported'&&row.decisions[mode]==='supported'),
        false_support:count(known,row=>row.expected==='contradicted'&&row.decisions[mode]==='supported'),
        correct_exclusion:count(known,row=>row.expected==='contradicted'&&row.decisions[mode]==='contradicted'),
        false_exclusion:count(known,row=>row.expected==='supported'&&row.decisions[mode]==='contradicted'),
        unknown:observed('unknown'),unknown_on_definite:count(known,row=>row.decisions[mode]==='unknown'),
        reported_on_uncertain:count(rows,row=>row.expected==='unknown'&&['supported','contradicted'].includes(row.decisions[mode])),
        reported_on_unjudged:count(rows,row=>row.expected==='unjudged'&&['supported','contradicted'].includes(row.decisions[mode])),
        unjudged:count(rows,row=>row.expected==='unjudged')}
}
const taskMetrics=group=>Object.fromEntries(modes.map(mode=>[mode,judgments(group,mode)]))
const grade=(query,id)=>grades.get(query.query_id)?.get(id)??'unjudged'
const oracle=row=>Object.values(row.window).filter(id=>grade(row,id)==='full').slice(0,5)
const historical=queries.filter(row=>row.id===row.query_id)
const augmented=queries.filter(row=>row.id!==row.query_id)
const allKnown=sum([...grades.values()].map(g=>count([...g.values()],y=>y==='full')))
const baselines=['A','B','C','Oracle']
const oldFull=(row,id)=>row.baseline.A.shown.includes(id)&&grade(row,id)==='full'
function selection(group,select,baseline=true){
    const outcomes=group.map(row=>[row,select(row)])
    const cards=outcomes.flatMap(([row,profile])=>profile.shown.map(id=>[row,id]))
    const full=count(cards,([row,id])=>grade(row,id)==='full')
    const present=sum(group.map(row=>count(Object.values(row.window),id=>grade(row,id)==='full')))
    const negativeCases=group.filter(row=>['D01','D08','C01','C08','N22'].includes(row.query_id)&&!Object.values(row.window).some(id=>grade(row,id)==='full'))
    const allowed=outcomes.flatMap(([,p])=>p.resolved??[])
    return {full:ratio(full,cards.length),known_window_recall:ratio(full,present),precision_at5:ratio(full,5*group.length),
        previous_retained:ratio(count(cards,([row,id])=>oldFull(row,id)),sum(group.map(row=>count(row.baseline.A.shown,id=>oldFull(row,id))))),
        newly_full_vs_C:count(cards,([row,id])=>grade(row,id)==='full'&&!row.baseline.C.shown.includes(id)),
        false_supported:count(cards,([row,id])=>['irrelevant','partial'].includes(grade(row,id))),
        unjudged:count(cards,([row,id])=>grade(row,id)==='unjudged'),
        refusals:ratio(count(outcomes,([row,p])=>negativeCases.includes(row)&&p.shown.length===0),negativeCases.length),
        unknown:baseline?null:sum(outcomes.map(([,p])=>p.unknown??0)),
        calls:sum(outcomes.map(([,p])=>p.calls??0)),
        replay_gate_exceeds:count(outcomes,([row,p])=>!baseline&&(p.calls??0)<p.allowed&&p.elapsed_ms>=0),
        resolved:allowed.length,resolved_conflicts:count(allowed,row=>['v1_v2_conflict','conflicting_metadata'].includes(row.before))}
}
function ranking(group){
    return {baseline:Object.fromEntries(baselines.map(mode=>[mode,selection(group,row=>mode==='Oracle'?{shown:oracle(row)}:row.baseline[mode])])),
        r4:Object.fromEntries(['D','E'].map(mode=>[mode,Object.fromEntries(plan.protocol.budgets.map(budget=>[budget,
            Object.fromEntries(plan.protocol.policies.map(policy=>[policy,Object.fromEntries(['primary','presence'].map(intent=>[intent,
                selection(group,row=>({...row.r4[mode][budget][policy][intent],allowed:Math.min(budget,row.chosen.length)}),false)]))]))]))]))}
}
function model(mode){
    const received=analyses.filter(row=>row.variant===mode)
    const verified=tasks.filter(row=>row.verified[mode])
    return {payload_valid:ratio(count(received,row=>row.record!==null),received.length),validated:ratio(verified.length,received.length),
        calls:sum(received.map(row=>row.attempts.length)),retries:count(received,row=>row.attempts.length>1),
        error:labels(received.filter(row=>row.error!==null).map(row=>row.error)),model_time:latency(received.map(row=>row.elapsed_ms)),
        input_image:volume(received.map(row=>row.image_bytes)),prompt_json:volume(received.map(row=>row.prompt_bytes)),
        request_json:volume(received.map(row=>row.attempts[0]?.request_bytes)),response_json:volume(received.map(row=>row.attempts[0]?.response_bytes))}
}
function http(mode){
    const sample=requests.filter(row=>row.variant===mode), active=sample.filter(row=>row.rows.length>0)
    return {all:latency(sample.map(row=>row.wall_ms)),with_vision:latency(active.map(row=>row.wall_ms)),
        warm_active:latency(active.filter(row=>row.model_before.state==='warm').map(row=>row.wall_ms)),
        cold_active:latency(active.filter(row=>row.model_before.state==='cold').map(row=>row.wall_ms)),
        no_vision:latency(sample.filter(row=>!row.rows.length).map(row=>row.wall_ms)),
        calls:sum(sample.map(row=>sum(row.rows.map(result=>result.attempts.length)))),timeouts:sum(sample.map(row=>count(row.rows,result=>result.error==='time_budget'))),
        http_errors:count(sample,row=>row.http!==200),over_8s:count(sample,row=>row.wall_ms>8000),
        unchecked_by_deadline:sum(sample.map(row=>row.remaining_unchecked)),
        active_call_distribution:labels(active.map(row=>sum(row.rows.map(task=>task.attempts.length))))}
}
const host=existsSync(join(out,'host-resource.ndjson'))?rows(read('host-resource.ndjson')):[]
const observed=host.filter(row=>analyses.some(call=>{const start=Date.parse(call.started_at), point=Date.parse(row.time);return point>=start&&point<=start+call.elapsed_ms}))
const resources={samples:host.length,active_samples:observed.length,active_gpu_percent:latency(observed.map(row=>row.gpu_percent)).p50_ms,
    max_gpu_percent:observed.length?Math.max(...observed.map(row=>row.gpu_percent)):null,
    active_gpu_mib:latency(observed.map(row=>row.gpu_used_mib)).p50_ms,active_ram_mib:latency(observed.map(row=>row.host_used_mib)).p50_ms,
    model_vram:vision.at(-1).resident.vram_bytes}
const result={ tasks:taskMetrics(tasks), by_feature:Object.fromEntries(['format','background','presence','role'].map(kind=>[kind,taskMetrics(tasks.filter(row=>row.feature===kind))])),
    same_model_agreement:ratio(count(tasks,row=>row.decisions.D===row.decisions.E),tasks.length),
    same_definite:count(tasks,row=>row.decisions.D===row.decisions.E&&row.decisions.D!=='unknown'),
    same_unknown:count(tasks,row=>row.decisions.D==='unknown'&&row.decisions.E==='unknown'),
    cohort:{historical:ranking(historical),augmented:ranking(augmented)},all_known_catalog_pairs:allKnown,
    stages:{selected:count(tasks,row=>row.reason!=='predeclared_control'),skipped_enough:count(queries,row=>row.already_enough),
        structural_candidates:sum(queries.map(row=>row.structural)),outside_retrieval:count(historical,row=>['D08','N18'].includes(row.id)&&oracle(row).length===0),
        access_denied:after.denied,verified_originals:factors[0].verified_originals},
    model:Object.fromEntries(['D','E'].map(mode=>[mode,model(mode)])),http:Object.fromEntries(['D','E'].map(mode=>[mode,http(mode)])),resources,
    reference:{independent_submissions:0,prior_queue_sha256:plan.prior_queue_sha256,
        supplement_sha256:sha256(read('review/supplement/queue.json')),supplement_pairs:4},
    integrity,decision:{integration:'D',active:'V1 R3A',next:'5.4-2D-1',holdout_executed:false},
}
writeFileSync(join(out,'metrics.json'),jsonBytes(result),{flag:'wx'})
