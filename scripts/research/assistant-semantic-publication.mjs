import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [r1, r2, output, r2b, r2c] = process.argv.slice(2)
if (!r1 || !r2 || !output) throw Error('Pass local R1, local R2A, an empty publication directory, and optionally local R2B and R2C-1')
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const read = (dir, name) => readFileSync(join(dir, name))
const json = bytes => JSON.parse(bytes.toString('utf8').replace(/^\uFEFF/, ''))
const r1Manifest = json(read(r1, 'manifest.json'))
const r1ProtocolBytes = read(r1, 'protocol.json')
const r1ResultsBytes = read(r1, 'comparison.json')
assert.equal(sha(r1ProtocolBytes), r1Manifest.protocol_sha256)
assert.equal(sha(r1ResultsBytes), r1Manifest.sha256['comparison.json'])
const r1Protocol = json(r1ProtocolBytes)
const r1Results = json(r1ResultsBytes)
const r2ProtocolBytes = readFileSync(new URL('assistant-semantic-cases.json', import.meta.url))
const r2Protocol = json(r2ProtocolBytes)
const r2Summary = json(read(r2, 'metrics.json'))
const frozen = json(read(r2, 'frozen-inputs.json'))
assert.equal(frozen.protocol_sha256, sha(r2ProtocolBytes))
assert.equal(frozen.r1_holdout_sha256, r1Manifest.protocol_sha256)
assert.equal(frozen.holdout_executed, false)
assert.equal(r1Manifest.holdout_run, false)

const number = value => {
    assert(Number.isFinite(value) && value >= 0)
    return value
}
const keys = (record, allowed) => Object.fromEntries(allowed.map(key => [key, number(record[key])]))
const digest = value => {
    assert.match(value, /^[a-f0-9]{64}$/)
    return value
}
const ids = list => list.map(id => {
    assert.match(id, /^[DCNR]\d{2}$/)
    return id
})
const ratio = value => keys(value, ['numerator', 'denominator'])
const latency = value => value ? keys(value, ['n', 'p50_ms', 'p95_ms']) : null
const records = (record, names, project) => Object.fromEntries(names.map(name => [name, project(record[name])]))
const projectR1 = record => keys(record, ['turns', 'searched', 'intent_calls', 'composer_calls',
    'partial', 'supported', 'searched_p50_ms', 'searched_p95_ms', 'citation_check_passes'])
const rateNames = ['precision_at5', 'known_full_found', 'irrelevant_shown', 'previously_shown_relevant_excluded',
    'previously_shown_full_excluded', 'negative_semantic_refusals', 'unknown', 'technical_fallbacks']
