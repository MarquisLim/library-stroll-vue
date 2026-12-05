import assert from 'node:assert/strict'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [archive, r3a, output] = process.argv.slice(2)
if (!output) throw Error('Pass R2C-2, R3A and the R3B output directory')
const raw = (dir, file) => readFileSync(join(dir,file))
const json = (dir, file) => readJson(join(dir,file))
const rows = bytes => bytes.toString().replace(/^\uFEFF/,'').trim().split(/\r?\n/).map(JSON.parse)
const source = json(archive,'manifest.json')
const pinned = file => {
    const bytes = raw(archive,file)
    assert.equal(sha256(bytes),source.sha256[file])
    return JSON.parse(bytes.toString().replace(/^\uFEFF/,''))
}
const factors = rows(raw(output,'factors.ndjson'))
const vision = rows(raw(output,'vision.ndjson'))
const input = json(output,'inputs.json')
const ref = json(output,'reference.local.json')
const wire = rows(raw(output,'wire.ndjson'))
const archived = json(r3a,'manifest.json')
const protocol = readFileSync(new URL('assistant-typed-visual-protocol.json',import.meta.url))
assert.equal(factors[0].input_sha256,sha256(raw(output,'inputs.json')))
assert.equal(factors[0].reference_sha256,sha256(raw(output,'reference.local.json')))
assert.equal(factors[0].vision_sha256,sha256(raw(output,'vision.ndjson')))
assert.equal(factors[0].protocol_sha256,sha256(protocol))
assert.equal(input.holdout_executed,false)
assert.equal(archived.holdout_sha256,input.holdout_sha256)
assert.equal(archived.sha256['frozen.json'],input.panel_sha256)
assert.equal(ref.queue_sha256,input.queue_sha256)
assert.equal(ref.independent_human,false)
assert.equal(vision.at(-1).analyses,94)
assert.equal(wire.at(-1).cases,48)
const integrity = json(output,'wire-integrity-after.json')
assert.deepEqual(integrity,json(output,'wire-integrity-before.json'))
assert.deepEqual(integrity,json(r3a,'wire-integrity-after.json'))

const spec = pinned('inputs.json')
const label = new Map(spec.cases.map(row=>[row.id,new Map(Object.entries(row.extended_labels??row.labels??{}).map(([id,grade])=>[Number(id),grade]))]))
const blindKey = pinned('visual/key.local.json').key
const rating = pinned('visual/ratings.local.json')
for (const [alias, grade] of Object.entries(rating.ratings)) {
    const {case:id,artwork} = blindKey[alias]
    const old = label.get(id).get(artwork)
    assert(!old || old==='unjudged' || old===grade.label)
    label.get(id).set(artwork,grade.label)
}
for (const item of rating.catalog_checks??[]) label.get(item.case).set(blindKey[item.original_pair].artwork,item.label)

const modes = ['A','B','C','D','Oracle']
const analysis = vision.filter(row=>row.kind==='analysis')
const panel = factors.filter(row=>row.kind==='panel')
const regression = factors.filter(row=>row.kind==='regression')
const controls = factors.filter(row=>row.kind==='control')
const branch = factors.filter(row=>row.kind==='attribute')
const count = (rows,fn) => rows.filter(fn).length
const sum = xs => xs.reduce((a,b)=>a+b,0)
const ratio = (numerator,denominator) => ({numerator,denominator})
const fraction = (a,b) => b ? a/b : null
const counts = xs => Object.fromEntries([...new Set(xs)].map(x=>[x,count(xs,y=>y===x)]))
function describe(values) {
    const xs = values.filter(Number.isFinite).sort((a,b)=>a-b)
    return {n:xs.length,p50_ms:xs[Math.ceil(xs.length*.5)-1]??null,p95_ms:xs[Math.ceil(xs.length*.95)-1]??null}
}
function volume(values) {
    const stats = describe(values)
    return {n:stats.n,p50_bytes:stats.p50_ms,p95_bytes:stats.p95_ms}
}
const score = (tp,predicted,reference) => ({precision:ratio(tp,predicted),recall:ratio(tp,reference),f1:fraction(2*tp,predicted+reference),
    false_positive:predicted-tp,false_negative:reference-tp})
