import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [dir] = process.argv.slice(2)
if (!dir) throw Error('Pass the local R2C-1 output directory')
const path = name => join(dir, name)
const read = name => readFileSync(path(name), 'utf8').replace(/^\uFEFF/, '')
const rows = name => read(name).trim().split('\n').map(JSON.parse)
const sha = name => createHash('sha256').update(readFileSync(path(name))).digest('hex')
const input = JSON.parse(read('frozen-inputs.json'))
const trace = rows('benchmark.ndjson')
assert.equal(trace[0].input_sha256, sha('frozen-inputs.json'))
assert.equal(trace.at(-1).kind, 'completed')
assert.equal(trace.at(-1).frozen, 11)
assert.equal(input.holdout_executed, false)
const comparisons = trace.filter(row => row.kind === 'comparison')
const ratios = (numerator, denominator) => ({ numerator, denominator })
const sum = xs => xs.reduce((a, b) => a + b, 0)
const timing = items => {
    const sorted = items.filter(Number.isFinite).sort((a, b) => a - b)
    return sorted.length === 0 ? null : { n: sorted.length,
        p50_ms: sorted[Math.ceil(sorted.length * .5) - 1], p95_ms: sorted[Math.ceil(sorted.length * .95) - 1] }
}
const cohort = (name, depth) => comparisons.filter(row => row.cohort === name && row.depth === depth)
const assess = (group, mode) => {
    const cases = group.map(row => {
        const variant = row.results[mode]
        const isFull = id => row.labels[id] === 'full'
        const isRelevant = id => isFull(id) || row.labels[id] === 'partial'
        const displayed = variant.shown.map(card => card.id)
        const prior = row.baseline.filter(card => isFull(card.id)).map(card => card.id)
        const full = displayed.filter(isFull)
        const before = variant.admitted_ids.filter(isFull)
        const oracleLimit = Math.min(5, before.length)
        const ranked = mode === 'C' || mode.endsWith('_C')
        return {
            known_window: Object.values(row.window).filter(isFull).length,
            judged_window: Object.values(row.window).filter(id => row.labels[id] && row.labels[id] !== 'unjudged').length,
            candidate_count: Object.keys(row.window).length,
            known_relevant_window: Object.values(row.window).filter(isRelevant).length,
            full_before: before.length, full_selected_raw: ranked ? 0 : variant.composer_ids.filter(isFull).length,
            full_shown: full.length, relevant_shown: displayed.filter(isRelevant).length, shown: displayed.length,
            irrelevants: displayed.filter(id => row.labels[id] === 'irrelevant').length,
            unjudged: displayed.filter(id => !row.labels[id] || row.labels[id] === 'unjudged').length,
            partial: variant.shown.filter(card => card.match === 'partial').length,
            supported: variant.shown.filter(card => card.match === 'supported').length,
            false_supported: variant.shown.filter(card => card.match === 'supported'
                && ['partial', 'irrelevant'].includes(row.labels[card.id])).length,
            unjudged_supported: variant.shown.filter(card => card.match === 'supported'
                && (!row.labels[card.id] || row.labels[card.id] === 'unjudged')).length,
            unknown: variant.states.unknown ?? 0,
            negative: Number(row.negative), correct_rejection: Number(row.negative && displayed.length === 0
                && ['insufficient_evidence', 'no_confirmed_matches'].includes(variant.status)),
            technical: Number(variant.status === 'qualification_unavailable'),
            abstained_with_admitted: Number(variant.status === 'composer_abstained'),
            omitted_admitted: Object.values(variant.omitted_admitted_ids).length,
            prior_full: prior.length, retained_full: prior.filter(id => full.includes(id)).length,
            additional_full: full.filter(id => !prior.includes(id)).length,
            avoidable_gap: Math.max(oracleLimit - full.length, 0), attainable_top5: oracleLimit,
            historical_estimate_ms: !Number.isFinite(row.historical_server_ms) || !Number.isFinite(row.historical_composer_ms) ? null
                : Math.max(0, row.historical_server_ms - row.historical_composer_ms) + (variant.composer.ms ?? 0)
                    + (variant.composer.packing_ms ?? 0) + variant.qualification_ms + row.parse_ms,
        }
    })
    const totals = key => sum(cases.map(row => row[key]))
    const results = group.map(row => row.results[mode])
    const rates = {
        precision_at5: ratios(totals('full_shown'), group.length * 5),
        full_among_shown: ratios(totals('full_shown'), totals('shown')),
        recall_known_full: ratios(totals('full_shown'), totals('known_window')),
        loss_known_relevant: ratios(totals('known_relevant_window') - totals('relevant_shown'), totals('known_relevant_window')),
        loss_after_admission_full: ratios(totals('full_before') - totals('full_shown'), totals('full_before')),
        avoidable_gap: ratios(totals('avoidable_gap'), totals('attainable_top5')),
        partial: ratios(totals('partial'), totals('shown')),
        unknown: ratios(totals('unknown'), totals('candidate_count')),
        judged_window: ratios(totals('judged_window'), totals('candidate_count')),
        false_supported: ratios(totals('false_supported'), totals('supported') - totals('unjudged_supported')),
        retained_full: ratios(totals('retained_full'), totals('prior_full')),
        semantic_refusals: ratios(totals('correct_rejection'), totals('negative')),
        technical: ratios(totals('technical'), group.length),
    }
    return { queries: group.length, ...Object.fromEntries(['known_window', 'full_before', 'full_selected_raw', 'full_shown', 'shown',
        'irrelevants', 'unjudged', 'unjudged_supported', 'additional_full', 'abstained_with_admitted', 'omitted_admitted']
        .map(key => [key, totals(key)])), ...rates,
        composer_requests: mode === 'A' || mode.startsWith('Oracle_A') || mode === 'Vision_A' ? 0 : sum(results.map(row => row.composer.requests)),
        composer_llm_calls: sum(results.map(row => row.composer.calls ?? 0)),
        composer_unobserved_calls: results.filter(row => row.composer.calls === null).length,
        parser_archived_calls: mode.startsWith('Oracle_') ? 0 : sum(group.map(row => row.parse_calls)),
        context_bytes: sum(results.map(row => row.composer.bytes)),
        qualification: timing(results.map(row => row.qualification_ms)), packing: timing(results.map(row => row.composer.packing_ms)),
        composer: timing(results.map(row => row.composer.ms)), estimated_server: timing(cases.map(row => row.historical_estimate_ms)),
    }
}
const assessCohort = (group, names) => Object.fromEntries(names.map(mode => [mode, assess(group, mode)]))
const main = cohort('frozen', 10)
const wide = cohort('frozen', 20)
assert.equal(main.length, 11)
assert.equal(wide.length, 11)
const dialogue = trace.filter(row => row.kind === 'dialogue')
const http = existsSync(path('http.ndjson')) && read('http.ndjson').trim() ? rows('http.ndjson') : []
const dialogueRetrieval = existsSync(path('dialogue-retrieval.ndjson')) ? rows('dialogue-retrieval.ndjson')
    : http.filter(row => row.kind === 'dialogue_retrieval')
