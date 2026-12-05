import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [directory, replay = 'frozen-final.ndjson', wire = 'wire-study.ndjson'] = process.argv.slice(2)
const read = name => readFileSync(join(directory, name))
const parse = data => JSON.parse(data.toString().replace(/^\uFEFF/, ''))
const rows = name => read(name).toString().replace(/^\uFEFF/, '').trim().split(/\r?\n/).map(JSON.parse)
const sha = data => createHash('sha256').update(data).digest('hex')
const modes = ['A', 'B', 'C', 'D']
const protocolBytes = readFileSync(new URL('assistant-natural-protocol.json', import.meta.url))
const protocol = parse(protocolBytes)
const frozen = rows(replay)
const http = rows(wire)
const paired = frozen.filter(row => row.kind === 'case')
const turns = http.filter(row => row.kind === 'turn')
const histories = http.filter(row => row.kind === 'history')
assert.equal(frozen[0].protocol_sha256, sha(protocolBytes))
assert.equal(frozen.at(-1).cases, 20)
assert.equal(paired.length, 20)
assert.equal(paired.reduce((sum, row) => sum + row.cards.length, 0), 21)
assert.equal(http.at(-1).kind, 'completed')
assert.equal(turns.length, http.at(-1).paired_steps * modes.length)

const stats = (list, unit = 'ms') => {
    const ordered = list.filter(Number.isFinite).sort((a, b) => a - b)
    const n = ordered.length
    return { n, ['p50_'+unit]: ordered[Math.ceil(n * .50) - 1] ?? null, ['p95_'+unit]: ordered[Math.ceil(n * .95) - 1] ?? null }
}
const sum = (list, key) => list.reduce((n, row) => n + (row[key] ?? 0), 0)
const record = (names, value) => Object.fromEntries(names.map(name => [name, value(name)]))
const lane = row => row.action === 'compare_previous' ? 'comparison'
    : row.action === 'describe_previous' ? 'description' : row.action === 'new_search' ? 'search' : 'other'
const text = natural => natural
    ? [natural.intro, ...natural.claims.map(v => v.text), natural.limitation].filter(Boolean).join(' ')
    : null

const metrics = {
    protocol_sha256: sha(protocolBytes), holdout_sha256: frozen[0].holdout_sha256, holdout_executed: false,
    frozen_queries: paired.length, frozen_cards: 21, eligible_cases: paired.filter(row => row.cards.length).length,
    paired_http_steps: http.at(-1).paired_steps, independent_reviews: 0,
    candidate_plan_sha256: frozen[0].plan_sha256,
    controls_sha256: sha(readFileSync(new URL('assistant-natural-wire-controls.json', import.meta.url))),
    frozen_modes: record(modes, mode => {
        const outputs = paired.map(row => row.modes[mode])
        return { cards: 21, claims: sum(outputs, 'claims'), requests: sum(outputs, 'requests'), llm_calls: sum(outputs, 'model_calls'),
            fallback: outputs.filter(row => row.fallback).length,
            presentation_changes_vs_b: paired.filter(row => row.modes[mode].text !== row.modes.B.text).length,
            text_chars: stats(outputs.map(row => [...row.text].length), 'chars'),
            component: stats(outputs.map(row => row.component_ms)),
            generation: stats(outputs.map(row => row.generation_ms)),
            validation: stats(outputs.map(row => row.validation_ms)),
            input_bytes: stats(outputs.map(row => row.context_bytes), 'bytes'), output_tokens: stats(outputs.map(row => row.output_tokens), 'tokens') }
    }),
    http_modes: record(modes, profile => {
        const selected = turns.filter(row => row.profile === profile)
        const generation = selected.map(row => row.generation).filter(Boolean)
        const requests = generation.filter(row => row.requests === 1)
        const previous = histories.filter(row => row.profile === profile)
        return { turns: selected.length, requests: requests.length, llm_calls: sum(requests, 'model_calls'),
            fallback: requests.filter(row => row.fallback).length, unknown_call_count: requests.filter(row => row.model_calls === null).length,
            presentation_changes_vs_b: profile === 'A' ? null : selected.filter(row => JSON.stringify(row.natural)
                !== JSON.stringify(turns.find(other => other.profile === 'B' && other.id === row.id).natural)).length,
            parse_calls: sum(selected, 'parse_calls'), retrievals: selected.filter(row => row.retrieval).length,
            no_retrieval_info: selected.filter(row => row.action === 'informational' && row.retrieval === false).length,
            preserved_histories: previous.length, first_http_ms: selected[0].wall_ms,
            http: stats(selected.map(row => row.wall_ms)), generation: stats(requests.map(row => row.generation_ms)),
            validation: stats(requests.map(row => row.validation_ms)),
            input_bytes: stats(requests.map(row => row.context_bytes), 'bytes'), output_tokens: stats(requests.map(row => row.output_tokens), 'tokens'),
            active_http: stats(selected.filter(row => row.generation?.requests).map(row => row.wall_ms)),
            lanes: record(['comparison', 'description', 'search', 'other'], name => stats(selected.filter(row => lane(row) === name).map(row => row.wall_ms))),
            history: stats(previous.map(row => row.history_ms)), export: stats(previous.map(row => row.export_ms)),
        }
    }),
    local_artifact_sha256: { replay_sha256: sha(read(replay)), wire_sha256: sha(read(wire)) },
}