const formatNames = ['photo','painting','drawing','engraving','illustration','render','mixed','other','unknown']
const type = label => ({ photograph:'photo', print:'engraving', digital_illustration:'illustration', rendering:'render' })[label]??label
const canonicalColors = colors => [...new Set(colors.map(c=>c==='gold'?'yellow':c))].sort()
const outcome = (row,mode) => mode==='Oracle' ? {type:ref.cases[row.alias].type,
    background:ref.cases[row.alias].background??{state:'unknown',colors:[]},
    subjects:Object.fromEntries(ref.cases[row.alias].subjects.map(item=>[item.name,item.role])),valid:true} : row.observed[mode]

function format(mode) {
    const graded = panel.filter(row=>ref.cases[row.alias].type!=='unknown')
    const rows = formatNames.slice(0,6)
    const matrix = Object.fromEntries(rows.map(expected=>[expected,Object.fromEntries(formatNames.map(observed=>[observed,
        count(graded,row=>ref.cases[row.alias].type===expected&&type(outcome(row,mode).type)===observed)]))]))
    const per_type = Object.fromEntries(rows.map(key=>[key,score(matrix[key][key],sum(Object.values(matrix).map(row=>row[key])),sum(Object.values(matrix[key])))]))
    const macro = Object.values(per_type).filter(row=>row.recall.denominator>0)
    const correct = count(graded,row=>ref.cases[row.alias].type===type(outcome(row,mode).type))
    const predicted = count(graded,row=>outcome(row,mode).type!=='unknown')
    return { ...score(correct,predicted,graded.length),matrix,per_type,macro_f1:fraction(sum(macro.map(row=>row.f1)),macro.length),
        macro_classes:macro.length,unknown:ratio(count(panel,row=>outcome(row,mode).type==='unknown'),panel.length),
        predicted_on_unjudged:count(panel,row=>ref.cases[row.alias].type==='unknown'&&outcome(row,mode).type!=='unknown'),
        coverage:counts(panel.map(row=>type(outcome(row,mode).type))), invalid:count(panel,row=>!outcome(row,mode).valid) }
}
function background(mode) {
    const graded = panel.filter(row=>ref.cases[row.alias].background!==null)
    const colors = graded.filter(row=>['known','absent'].includes(ref.cases[row.alias].background.state))
    const refs = sum(colors.map(row=>canonicalColors(ref.cases[row.alias].background.colors).length))
    const found = sum(colors.map(row=>canonicalColors(outcome(row,mode).background.colors).length))
    const hit = sum(colors.map(row=>count(canonicalColors(outcome(row,mode).background.colors),color=>canonicalColors(ref.cases[row.alias].background.colors).includes(color))))
    const states = ['known','ambiguous','absent','unknown']
    const matrix = Object.fromEntries(states.map(expected=>[expected,Object.fromEntries(states.map(observed=>[observed,
        count(graded,row=>ref.cases[row.alias].background.state===expected&&outcome(row,mode).background.state===observed)]))]))
    return { ...score(hit,found,refs),state_accuracy:ratio(sum(states.map(state=>matrix[state][state])),graded.length),matrix,
        color_pairs:colors.length, coverage:counts(panel.map(row=>outcome(row,mode).background.state)),
        unjudged:panel.length-graded.length,affirmative_on_ambiguous:matrix.ambiguous.known }
}
function subjects(mode) {
    const pairs = panel.flatMap(row=>ref.cases[row.alias].subjects.map(expected=>({expected:expected.role,observed:outcome(row,mode).subjects[expected.name]??'unknown'})))
    const labels = ['primary','secondary','incidental','absent','unknown']
    const matrix = Object.fromEntries(labels.map(expected=>[expected,Object.fromEntries(labels.map(observed=>[observed,
        count(pairs,row=>row.expected===expected&&row.observed===observed)]))]))
    const roles = labels.slice(0,3)
    const scored = Object.fromEntries(roles.map(role=>[role,score(matrix[role][role],count(pairs,row=>row.observed===role),count(pairs,row=>row.expected===role))]))
    return { ...score(sum(roles.map(role=>matrix[role][role])),count(pairs,row=>roles.includes(row.observed)),count(pairs,row=>roles.includes(row.expected))),
        named_pairs:pairs.length, matrix,per_role:scored, unknown:ratio(count(pairs,row=>row.observed==='unknown'),pairs.length),
        primary_false_positive:scored.primary.false_positive,unjudged_images:count(panel,row=>ref.cases[row.alias].subjects.length===0) }
}

const variants = ['A','B','C_type','C_type_background','C_all','D_type','D_type_background','D_all','Oracle']
const grade = (row,id) => row.kind==='regression' ? label.get(row.id).get(id)??'unjudged'
    : row.known_full.includes(id)?'full':row.judged.includes(id)?'irrelevant':'unjudged'
