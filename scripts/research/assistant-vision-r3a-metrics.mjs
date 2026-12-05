import assert from 'node:assert/strict'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [r1, r2c2, prior, output] = process.argv.slice(2)
if (!output) throw Error('Pass R1, R2C-2, R2C-2F and the R3A output directory')
const json = (dir, file) => readJson(join(dir,file))
const ndjson = data => data.toString().replace(/^\uFEFF/,'').trim().split(/\r?\n/).map(JSON.parse)
const checked = (dir,file) => {
    const data = readFileSync(join(dir,file))
    assert.equal(sha256(data),json(dir,'manifest.json').sha256[file])
    return data
}
const locals = file => readFileSync(join(output,file))
const frozen = json(output,'frozen.json')
const factor = ndjson(locals('factors.ndjson'))
const metadata = ndjson(locals('metadata.ndjson'))[0]
assert.equal(factor[0].frozen_sha256,sha256(locals('frozen.json')))
assert.equal(factor[0].metadata_sha256,sha256(locals('metadata.ndjson')))
assert.equal(sha256(readFileSync(join(r1,'protocol.json'))),frozen.holdout_sha256)
assert.equal(sha256(checked(prior,'factors.ndjson')),frozen.factors_sha256)
const originals = new Map(ndjson(checked(r1,'catalog.ndjson')).filter(row=>row.kind==='work').map(row=>[row.id,row]))
const legacyRetrieval = ndjson(checked(r2c2,'retrieval.ndjson'))
const baseline = new Map(legacyRetrieval.filter(row=>row.kind==='case').map(row=>[row.id,row.rankings.E]))
const input = JSON.parse(checked(r2c2,'inputs.json'))
const labels = new Map(input.cases.map(row=>[row.id,new Map(Object.entries(row.extended_labels??row.labels??{}).map(([id,label])=>[Number(id),label]))]))
const key = JSON.parse(checked(r2c2,'visual/key.local.json')).key
const ratings = JSON.parse(checked(r2c2,'visual/ratings.local.json'))
for (const [alias, rating] of Object.entries(ratings.ratings)) {
    const {case:id,artwork} = key[alias]
    const old = labels.get(id).get(artwork)
    assert(!old || old==='unjudged' || old===rating.label)
    labels.get(id).set(artwork,rating.label)
}
for (const entry of ratings.catalog_checks??[]) labels.get(entry.case).set(key[entry.original_pair].artwork,entry.label)

