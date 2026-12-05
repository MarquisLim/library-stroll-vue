import assert from 'node:assert/strict'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [archive, prior, output, mode] = process.argv.slice(2)
if (!output) throw Error('Pass R2C-2, R2C-2R and the R2C-2F output directory')
const bytes = (path, file) => readFileSync(join(path, file))
const ndjson = (path, file) => bytes(path, file).toString('utf8').replace(/^\uFEFF/, '').trim().split(/\r?\n/).map(JSON.parse)
const manifest = readJson(join(archive, 'manifest.json'))
const check = file => {
    const value = bytes(archive, file)
    assert.equal(sha256(value), manifest.sha256[file])
    return JSON.parse(value)
}
const factors = ndjson(output, 'factors.ndjson')
assert.equal(factors.at(-1).cases, 20)
assert.equal(factors[0].r2c2_manifest_sha256, sha256(bytes(archive, 'manifest.json')))
assert.equal(factors[0].r2c2r_manifest_sha256, sha256(bytes(prior, 'manifest.json')))
assert.equal(factors[0].retrieval_sha256, manifest.sha256['retrieval.ndjson'])
const spec = new Map(check('inputs.json').cases.map(row => [row.id, row]))
const blind = check('visual/ratings.local.json')
const blindKey = check('visual/key.local.json').key
const queue = check('visual/queue.json')
const historical = new Map(ndjson(prior, 'factors.ndjson').filter(row => row.kind === 'case').map(row => [row.id, row.run.F2.policies.P2.shown]))
const old = new Map(ndjson(archive, 'retrieval.ndjson').filter(row => row.kind === 'case').map(row => [row.id, row.rankings]))
const labels = new Map([...spec].map(([id, row]) => [id, new Map(Object.entries(row.extended_labels ?? row.labels ?? {}).map(([work, label]) => [Number(work), label]))]))
for (const [alias, rating] of Object.entries(blind.ratings)) {
    const { case: id, artwork } = blindKey[alias]
    const existing = labels.get(id).get(artwork)
    assert(!existing || existing === 'unjudged' || existing === rating.label)
    labels.get(id).set(artwork, rating.label)
}
for (const check of blind.catalog_checks ?? []) labels.get(check.case).set(blindKey[check.original_pair].artwork, check.label)

const cases = factors.filter(row => row.kind === 'case')
const profiles = ['A', 'B', 'C']
const sum = values => values.reduce((total, value) => total + value, 0)
const ratio = (numerator, denominator) => ({ numerator, denominator })
const quantile = (sorted, p) => sorted.length ? sorted[Math.max(0, Math.ceil(sorted.length * p) - 1)] : null
const time = sequence => {
    const rows = sequence.filter(Number.isFinite).sort((a, b) => a - b)
    return { n: rows.length, p50_ms: quantile(rows, 0.5), p95_ms: quantile(rows, 0.95) }
}
const finiteMs = (row, key) => row.stages[key]?.ms ?? null
const rates = (left, right) => ratio(sum(left), sum(right))
const grade = (id, work) => labels.get(id).get(work) ?? 'unjudged'
const known = id => [...labels.get(id)].filter(([, label]) => label === 'full').map(([work]) => work)
const full = (id, works) => works.filter(work => grade(id, work) === 'full')
const difference = (left, right) => left.filter(value => !right.includes(value))
const gains = { full: 3, partial: 1, irrelevant: 0 }
const dcg = gs => sum(gs.map((gain, i) => gain / Math.log2(i + 2)))
const assessedPrefix = (row, profile, k) => row.lists[profile].slice(0, k).map(work => grade(row.id, work))
const common = (group, k) => group.filter(row => [...labels.get(row.id).values()].some(label => gains[label] > 0)
    && profiles.every(profile => assessedPrefix(row, profile, k).every(label => Object.hasOwn(gains, label))))
const ndcg = (row, profile, k) => dcg(assessedPrefix(row, profile, k).map(label => gains[label])) /
    dcg([...labels.get(row.id).values()].map(label => gains[label] ?? 0).sort((a, b) => b - a).slice(0, k))
const technical = new Set(['qualification_unavailable', 'search_fallback'])
const controlNegatives = ['D01', 'D08', 'C01', 'C08', 'N22']
const unanswered = new Set(['no_confirmed_matches', 'insufficient_evidence'])
const expectedRefusal = row => controlNegatives.includes(row.id)