const selected = (row,variant) => variant==='Oracle' ? Object.values(row.window).filter(id=>grade(row,id)==='full').slice(0,5)
    : row.runs[variant].shown.map(card=>card.id)
function qualifications(group,variant) {
    const cards = group.flatMap(row=>selected(row,variant).map(id=>grade(row,id)))
    const full = count(cards,x=>x==='full')
    const known = sum(group.map(row=>count(Object.values(row.window),id=>grade(row,id)==='full')))
    const previous = group.flatMap(row=>selected(row,'B').filter(id=>grade(row,id)==='full').map(id=>[row,id]))
    const decisions = variant==='Oracle'?[]:group.flatMap(row=>Object.values(row.runs[variant].decisions))
    return {full:ratio(full,cards.length),precision_at5:ratio(full,group.length*5),known_in_window:ratio(full,known),
        retained:ratio(count(previous,([row,id])=>selected(row,variant).includes(id)),previous.length),
        unjudged:count(cards,x=>x==='unjudged'),false_supported:count(cards,x=>['partial','irrelevant'].includes(x)),
        conflicts:sum(decisions.map(row=>count(Object.values(row.conditions),c=>c.reason==='v1_v2_conflict'))),
        typed_confirmations:sum(decisions.map(row=>count(Object.values(row.conditions),c=>c.state==='supported'&&c.evidence.some(e=>e.typed_key)))),
        qualified_unknown:ratio(count(decisions,row=>row.state==='unknown'),decisions.length),
        typed_proof_cards:variant==='Oracle'?0:sum(group.map(row=>Object.keys(row.runs[variant].proofs??{}).length)),
        qualification_ms:describe(variant==='Oracle'?[]:group.map(row=>row.runs[variant].ms)) }
}

const known = sum([...label.values()].map(rows=>count([...rows.values()],x=>x==='full')))
const groups = Object.fromEntries(['C','D'].map(mode=>{
    const rows = branch.filter(row=>row.variant===mode)
    const before = k => sum(rows.map(row=>count(row.archived.slice(0,k),id=>label.get(row.id).get(id)==='full')))
    const after = k => sum(rows.map(row=>count(row.merged.slice(0,k),id=>label.get(row.id).get(id)==='full')))
    const byCase = new Map(regression.map(row=>[row.id,selected(row,'B').filter(id=>grade(row,id)==='full')]))
    const retained = sum(rows.map(row=>count(byCase.get(row.id),id=>row.selected.some(card=>card.id===id))))
    const finals = rows.flatMap(row=>row.selected.map(card=>label.get(row.id).get(card.id)??'unjudged'))
    return [mode,{added_branch:sum(rows.map(row=>row.added_to_branch.length)),different_rag_windows:count(rows,row=>JSON.stringify(row.archived.slice(0,10))!==JSON.stringify(row.merged.slice(0,10))),
        before10:ratio(before(10),known),after10:ratio(after(10),known),before20:ratio(before(20),known),after20:ratio(after(20),known),
        final_full:count(finals,x=>x==='full'),final_cards:finals.length,retained:ratio(retained,sum([...byCase.values()].map(list=>list.length))),
        final_false_supported:count(finals,x=>['partial','irrelevant'].includes(x)),final_unjudged:count(finals,x=>x==='unjudged'),
        bounded_branch_ms:describe(rows.map(row=>row.elapsed_ms))}]
}))
const extraction = Object.fromEntries(['C','D'].map(mode=>{
    const rows = analysis.filter(row=>row.variant===mode)
    const attempts = rows.flatMap(row=>row.attempts)
    assert.equal(rows.length,47)
    return [mode,{valid:ratio(count(rows,row=>row.record!==null),47), errors:counts(rows.filter(row=>row.error!==null).map(row=>row.error)),
        attempt_outcomes:counts(attempts.map(row=>row.outcome)),attempts:attempts.length,retries:count(rows,row=>row.attempts.length>1),
        elapsed:describe(rows.map(row=>row.elapsed_ms)),image_bytes:volume(rows.map(row=>row.image_bytes)),
        request_base64_bytes:volume(rows.map(row=>row.base64_bytes)),hints_utf8_bytes:volume(rows.map(row=>row.hints_bytes)),
        metadata_bytes:volume(rows.filter(row=>row.record).map(row=>row.record_bytes)),panel_wall_ms:sum(rows.map(row=>row.elapsed_ms))}]
}))