const reference = json(output,'development-reference.local.json')
assert.equal(reference.independent_human,false)
const samples = new Map(frozen.samples.map(row=>[row.id,row]))
const controls = factor.filter(row=>row.kind==='feature')
const media = factor.filter(row=>row.kind==='media')
const historical = factor.filter(row=>row.kind==='regression')
assert.deepEqual(factor.at(-1),{ kind:'completed', regressions:20,panel:47,controls:11 })
const counts = values => Object.fromEntries([...new Set(values)].map(value=>[value,values.filter(other=>other===value).length]))
const count = (values,test) => values.filter(test).length
const sum = values => values.reduce((a,b)=>a+b,0)
const ratio = (numerator,denominator) => ({numerator,denominator})
const fraction = (a,b) => b ? a/b : null
const latency = values => {
    const sorted = values.filter(Number.isFinite).sort((a,b)=>a-b)
    return { n:sorted.length, p50_ms:sorted[Math.ceil(sorted.length*.5)-1]??null, p95_ms:sorted[Math.ceil(sorted.length*.95)-1]??null }
}
const formatType = ['photo','painting','drawing','engraving','illustration','render','unknown']
const positive = (row,mode) => Object.entries(row.formats[mode]).filter(([,decision])=>decision.state==='confirmed').map(([name])=>name)
const typeOf = (row,mode) => {
    const hits = positive(row,mode)
    return hits.length===1 ? hits[0] : 'unknown'
}
const formatRows = media.map(row=>{
    const sample = samples.get(row.id)
    const grade = reference.media[sample.alias]
    assert(grade && formatType.includes(grade.type))
    const source = originals.get(row.id)
    const prose = source.summary??''
    const cues = {
        subject_inventory: source.objects.length>0, dominant_palette: source.colors.length>0,
        background_mention:/\b(?:background|backdrop)\b/i.test(prose),
        background_color_cue:/\b(?:red|blue|green|gray|grey|black|white|yellow|golden|brown|orange|purple|pink|beige|teal) (?:\w+ )?(?:background|backdrop)\b|\bbackground\b[^.!?]{0,45}\b(?:red|blue|green|gray|grey|black|white|yellow|golden|brown|orange|purple|pink|beige|teal)\b/i.test(prose),
        object_color_cue:/\b(?:red|blue|green|gray|grey|black|white|yellow|golden|brown|orange|purple|pink|beige|teal) (?:\w+ )?(?:bird|birds|jacket|dress|feathers|flowers|vase|cloak|hat|cap|wings|beak)\b/i.test(prose),
        count_cue:/\b(?:one|single|two|three|four|five|six|several|7|8|9)\s+(?:[a-z]+\s+)?(?:birds?|men|people|women|figures?|ships?|vases?|objects?|columns?|panels?|children|holes|poles)\b/i.test(prose),
        relation_cue:/\b(?:behind|above|below|beneath|beside|to the left of|to the right of|in front of)\b/i.test(prose),
        negative_cue:/\b(?:no|without|none)\b/i.test(prose),
        primary_secondary_cue:/\b(?:foreground|background|central|main subject|focal|alongside|behind)\b/i.test(prose),
    }
    const results = Object.fromEntries(['A','B','B_short'].map(mode=>[mode,typeOf(row,mode)]))
    const conflict = ['A','B'].some(mode=>Object.values(row.formats[mode]).some(decision=>decision.reason==='conflicting_metadata'))
    const errors = [grade.textual_cue==='absent'&&'A', results.B!=='unknown'&&results.B_short==='unknown'&&'B',
        grade.type!=='unknown'&&grade.textual_cue==='direct'&&results.B!==grade.type&&'C', grade.textual_cue==='wrong_scope'&&'D',
        (conflict || grade.textual_cue==='wrong_scope' && grade.type!=='unknown' && results.A!=='unknown' && results.A!==grade.type)&&'E',
        grade.type==='unknown'&&'F'].filter(Boolean)
    return { id:row.id,alias:sample.alias,stratum:sample.stratum,reference:grade,cues,results,errors }
})
const confusion = (rows, mode) => {
    const truth = rows.filter(row=>row.reference.type!=='unknown')
    const obtained = row => mode==='Oracle' ? row.reference.type : row.results[mode]
    const matrix = Object.fromEntries(formatType.slice(0,-1).map(label=>[label,Object.fromEntries(formatType.map(predicted=>[predicted,
        count(truth,row=>row.reference.type===label&&obtained(row)===predicted)]))]))
    const perType = Object.fromEntries(formatType.slice(0,-1).map(label=>{
        const tp = matrix[label][label]
        const predicted = sum(Object.values(matrix).map(row=>row[label]))
        const actual = sum(Object.values(matrix[label]))
        const falseNegative = actual-tp
        return [label,{precision:ratio(tp,predicted),recall:ratio(tp,actual),f1:fraction(2*tp,predicted+actual),
            explicit_wrong:actual-tp-matrix[label].unknown,abstentions:matrix[label].unknown,false_negative:falseNegative}]
    }))
    const macro = Object.values(perType).filter(row=>row.recall.denominator>0)
    const predicted = count(truth,row=>obtained(row)!=='unknown')
    const correct = count(truth,row=>obtained(row)===row.reference.type)
    return { per_type:perType,matrix, precision:ratio(correct,predicted),recall:ratio(correct,truth.length),
        f1:fraction(2*correct,predicted+truth.length),macro_f1:fraction(sum(macro.map(row=>row.f1)),macro.length),macro_classes:macro.length,
        unknown:ratio(count(rows,row=>obtained(row)==='unknown'),rows.length),
        on_unknown_reference:count(rows,row=>row.reference.type==='unknown'&&obtained(row)!=='unknown') }
}
const featureRows = controls.map(row=>{
    const ref = reference.feature[row.id]
    assert(ref)
    const states = Object.fromEntries(['A','B','B_short'].map(mode=>[mode,row[mode].decisions.s1?.state??'invalid_structure']))
    const condition = row.B.decisions.s1?.conditions
    return { case:row.id,work:row.work,feature:row.feature,reference:ref,states,
        reason:row.B.decisions.s1?.reason??null,fact_refs:[...new Set(Object.values(condition??{}).flatMap(c=>c.evidence.map(f=>f.fact_ref)))] }
})
function binary(rows,mode) {
    const adjudicated = rows.filter(row=>row.reference.expected!=='unknown')
    const positives = count(adjudicated,row=>row.reference.expected==='yes')
    const supports = row => mode==='Oracle' ? row.reference.expected==='yes' : row.states[mode]==='supported'
    const predicted = count(adjudicated,supports)
    const tp = count(adjudicated,row=>row.reference.expected==='yes'&&supports(row))
    return { precision:ratio(tp,predicted),recall:ratio(tp,positives),f1:fraction(2*tp,predicted+positives),
        missing_positives:positives-tp,false_supported:predicted-tp,
        uncertain:ratio(count(rows,row=>['unknown','partial','invalid_structure'].includes(row.states[mode])),rows.length) }
}
const readGrade = (query,id) => labels.get(query).get(id)??'unjudged'
const historicCards = (row,mode) => mode==='Oracle' ? Object.values(row.window).filter(id=>readGrade(row.id,id)==='full').slice(0,5)
    : row.runs[mode].shown.map(card=>card.id)