const projectR2 = record => ({
    ...keys(record, ['search_queries', 'shown_top5', 'shown_unjudged']),
    ...Object.fromEntries(rateNames.map(key => [key, ratio(record[key])])),
    measured_r1_wall: latency(record.measured_r1_wall), measured_parser: latency(record.measured_parser),
    measured_qualification: latency(record.measured_qualification), estimated_wall: latency(record.estimated_wall),
    llm_calls: keys(record.llm_calls, ['baseline', 'additional']),
})
const projectPacking = record => ({
    candidate_state_changes: ratio(record.candidate_state_changes),
    ...keys(record, ['lost_supported_conditions', 'lost_contradicted_conditions']),
})
const files = {
    'protocol.json': {
        version: 1,
        r1: { development_cases: ids(r1Protocol.development_cases), development_controls: ids(r1Protocol.development_controls),
            holdout_count: number(r1Protocol.holdout.length), holdout_sha256: digest(frozen.r1_holdout_sha256), holdout_executed: false },
        r2a: { development_sha256: digest(frozen.protocol_sha256), development_cases: ids(r2Protocol.cases.map(row => row.id)),
            source_archive_sha256: digest(frozen.r1_archive_sha256), chat_model_digest: digest(frozen.chat_digest),
            variants: ['A', 'B', 'C', 'C_packed', 'C_oracle', 'C_oracle_packed'] },
    },
    'aggregates.json': {
        r1: { legacy: projectR1(r1Results.metrics.legacy), C10: projectR1(r1Results.metrics.C10),
            identical_visible_search_pairs: number(r1Results.pairs.filter(row => row.both_searched && row.identical_full_visible_retrieval).length) },
        r2a: {
            variants: Object.fromEntries(['A', 'B', 'C', 'C_packed', 'C_oracle', 'C_oracle_packed']
                .map(name => [name, projectR2(r2Summary.reports[name])])),
            packing: { live_parser: projectPacking(r2Summary.packing.live_parser), oracle: projectPacking(r2Summary.packing.oracle) },
            verified_originals: number(r2Summary.verified_originals),
        },
    },
}
if (r2b) {
    const bytes = readFileSync(new URL('assistant-query-recovery-cases.json', import.meta.url))
    const protocol = json(bytes)
    const run = json(read(r2b, 'metrics.json'))
    assert.equal(sha(bytes), read(r2b, 'development.sha256').toString('utf8').trim())
    assert.deepEqual(protocol.frozen_r2a_cases, r2Protocol.cases.map(row => row.id))
    const parserRates = ['valid', 'primary', 'additional', 'condition_type', 'binding', 'required_coverage', 'excess_ambiguity', 'coverage_complete']
    const qualificationRates = ['full_precision', 'retained_full', 'irrelevant', 'semantic_refusals', 'unknown', 'fallback', 'false_supported']
    const profiles = ['A', 'B', 'C', 'Oracle']
    files['protocol.json'].r2b = {
        development_sha256: digest(sha(bytes)), frozen_r2a_sha256: digest(sha(read(r2, 'frozen-inputs.json'))),
        frozen_r2a_cases: ids(protocol.frozen_r2a_cases), parser_controls: ids(protocol.parser_controls.map(row => row.id)),
        dialogue_cases: ids(protocol.dialogue.map(row => row.id)), profiles, holdout_executed: false,
    }
    files['aggregates.json'].r2b = {
        parser: records(run.parser, ['frozen', 'new_controls'], cohort => records(cohort, profiles, row => ({
            ...records(row, parserRates, ratio), ...keys(row, ['llm_calls', 'rule_cases']),
            measured_model: row.measured_model.n > 0 ? latency(row.measured_model) : null,
            measured_rules: latency(row.measured_rules), component_budget: latency(row.component_budget),
        }))),
        qualifications: records(run.qualifications, [...profiles, 'R2A'], variant => records(variant,
            ['canonical', 'packed', 'vision'], row => ({
                ...records(row, qualificationRates, ratio), ...keys(row, ['shown', 'supported_cards', 'partial_cards']),
                measured_qualification: latency(row.measured_qualification), estimated_pipeline: latency(row.estimated_pipeline),
            }))),
        dialogue: records(run.dialogue, ['A', 'C'], row => ({
            correct: ratio(row.correct), llm_calls: number(row.llm_calls), measured_route: latency(row.measured_route),
        })),
        ...keys(run, ['verified_originals', 'vision_expanded']),
    }
}
if (r2c) {
    assert(r2b)
    const bytes = readFileSync(new URL('assistant-preselection-cases.json', import.meta.url))
    const controls = json(bytes)
    const inputBytes = read(r2c, 'frozen-inputs.json')
    const input = json(inputBytes)
    const run = json(read(r2c, 'metrics.json'))
    const model = json(read(r2c, 'models.json'))
    const benchmark = read(r2c, 'benchmark.ndjson').toString('utf8').replace(/^\uFEFF/, '').trim().split('\n')
    assert.equal(JSON.parse(benchmark[0]).input_sha256, sha(inputBytes))
    assert.equal(JSON.parse(benchmark.at(-1)).kind, 'completed')
    assert.equal(input.r2a_sha256, sha(read(r2, 'frozen-inputs.json')))
    assert.equal(input.r2b_sha256, sha(read(r2b, 'benchmark.ndjson')))
    assert.equal(input.development_sha256, sha(bytes))
    assert.equal(input.holdout_sha256, frozen.r1_holdout_sha256)
    assert.equal(input.holdout_executed, false)
    assert.equal(model.chat_digest, frozen.chat_digest)
    assert.deepEqual(input.cases.map(row => row.id), r2Protocol.cases.map(row => row.id))
    const variants = ['A_live', 'B', 'C']
    const rates = ['precision_at5', 'full_among_shown', 'recall_known_full', 'loss_known_relevant', 'loss_after_admission_full',
        'avoidable_gap', 'partial', 'unknown', 'judged_window', 'false_supported', 'retained_full', 'semantic_refusals', 'technical']
    const numeric = ['queries', 'known_window', 'full_before', 'full_selected_raw', 'full_shown', 'shown', 'irrelevants', 'unjudged',
        'unjudged_supported', 'additional_full', 'abstained_with_admitted', 'omitted_admitted', 'composer_requests', 'composer_llm_calls',
        'composer_unobserved_calls', 'parser_archived_calls', 'context_bytes']
    const summarize = row => ({
        ...keys(row, numeric), ...records(row, rates, ratio),
        ...records(row, ['qualification', 'packing', 'composer', 'estimated_server'], latency),
    })
    files['protocol.json'].r2c_1 = {
        development_sha256: digest(sha(bytes)), frozen_inputs_sha256: digest(sha(inputBytes)),
        source_r2b_sha256: digest(input.r2b_sha256), chat_model_digest: digest(model.chat_digest),
        development_cases: ids(input.cases.map(row => row.id)), constructed_controls: ids(controls.controls.map(row => row.id)),
        dialogue_cases: ids(controls.dialogue.map(row => row.id)),
        variants: ['A', ...variants, 'Oracle_A', 'Oracle_C'], qualification_depths: [10, 20], holdout_executed: false,
        precision_at5: 'full matches over five slots per query', corpus_funnel: 'counts of explicitly confirmed catalog examples',
    }
    files['aggregates.json'].r2c_1 = {
        main: records(run.main, ['A', ...variants, 'Oracle_A', 'Oracle_C'], summarize),
        depth: records(run.depth, ['top10', 'top20'], group => records(group, variants, summarize)),
        vision: records(run.vision, ['A', 'Vision_A', 'C', 'Vision_C'], summarize),
        constructed: records(run.constructed, variants, summarize),
        dialogue: { ...records(run.dialogue, ['correct', 'live_correct'], ratio), route: latency(run.dialogue.route),
            ...keys(run.dialogue, ['live_searches', 'excluded_repeats']) },
        live: records(run.live, variants, row => ({
            ...records(row, ['http_success', 'archived_retrieval_equal'], ratio),
            ...records(row, ['wall', 'qualification', 'retrieval', 'composer', 'packing'], latency),
            ...keys(row, ['composer_calls', 'parser_calls', 'context_bytes']),
        })),
        funnel: run.funnel.map(row => ({ case: ids([row.id])[0], ...keys(row, ['confirmed_catalog', 'dense_top50', 'hybrid_top20',
            'rag_top10', 'r2b', 'ranked_top20']) })),
        ...keys(run, ['verified_originals', 'vision_extended_pairs']),
    }
}
mkdirSync(output, { recursive: true })
const sums = Object.entries(files).map(([name, data]) => {
    const bytes = JSON.stringify(data, null, 2) + '\n'
    writeFileSync(join(output, name), bytes, { flag: 'wx' })
    return `${sha(bytes)}  ${name}`
})
writeFileSync(join(output, 'SHA256SUMS'), sums.join('\n') + '\n', { flag: 'wx' })