function retrieval(group, profile) {
    const at = k => group.flatMap(row => row.lists[profile].slice(0, k).map(work => grade(row.id, work)))
    const counts = (k, label) => at(k).filter(value => value === label).length
    const denominator = sum(group.map(row => known(row.id).length))
    return {
        ...Object.fromEntries([10,20,50].map(k => [`recall_at${k}`, ratio(counts(k, 'full'), denominator)])),
        precision_at5: ratio(counts(5, 'full'), group.length * 5),
        ...Object.fromEntries([5,10].map(k => {
            const cohort = common(group, k)
            return [`ndcg_at${k}`, { n: cohort.length, mean: cohort.length ? sum(cohort.map(row => ndcg(row, profile, k))) / cohort.length : null }]
        })),
        ...Object.fromEntries([10,20,50].map(k => [`changes_at${k}`, {
            added_full: sum(group.map(row => difference(full(row.id, row.lists[profile].slice(0, k)), row.lists.A.slice(0, k)).length)),
            lost_full: sum(group.map(row => difference(full(row.id, row.lists.A.slice(0, k)), row.lists[profile].slice(0, k)).length)),
            unjudged: counts(k, 'unjudged'),
        }])),
    }
}

function outcome(group, profile, mode, depth20 = false) {
    const eligible = row => depth20 ? row.depth20_strict[profile] : row.runs[profile][mode]
    const cards = group.flatMap(row => eligible(row).shown.map(card => ({ label: grade(row.id, card.id), match: card.match })))
    const shown = row => eligible(row).shown.map(card => card.id)
    const count = cards.filter(card => card.label === 'full').length
    const knownCount = sum(group.map(row => known(row.id).length))
    const judged = cards.filter(card => card.label !== 'unjudged')
    const supported = judged.filter(card => card.match === 'supported')
    const partial = judged.filter(card => card.match === 'partial')
    const previous = row => full(row.id, historical.get(row.id).map(card => card.id))
    const totalWindow = sum(group.map(row => Object.keys(row.runs[profile].window).length))
    return { shown: cards.length, precision_at5: ratio(count, group.length * 5), full_among_shown: ratio(count, cards.length),
        recall_known_full: ratio(count, knownCount),
        retention: rates(group.map(row => previous(row).filter(id => shown(row).includes(id)).length), group.map(row => previous(row).length)),
        recovered_vs_historical: sum(group.map(row => difference(full(row.id, shown(row)), previous(row)).length)),
        full_in_window: sum(group.map(row => full(row.id, Object.values(row.runs[profile].window)).length)),
        full_admitted: sum(group.map(row => full(row.id, row.runs[profile].admitted.map(card => card.id)).length)),
        irrelevant: ratio(cards.filter(card => card.label === 'irrelevant').length, cards.length),
        unjudged: cards.length - judged.length,
        false_supported: ratio(supported.filter(card => card.label !== 'full').length, supported.length),
        false_partial: ratio(partial.filter(card => card.label === 'irrelevant').length, partial.length),
        unknown: ratio(sum(group.map(row => row.runs[profile].states.unknown ?? 0)), totalWindow),
        refusals: ratio(group.filter(row => expectedRefusal(row) && !shown(row).length && unanswered.has(eligible(row).status)).length, group.filter(expectedRefusal).length),
        technical: ratio(group.filter(row => technical.has(eligible(row).status)).length, group.length),
        qualification: time(group.map(row => row.runs[profile].qualification_ms)),
        selection: time(group.map(row => row.runs[profile].source_selection_ms)),
        ...(mode === 'composer' ? { composer: time(group.map(row => eligible(row).ms)),
            bytes: sum(group.map(row => eligible(row).bytes)), calls: sum(group.map(row => eligible(row).calls)) } : {}),
    }
}

