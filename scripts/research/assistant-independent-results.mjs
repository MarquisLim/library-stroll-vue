import { createHash } from 'node:crypto'
import { mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const root = process.argv[3] ?? 'storage/app/ai-stage-05-04/5.4-2d-3'
const read = file => JSON.parse(readFileSync(join(root, file), 'utf8').replace(/^\uFEFF/, ''))
const hash = value => createHash('sha256').update(value).digest('hex')
const frozen = read('frozen.json')
const seal = read('frozen.sha256.json').sha256
if (hash(readFileSync(join(root, 'frozen.json'))) !== seal) throw new Error('Frozen protocol hash mismatch.')
const out = (name, data) => writeFileSync(join(root, name), JSON.stringify(data, null, 2) + '\n')
const headers = rows => rows.length ? Object.keys(rows[0]) : []
const tsv = (name, rows) => {
    const fields = headers(rows)
    const lines = rows.map(row => fields.map(key => String(row[key] ?? '').replace(/[\t\r\n]+/g, ' ')).join('\t'))
    writeFileSync(join(root, name), [fields.join('\t'), ...lines].join('\n') + '\n')
}
const rowsFor = prefix => readdirSync(join(root, 'runs')).filter(name => name.startsWith(prefix) && name.endsWith('.ndjson'))
    .sort().flatMap(name => {
        const rows = readFileSync(join(root, 'runs', name), 'utf8').trim().split(/\r?\n/).map(line => JSON.parse(line))
        const footer = rows.pop()
        if (!footer?.execution_and_answer_preserved || footer.history !== rows.length) throw new Error('Incomplete run ' + name)
        return rows
    })

function primary() {
    const allRows = rowsFor('main-')
    const rows = allRows.filter(row => !row.case.endsWith(':setup'))
    const byKey = new Map(rows.map(row => [row.case, row]))
    const setup = new Map(allRows.filter(row => row.case.endsWith(':setup')).map(row => [row.case, row]))
    const queryRuns = Object.fromEntries(frozen.cases.map(query => [query.id,
        Object.fromEntries(Object.entries(frozen.profiles).map(([method, profile]) => {
            const row = byKey.get(query.id + ':' + method)
            if (!row || row.execution.search.requested_profile !== profile || row.execution.answer.requested_mode !== 'deterministic'
                || row.details.query.original !== query.query
                || (query.previous && setup.get(query.id + ':' + method + ':setup')?.details.query.original !== query.previous)
                || JSON.stringify(row.execution.server_preset) !== JSON.stringify(frozen.preset)) throw new Error('Wrong or missing execution: ' + query.id + ':' + method)
            const meta = row.details
            const retrieved = meta.candidates.filter(candidate => candidate.retrieved)
            const rank = candidate => candidate.attribute_merged_rank ?? candidate.hybrid_rank ?? candidate.dense_rank ?? candidate.lexical_rank
            if (retrieved.some(candidate => !Number.isInteger(rank(candidate))) ||
                new Set(retrieved.map(rank)).size !== retrieved.length ||
                (row.execution.search.effective_profile !== 'exact_title' && retrieved.length !== (row.execution.search.candidates ?? 0))) {
                throw new Error('Incomplete or ambiguous candidate window for ' + row.case)
            }
            const candidates = [...retrieved].sort((a, b) => rank(a) - rank(b)).map(candidate => candidate.artwork_id)
            const qualifications = Object.fromEntries((meta.rag?.qualifications ?? []).map(decision =>
                [decision.artwork_id, { state: decision.state, reason: decision.reason, exclusions: decision.exclusion_reason,
                    checks: Object.values(decision.conditions ?? {}).map(check => [check.kind, check.state, check.reason]) }]))
            const inTrace = Object.fromEntries(meta.candidates.map(candidate => [candidate.artwork_id, {
                dense: candidate.dense_rank, lexical: candidate.lexical_rank, hybrid: candidate.hybrid_rank,
                attribute: candidate.attribute_rank, window: candidate.attribute_merged_rank,
                exclusion: candidate.exclusions,
            }]))
            return [method, { profile, effective: row.execution.search.effective_profile, status: row.status, action: row.execution.action,
                candidates, qualifications, trace: inTrace, final: row.cards,
                checked: row.execution.search.qualification?.evaluated ?? null, stages: row.details.stages,
                fallbacks: row.execution.search.fallbacks, answer_fallback: row.execution.answer.fallback,
                processing: row.details.query_understanding ?? null, intent: row.details.intent,
                applied_query: row.applied_query, calls: row.llm_calls,
                planner_requests: row.execution.answer.planner_requests, planner_calls: row.execution.answer.llm_calls,
                ms: row.elapsed_ms, compute_ms: row.execution.ms }]
        }))]))
    if (rows.length !== frozen.cases.length * Object.keys(frozen.profiles).length || byKey.size !== rows.length) throw new Error('Duplicate or extra comparison rows.')
    return queryRuns
}

const percentile = (samples, p) => {
    const sorted = samples.filter(Number.isFinite).sort((a, b) => a - b)
    return sorted.length ? sorted[Math.ceil(p * sorted.length) - 1] : null
}
const timing = samples => ({ n: samples.filter(Number.isFinite).length, p50: percentile(samples, 0.5), p95: percentile(samples, 0.95) })
const count = values => Object.fromEntries([...new Set(values)].map(value => [value, values.filter(entry => entry === value).length]))
const stages = ['lexical', 'dense', 'rrf', 'hybrid', 'assistant_visibility', 'intent', 'query_understanding', 'attribute_retrieval',
    'attribute_fusion', 'qualification_window', 'qualification_window_expansion', 'semantic_qualification', 'rag_recheck', 'rag_proof_recheck', 'natural_generation']
const timesBy = records => Object.fromEntries(stages.map(stage => [stage, timing(records.map(study => study.stages?.[stage]?.ms))]))

function prepareResults() {
    const data = primary()
    const byMethod = Object.fromEntries(Object.keys(frozen.profiles).map(method => {
        const rows = Object.values(data).map(methods => methods[method])
        return [method, {
            n: rows.length, http: timing(rows.map(row => row.ms)), compute: timing(rows.map(row => row.compute_ms)),
            statuses: count(rows.map(row => row.status)), effective: count(rows.map(row => row.effective ?? 'no_search')),
            fallbacks: count(rows.flatMap(row => row.fallbacks)),
            nonempty: rows.filter(row => row.final.length).length,
            final_count: rows.flatMap(row => row.final).length, checked_count: rows.reduce((sum, row) => sum + (row.checked ?? 0), 0),
            queries_over_ten: rows.filter(row => row.checked > 10).length,
            intent_calls: count(rows.map(row => row.calls.intent ?? 'unconfirmed')),
            understanding_calls: count(rows.map(row => row.processing === null ? 'not_executed' : row.calls.query_understanding ?? 'unconfirmed')),
            planner_calls: count(rows.map(row => row.planner_calls ?? 'unconfirmed')),
            stages: timesBy(rows),
        }]
    }))
    const temperatureRows = rowsFor('temperature')
    const temperature = Object.fromEntries(['dense', 'intent'].map(group => {
        const rows = temperatureRows.filter(row => row.case.startsWith(group + '-'))
        const stage = group === 'dense' ? 'dense' : 'intent'
        return [group, { first: rows[0] ? { ms: rows[0].elapsed_ms, stage: rows[0].details.stages[stage] } : null,
            warm: timing(rows.slice(1).map(row => row.elapsed_ms)), warm_stage: timing(rows.slice(1).map(row => row.details.stages[stage]?.ms)) }]
    }))
    const concurrency = rowsFor('parallel-').map(row => ({
        case: row.case, ms: row.elapsed_ms, status: row.status, effective: row.execution.search.effective_profile,
        captured_utc: row.details.captured_at, backend_ms: row.execution.ms,
        fallbacks: row.execution.search.fallbacks, branches: row.execution.search.branches,
    }))
    const responseRows = [...rowsFor('answers'), ...rowsFor('answer-compare')]
    const response = Object.fromEntries(['deterministic', 'adaptive', 'planned'].map(mode => {
        const rows = responseRows.filter(row => row.execution.answer.requested_mode === mode)
        return [mode, { n: rows.length, http: timing(rows.map(row => row.elapsed_ms)),
            effective: count(rows.map(row => row.execution.answer.effective_mode)),
            fallbacks: count(rows.map(row => row.execution.answer.fallback ?? 'none')),
            intent_calls: count(rows.map(row => row.llm_calls.intent ?? 'unconfirmed')),
            understanding_calls: count(rows.map(row => row.details.query_understanding === null ? 'not_executed' : row.llm_calls.query_understanding ?? 'unconfirmed')),
            planner_calls: count(rows.map(row => row.execution.answer.llm_calls ?? 'unconfirmed')) }]
    }))
    const pool = Object.fromEntries(Object.entries(data).map(([id, methods]) =>
        [id, [...new Set(Object.values(methods).flatMap(row => [...row.candidates, ...row.final]))].sort((a, b) => a - b)]))
    mkdirSync(join(root, 'private'), { recursive: true })
    mkdirSync(join(root, 'blind', 'images'), { recursive: true })
    const extraSources = responseRows.flatMap(row => row.cards)
    out('private/selection.json', [...new Set([...Object.values(pool).flat(), ...extraSources])].sort((a, b) => a - b))
    out('technical.json', { seal, byMethod, temperature, concurrency, response, pool, queries: data, final_holdout_executed: false })
    tsv('methods.tsv', Object.entries(byMethod).map(([method, data]) => ({
        method, queries: data.n, with_cards: data.nonempty, cards: data.final_count, checked: data.checked_count,
        http_p50_ms: data.http.p50, http_p95_ms: data.http.p95, fallbacks: JSON.stringify(data.fallbacks),
    })))
    tsv('per-query.tsv', frozen.cases.flatMap(query => Object.entries(data[query.id]).map(([method, row]) => ({
        query_id: query.id, method, profile: row.effective, status: row.status,
        candidates: row.candidates.join(','), checked: row.checked, cards: row.final.join(','),
        fallback: row.fallbacks.join(','), http_ms: row.ms,
    }))))
    tsv('technical-failures.tsv', frozen.cases.flatMap(query => Object.entries(data[query.id]).flatMap(([method, row]) => {
        const codes = []
        if (row.status === 'query_processing_failed') codes.push('C')
        if (row.status === 'query_processing_unavailable' || row.fallbacks.some(code => /timeout|budget|unavailable|failure/.test(code))) codes.push('H')
        return codes.map(code => ({ query: query.id, method, code, status: row.status, fallback: row.fallbacks.join(',') }))
    })))
    console.log(JSON.stringify({ pairs: Object.values(pool).flat().length, images: read('private/selection.json').length, byMethod, temperature, response }))
}

function shortHash(value) { return hash(seal + ':' + value).slice(0, 20) }
function prepareBlind() {
    const data = read('technical.json')
    const originals = read('private/originals.json')
    const mappings = {}
    const skipped = []
    const task = { images: [], queries: [], answers: [] }
    for (const query of frozen.cases) {
        for (const artwork of data.pool[query.id]) {
            const original = originals[artwork]
            if (!original) {
                skipped.push({ query: query.id, artwork })
                continue
            }
            const key = shortHash(`image:${query.id}:${artwork}`)
            mappings[key] = { kind: 'images', query: query.id, artwork, image_sha256: original.sha256 }
            task.images.push({ key, query: query.query, previous: query.previous, criteria: query.criteria, image: 'images/' + original.image,
                title: query.group === 'exact_title' ? original.title : undefined })
        }
        const variants = new Map()
        for (const [method, row] of Object.entries(data.queries[query.id])) {
            const raw = row.processing?.structure ?? null
            const normalized = row.processing?.normalized_objects ?? []
            const view = { intent: row.intent?.intent ?? null, action: row.action, applied: row.applied_query ?? null,
                title_lookup: row.effective === 'exact_title', raw, normalized }
            const identity = JSON.stringify(view)
            if (!variants.has(identity)) variants.set(identity, { view, methods: [] })
            variants.get(identity).methods.push(method)
        }
        for (const [identity, { view, methods }] of variants) {
            const key = shortHash(`query:${query.id}:${identity}`)
            mappings[key] = { kind: 'queries', query: query.id, methods }
            task.queries.push({ key, query: query.query, previous: query.previous, criteria: query.criteria, view })
        }
    }
    const groups = new Map()
    for (const row of [...rowsFor('answers'), ...rowsFor('answer-compare')]) {
        const [language, action] = row.case.split(':')
        const key = language + ':' + action
        if (!groups.has(key)) groups.set(key, [])
        groups.get(key).push(row)
    }
    const excludedAnswers = []
    for (const [group, rows] of groups) {
        if (rows.length !== 3 || !rows.every(row => JSON.stringify(row.cards) === JSON.stringify(rows[0].cards)
            && row.status === rows[0].status && row.execution.action === rows[0].execution.action)) {
            excludedAnswers.push(group)
            continue
        }
        const variants = new Map()
        for (const row of rows) {
            const positions = Object.fromEntries(row.cards.map((artwork, i) => [artwork, i + 1]))
            const qualifications = row.details.rag?.qualifications ?? []
            const references = ['describe_previous', 'compare_previous', 'filter_previous'].includes(row.execution.action)
                ? Object.fromEntries(row.cards.map((artwork, i) => ['s' + (i + 1), positions[artwork]]))
                : Object.fromEntries(qualifications.filter(check => positions[check.artwork_id])
                    .map(check => [check.source_ref, positions[check.artwork_id]]))
            const answer = row.answer ? { intro: row.answer.intro, limitation: row.answer.limitation,
                claims: row.answer.claims.map(claim => ({ text: claim.text, sources: claim.sources.map(ref => references[ref] ?? null) })) } : null
            const body = JSON.stringify(answer)
            if (!variants.has(body)) variants.set(body, { answer, modes: [] })
            variants.get(body).modes.push(row.execution.answer.requested_mode)
        }
        for (const [body, { answer, modes }] of variants) {
            const key = shortHash(`answer:${group}:${body}`)
            mappings[key] = { kind: 'answers', group, modes }
            const originalContext = group.includes(':direct-') ? ['Изображения с красным фоном.', 'Images with a red background.']
                : ['Изображения птиц у воды.', 'Images of birds by water.']
            task.answers.push({ key, query: rows[0].details.query.original,
                context: rows[0].applied_query ?? originalContext[group.startsWith('ru') ? 0 : 1],
                answer, images: rows[0].cards.flatMap(artwork => originals[artwork] ? ['images/' + originals[artwork].image] : []) })
        }
    }
    for (const list of Object.values(task)) list.sort((a, b) => a.key.localeCompare(b.key))
    const queueHash = hash(JSON.stringify(task))
    out('private/reviewer-map.json', { queue_sha256: queueHash, mappings, skipped, excluded_answers: excludedAnswers })
    // The HTML is portable and exposes only the material needed for blind judging.
    const html = readFileSync(new URL('assistant-independent-review.html', import.meta.url), 'utf8')
    writeFileSync(join(root, 'blind', 'index.html'), html.replace('/*__FROZEN_QUEUE__*/', () =>
        JSON.stringify({ ...task, queue_sha256: queueHash }).replaceAll('<', '\\u003c')))
    out('annotation-status.json', { queue_sha256: queueHash, image_tasks: task.images.length, query_tasks: task.queries.length,
        answer_tasks: task.answers.length, unavailable_originals: skipped.length, excluded_answer_groups: excludedAnswers,
        human_reviews: 0, relevance_metrics: null })
    console.log(JSON.stringify(read('annotation-status.json')))
}

if (process.argv[2] === 'collect') prepareResults()
else if (process.argv[2] === 'blind') prepareBlind()
else throw new Error('Use collect or blind.')
