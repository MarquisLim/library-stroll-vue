import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [out] = process.argv.slice(2)
if (!out) throw Error('Pass the local R2A directory')
const read = name => readFileSync(join(out, name))
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const data = JSON.parse(read('frozen-inputs.json'))
const rows = read('qualifications.ndjson').toString('utf8').replace(/^\uFEFF/, '').trim().split('\n').map(line => JSON.parse(line))
assert.equal(rows[0].frozen_sha256, sha(read('frozen-inputs.json')))
assert.equal(rows[0].parser_sha256, sha(read('query-parser.ndjson')))
assert.equal(rows.at(-1).cases, data.cases.length)
const quantile = (ms, p) => [...ms].sort((left, right) => left - right)[Math.ceil(ms.length * p) - 1]
const latency = ms => ({ n: ms.length, p50_ms: quantile(ms, 0.5), p95_ms: quantile(ms, 0.95) })
const ratio = (numerator, denominator) => ({ numerator, denominator, ratio: denominator ? numerator / denominator : null })
const scans = Object.fromEntries(rows.filter(row => row.kind === 'result').map(row => [row.case, row]))
const reports = {};
for (const [variant, parser, facts] of [
    ['A'], ['B'], ['C', 'live_parser', 'full'], ['C_packed', 'live_parser', 'packed'],
    ['C_oracle', 'oracle', 'full'], ['C_oracle_packed', 'oracle', 'packed'],
]) {
    const outcomes = data.cases.map(test => {
        if (!parser) return { test, ids: test[variant].ids, status: test[variant].status, decisions: [] }
        const result = scans[test.id].results[parser]
        return { test, ids: result[facts].map(row => row.id), status: (facts === 'packed' ? result.packed_status : result.status) ?? result.status,
            decisions: Object.values(result.decisions).map(item => facts === 'packed' ? item.packed_state : item.state) }
    })
    const keptLabels = outcomes.flatMap(({ test, ids }) => ids.slice(0, 5).map(id => test.labels[id]))
    assert(keptLabels.every(Boolean))
    const full = keptLabels.filter(label => label === 'full').length
    const possible = data.cases.reduce((n, test) => n + Object.values(test.labels).filter(label => label === 'full').length, 0)
    const previouslyRelevant = outcomes.flatMap(({ test, ids }) => test.B.ids.filter(id => ['full', 'partial'].includes(test.labels[id]))
        .map(id => ({ omitted: !ids.includes(id), label: test.labels[id] })))
    const negatives = outcomes.filter(({ test }) => test.negative_window && !Object.values(test.labels).includes('unjudged'))
    const decisions = outcomes.flatMap(outcome => outcome.decisions)
    const fallbacks = outcomes.filter(row => ['search_fallback', 'qualification_unavailable'].includes(row.status))
    const refusals = negatives.filter(row => row.ids.length === 0 && ['insufficient_evidence', 'no_confirmed_matches'].includes(row.status))
    reports[variant] = {
        search_queries: outcomes.length, shown_top5: keptLabels.length,
        shown_unjudged: keptLabels.filter(label => label === 'unjudged').length,
        precision_at5: ratio(full, keptLabels.length),
        known_full_found: ratio(full, possible),
        irrelevant_shown: ratio(keptLabels.filter(label => label === 'irrelevant').length, keptLabels.length),
        previously_shown_relevant_excluded: ratio(previouslyRelevant.filter(row => row.omitted).length, previouslyRelevant.length),
        previously_shown_full_excluded: ratio(previouslyRelevant.filter(row => row.omitted && row.label === 'full').length,
            previouslyRelevant.filter(row => row.label === 'full').length),
        negative_semantic_refusals: ratio(refusals.length, negatives.length),
        unknown: ratio(decisions.filter(state => state === 'unknown').length, decisions.length),
        technical_fallbacks: ratio(fallbacks.length, outcomes.length),
        by_case: outcomes.map(({ test, ids, status }) => ({ id: test.id, ids, status })),
    }
    const baseline = data.cases.map(test => test[variant === 'A' ? 'A' : 'B'])
    const baselineCalls = baseline.reduce((n, row) => n + row.intent_calls + row.composer_calls, 0)
    if (!parser) {
        reports[variant].measured_r1_wall = latency(baseline.map(row => row.server_ms))
        reports[variant].llm_calls = { baseline: baselineCalls, additional: 0 }
    } else {
        const parserTimes = data.cases.map(test => parser === 'live_parser' ? scans[test.id].parser_ms : 0)
        const qualification = data.cases.map(test => scans[test.id].results[parser].elapsed_ms)
        if (facts === 'full') {
            reports[variant].measured_parser = parser === 'live_parser' ? latency(parserTimes) : null
            reports[variant].measured_qualification = latency(qualification)
            reports[variant].estimated_wall = latency(baseline.map((row, index) => row.server_ms + parserTimes[index] + qualification[index]))
        }
        reports[variant].llm_calls = { baseline: baselineCalls,
            additional: parser === 'live_parser' ? Object.values(scans).reduce((n, row) => n + row.parser_llm_calls, 0) : 0 }
    }
}
const packing = Object.fromEntries(['live_parser', 'oracle'].map(parser => {
    const decisions = Object.values(scans).flatMap(row => Object.values(row.results[parser].decisions))
    const changed = decisions.flatMap(row => Object.values(row.packing_losses))
    return [parser, {
        candidate_state_changes: ratio(decisions.filter(row => row.packed_state !== row.state).length, decisions.length),
        lost_supported_conditions: changed.filter(delta => delta.canonical === 'supported' && delta.packed === 'unknown').length,
        lost_contradicted_conditions: changed.filter(delta => delta.canonical === 'contradicted' && delta.packed === 'unknown').length,
    }]
}))
writeFileSync(join(out, 'metrics.json'), JSON.stringify({ reports, packing, verified_originals: rows[0].verified_originals }, null, 2) + '\n')
