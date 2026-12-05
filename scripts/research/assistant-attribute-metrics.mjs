import assert from 'node:assert/strict'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [dir] = process.argv.slice(2)
if (!dir) throw Error('Pass the local R2C-2 directory')
const path = name => join(dir, name)
const bytes = name => readFileSync(path(name))
const lines = name => bytes(name).toString('utf8').replace(/^\uFEFF/, '').trim().split('\n').map(JSON.parse)
const input = readJson(path('inputs.json'))
const retrieval = lines('retrieval.ndjson')
const answers = lines('answers.ndjson')
const http = lines('http.ndjson')
const queue = readJson(path('visual/queue.json'))
const key = readJson(path('visual/key.local.json'))
const exportProof = readJson(path('visual/export.json'))
const ratings = existsSync(path('visual/ratings.local.json')) ? readJson(path('visual/ratings.local.json'))
    : { queue_sha256: sha256(bytes('visual/queue.json')), ratings: {} }
assert.equal(ratings.queue_sha256, sha256(bytes('visual/queue.json')))
assert.equal(queue.ranking_sha256, sha256(bytes('retrieval.ndjson')))
assert.equal(answers[0].retrieval_sha256, queue.ranking_sha256)
assert.equal(retrieval[0].inputs_sha256, sha256(bytes('inputs.json')))
assert.equal(input.holdout_executed, false)
for (const file of [retrieval, answers, http]) assert.equal(file.at(-1).kind, 'completed')

const ratios = (numerator, denominator) => ({ numerator, denominator })
const sum = values => values.reduce((a, b) => a + b, 0)
const timing = values => {
    const sorted = values.filter(Number.isFinite).sort((a, b) => a - b)
    return sorted.length === 0 ? null : { n: sorted.length,
        p50_ms: sorted[Math.ceil(sorted.length * .5) - 1], p95_ms: sorted[Math.ceil(sorted.length * .95) - 1] }
}
const modes = ['A','B','C','D','E','E_RRF','Oracle_D','Oracle_E']
const rows = retrieval.filter(row => row.kind === 'case')
const answerRows = new Map(answers.filter(row => row.kind === 'case').map(row => [row.id, row]))
const oldRows = new Map(answers.filter(row => row.kind === 'r2c1').map(row => [row.id, row]))
const specs = new Map(input.cases.map(row => [row.id, row]))
const grades = new Map(input.cases.map(row => [row.id, new Map(Object.entries(row.extended_labels ?? row.labels ?? {}).map(([id, label]) => [Number(id), label]))]))
const manualLabels = { full: 0, partial: 0, irrelevant: 0, unjudged: 0 }
const missing = new Set(exportProof.unavailable_aliases)
for (const [alias, review] of Object.entries(ratings.ratings)) {
    const item = key.key[alias]
    assert(item && !missing.has(item.asset), alias)
    assert(Object.hasOwn(manualLabels, review.label) && typeof review.note === 'string', alias)
    manualLabels[review.label]++
    const judgement = grades.get(item.case)
    assert(!judgement.has(item.artwork) || ['unjudged', review.label].includes(judgement.get(item.artwork)), 'Historical labels are immutable')
    judgement.set(item.artwork, review.label)
}
for (const check of ratings.catalog_checks ?? []) {
    const original = key.key[check.original_pair]
    assert(original && !missing.has(original.asset) && specs.has(check.case))
    assert(Object.hasOwn(manualLabels, check.label) && typeof check.note === 'string')
    assert(!grades.get(check.case).has(original.artwork))
    manualLabels[check.label]++
    grades.get(check.case).set(original.artwork, check.label)
}
const grade = (caseId, artwork) => grades.get(caseId).get(artwork) ?? 'unjudged'
const knownFull = caseId => [...grades.get(caseId)].filter(([, label]) => label === 'full').map(([id]) => id)
const ndcg = (id, candidates, depth) => {
    const gain = { full: 3, partial: 1, irrelevant: 0 }
    const observed = candidates.slice(0, depth).map(artwork => grade(id, artwork))
    if (observed.includes('unjudged')) return null
    const ideal = [...grades.get(id).values()].filter(label => label !== 'unjudged').map(label => gain[label]).sort((a,b) => b-a).slice(0, depth)
    const dcg = items => sum(items.map((item, index) => item / Math.log2(index + 2)))
    const best = dcg(ideal)
    return best === 0 ? null : dcg(observed.map(label => gain[label])) / best
}
const counts = (items, pluck) => Object.fromEntries(['mysql','qdrant','ollama','visibility','ai_http']
    .map(key => [key, sum(items.map(item => pluck(item)?.[key] ?? 0))]))