// Paired query bootstrap. A fixed seed and reused indices keep the estimates reproducible.
let seed = 2542026
function bootstrap(values) {
    const sorted = Array.from({ length: 10000 }, () => sum(values.map(() => {
        seed = (Math.imul(1664525, seed) + 1013904223) >>> 0
        return values[Math.floor(seed / 4294967296 * values.length)]
    })) / values.length).sort((a,b) => a-b)
    return { n: values.length, lower: quantile(sorted, 0.025), upper: quantile(sorted, 0.975), mean: sum(values) / values.length,
        improved: values.filter(value => value > 0).length, tied: values.filter(value => value === 0).length,
        worsened: values.filter(value => value < 0).length }
}
const comparative = Object.fromEntries([['original', cases.filter(row => spec.get(row.id).baseline)], ['controls', cases.filter(row => !spec.get(row.id).baseline)],
    ['all', cases]].map(([name, group]) => [name, {
    queries: group.length, retrieval: Object.fromEntries(profiles.map(p => [p, retrieval(group, p)])),
    strict: Object.fromEntries(profiles.map(p => [p, outcome(group, p, 'strict')])),
    mixed: Object.fromEntries(profiles.map(p => [p, outcome(group, p, 'mixed')])),
    composer_C: outcome(group, 'C', 'composer'),
    depth20_strict: Object.fromEntries(profiles.map(p => {
        const result = outcome(group, p, 'strict', true)
        return [p, { full_among_shown: result.full_among_shown, retention: result.retention, irrelevant: result.irrelevant, unjudged: result.unjudged }]
    })),
    common_ndcg_cases: Object.fromEntries([5,10].map(k => [k, common(group,k).map(row => row.id)])),
}]))
const paired = Object.fromEntries([['B','A'],['C','A'],['C','B']].map(([a,b]) => [`${a}_minus_${b}`, {
    full_at10: bootstrap(cases.map(row => full(row.id, row.lists[a].slice(0,10)).length - full(row.id, row.lists[b].slice(0,10)).length)),
    full_strict: bootstrap(cases.map(row => full(row.id, row.runs[a].strict.shown.map(card => card.id)).length -
        full(row.id, row.runs[b].strict.shown.map(card => card.id)).length)),
}]))

const attributes = factors.filter(row => row.kind === 'attribute')
const countsOf = values => Object.fromEntries([...new Set(values)].map(value => [value, values.filter(other => other === value).length]))
const attribute = Object.fromEntries(['D1','D2'].map(p => [p, {
    elapsed: time(attributes.map(r => r.measured[p].ms)), load: time(attributes.map(r => r.measured[p].stats.load_ms)),
    score: time(attributes.map(r => r.measured[p].stats.score_ms)), verification: time(attributes.map(r => r.measured[p].stats.visibility_ms)),
    mysql: sum(attributes.map(r => r.measured[p].mysql)), evidence_bytes: sum(attributes.map(r => r.measured[p].stats.evidence_bytes)),
    candidates: sum(attributes.map(r => r.measured[p].ids.length)), full: sum(attributes.map(r => full(r.id, r.measured[p].ids).length)),
    states: Object.fromEntries(['supported','partial','unknown','contradicted','irrelevant'].map(state => [state, sum(attributes.map(r => r.measured[p].stats.states[state] ?? 0))])),
    fallback: countsOf(attributes.map(r => r.measured[p].stats.fallback).filter(Boolean)),
}]))
const dChanges = attributes.flatMap(row => Object.entries(row.changed_evidence).map(([work, details]) => ({ case: row.id,
    work: Number(work), label: grade(row.id, Number(work)), from: details.decisions.D1.state, to: details.decisions.D2.state,
    added: row.measured.D2.ids.includes(Number(work)), unknown_conditions: Object.values(details.decisions.D2.conditions)
        .filter(condition => condition.state === 'unknown').map(condition => condition.kind),
})))
const additionalPairs = new Set(dChanges.filter(pair => pair.added && !Object.values(blindKey).some(item => item.case === pair.case && item.artwork === pair.work))
    .map(pair => `${pair.case}:${pair.work}`))
