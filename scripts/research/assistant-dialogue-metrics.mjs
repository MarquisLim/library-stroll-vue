import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [directory, phase = 'evaluation'] = process.argv.slice(2)
const records = readFileSync(join(directory, `${phase}.ndjson`), 'utf8').trim().split('\n').map(JSON.parse)
for (const record of records) {
    if (record.scope === 'fixed' && record.id.endsWith('-stale')) record.scope = 'fixed_stale'
}
const searches = new Set(['new_search', 'refine_search', 'continue_search'])
const previous = new Set(['describe_previous', 'compare_previous', 'filter_previous'])
const percentile = (values, p) => values.length ? values.toSorted((a, b) => a - b)[Math.ceil(p * values.length) - 1] : null
const ids = row => row.cards.map(card => card.artwork_id)
const unique = values => [...new Set(values)]
const explicitTerms = value => (typeof value === 'string' && value !== 'all' ? value.split(',') : [])

function measure(record) {
    let latest = record.seed ?? []
    let topicSeen = new Set(record.seed ?? [])
    const shown = new Map(record.seed ? [[1, latest]] : [])
    return record.rows.map(row => {
        const [query, expected, expectedScope, forbidden] = row.expected
        const rawAction = row.dialogue?.action
        const action = rawAction === 'use_previous' && previous.has(expected)
            ? (row.status === 'clarification_required' ? 'clarify' : 'use_previous')
            : rawAction
        // The old contract has one generic previous action, so count it as a compatible dispatch.
        const actionOk = row.code === 201 && (action === expected || (action === 'use_previous' && previous.has(expected)))
        const effective = (row.dialogue?.effective_query ?? row.query?.used ?? '').toLowerCase()
        const lost = explicitTerms(expectedScope).filter(term => !effective.includes(term))
        const added = explicitTerms(forbidden).filter(term => effective.includes(term))
        const turn = /(?:из (?:ответа|хода)|from (?:answer|turn))\s+(\d+)/iu.exec(query)
        const anchor = turn ? shown.get(Number(turn[1])) ?? [] : latest
        const expectedIds = Array.isArray(expectedScope)
            ? expectedScope.map(position => position === -1 ? anchor.at(-1) : anchor[position - 1])
            : expectedScope === 'all' ? anchor : null
        const returned = ids(row)
        const actual = row.dialogue?.resolved?.map(entry => entry.artwork_id) ?? returned
        const referencePossible = expectedIds !== null && expectedIds.length > 0 && expectedIds.every(Boolean)
        const referenceOk = expectedIds === null ? null : referencePossible && (
            expectedScope === 'all' && rawAction === 'use_previous' ? actual.length > 0 && actual.every(id => expectedIds.includes(id))
                : actual.length === expectedIds.length && actual.every((id, index) => id === expectedIds[index]))
        const repeats = expected === 'continue_search' ? returned.filter(id => topicSeen.has(id)).length : 0
        const continuation = expected === 'continue_search'
            ? actionOk && !lost.length && !added.length && repeats === 0 && returned.length > 0
            : null
        if (expected === 'new_search') {
            topicSeen = new Set()
            latest = []
        }
        if (searches.has(expected)) returned.forEach(id => topicSeen.add(id))
        if (returned.length) latest = returned
        const retrieval = row.execution?.retrieval_started
        const retrievalOk = retrieval === searches.has(expected)
        const reload = row.reload_before === null ? null : row.reload_before.code === 200
            && row.reload_before.turns.length === shown.size && row.reload_before.turns.every(turn => {
                const earlier = shown.get(turn.sequence)
                return earlier?.length === turn.cards.length && turn.cards.every(([position, id]) => earlier[position - 1] === id)
            })
        shown.set(row.sequence, returned)
        return { record: record.id, ...row, actionOk, lost, added, referenceOk, referencePossible,
            repeats, continuation, retrievalOk, reload, pass: actionOk && !lost.length && !added.length && referenceOk !== false
                && (continuation !== false || row.notice === 'search_exhausted') && retrievalOk && reload !== false && row.citations_valid }
    })
}