const scoreRankings = (group, mode) => {
    const full = (row, list) => list.filter(id => grade(row.id, id) === 'full')
    const known = sum(group.map(row => knownFull(row.id).length))
    const top = depth => group.flatMap(row => row.rankings[mode].slice(0, depth).map(id => grade(row.id, id)))
    const found5 = top(5).filter(label => label === 'full').length
    const fullAt20 = group.map(row => {
        const base = full(row, row.rankings.B.slice(0,20))
        const current = full(row, row.rankings[mode].slice(0,20))
        return { added: current.filter(id => !base.includes(id)).length, lost: base.filter(id => !current.includes(id)).length }
    })
    return { queries: group.length, known_full: known,
        ...Object.fromEntries([10,20,50].map(depth => [`recall_at${depth}`, ratios(top(depth).filter(label => label === 'full').length, known)])),
        precision_at5: ratios(found5, 5 * group.length), full_among_first5: ratios(found5, top(5).length),
        unjudged_at5: top(5).filter(label => label === 'unjudged').length,
        irrelevant_at5: top(5).filter(label => label === 'irrelevant').length,
        ...Object.fromEntries([5,10].map(depth => {
            const values = group.map(row => ndcg(row.id, row.rankings[mode], depth)).filter(Number.isFinite)
            return [`ndcg_at${depth}`, { n: values.length, mean: values.length ? sum(values)/values.length : null }]
        })),
        added_full_at20: sum(fullAt20.map(row => row.added)), lost_full_at20: sum(fullAt20.map(row => row.lost)),
        candidates_at50: top(50).length, unjudged_at50: top(50).filter(label => label === 'unjudged').length,
    }
}
const metricGroups = { frozen: rows.filter(row => oldRows.has(row.id)), controls: rows.filter(row => !oldRows.has(row.id)), all: rows }
const rank = Object.fromEntries(Object.entries(metricGroups).map(([cohort, group]) => [cohort,
    Object.fromEntries(modes.map(mode => [mode, scoreRankings(group, mode)]))]))
const answer = (group, retrievalMode, mode) => {
    const cards = group.flatMap(row => (answerRows.get(row.id).profiles[retrievalMode][mode] ?? []).map(item => ({
        ...item, label: grade(row.id, item.id), case: row.id,
    })))
    const full = cards.filter(card => card.label === 'full').length
    const judgedSupported = cards.filter(card => card.match === 'supported' && card.label !== 'unjudged')
    const knownPrior = group.flatMap(row => (oldRows.get(row.id)?.ranked ?? [])
        .filter(card => grade(row.id, card.id) === 'full').map(card => [row.id, card.id]))
    const profiles = group.map(row => answerRows.get(row.id).profiles[retrievalMode])
    const decisions = profiles.flatMap(profile => Object.values(profile.coverage))
    const plannedNegative = new Set(['D01','C01','C08'])
    const considered = group.filter(row => plannedNegative.has(row.id))
    const correct = considered.filter(row => {
        const profile = answerRows.get(row.id).profiles[retrievalMode]
        return profile[mode].length === 0 && ['no_results','no_confirmed_matches','insufficient_evidence'].includes(profile.status)
            && (mode !== 'composer' || !profile.composer_fallback)
    }).length
    return { shown: cards.length, precision_at5: ratios(full, group.length * 5), full_among_shown: ratios(full, cards.length),
        irrelevant: cards.filter(card => card.label === 'irrelevant').length, unjudged: cards.filter(card => card.label === 'unjudged').length,
        partial: ratios(cards.filter(card => card.match === 'partial').length, cards.length),
        false_supported: ratios(judgedSupported.filter(card => card.label !== 'full').length, judgedSupported.length),
        unknown: ratios(decisions.filter(row => row.F1.state === 'unknown').length, decisions.length),
        retained_r2c1: ratios(knownPrior.filter(([id, artwork]) => cards.some(card => card.case === id && card.id === artwork)).length,
            knownPrior.length),
        refusals: ratios(correct, considered.length),
        technical: ratios(profiles.filter(profile => profile.status === 'qualification_unavailable'
            || (mode === 'composer' && profile.composer_fallback)).length, profiles.length),
        qualification: timing(profiles.map(profile => profile.qualification_ms)),
        composer: mode === 'composer' ? timing(profiles.map(profile => profile.composer_ms)) : null,
        composer_calls: mode === 'composer' ? sum(profiles.map(profile => profile.composer_calls)) : 0,
        context_bytes: mode === 'composer' ? sum(profiles.map(profile => profile.bytes)) : 0,
    }
}
const final = Object.fromEntries(Object.entries(metricGroups).map(([cohort, group]) => [cohort, Object.fromEntries(['B','E'].map(mode =>
    [mode, Object.fromEntries(['ranked','composer','strict'].map(strategy => [strategy, answer(group, mode, strategy)]))]))]))
