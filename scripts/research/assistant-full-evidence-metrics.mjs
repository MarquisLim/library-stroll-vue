import assert from 'node:assert/strict'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [upstream, output] = process.argv.slice(2)
if (!output) throw Error('Pass the R2C-2 and R2C-2R directories')
const upstreamManifest = readJson(join(upstream, 'manifest.json'))
const read = file => {
    const bytes = readFileSync(join(upstream, file))
    assert.equal(sha256(bytes), upstreamManifest.sha256[file])
    return JSON.parse(bytes)
}
const input = read('inputs.json')
const blind = read('visual/ratings.local.json')
const key = read('visual/key.local.json')
const archive = read('metrics.json')
const review = readJson(join(output, 'review/status.json'))
const trace = readFileSync(join(output, 'factors.ndjson'), 'utf8').trim().split('\n').map(JSON.parse)
assert.equal(trace[0].upstream_sha256, sha256(readFileSync(join(upstream, 'manifest.json'))))
assert.equal(trace.at(-1).cases, 20)
assert.equal(review.queue_sha256, blind.queue_sha256)
assert.equal(review.status, 'pending_independent_human_review')
const factorNames = ['F1', 'F2', 'F2+', 'F3']
const policyNames = ['P1','P2','P3']
const states = ['supported','partial','unknown','contradicted','irrelevant']
const conditions = ['color','background_color','media','count','presence','relation']
const sum = xs => xs.reduce((a,b) => a+b, 0)
const ratio = (numerator, denominator) => ({ numerator, denominator })
const time = xs => {
    const sorted = [...xs].sort((a,b) => a-b)
    return { n: sorted.length, p50_ms: sorted[Math.ceil(sorted.length * .50)-1], p95_ms: sorted[Math.ceil(sorted.length * .95)-1] }
}
const cases = trace.filter(row => row.kind === 'case')
const controls = trace.filter(row => row.kind === 'diagnostic')
const grade = new Map(input.cases.map(row => [row.id, new Map(
    Object.entries(row.extended_labels ?? row.labels ?? {}).map(([id,label]) => [Number(id), label])
)]))
for (const [alias, rating] of Object.entries(blind.ratings)) {
    const item = key.key[alias]
    const old = grade.get(item.case).get(item.artwork)
    assert(old === undefined || old === 'unjudged' || old === rating.label)
    grade.get(item.case).set(item.artwork, rating.label)
}
for (const check of blind.catalog_checks ?? []) {
    grade.get(check.case).set(key.key[check.original_pair].artwork, check.label)
}
const spec = new Map(input.cases.map(row => [row.id, row]))
const gradeOf = (caseId, artwork) => grade.get(caseId).get(artwork) ?? 'unjudged'
const identity = (caseId, artwork) => `${caseId}:${artwork}`
const evaluate = (group, factor, policy, observed) => {
    const decisions = group.flatMap(row => Object.entries(row.run[factor].decisions)
        .map(([ref,decision]) => ({ id: row.source_ids[ref], ref, case: row.id, decision })))
    const allSelected = group.flatMap(row => row.run[factor].policies[policy].shown.map(card => ({
        ...card, case: row.id, label: gradeOf(row.id, card.id)
    })))
    const knownFull = group.flatMap(row => [...grade.get(row.id)].filter(([,label]) => label === 'full').map(([id]) => identity(row.id,id)))
    const knownRelevant = group.flatMap(row => [...grade.get(row.id)].filter(([,label]) => ['full','partial'].includes(label)).map(([id]) => identity(row.id,id)))
    const windowFull = group.flatMap(row => Object.values(row.source_ids)
        .filter(id => gradeOf(row.id,id) === 'full').map(id => identity(row.id,id)))
    const historical = group.flatMap(row => (spec.get(row.id).baseline ?? []).filter(card => gradeOf(row.id,card.id) === 'full').map(card => identity(row.id,card.id)))
    const baseline = group.flatMap(row => row.run.F1.policies.P1.shown.filter(card => gradeOf(row.id,card.id) === 'full').map(card => identity(row.id,card.id)))
    const full = new Set(allSelected.filter(card => card.label === 'full').map(card => identity(card.case,card.id)))
    const selectedRelevant = allSelected.filter(card => ['full','partial'].includes(card.label))
    const selectedJudged = allSelected.filter(card => card.label !== 'unjudged')
    const supported = selectedJudged.filter(card => card.match === 'supported')
    const partial = selectedJudged.filter(card => card.match === 'partial')
    const negatives = group.filter(row => ['D01','C01','C08'].includes(row.id))
    return { queries: group.length, candidate_pairs: decisions.length, shown: allSelected.length,
        precision_at5: ratio(full.size, group.length * 5), full_among_shown: ratio(full.size, allSelected.length),
        recall_known_full: ratio(full.size, knownFull.length), recall_known_relevant: ratio(selectedRelevant.length, knownRelevant.length),
        recall_frozen_window: ratio(full.size, windowFull.length), lost_full_in_window: windowFull.length - full.size,
        retained_r2c1: ratio(historical.filter(key => full.has(key)).length, historical.length),
        retained_r2c2: ratio(baseline.filter(key => full.has(key)).length, baseline.length),
        new_full_vs_r2c2: [...full].filter(key => !baseline.includes(key)).length,
        irrelevant: allSelected.filter(card => card.label === 'irrelevant').length,
        unjudged: allSelected.length - selectedJudged.length,
        false_supported: ratio(supported.filter(card => card.label !== 'full').length, supported.length),
        false_partial: ratio(partial.filter(card => card.label === 'irrelevant').length, partial.length),
        unknown: ratio(decisions.filter(row => row.decision.state === 'unknown').length, decisions.length),
        contradicted: ratio(decisions.filter(row => row.decision.state === 'contradicted').length, decisions.length),
        refusals: ratio(negatives.filter(row => {
            const result = row.run[factor].policies[policy]
            return result.shown.length === 0 && ['no_confirmed_matches','insufficient_evidence'].includes(result.status)
        }).length, negatives.length),
        technical: ratio(group.filter(row => row.run[factor].policies[policy].status === 'qualification_unavailable').length, group.length),
        hidden_by_strict: policy === 'P2' ? sum(group.map(row => row.run[factor].policies.P1.shown.length - row.run[factor].policies.P2.shown.length)) : 0,
        unverified_in_partial: Object.fromEntries(conditions.map(kind => {
            const rowKeys = new Set(allSelected.filter(card => card.match === 'partial').map(card => identity(card.case,card.id)))
            return [kind, decisions.filter(row => rowKeys.has(identity(row.case,row.id)) && Object.values(row.decision.conditions)
                .some(condition => condition.kind === kind && condition.state === 'unknown')).length]
        })),
        ...observed,
    }
}
const cohorts = { frozen: cases.filter(row => row.frozen), controls: cases.filter(row => !row.frozen), all: cases }
const summarize = group => Object.fromEntries(factorNames.map(factor => {
    const basis = group.map(row => row.run[factor])
    const observed = { volume_bytes: sum(basis.map(row => row.evidence_bytes)), composer_context_bytes: sum(basis.map(row => row.composer_bytes)),
        preparation: time(basis.map(row => row.preparation_ms)), qualification: time(basis.map(row => row.qualification_ms)),
        total: time(basis.map(row => row.preparation_ms + row.qualification_ms)),
        omitted_fields: sum(basis.map(row => row.omitted_fields)), composer_calls: 0,
    }
    return [factor, {
        ...observed, states: Object.fromEntries(states.map(state => [state, sum(basis.map(row => Object.values(row.decisions)
            .filter(decision => decision.state === state).length))])),
        policies: Object.fromEntries(policyNames.map(policy => [policy, evaluate(group, factor, policy, {})]))
    }]
}))
const transitions = (group, first, second) => {
    const table = Object.fromEntries(states.map(state => [state, Object.fromEntries(states.map(next => [next, 0]))]))
    const conditionChanges = Object.fromEntries(conditions.map(kind => [kind, { changed: 0, unknown_to_contradicted: 0, unknown_to_supported: 0 }]))
    let changed = 0
    for (const row of group) for (const [ref, current] of Object.entries(row.run[first].decisions)) {
        const after = row.run[second].decisions[ref]
        table[current.state][after.state]++
        if (current.state !== after.state) changed++
        for (const [key, check] of Object.entries(current.conditions)) {
            const to = after.conditions[key]
            if (!to || check.state === to.state || !conditionChanges[check.kind]) continue
            const count = conditionChanges[check.kind]
            count.changed++
            if (check.state === 'unknown' && to.state === 'contradicted') count.unknown_to_contradicted++
            if (check.state === 'unknown' && to.state === 'supported') count.unknown_to_supported++
        }
    }
    return { changed, states: table, conditions: conditionChanges }
}
const comparative = Object.fromEntries(Object.entries(cohorts).map(([name,group]) => [name, summarize(group)]))
assert.deepEqual(comparative.frozen.F1.policies.P1.full_among_shown, archive.final.frozen.E.ranked.full_among_shown)
assert.deepEqual(comparative.controls.F1.policies.P1.full_among_shown, archive.final.controls.E.ranked.full_among_shown)
for (const [name,group] of Object.entries(comparative)) for (const factor of factorNames) {
    assert.deepEqual(group[factor].policies.P1, group[factor].policies.P3, `P3 must only group the same cards, ${name}`)
}
const diagnostic = controls.flatMap(row => Object.entries(row.run.F1.decisions).map(([ref,decision]) => ({
    case: row.id, id: row.source_ids[ref], from: decision.state, to: row.run.F2.decisions[ref].state,
    expanded: row.run['F2+'].decisions[ref].state,
}))).filter(row => row.from !== row.to || row.to !== row.expanded)
const formats = trace.filter(row => row.kind === 'format')
const report = { factors: comparative, changes: Object.fromEntries(Object.entries(cohorts).map(([name,group]) => [name, {
    summary: transitions(group,'F1','F2'), lists: transitions(group,'F2','F2+'), packed: transitions(group,'F1','F3')
}])), diagnostic, format: { checked: formats.length, photo: formats.filter(row => row.visual === 'photo').length,
    supported: Object.fromEntries(factorNames.slice(0,3).map(factor => [factor, formats.filter(row => row.observed[factor].state === 'supported').length])),
    unknown_photo: Object.fromEntries(factorNames.slice(0,3).map(factor => [factor,
        formats.filter(row => row.visual === 'photo' && row.observed[factor].state === 'unknown').length])),
}, verified_originals: trace[0].verified_originals, review }
writeFileSync(join(output, 'metrics.json'), jsonBytes(report), { flag: 'wx' })