const knownFull = sum([...labels.values()].map(values=>count([...values.values()],value=>value==='full')))
function regression(mode) {
    const picked = historical.flatMap(row=>historicCards(row,mode).map(id=>readGrade(row.id,id)))
    const full = picked.filter(grade=>grade==='full').length
    const priorFull = historical.flatMap(row=>historicCards(row,'A').filter(id=>readGrade(row.id,id)==='full').map(id=>[row,id]))
    const knownAt = depth => sum(historical.map(row=>count(baseline.get(row.id).slice(0,depth),id=>readGrade(row.id,id)==='full')))
    return { pairs:200,final_full:ratio(full,picked.length),precision_at5:ratio(full,100),recall_known_final:ratio(full,knownFull),
        recall_at10:ratio(knownAt(10),knownFull),recall_at20:ratio(knownAt(20),knownFull),
        retained:ratio(count(priorFull,([row,id])=>historicCards(row,mode).includes(id)),priorFull.length),
        known_false_supported:count(picked,grade=>['irrelevant','partial'].includes(grade)),unjudged:count(picked,grade=>grade==='unjudged'),
        qualified_unknown:mode==='Oracle'?null:ratio(sum(historical.map(row=>row.runs[mode].states.unknown??0)),200),
        qualification_ms:mode==='Oracle'?null:latency(historical.map(row=>row.runs[mode].ms)),
    }
}
const wire = ndjson(locals('wire.ndjson'))
assert.equal(wire.at(-1).cases,32)
const integrity = json(output,'wire-integrity-after.json')
assert.deepEqual(integrity,json(output,'wire-integrity-before.json'))
assert.deepEqual(integrity,json(prior,'wire-integrity-after.json'))
const requests = wire.filter(row=>row.kind==='http')
const experiment = Object.fromEntries(['A','B'].map(mode=>{
    const rows = requests.filter(row=>row.profile===`R3A_${mode}`)
    assert.equal(rows.length,16)
    assert(rows.every(row=>row.vision_v1_matching===(mode==='B')))
    return [mode,{wall:latency(rows.map(row=>row.wall_ms)),first:latency(rows.filter(row=>row.temperature==='first_worker_request').map(row=>row.wall_ms)),
        subsequent:latency(rows.filter(row=>row.temperature==='subsequent').map(row=>row.wall_ms)),
        qualification:latency(rows.map(row=>row.stages.semantic_qualification?.ms)),
        by_query:rows.map(row=>({id:row.id,shown:row.shown,query_calls:row.query_calls,status:row.status})),
        db_model_calls:Object.fromEntries(['mysql','qdrant','ollama'].map(backend=>[backend,sum(rows.map(row=>row.counts[backend]))])),
        http_error:count(rows,row=>row.http!==200),technical_error:count(rows,row=>['qualification_unavailable','search_fallback'].includes(row.status))}]
}))
const matching = [...new Set(requests.map(row=>row.id))].map(id=>{
    const group = requests.filter(row=>row.id===id)
    return { id, same_retrieval:new Set(group.map(row=>row.retrieved_digest)).size===1,
        same_output:new Set(group.map(row=>row.shown_digest)).size===1,
        shown:counts(group.map(row=>`${row.profile}:${row.shown}`)) }
})
const state = json(output,'review/status.json')
assert.equal(state.submissions,0)
assert.equal(state.queue_sha256,sha256(locals('review/packet/queue.json')))
const comparison = {
    media:Object.fromEntries(['A','B','B_short','Oracle'].map(mode=>[mode,confusion(formatRows,mode)])),
    features:Object.fromEntries(['A','B','B_short','Oracle'].map(mode=>[mode,binary(featureRows,mode)])),
    feature_types:Object.fromEntries([...new Set(featureRows.map(row=>row.feature))].map(feature=>[feature,
        Object.fromEntries(['A','B','Oracle'].map(mode=>[mode,binary(featureRows.filter(row=>row.feature===feature),mode)]))])),
    regression:Object.fromEntries(['A','B','Oracle'].map(mode=>[mode,regression(mode)])),
    coverage:{ panel:frozen.samples.length,panel_frame:frozen.sample_frame,strata:frozen.strata,
        media_cues:counts(formatRows.map(row=>row.reference.textual_cue)), oracle_types:counts(formatRows.map(row=>row.reference.type)),
        all_lexical_cues:Object.fromEntries(Object.keys(formatRows[0].cues).map(cue=>[cue,count(formatRows,row=>row.cues[cue])])),
        positive_controls_with_direct_fact:ratio(count(featureRows,row=>row.reference.expected==='yes'&&row.reference.textual_cue==='direct'),
            count(featureRows,row=>row.reference.expected==='yes')),
        classification:counts(formatRows.flatMap(row=>row.errors)),
        panel_conflicting_format:ratio(count(formatRows,row=>row.errors.includes('E')),formatRows.length),
    },
    traces:{ format:formatRows,features:featureRows },
    wire:{ profiles:experiment,pairs:matching,identical_retrieval:ratio(count(matching,row=>row.same_retrieval),matching.length),
        identical_output:ratio(count(matching,row=>row.same_output),matching.length) },
    verified:{ all_originals:factor[0].works,panel:factor[0].panel, versions:counts(frozen.samples.map(row=>
        `${metadata.identity[row.id].metadata_schema}/${metadata.identity[row.id].prompt_version}`)),index:integrity },review:state,
}
writeFileSync(join(output,'metrics.json'),jsonBytes(comparison),{flag:'wx'})