const requests = wire.filter(row=>row.kind==='http')
const mapping = new Map(input.images.map(row=>[row.artwork_id,row.alias]))
const liveType = {V01:'photo',V02:'photo',V03:'drawing',V04:'painting'}
function live(mode) {
    const group = requests.filter(row=>row.profile===`R3B_${mode}`)
    const mediaRows = group.filter(row=>liveType[row.id])
    const rows = mediaRows.flatMap(row=>{
        const judged = row.shown_panel.map(id=>ref.cases[mapping.get(id)].type).filter(type=>type!=='unknown')
        return [{correct:count(judged,type=>type===liveType[row.id]),judged:judged.length,unjudged:row.shown-judged.length,shown:row.shown}]
    })
    return {real_http:describe(group.map(row=>row.wall_ms)),kernel:describe(group.map(row=>row.kernel_ms)),
        hybrid:describe(group.map(row=>row.hybrid_ms)),attribute:describe(group.map(row=>row.attribute_ms)),load_and_verify:describe(group.map(row=>row.metadata_ms)),
        qualification:describe(group.map(row=>row.qualify_ms)),errors:count(group,row=>row.http!==200),
        four_format_requests:{correct_of_judged:ratio(sum(rows.map(row=>row.correct)),sum(rows.map(row=>row.judged))),
            unjudged:sum(rows.map(row=>row.unjudged)),shown:sum(rows.map(row=>row.shown)),requests:mediaRows.length} }
}
const livePairs = [...new Set(requests.map(row=>row.id))].map(id=>{
    const group = requests.filter(row=>row.id===id)
    return {id,same_window:new Set(group.map(row=>row.window_sha256)).size===1,same_output:new Set(group.map(row=>row.shown_sha256)).size===1}
})
const diagnostics = [35,281,286,288,292,294,344].map(id=>{
    const row=panel.find(x=>x.id===id)
    return {id,reference:ref.cases[row.alias],outputs:row.observed}
})
const resourceFiles = ['resource-probe.ndjson','resource-samples.ndjson']
const resource = resourceFiles.every(file=>existsSync(join(output,file))) ? (()=>{
    const probe = rows(raw(output,resourceFiles[0])).filter(row=>row.kind==='analysis')
    const recorded = rows(raw(output,resourceFiles[1]))
    assert.equal(probe.length,6)
    const active = recorded.filter(row=>probe.some(call=>{
        const started=Date.parse(call.started_at), sample=Date.parse(row.time)
        return sample>=started&&sample<=started+call.elapsed_ms
    }))
    const range = key => {
        const values=active.map(row=>row[key]).sort((a,b)=>a-b)
        return {n:values.length,min:values[0]??null,median:values[Math.ceil(values.length*.5)-1]??null,max:values.at(-1)??null}
    }
    return {images:3,analyses:probe.length,all_samples:recorded.length,active_samples:active.length,
        gpu_percent:range('gpu_percent'),gpu_used_mib:range('gpu_used_mib'),host_used_mib:range('host_used_mib')}
})() : null
const results = { format:Object.fromEntries(modes.map(mode=>[mode,format(mode)])),background:Object.fromEntries(modes.map(mode=>[mode,background(mode)])),
    subjects:Object.fromEntries(modes.map(mode=>[mode,subjects(mode)])),
    fixed:Object.fromEntries(variants.map(mode=>[mode,qualifications(regression,mode)])),
    diagnostic_controls:Object.fromEntries(variants.map(mode=>[mode,qualifications(controls,mode)])),
    controls_by_query:controls.map(row=>({id:row.id,known:row.known_full,shown:Object.fromEntries(variants.map(mode=>[mode,selected(row,mode)]))})),
    attribute:groups, extraction, live:Object.fromEntries(['B','C','D'].map(mode=>[mode,live(mode)])),
    live_pairs:livePairs, resident:vision.filter(row=>row.kind==='resident'), resource_probe:resource, diagnostics,
    integrity, verified_originals:factors[0].verified_originals, reference:{images:panel.length,independent_human:false,submissions:json(r3a,'review/status.json').submissions},
    branch_queries:branch.filter(row=>row.panel_candidates.length).map(row=>({case:row.id,variant:row.variant,added:row.added_to_branch,rank10:row.merged.slice(0,10)})) }
writeFileSync(join(output,'metrics.json'),jsonBytes(results),{flag:'wx'})
