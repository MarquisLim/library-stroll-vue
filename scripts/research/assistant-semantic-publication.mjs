import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [r1, r2, output, r2b, r2c, r2c2, r2c2r, r2c2f, r3a, r3b, r4, r2d1] = process.argv.slice(2)
if (!r1 || !r2 || !output) throw Error('Pass local R1, local R2A, an empty publication directory, then optional stages through 2D-1')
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
if (r2c2) {
    assert(r2c)
    const run = json(read(r2c2, 'metrics.json'))
    const inputBytes = read(r2c2, 'inputs.json')
    const source = json(inputBytes)
    const controlsBytes = readFileSync(new URL('assistant-attribute-cases.json', import.meta.url))
    const controls = json(controlsBytes)
    const queueBytes = read(r2c2, 'visual/queue.json')
    const annotations = json(read(r2c2, 'visual/ratings.local.json'))
    const retrieval = read(r2c2, 'retrieval.ndjson')
    const trace = retrieval.toString('utf8').replace(/^\uFEFF/, '').trim().split('\n')
    assert.equal(JSON.parse(trace[0]).inputs_sha256, sha(inputBytes))
    assert.equal(JSON.parse(trace.at(-1)).kind, 'completed')
    assert.equal(json(queueBytes).ranking_sha256, sha(retrieval))
    assert.equal(annotations.queue_sha256, sha(queueBytes))
    assert.equal(source.prior_sha256, sha(read(r2c, 'frozen-inputs.json')))
    assert.equal(source.controls_sha256, sha(controlsBytes))
    assert.equal(source.holdout_sha256, frozen.r1_holdout_sha256)
    assert.equal(source.holdout_executed, false)
    for (const phase of ['retrieval', 'answers', 'http']) {
        const before = json(read(r2c2, phase+'-integrity-before.json'))
        const after = json(read(r2c2, phase+'-integrity-after.json'))
        assert.deepEqual(before, after)
        assert.deepEqual(before.models, source.digests)
    }
    const profiles = ['A','B','C','D','E','E_RRF','Oracle_D','Oracle_E']
    const cohorts = ['frozen','controls','all']
    const outcomes = ['ranked','composer','strict']
    const backends = ['mysql','qdrant','ollama','visibility','ai_http']
    const rankRates = ['recall_at10','recall_at20','recall_at50','precision_at5','full_among_first5']
    const answerRates = ['precision_at5','full_among_shown','partial','unknown','false_supported','retained_r2c1','refusals','technical']
    const dcg = row => ({ n: number(row.n), mean: row.n ? number(row.mean) : null })
    const rankMetrics = row => ({ ...records(row, rankRates, ratio),
        ...records(row, ['ndcg_at5','ndcg_at10'], dcg),
        ...keys(row, ['queries','known_full','unjudged_at5','irrelevant_at5','added_full_at20','lost_full_at20','candidates_at50','unjudged_at50']),
    })
    const answerMetrics = row => ({ ...records(row, answerRates, ratio),
        ...records(row, ['qualification','composer'], latency),
        ...keys(row, ['shown','irrelevant','unjudged','composer_calls','context_bytes']),
    })
    const evidence = row => ({ ...keys(row, ['pairs','expanded','f1_to_f2','partial_to_contradicted','full_to_compact_lost']),
        versions: records(row.versions, ['F1','F2','F3'], state => keys(state, ['supported','partial','unknown','contradicted','irrelevant'])) })
    const components = row => ({
        ...records(row, ['dense','wall','metadata_load','metadata_score','estimated_component_wall'], latency),
        backend_counts: keys(row.backend_counts, backends),
        ...(Object.hasOwn(row, 'llm_calls') ? keys(row, ['llm_calls']) : {}),
    })
    const fallbackReasons = ['ambiguous_query','unresolved_query_terms','structure_unavailable','missing_query_condition',
        'no_visual_target','time_budget','corpus_limit','branch_unavailable']
    files['protocol.json'].r2c_2 = {
        development_sha256: digest(sha(controlsBytes)), frozen_inputs_sha256: digest(sha(inputBytes)),
        visual_queue_sha256: digest(sha(queueBytes)), prior_r2c_1_sha256: digest(source.prior_sha256),
        model_digests: records(source.digests, ['chat','vision','embedding'], digest),
        development_cases: ids(source.cases.filter(row => row.baseline).map(row => row.id)), controls: ids(controls.controls.map(row => row.id)),
        variants: profiles, candidate_budget: number(source.budget), rag_window: number(source.rag_window), holdout_executed: false,
        relevance_scope: 'known positives in the pooled visual review and verified catalog examples',
    }
    files['aggregates.json'].r2c_2 = {
        archival: { ...keys(run.archival, ['cases','full','shown','irrelevant']), semantic_refusals: ratio(run.archival.semantic_refusals) },
        rank: records(run.rank, cohorts, group => records(group, profiles, rankMetrics)),
        final: records(run.final, cohorts, group => records(group, ['B','E'], row => records(row, outcomes, answerMetrics))),
        evidence: records(run.evidence, ['B','E','r2c1_controls'], evidence),
        components: records(run.components, ['A','B','C','D','E','Oracle_D','parser_controls'], components),
        live: records(run.live, ['B_ranked','E_ranked','E_composer'], row => ({
            ...records(row, ['wall','attribute','qualification','composer'], latency),
            success: ratio(row.success), ...keys(row, ['composer_calls','parser_calls']), backend_counts: keys(row.backend_counts, backends),
        })),
        funnel: run.funnel.map(row => ({ case: ids([row.case])[0], ...keys(row, ['known','dense50','hybrid20','e20','rag10','admitted','ranked','composer']) })),
        branch_fallback: records(run.branch_fallback, ['D','Oracle_D'], row =>
            Object.fromEntries(fallbackReasons.filter(reason => Object.hasOwn(row, reason)).map(reason => [reason, number(row[reason])]))),
        pool: { ...keys(run.pool, ['pairs','indexed_demo','originals','missing']),
            manual: keys(run.pool.manual, ['full','partial','irrelevant','unjudged']), dense_equal: ratio(run.pool.dense_equal) },
    }
}
if (r2c2r) {
    assert(r2c2)
    const run = json(read(r2c2r, 'metrics.json'))
    const source = json(read(r2c2, 'manifest.json'))
    const traceBytes = read(r2c2r, 'factors.ndjson')
    const trace = traceBytes.toString('utf8').trim().split('\n')
    const start = JSON.parse(trace[0])
    assert.equal(JSON.parse(trace.at(-1)).cases, 20)
    assert.equal(start.upstream_sha256, sha(read(r2c2, 'manifest.json')))
    assert.equal(start.retrieval_sha256, source.sha256['retrieval.ndjson'])
    assert.equal(run.review.queue_sha256, source.sha256['visual/queue.json'])
    assert.equal(run.review.status, 'pending_independent_human_review')
    assert.equal(run.review.submissions, 0)
    assert.equal(source.holdout_executed, false)
    const factors = ['F1','F2','F2+','F3']
    const policies = ['P1','P2','P3']
    const states = ['supported','partial','unknown','contradicted','irrelevant']
    const conditions = ['color','background_color','media','count','presence','relation']
    const cohorts = ['frozen','controls','all']
    const summarizePolicy = row => ({
        ...keys(row, ['queries','candidate_pairs','shown','irrelevant','unjudged','lost_full_in_window','new_full_vs_r2c2','hidden_by_strict']),
        ...records(row, ['precision_at5','full_among_shown','recall_known_full','recall_known_relevant','recall_frozen_window','retained_r2c1',
            'retained_r2c2','false_supported','false_partial','unknown','contradicted','refusals','technical'], ratio),
        unverified_in_partial: keys(row.unverified_in_partial, conditions),
    })
    const summarizeFactor = row => ({
        ...keys(row, ['volume_bytes','composer_context_bytes','omitted_fields','composer_calls']),
        ...records(row, ['preparation','qualification','total'], latency), states: keys(row.states, states),
        policies: records(row.policies, policies, summarizePolicy),
    })
    const transition = row => ({ changed: number(row.changed), states: records(row.states, states, state => keys(state, states)),
        conditions: records(row.conditions, conditions, value => keys(value, ['changed','unknown_to_contradicted','unknown_to_supported'])) })
    files['protocol.json'].r2c_2r = {
        source_r2c_2_sha256: digest(start.upstream_sha256), retrieval_sha256: digest(start.retrieval_sha256),
        visual_queue_sha256: digest(run.review.queue_sha256),
        format_probe_sha256: digest(sha(readFileSync(new URL('assistant-full-evidence-formats.json', import.meta.url)))),
        factors, policies, cases: 20, frozen: 11, controls: 9, holdout_executed: false,
        visual_review: 'pending_independent_human_review',
    }
    files['aggregates.json'].r2c_2r = {
        factors: records(run.factors, cohorts, cohort => records(cohort, factors, summarizeFactor)),
        changes: records(run.changes, cohorts, cohort => records(cohort, ['summary','lists','packed'], transition)),
        diagnostics: { changed_pairs: number(run.diagnostic.length),
            partial_to_contradicted: number(run.diagnostic.filter(row => row.from === 'partial' && row.to === 'contradicted').length) },
        visual_formats: { ...keys(run.format, ['checked','photo']), supported: keys(run.format.supported, factors.slice(0,3)),
            unknown_photo: keys(run.format.unknown_photo, factors.slice(0,3)) },
        review: { status: 'pending_independent_human_review', ...keys(run.review, ['pairs','submissions']) },
        verified_originals: number(run.verified_originals),
    }
}
if (r2c2f) {
    assert(r2c2r)
    const run = json(read(r2c2f, 'metrics.json'))
    const http = json(read(r2c2f, 'wire-metrics.json'))
    const paths = [['factors', 'factors.ndjson'], ['http', 'http.ndjson'], ['wire', 'wire.ndjson']]
    const source = json(read(r2c2, 'manifest.json'))
    const factorBytes = read(r2c2f, 'factors.ndjson')
    const start = JSON.parse(factorBytes.toString().trim().split('\n')[0])
    assert.equal(start.r2c2_manifest_sha256, sha(read(r2c2, 'manifest.json')))
    assert.equal(start.r2c2r_manifest_sha256, sha(read(r2c2r, 'manifest.json')))
    assert.equal(start.retrieval_sha256, source.sha256['retrieval.ndjson'])
    assert.equal(start.holdout_sha256, frozen.r1_holdout_sha256)
    assert.equal(source.holdout_executed, false)
    assert.equal(run.review.queue_sha256, source.sha256['visual/queue.json'])
    for (const [phase] of paths) {
        const before = json(read(r2c2f, phase+'-integrity-before.json'))
        const after = json(read(r2c2f, phase+'-integrity-after.json'))
        assert.deepEqual(before, after)
        assert.deepEqual(before, run.integrity)
    }
    const profiles = ['A','B','C']
    const groups = ['original','controls','all']
    const states = ['supported','partial','unknown','contradicted','irrelevant']
    const backends = ['mysql','qdrant','ollama','visibility','ai_http']
    const fallback = value => Object.fromEntries(['unresolved_query_terms','ambiguous_query','missing_query_condition','structure_unavailable',
        'no_visual_target','time_budget','corpus_limit','branch_unavailable']
        .filter(key => Object.hasOwn(value, key)).map(key => [key, number(value[key])]))
    const dcg = value => ({ n: number(value.n), mean: value.n ? number(value.mean) : null })
    const retrieval = value => ({ ...records(value, ['recall_at10','recall_at20','recall_at50','precision_at5'], ratio),
        ...records(value, ['ndcg_at5','ndcg_at10'], dcg),
        ...records(value, ['changes_at10','changes_at20','changes_at50'], row => keys(row, ['added_full','lost_full','unjudged'])) })
    const answer = value => ({
        ...keys(value, ['shown','recovered_vs_historical','full_in_window','full_admitted','unjudged']),
        ...records(value, ['precision_at5','full_among_shown','recall_known_full','retention','irrelevant',
            'false_supported','false_partial','unknown','refusals','technical'], ratio),
        ...records(value, ['qualification','selection'], latency),
    })
    const composition = value => ({ ...answer(value), composer: latency(value.composer), ...keys(value, ['bytes','calls']) })
    const interval = value => {
        const { lower, upper, mean } = value
        assert([lower, upper, mean].every(Number.isFinite))
        return { ...keys(value, ['n','improved','tied','worsened']), lower, upper, mean }
    }
    const maybeLatency = value => value.n ? latency(value) : { n: 0, p50_ms: null, p95_ms: null }
    const performance = value => ({
        ...records(value, ['wall','kernel'], maybeLatency), counts: keys(value.counts, backends),
        phases: records(value.phases, ['query_understanding','hybrid','dense','attribute_retrieval','attribute_fusion','semantic_qualification','source_selection','rag_recheck'], maybeLatency),
        ...keys(value, ['evidence_bytes','attribute_documents','parser_calls','composer_calls','http_errors','technical_errors']),
        branch_fallback: fallback(value.branch_fallback),
    })
    const review = json(read(r2c2f, 'review/status.json'))
    const supplementBytes = read(r2c2f, 'review/supplement/queue.json')
    assert.equal(sha(supplementBytes), review.queue_sha256)
    assert.equal(review.pairs, run.attribute_unpooled.length)
    assert.equal(review.status, 'pending_independent_human_review')
    assert.equal(review.submissions, 0)
    const supplemental = number(review.pairs)
    files['protocol.json'].r2c_2f = {
        source_r2c_2_sha256: digest(start.r2c2_manifest_sha256), source_r2c_2r_sha256: digest(start.r2c2r_manifest_sha256),
        retrieval_sha256: digest(start.retrieval_sha256), visual_queue_sha256: digest(run.review.queue_sha256),
        supplemental_queue_sha256: digest(review.queue_sha256), holdout_executed: false,
        evidence: 'vision-summary-v2', policy: 'strict', selection: 'ranked', branch_evidence: 'short',
        candidate_budget: 50, http_candidate_budget: 20, rag_window: 10, displayed_maximum: 5, rrf_k: number(start.rrf_k),
        bootstrap_iterations: 10000, bootstrap_seed: 2542026, nDCG_gains: [3,1,0],
        variants: ['Hybrid','Hybrid+Reserve','Hybrid+two-level-RRF'], diagnostic_factors: ['mixed','strict-composer-on-C','full-summary-retrieval'],
        provisional_profile: 'Hybrid+Reserve/D1/F2/Strict/ranked', visual_review: 'pending_independent_human_review',
        artifact_sha256: Object.fromEntries([...paths.map(([,name]) => name), 'metrics.json', 'wire-metrics.json'].map(name => [name, digest(sha(read(r2c2f, name)))])),
    }
    files['aggregates.json'].r2c_2f = {
        comparisons: records(run.comparative, groups, cohort => ({ queries: number(cohort.queries),
            retrieval: records(cohort.retrieval, profiles, retrieval), strict: records(cohort.strict, profiles, answer),
            mixed: records(cohort.mixed, profiles, answer), composer_C: composition(cohort.composer_C),
            depth20_strict: records(cohort.depth20_strict, profiles, row => ({ ...records(row, ['full_among_shown','retention','irrelevant'], ratio), unjudged: number(row.unjudged) })),
        })),
        paired: records(run.paired, ['B_minus_A','C_minus_A','C_minus_B'], row => records(row, ['full_at10','full_strict'], interval)),
        attribute: records(run.attribute, ['D1','D2'], row => ({ ...records(row, ['elapsed','load','score','verification'], latency),
            ...keys(row, ['mysql','evidence_bytes','candidates','full']), states: keys(row.states, states), fallback: fallback(row.fallback) })),
        attribute_added: { all: number(run.attribute_changes.filter(row => row.added).length), full: number(run.attribute_changes.filter(row => row.added && row.label === 'full').length),
            unjudged: number(run.attribute_changes.filter(row => row.added && row.label === 'unjudged').length), excluded: number(run.attribute_changes.filter(row => !row.added).length),
            same_D1_as_archive: number(run.d1_same_as_r2c2) },
        wire_http: records(http, ['A','B','C','C_D2'], row => records(row, ['all','first_rules','first_llm','subsequent_rules','subsequent_llm'], performance)),
        review: { historical_pairs: number(run.review.historical_pairs), independent_submissions: number(run.review.independent_submissions),
            supplemental_pairs: supplemental, supplemental_submissions: number(review.submissions) },
        verified_window_originals: number(start.verified_window_originals), qdrant_points_verified: number(run.integrity.points),
    }
}
if (r3a) {
    assert(r2c2f)
    const study = json(read(r3a, 'metrics.json'))
    const frozenBytes = read(r3a, 'frozen.json')
    const input = json(frozenBytes)
    const factor = read(r3a, 'factors.ndjson').toString('utf8').trim().split('\n')
    const first = JSON.parse(factor[0])
    const review = json(read(r3a, 'review/status.json'))
    assert.equal(first.frozen_sha256, sha(frozenBytes))
    assert.equal(first.metadata_sha256, sha(read(r3a, 'metadata.ndjson')))
    assert.equal(first.holdout_sha256, frozen.r1_holdout_sha256)
    assert.equal(input.holdout_executed, false)
    assert.equal(input.controls_sha256,sha(readFileSync(new URL('assistant-vision-r3a-controls.json', import.meta.url))))
    assert.equal(input.factors_sha256,sha(read(r2c2f, 'factors.ndjson')))
    assert.equal(review.queue_sha256,sha(read(r3a, 'review/packet/queue.json')))
    assert.equal(review.status,'pending_independent_human_review')
    assert.equal(review.submissions,0)
    assert.deepEqual(json(read(r3a, 'wire-integrity-before.json')),json(read(r3a, 'wire-integrity-after.json')))
    assert.deepEqual(study.verified.index,json(read(r2c2f, 'wire-integrity-before.json')))
    const types = ['photo','painting','drawing','engraving','illustration','render','unknown']
    const models = ['A','B','B_short','Oracle']
    const numberOrNull = value => value === null ? null : number(value)
    const format = value => ({ ...records(value, ['precision','recall','unknown'], ratio),
        ...keys(value,['macro_classes','on_unknown_reference']), f1:numberOrNull(value.f1),macro_f1:numberOrNull(value.macro_f1),
        matrix:records(value.matrix,types.slice(0,-1), row=>keys(row,types)),
        per_type:records(value.per_type,types.slice(0,-1),row=>({ ...records(row,['precision','recall'],ratio),
            f1:numberOrNull(row.f1), ...keys(row,['explicit_wrong','abstentions','false_negative']) })),
    })
    const binary = value => ({ ...records(value,['precision','recall','uncertain'],ratio),
        ...keys(value,['missing_positives','false_supported']),f1:numberOrNull(value.f1), })
    const legacy = value => ({ ...records(value,['final_full','precision_at5','recall_known_final','recall_at10','recall_at20','retained'],ratio),
        ...keys(value,['pairs','known_false_supported','unjudged']),qualification_ms:latency(value.qualification_ms),
        qualified_unknown:value.qualified_unknown===null?null:ratio(value.qualified_unknown) })
    const wire = value => ({ ...records(value,['wall','first','subsequent','qualification'],latency),
        db_model_calls:keys(value.db_model_calls,['mysql','qdrant','ollama']), ...keys(value,['http_error','technical_error']) })
    files['protocol.json'].r3a = {
        frozen_sample_sha256:digest(first.frozen_sha256),metadata_snapshot_sha256:digest(first.metadata_sha256),
        upstream_factors_sha256:digest(input.factors_sha256),controls_sha256:digest(input.controls_sha256),visual_queue_sha256:digest(review.queue_sha256),
        holdout_executed:false,profiles:models,reference:'local development image inspection and archived ratings',
        retrieval:'Hybrid + Reserve',attribute_evidence:'D1',evidence:'vision-summary-v2',policy:'strict',selection:'ranked',independent_review:'pending',
        provisional_matcher:'B opt-in',
        artifact_sha256:Object.fromEntries(['factors.ndjson','metrics.json','wire.ndjson'].map(file=>[file,digest(sha(read(r3a,file)))])),
    }
    const coverage = study.coverage
    files['aggregates.json'].r3a = {
        media:records(study.media,models,format),features:records(study.features,models,binary),
        feature_types:records(study.feature_types,['background_color','subject','subject_role','relation','object_color','count','negative'],
            row=>records(row,['A','B','Oracle'],binary)),regression:records(study.regression,['A','B','Oracle'],legacy),
        coverage:{ ...keys(coverage,['panel','panel_frame']),
            strata:keys(coverage.strata,['diagnostic','photograph','drawing','painting','print','illustration','render','ambiguous','background','background_multicolor','relation']),
            media_cues:keys(coverage.media_cues,['direct','absent','weak','field_only','wrong_scope']),
            oracle_types:Object.fromEntries(types.map(type=>[type,number(coverage.oracle_types[type]??0)])),
            all_lexical_cues:keys(coverage.all_lexical_cues,['subject_inventory','dominant_palette','background_mention','background_color_cue',
                'object_color_cue','count_cue','relation_cue','negative_cue','primary_secondary_cue']),
            classification:Object.fromEntries(['A','B','C','D','E','F'].map(key=>[key,number(coverage.classification[key]??0)])),
            ...records(coverage,['positive_controls_with_direct_fact','panel_conflicting_format'],ratio), },
        wire:{ profiles:records(study.wire.profiles,['A','B'],wire),
            ...records(study.wire,['identical_retrieval','identical_output'],ratio) },
        review:keys(review,['count','submissions']),verified_originals:number(study.verified.all_originals),
    }
}
if (r3b) {
    assert(r3a)
    const data = json(read(r3b,'metrics.json'))
    const inputBytes = read(r3b,'inputs.json')
    const inputs = json(inputBytes)
    const factors = read(r3b,'factors.ndjson').toString().trim().split('\n')
    const start = JSON.parse(factors[0])
    const end = JSON.parse(factors.at(-1))
    const vision = read(r3b,'vision.ndjson').toString().trim().split('\n')
    const extraction = JSON.parse(vision[0])
    assert.equal(inputs.holdout_executed,false)
    assert.equal(inputs.holdout_sha256,frozen.r1_holdout_sha256)
    assert.equal(start.holdout_sha256,inputs.holdout_sha256)
    assert.equal(inputs.panel_sha256,sha(read(r3a,'frozen.json')))
    assert.equal(inputs.metadata_sha256,sha(read(r3a,'metadata.ndjson')))
    assert.equal(inputs.queue_sha256,sha(read(r3a,'review/packet/queue.json')))
    assert.equal(start.input_sha256,sha(inputBytes))
    assert.equal(extraction.inputs_sha256,start.input_sha256)
    assert.equal(start.protocol_sha256,sha(readFileSync(new URL('assistant-typed-visual-protocol.json',import.meta.url))))
    assert.equal(start.vision_sha256,sha(read(r3b,'vision.ndjson')))
    assert.equal(start.reference_sha256,sha(read(r3b,'reference.local.json')))
    assert.equal(JSON.parse(vision.at(-1)).analyses,94)
    assert.equal(end.regressions,20)
    assert.equal(end.panel,47)
    assert.deepEqual(data.integrity,json(read(r3b,'wire-integrity-before.json')))
    assert.deepEqual(data.integrity,json(read(r3b,'wire-integrity-after.json')))
    assert.deepEqual(data.integrity,json(read(r3a,'wire-integrity-after.json')))
    assert.equal(data.reference.independent_human,false)
    const modelModes = ['A','B','C','D','Oracle']
    const variants = ['A','B','C_type','C_type_background','C_all','D_type','D_type_background','D_all','Oracle']
    const types = ['photo','painting','drawing','engraving','illustration','render','mixed','other','unknown']
    const states = ['known','ambiguous','absent','unknown']
    const roles = ['primary','secondary','incidental','absent','unknown']
    const numbers = (record, labels) => Object.fromEntries(labels.map(label=>[label,number(record[label]??0)]))
    const score = item => ({ ...records(item,['precision','recall'],ratio), f1:item.f1===null?null:number(item.f1),
        ...keys(item,['false_positive','false_negative']) })
    const maybeLatency = value => value.n ? latency(value) : {n:0,p50_ms:null,p95_ms:null}
    const volume = value => keys(value,['n','p50_bytes','p95_bytes'])
    const fusion = item => ({ ...records(item,['full','precision_at5','known_in_window','retained','qualified_unknown'],ratio),
        ...keys(item,['unjudged','false_supported','conflicts','typed_confirmations','typed_proof_cards']), qualification_ms:maybeLatency(item.qualification_ms) })
    files['protocol.json'].r3b = {
        upstream_panel_sha256:digest(inputs.panel_sha256),upstream_metadata_sha256:digest(inputs.metadata_sha256),visual_queue_sha256:digest(inputs.queue_sha256),
        inputs_sha256:digest(start.input_sha256),local_reference_sha256:digest(start.reference_sha256),protocol_sha256:digest(start.protocol_sha256),
        model_digest:digest(extraction.digest),prompt_version:'typed-visual-v2.1',schema_version:2,development_panel:47,paired_runs:94,holdout_executed:false,
        qualification:'F2 + typed factors, Strict ranked',candidate_baseline:'Hybrid + Reserve/D1', modes:modelModes,
        independent_review:'pending',application_storage:'isolated',
        artifact_sha256:Object.fromEntries(['factors.ndjson','metrics.json','vision.ndjson','wire.ndjson'].map(name=>[name,digest(sha(read(r3b,name)))])),
    }
    files['aggregates.json'].r3b = {
        format:records(data.format,modelModes,value=>({ ...score(value),unknown:ratio(value.unknown),
            ...keys(value,['macro_classes','predicted_on_unjudged','invalid']),macro_f1:number(value.macro_f1),
            coverage:numbers(value.coverage,types),matrix:records(value.matrix,types.slice(0,6),row=>keys(row,types)),
            per_type:records(value.per_type,types.slice(0,6),score) })),
        background:records(data.background,modelModes,value=>({ ...score(value),state_accuracy:ratio(value.state_accuracy),
            ...keys(value,['color_pairs','unjudged','affirmative_on_ambiguous']),coverage:numbers(value.coverage,states),
            matrix:records(value.matrix,states,row=>keys(row,states)) })),
        subjects:records(data.subjects,modelModes,value=>({ ...score(value),unknown:ratio(value.unknown),
            ...keys(value,['named_pairs','primary_false_positive','unjudged_images']),matrix:records(value.matrix,roles,row=>keys(row,roles)),
            per_role:records(value.per_role,roles.slice(0,3),score) })),
        frozen:records(data.fixed,variants,fusion), diagnostic_controls:records(data.diagnostic_controls,variants,fusion),
        attribute:records(data.attribute,['C','D'],value=>({ ...keys(value,['added_branch','different_rag_windows','final_full','final_cards','final_false_supported','final_unjudged']),
            ...records(value,['before10','after10','before20','after20','retained'],ratio),bounded_branch_ms:latency(value.bounded_branch_ms) })),
        extraction:records(data.extraction,['C','D'],value=>({ valid:ratio(value.valid),...keys(value,['attempts','retries','panel_wall_ms']),elapsed:latency(value.elapsed),
            ...records(value,['image_bytes','request_base64_bytes','hints_utf8_bytes','metadata_bytes'],volume),
            error_counts:numbers(value.errors,['invalid_structured_metadata','invalid_json','missing_required_fields','generation_limit','TimeoutError','ReadTimeout','HTTPStatusError']),
            attempt_outcomes:numbers(value.attempt_outcomes,['vision','invalid_structured_metadata','invalid_json','missing_required_fields','generation_limit','TimeoutError','ReadTimeout','HTTPStatusError']) })),
        http:records(data.live,['B','C','D'],value=>({ ...records(value,['real_http','kernel','hybrid','attribute','load_and_verify','qualification'],maybeLatency),
            errors:number(value.errors),four_format_requests:{ ...keys(value.four_format_requests,['unjudged','shown','requests']),
                correct_of_judged:ratio(value.four_format_requests.correct_of_judged) } })),
        live_windows_equal:ratio({numerator:data.live_pairs.filter(pair=>pair.same_window).length,denominator:data.live_pairs.length}),
        live_outputs_equal:ratio({numerator:data.live_pairs.filter(pair=>pair.same_output).length,denominator:data.live_pairs.length}),
        resource_probe:data.resource_probe===null?null:{ ...keys(data.resource_probe,['images','analyses','all_samples','active_samples']),
            ...records(data.resource_probe,['gpu_percent','gpu_used_mib','host_used_mib'],row=>row.n?keys(row,['n','min','median','max']):{n:0,min:null,median:null,max:null}) },
        verified_originals:number(data.verified_originals),verified_index_points:number(data.integrity.points),
        review:keys(data.reference,['images','submissions']),
    }
}
if (r4) {
    assert(r3b)
    const m=json(read(r4,'metrics.json'))
    const bytes=read(r4,'plan.json')
    const plan=json(bytes)
    const fact=JSON.parse(read(r4,'factors.ndjson').toString().split('\n')[0])
    const priorQueue=read(r3a,'review/packet/queue.json')
    const supplement=read(r4,'review/supplement/queue.json')
    assert.equal(fact.plan_sha256,sha(bytes))
    assert.equal(fact.vision_sha256,sha(read(r4,'vision.ndjson')))
    assert.equal(plan.r3b_sha256,sha(read(r3b,'vision.ndjson')))
    assert.equal(plan.holdout_sha256,frozen.r1_holdout_sha256)
    assert.equal(plan.holdout_executed,false)
    assert.equal(plan.prior_queue_sha256,sha(priorQueue))
    assert.equal(plan.protocol_sha256,sha(readFileSync(new URL('assistant-targeted-visual-protocol.json',import.meta.url))))
    assert.equal(m.reference.supplement_sha256,sha(supplement))
    assert.equal(m.reference.independent_submissions,0)
    assert.deepEqual(m.integrity,json(read(r3b,'wire-integrity-after.json')))
    const judgments=['pairs','definite_reference','positives','negatives','correct_support','false_support','correct_exclusion','false_exclusion',
        'unknown','unknown_on_definite','reported_on_uncertain','reported_on_unjudged','unjudged']
    const modes=['A','B','C','D','E','Oracle']
    const taskScores=row=>records(row,modes,value=>keys(value,judgments))
    const outcome=row=>({ ...records(row,['full','known_window_recall','precision_at5','previous_retained','refusals'],ratio),
        ...keys(row,['newly_full_vs_C','false_supported','unjudged','calls','replay_gate_exceeds','resolved','resolved_conflicts']),
        unknown:row.unknown===null?null:number(row.unknown) })
    const safeTime=row=>row.n?latency(row):{n:0,p50_ms:null,p95_ms:null}
    const safeNullable=value=>value===null?null:number(value)
    files['protocol.json'].r4={
        plan_sha256:digest(fact.plan_sha256),protocol_sha256:digest(plan.protocol_sha256),prior_vision_sha256:digest(plan.r3b_sha256),
        prior_queue_sha256:digest(plan.prior_queue_sha256),supplement_sha256:digest(m.reference.supplement_sha256),
        model_digest:digest(plan.model_digest),prompt_version:'targeted-visual-r4.1',max_candidates:3,budgets:[1,2,3],
        timeout_ms_per_request:8000,timeout_ms_per_call:5000,adequate_supported:3,frozen_windows:24,development_conditions:29,
        comparisons:modes, conflict_policies:['preserve','novel','concrete'],independent_review:'pending',holdout_executed:false,
        integration_decision:'D',active_search:'V1 R3A',next:'5.4-2D-1',
        artifact_sha256:Object.fromEntries(['vision.ndjson','factors.ndjson','metrics.json','integrity.json'].map(name=>[name,digest(sha(read(r4,name)))])),
    }
    files['aggregates.json'].r4={
        tasks:taskScores(m.tasks),by_feature:records(m.by_feature,['format','background','presence','role'],taskScores),
        same_model_agreement:ratio(m.same_model_agreement), ...keys(m,['same_definite','same_unknown','all_known_catalog_pairs']),
        stages:keys(m.stages,['selected','skipped_enough','structural_candidates','outside_retrieval','access_denied','verified_originals']),
        cohorts:records(m.cohort,['historical','augmented'],row=>({baseline:records(row.baseline,['A','B','C','Oracle'],outcome),
            budget:records(row.r4,['D','E'],mode=>records(mode,['1','2','3'],value=>outcome(value.concrete.presence))),
            policy_at_three:records(row.r4,['D','E'],mode=>records(mode['3'],['preserve','novel','concrete'],value=>records(value,['primary','presence'],outcome))),
        })),
        vision:records(m.model,['D','E'],row=>({ ...records(row,['payload_valid','validated'],ratio),...keys(row,['calls','retries']),
            model_time:latency(row.model_time),...records(row,['input_image','prompt_json','request_json','response_json'],value=>keys(value,['n','p50_bytes','p95_bytes'])),
            schema_errors:number(row.error.invalid_structured_metadata??0),invalid_json:number(row.error.invalid_json??0),budget_failures:number(row.error.time_budget??0),
        })),
        http:records(m.http,['D','E'],row=>({ ...records(row,['all','with_vision','warm_active','cold_active','no_vision'],safeTime),
            ...keys(row,['calls','timeouts','http_errors','over_8s','unchecked_by_deadline']), })),
        resource:{ ...keys(m.resources,['samples','active_samples']),
            ...records(m.resources,['active_gpu_percent','max_gpu_percent','active_gpu_mib','active_ram_mib','model_vram'],safeNullable) },
        review:keys(m.reference,['independent_submissions','supplement_pairs']),verified_index_points:number(m.integrity.points),
    }
}
if (r2d1) {
    assert(r4)
    const metricsBytes = read(r2d1, 'metrics.json')
    const m = json(metricsBytes)
    const protocol = readFileSync(new URL('assistant-natural-protocol.json', import.meta.url))
    const controls = readFileSync(new URL('assistant-natural-wire-controls.json', import.meta.url))
    assert.equal(m.protocol_sha256, sha(protocol))
    assert.equal(m.controls_sha256, sha(controls))
    assert.equal(m.holdout_sha256, r1Manifest.protocol_sha256)
    assert.equal(m.candidate_plan_sha256, sha(read(r4, 'plan.json')))
    assert.equal(m.blind_packet_sha256, sha(read(r2d1, 'review/packet.json')))
    assert.equal(m.local_artifact_sha256.replay_sha256, sha(read(r2d1, 'frozen-final.ndjson')))
    assert.equal(m.local_artifact_sha256.wire_sha256, sha(read(r2d1, 'wire-study.ndjson')))
    assert.equal(m.holdout_executed, false)
    const modes = ['A','B','C','D']
    const series = (row, unit = 'ms') => row.n === 0
        ? {n:0, ['p50_'+unit]:null, ['p95_'+unit]:null}
        : keys(row, ['n', 'p50_'+unit, 'p95_'+unit])
    files['protocol.json'].r2d1 = {
        protocol_sha256:digest(m.protocol_sha256), controls_sha256:digest(m.controls_sha256), candidate_plan_sha256:digest(m.candidate_plan_sha256),
        blind_packet_sha256:digest(m.blind_packet_sha256), metrics_sha256:digest(sha(metricsBytes)), comparisons:modes,
        schema:'grounded-v1', model:'qwen3:8b', warm_generation_p95_target_ms:number(json(protocol).warm_generation_p95_ms),
        holdout_executed:false, independent_review:'pending', default_mode:'off', recommended_experiment:'deterministic', next:'5.4-2D-2',
    }
    files['aggregates.json'].r2d1 = {
        ...keys(m,['frozen_queries','frozen_cards','eligible_cases','paired_http_steps','independent_reviews']),
        frozen:records(m.frozen_modes,modes,row=>({
            ...keys(row,['cards','claims','requests','llm_calls','fallback','presentation_changes_vs_b']), text_chars:series(row.text_chars,'chars'),
            ...records(row,['component','generation','validation'],value=>series(value)),
            input_bytes:series(row.input_bytes,'bytes'), output_tokens:series(row.output_tokens,'tokens'),
        })),
        wire:records(m.http_modes,modes,row=>({
            ...keys(row,['turns','requests','llm_calls','fallback','unknown_call_count','parse_calls','retrievals','no_retrieval_info','preserved_histories','first_http_ms']),
            presentation_changes_vs_b:row.presentation_changes_vs_b===null?null:number(row.presentation_changes_vs_b),
            ...records(row,['http','generation','validation','active_http','history','export'],value=>series(value)),
            lanes:records(row.lanes,['search','description','comparison','other'],value=>series(value)),
            input_bytes:series(row.input_bytes,'bytes'), output_tokens:series(row.output_tokens,'tokens'),
        })),
    }
}
mkdirSync(output, { recursive: true })
const sums = Object.entries(files).map(([name, data]) => {
    const bytes = JSON.stringify(data, null, 2) + '\n'
    writeFileSync(join(output, name), bytes, { flag: 'wx' })
    return `${sha(bytes)}  ${name}`
})
writeFileSync(join(output, 'SHA256SUMS'), sums.join('\n') + '\n', { flag: 'wx' })