function summarize(group) {
    const evaluated = group.map(measure)
    const rows = evaluated.flat()
    const count = predicate => rows.filter(predicate).length
    const sum = (field) => rows.reduce((total, row) => total + field(row), 0)
    return {
        scenarios: group.length, turns: rows.length, complete: evaluated.filter(dialogue => dialogue.every(row => row.pass)).length,
        correct_actions: count(row => row.actionOk), reference_turns: count(row => row.referenceOk !== null),
        resolvable_reference_turns: count(row => row.referencePossible), correct_references: count(row => row.referenceOk),
        refinement_turns: count(row => row.expected[1] === 'refine_search'),
        refinements_preserved: count(row => row.expected[1] === 'refine_search' && row.actionOk && !row.lost.length && !row.added.length),
        lost_annotated_terms: sum(row => row.lost.length), added_forbidden_terms: sum(row => row.added.length),
        new_topic_controls: count(row => row.expected[1] === 'new_search' && row.expected.length >= 4),
        new_topics_preserved: count(row => row.expected[1] === 'new_search' && row.expected.length >= 4 && row.actionOk && !row.lost.length && !row.added.length),
        continuation_turns: count(row => row.continuation !== null), continuations_with_new_cards: count(row => row.continuation),
        exhaustion: count(row => row.notice === 'search_exhausted'), repeated_cards: sum(row => row.repeats),
        unexpected_retrieval: count(row => !searches.has(row.expected[1]) && row.execution?.retrieval_started),
        missed_retrieval: count(row => searches.has(row.expected[1]) && !row.execution?.retrieval_started),
        unexpected_clarification: count(row => row.expected[1] !== 'clarify' && row.status === 'clarification_required'),
        citation_count: sum(row => row.answer.length), invalid_citation_turns: count(row => !row.citations_valid),
        reloads: count(row => row.reload !== null), correct_reloads: count(row => row.reload),
        llm_calls_known: sum(row => Object.values(row.llm_calls).filter(Number.isFinite).reduce((n, value) => n + value, 0)),
        unknown_call_counts_on_executed_stages: sum(row => Object.entries(row.llm_calls).filter(([stage, value]) =>
            value === null && ({intent: row.intent?.requests, composer: row.execution?.composer_started, resolver: row.dialogue?.resolver_action})[stage]).length),
        server_ms: { p50: percentile(rows.map(row => row.server_ms), .5), p95: percentile(rows.map(row => row.server_ms), .95) },
        new_search_ms: {
            p50: percentile(rows.filter(row => row.expected[1] === 'new_search' && row.actionOk).map(row => row.server_ms), .5),
            p95: percentile(rows.filter(row => row.expected[1] === 'new_search' && row.actionOk).map(row => row.server_ms), .95),
        },
        http_error_turns: count(row => row.code !== 201),
        fallback_turns: count(row => row.status === 'search_fallback' || row.intent?.method === 'fallback'),
        service_error_events: sum(row => row.errors.length),
        failures: rows.filter(row => !row.pass).map(({ record, sequence, expected, dialogue, status, lost, added, repeats, referencePossible, referenceOk, reload }) =>
            ({ record, sequence, expected, action: dialogue?.action, status, lost, added, repeats, referencePossible, referenceOk, reload })),
    }
}

const summary = {}
for (const scope of unique(records.map(record => record.scope))) {
    summary[scope] = {}
    for (const mode of unique(records.filter(record => record.scope === scope).map(record => record.mode))) {
        const group = records.filter(record => record.scope === scope && record.mode === mode)
        summary[scope][mode] = { all: summarize(group), ru: summarize(group.filter(record => record.lang === 'ru')),
            en: summarize(group.filter(record => record.lang === 'en')) }
    }
}
writeFileSync(join(directory, `${phase}-metrics.json`), JSON.stringify(summary, null, 2) + '\n')

const catalogA = records.filter(record => record.scope === 'catalog' && record.mode === 'A')
const catalogB = new Map(records.filter(record => record.scope === 'catalog' && record.mode === 'B').map(record => [record.id, record]))
const paired = catalogA.flatMap(record => record.rows.flatMap((left, index) => {
    const right = catalogB.get(record.id)?.rows[index]
    if (left.expected[1] !== 'new_search'
        || ![left, right].every(row => row?.dialogue?.action === 'new_search' && row.execution?.retrieval_started)) return []
    return [{ id: record.id, sequence: left.sequence, A_ms: left.server_ms, B_ms: right.server_ms,
        same_query: left.query?.used === right.query?.used,
        same_candidate_ids: JSON.stringify(left.candidate_ids) === JSON.stringify(right.candidate_ids) }]
}))
const elapsed = mode => ({ p50: percentile(paired.map(row => row[`${mode}_ms`]), .5),
    p95: percentile(paired.map(row => row[`${mode}_ms`]), .95) })
writeFileSync(join(directory, `${phase}-paired-search.json`), JSON.stringify({
    matched_searches: paired.length, equal_queries: paired.filter(row => row.same_query).length,
    equal_candidate_lists: paired.filter(row => row.same_candidate_ids).length, A_ms: elapsed('A'), B_ms: elapsed('B'), pairs: paired,
}, null, 2) + '\n')