const http = ndjson(output, 'http.ndjson').filter(row => row.kind === 'http')
assert.equal(http.length, 48)
const phaseIntegrity = Object.fromEntries(['http', 'factors'].map(phase => {
    const before = readJson(join(output, `${phase}-integrity-before.json`))
    assert.deepEqual(before, readJson(join(output, `${phase}-integrity-after.json`)))
    return [phase, before]
}))
assert.deepEqual(phaseIntegrity.http, phaseIntegrity.factors)
function performance(group) {
    return { wall: time(group.map(row => row.wall_ms)),
        kernel: time(group.map(row => row.kernel_ms)),
        phases: Object.fromEntries(['query_understanding','hybrid','dense','attribute_retrieval','attribute_fusion','semantic_qualification','source_selection','rag_recheck']
            .map(key => [key, time(group.map(row => finiteMs(row, key)))])),
        counts: Object.fromEntries(['mysql','qdrant','ollama','visibility','ai_http'].map(key => [key, sum(group.map(row => row.counts[key]))])),
        evidence_bytes: sum(group.map(row => row.stages.attribute_retrieval?.evidence_bytes ?? 0)),
        attribute_documents: sum(group.map(row => row.stages.attribute_retrieval?.documents ?? 0)),
        parser_calls: sum(group.map(row => row.query_calls ?? 0)), composer_calls: sum(group.map(row => row.composer_calls ?? 0)),
        http_errors: group.filter(row => row.http !== 200).length, technical_errors: group.filter(row => technical.has(row.status)).length,
        branch_fallback: countsOf(group.map(row => row.stages.attribute_retrieval?.fallback).filter(Boolean)),
    }
}
const live = Object.fromEntries(['A','B','C','C_D2'].map(p => {
    const group = http.filter(row => row.profile === p)
    return [p, Object.fromEntries([['all', group], ['first', group.filter(row => row.temperature === 'first_kernel_request')],
        ['rules', group.filter(row => row.temperature === 'subsequent' && row.query_calls === 0)],
        ['llm', group.filter(row => row.temperature === 'subsequent' && row.query_calls > 0)]].map(([key, subset]) => [key, performance(subset)]))]
}))
if (mode === '--wire') {
    const trace = ndjson(output, 'wire.ndjson')
    const before = readJson(join(output, 'wire-integrity-before.json'))
    assert.deepEqual(before, readJson(join(output, 'wire-integrity-after.json')))
    assert.deepEqual(before, phaseIntegrity.http)
    const rows = trace.filter(row => row.kind === 'http')
    assert.equal(trace.at(-1).cases, 48)
    assert.equal(rows.length, 48)
    const wire = Object.fromEntries(['A', 'B', 'C', 'C_D2'].map(profile => {
        const group = rows.filter(row => row.profile === profile)
        assert.equal(group.length, 12)
        const subset = (parse, first) => group.filter(row => row.lane === parse && (row.temperature === 'first_worker_request') === first)
        assert(group.every(row => row.lane === (row.query_calls > 0 ? 'llm' : 'rules')))
        return [profile, Object.fromEntries([['all', group], ['first_rules', subset('rules', true)], ['first_llm', subset('llm', true)],
            ['subsequent_rules', subset('rules', false)], ['subsequent_llm', subset('llm', false)]].map(([key, subset]) => [key, performance(subset)]))]
    }))
    writeFileSync(join(output, 'wire-metrics.json'), jsonBytes(wire), { flag: 'wx' })
    process.exit(0)
}
const last = factors.find(row => row.kind === 'format')
const format = { direct_photo_phrase: last.direct_photo_phrase, phrase_in_excerpt: last.phrase_in_excerpt, states: last.states }
const perQuery = cases.map(row => ({ case: row.id, known: known(row.id), results: Object.fromEntries(profiles.map(profile => [profile, {
    dense: full(row.id, old.get(row.id).A), retrieved20: full(row.id, row.lists[profile].slice(0, 20)), window: full(row.id, Object.values(row.runs[profile].window)),
    admitted: full(row.id, row.runs[profile].admitted.map(card => card.id)), output: full(row.id, row.runs[profile].strict.shown.map(card => card.id)),
    status: row.runs[profile].strict.status,
}])) }))
const finalUnpooled = cases.flatMap(row => profiles.flatMap(p => row.runs[p].strict.shown.filter(card =>
    !Object.values(blindKey).some(pair => pair.case === row.id && pair.artwork === card.id))))
assert.equal(finalUnpooled.length, 0, 'New final cards need a separate blind packet')
const report = { comparative, paired, per_query: perQuery, attribute, attribute_changes: dChanges, attribute_unpooled: [...additionalPairs],
    d1_same_as_r2c2: attributes.filter(row => JSON.stringify(row.measured.D1.ids) === JSON.stringify(old.get(row.id).D)).length,
    live, format, review: { historical_pairs: queue.pairs.length, independent_submissions: readJson(join(prior, 'review/status.json')).submissions,
        queue_sha256: sha256(bytes(archive, 'visual/queue.json')) }, integrity: phaseIntegrity.http }
writeFileSync(join(output, 'metrics.json'), jsonBytes(report), { flag: 'wx' })