for (const row of paired) {
    for (const profile of ['B', 'C', 'D']) {
        for (const references of row.modes[profile].sources) {
            assert(references.every(ref => row.cards.some(card => card.source_ref === ref)))
        }
    }
}
for (const row of turns) {
    const baseline = turns.find(item => item.profile === 'A' && item.id === row.id)
    for (const key of ['cards', 'matches', 'status', 'action', 'retrieval']) assert.deepEqual(row[key], baseline[key])
}

const mixed = []
for (const row of paired) {
    for (const profile of modes) {
        mixed.push({ item: { query: row.query, displayed: row.cards.map(card => card.source_ref), answer: row.modes[profile].text,
            citations: row.modes[profile].sources ?? row.cards.map(card => [card.source_ref]) },
        key: { id: 'frozen-'+row.id, profile } })
    }
}
const legacyText = row => {
    const ru = /\p{Script=Cyrillic}/u.test(row.query)
    const old = row.legacy
    if (typeof old === 'string') return old
    const notice = {
        card_unavailable: ['Эта карточка недоступна. Укажите номер другой работы.', 'That card is unavailable. Please specify another card number.'],
        ambiguous_reference: ['Уточните, о какой карточке или детали идёт речь.', 'Which card or detail do you mean?'],
        details_limited: ['По доступным метаданным можно подтвердить лишь часть запрошенных сведений.',
            'The available metadata only supports part of what you asked for.'],
        search_exhausted: ['В текущей выдаче больше нет новых доступных работ. Попробуйте уточнить запрос.',
            'No new accessible images remain in the current result set. Try refining your query.'],
    }[row.notice]
    const intro = notice ?? {
        clarification_required: ['Попробуйте уточнить запрос, добавив конкретную деталь.', 'Попробуйте уточнить запрос, добавив конкретную деталь.'],
        no_results: ['Поиск не вернул доступных изображений. Попробуйте переформулировать запрос.', 'Search returned no accessible images. Try rephrasing your query.'],
        no_confirmed_matches: ['В текущей выдаче не удалось подтвердить ни одного совпадения.', 'I could not confirm a match in the results.'],
        qualification_unavailable: ['Проверить найденные работы не удалось. Попробуйте ещё раз.', 'I could not verify the results. Try again.'],
        insufficient_evidence: ['Сведений о найденных работах недостаточно для ответа. Попробуйте уточнить визуальную деталь.',
            'The available results lack enough evidence to answer. Try adding or changing a visual detail.'],
        ok: row.matches.length ? ['В источниках ниже указано, чем найденные работы подходят запросу.', 'The cited metadata describes why these results may match.'] : null,
    }[row.status]
    return [intro?.[ru ? 0 : 1], ...(old ?? [])].filter(Boolean).join(' ')
}
for (const row of turns) {
    const [scenario, step] = row.id.split('-')
    const context = turns.filter(item => item.profile === 'A' && item.id.startsWith(scenario+'-') && Number(item.id.split('-')[1]) < Number(step))
        .map(item => ({ query: item.query, status: item.status, displayed: item.cards.length }))
    mixed.push({ item: { query: row.query, context, displayed: row.cards.map((_, i) => 's'+(i+1)),
        answer: text(row.natural) ?? legacyText(row),
        citations: row.natural?.claims.map(value => value.sources)
            ?? (Array.isArray(row.legacy) ? row.cards.slice(0, row.legacy.length).map((_, i) => ['s'+(i+1)]) : []) },
    key: { id: row.id, profile: row.profile } })
}
mixed.sort((a, b) => sha(protocol.blind_review.seed+JSON.stringify(a.key)).localeCompare(sha(protocol.blind_review.seed+JSON.stringify(b.key))))
const anonymized = mixed.map(({ item }, i) => ({ alias: 'T'+String(i+1).padStart(3, '0'), ...item }))
const key = mixed.map((row, i) => ({ alias: anonymized[i].alias, ...row.key }))
const review = join(directory, 'review')
mkdirSync(review, { recursive: true })
const write = (path, value) => writeFileSync(path, JSON.stringify(value, null, 2)+'\n', { flag: 'wx' })
write(join(review, 'packet.json'), { rubric: protocol.blind_review, texts: anonymized })
write(join(review, 'key.local.json'), key)
write(join(review, 'ratings-template.json'), { independent_human: null, reviewer: null,
    ratings: anonymized.map(row => ({ alias: row.alias, scores: record(protocol.blind_review.dimensions, () => null), notes: '' })) })
metrics.blind_packet_sha256 = sha(read('review/packet.json'))
write(join(directory, 'metrics.json'), metrics)