const live = Object.fromEntries(['A_live', 'B', 'C'].map(profile => {
    const matched = http.filter(row => row.profile === profile)
    const ok = matched.filter(row => row.http === 200)
    return [profile, { http_success: ratios(ok.length, matched.length), wall: timing(ok.map(row => row.wall_ms)),
        qualification: timing(ok.map(row => row.stages?.semantic_qualification?.ms)),
        retrieval: timing(ok.map(row => row.stages?.hybrid?.ms)),
        composer: timing(ok.map(row => row.stages?.composer?.ms)), packing: timing(ok.map(row => row.stages?.rag_pack?.ms)),
        archived_retrieval_equal: ratios(ok.filter(row => row.archived_retrieval_equal).length, ok.length),
        composer_calls: sum(ok.map(row => row.composer_calls ?? 0)), parser_calls: sum(ok.map(row => row.parser_calls ?? 0)),
        context_bytes: sum(ok.map(row => row.composer_context_bytes ?? 0)),
    }]
}))
const funnel = input.funnels.map(row => ({ id: row.id, confirmed_catalog: row.confirmed_in_catalog.length,
    dense_top50: row.confirmed_in_catalog.filter(item => item.dense_rank > 0 && item.dense_rank <= 50).length,
    hybrid_top20: row.confirmed_in_catalog.filter(item => item.rag_top20_rank !== null).length,
    rag_top10: row.confirmed_in_catalog.filter(item => item.rag_top10_rank !== null).length,
    r2b: row.confirmed_in_catalog.filter(item => item.r2b_shown).length,
    ranked_top20: row.confirmed_in_catalog.filter(item =>
        wide.find(result => result.id === row.id).results.C.shown.some(source => source.id === item.artwork)).length,
}))
writeFileSync(path('metrics.json'), JSON.stringify({
    main: assessCohort(main, ['A', 'A_live', 'B', 'C', 'Oracle_A', 'Oracle_C']),
    depth: { top10: assessCohort(main, ['A_live', 'B', 'C']), top20: assessCohort(wide, ['A_live', 'B', 'C']) },
    vision: assessCohort(main, ['A', 'Vision_A', 'C', 'Vision_C']),
    constructed: assessCohort(cohort('constructed', 10), ['A_live', 'B', 'C']),
    dialogue: { correct: ratios(dialogue.filter(row => row.correct).length, dialogue.length), route: timing(dialogue.map(row => row.ms)),
        live_correct: ratios(dialogueRetrieval.filter(row => row.correct).length, dialogueRetrieval.length),
        live_searches: dialogueRetrieval.filter(row => row.searched).length,
        excluded_repeats: sum(dialogueRetrieval.map(row => row.excluded_repeats)),
    },
    live, funnel, verified_originals: trace[0].verified_originals,
    vision_extended_pairs: sum(main.map(row => Object.keys(row.full_vision_facts).length)),
}, null, 2) + '\n')