const evidence = (profiles) => {
    const entries = profiles.flatMap(profile => Object.values(profile.coverage))
    const factVersions = ['F1','F2','F3']
    const versions = Object.fromEntries(factVersions.map(version => [version, Object.fromEntries(
        ['supported','partial','unknown','contradicted','irrelevant'].map(state => [state, entries.filter(row => row[version].state === state).length]))]))
    return { pairs: entries.length, versions,
        expanded: sum(profiles.map(profile => Object.keys(profile.full_facts).length)),
        f1_to_f2: entries.filter(row => row.F1.state !== row.F2.state).length,
        partial_to_contradicted: entries.filter(row => row.F1.state === 'partial' && row.F2.state === 'contradicted').length,
        full_to_compact_lost: entries.filter(row => row.F1.state === 'supported' && row.F3.state !== 'supported').length,
    }
}
const splitEvidence = Object.fromEntries(['B','E'].map(mode => [mode,
    evidence([...answerRows.values()].map(row => row.profiles[mode]))]))
splitEvidence.r2c1_controls = evidence(answers.filter(row => row.kind === 'constructed').map(row => row.result))
const components = {
    A: { dense: timing(rows.map(row => row.measurements.B.dense_stage?.ms)),
        backend_counts: counts(rows, row => ({ ...row.measurements.B.counts, mysql: 0 })) },
    ...Object.fromEntries(['B','C','D','Oracle_D'].map(mode => [mode,{
        wall: timing(rows.map(row => row.measurements[mode].wall_ms)),
        metadata_load: timing(rows.map(row => row.measurements[mode].branch?.load_ms ?? row.measurements[mode].lexical?.load_ms)),
        metadata_score: timing(rows.map(row => row.measurements[mode].branch?.score_ms ?? row.measurements[mode].lexical?.score_ms)),
        backend_counts: counts(rows, row => row.measurements[mode].counts),
    }])),
    E: { estimated_component_wall: timing(rows.map(row => row.measurements.B.wall_ms + row.measurements.D.wall_ms)),
        backend_counts: counts(rows, row => Object.fromEntries(['mysql','qdrant','ollama','visibility','ai_http']
            .map(key => [key, row.measurements.B.counts[key] + row.measurements.D.counts[key]]))) },
    parser_controls: { wall: timing(rows.map(row => row.parse?.wall_ms)),
        backend_counts: counts(rows, row => row.parse?.counts), llm_calls: sum(rows.map(row => row.parse?.llm_calls ?? 0)) },
}
const live = Object.fromEntries(['B_ranked','E_ranked','E_composer'].map(profile => {
    const records = http.filter(row => row.profile === profile)
    return [profile, {
        wall: timing(records.map(row => row.wall_ms)),
        success: ratios(records.filter(row => row.http === 200 && row.status !== null).length, records.length),
        attribute: timing(records.map(row => row.stages?.attribute_retrieval?.ms)),
        qualification: timing(records.map(row => row.stages?.semantic_qualification?.ms)),
        composer: timing(records.map(row => row.stages?.composer?.ms)),
        composer_calls: sum(records.map(row => row.composer_calls ?? 0)), parser_calls: sum(records.map(row => row.query_calls ?? 0)),
        backend_counts: counts(records, row => row.counts),
    }]
}))
const branchFallback = Object.fromEntries(['D','Oracle_D'].map(mode => [mode, Object.fromEntries(
    [...new Set(rows.map(row => row.measurements[mode].branch.fallback).filter(Boolean))].sort()
        .map(reason => [reason, rows.filter(row => row.measurements[mode].branch.fallback === reason).length])
)]))
const funnel = rows.map(row => {
    const isFull = id => grade(row.id,id) === 'full'
    const known = knownFull(row.id)
    const profile = answerRows.get(row.id).profiles.E
    return { case: row.id, known: known.length, dense50: row.rankings.A.filter(isFull).length, hybrid20: row.rankings.B.slice(0,20).filter(isFull).length,
        e20: row.rankings.E.slice(0,20).filter(isFull).length, rag10: row.rankings.E.slice(0,10).filter(isFull).length,
        admitted: Object.values(profile.coverage).filter(item => isFull(item.id) && ['supported','partial'].includes(item.F1.state)).length,
        ranked: profile.ranked.filter(item => isFull(item.id)).length, composer: profile.composer.filter(item => isFull(item.id)).length }
})
const archival = {
    cases: oldRows.size, full: sum([...oldRows].map(([id,row]) => row.ranked.filter(card => specs.get(id).labels[card.id] === 'full').length)),
    shown: sum([...oldRows.values()].map(row => row.ranked.length)),
    irrelevant: sum([...oldRows].map(([id,row]) => row.ranked.filter(card => specs.get(id).labels[card.id] === 'irrelevant').length)),
    semantic_refusals: ratios(input.negative_frozen.filter(id => ['no_confirmed_matches','insufficient_evidence'].includes(oldRows.get(id).status)).length,
        input.negative_frozen.length),
}
const output = { archival, rank, final, evidence: splitEvidence, components, live, funnel, branch_fallback: branchFallback,
    pool: { pairs: queue.pairs.length, indexed_demo: retrieval[0].public_demo, originals: exportProof.verified_originals,
        missing: exportProof.unavailable_aliases.length, manual: manualLabels, dense_equal: ratios(rows.filter(row => row.dense_equal).length, rows.length) } }
writeFileSync(path('metrics.json'), jsonBytes(output))
