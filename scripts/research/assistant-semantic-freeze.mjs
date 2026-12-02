import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [r1, output] = process.argv.slice(2)
if (!r1 || !output) throw Error('Pass the local R1 directory and a new R2A output directory')
const bytes = path => readFileSync(path)
const sha = value => createHash('sha256').update(value).digest('hex')
const decode = value => value.toString('utf8').replace(/^\uFEFF/, '')
const json = value => JSON.parse(decode(value))
const ndjson = value => decode(value).trim().split('\n').map(line => JSON.parse(line))
const manifest = json(bytes(join(r1, 'manifest.json')))
const readR1 = name => {
    const value = bytes(join(r1, name))
    assert.equal(sha(value), manifest.sha256[name], name)
    return value
}
const protocolHash = sha(readR1('protocol.json'))
assert.equal(protocolHash, decode(readR1('protocol.sha256')).trim())
const protocolBytes = bytes(new URL('assistant-semantic-cases.json', import.meta.url))
assert.equal(sha(protocolBytes), decode(bytes(join(output, 'development.sha256'))).trim())
const protocol = json(protocolBytes)
const archive = ndjson(readR1('replay-paired.ndjson'))
const catalog = new Map(ndjson(readR1('catalog.ndjson')).filter(row => row.kind === 'work').map(row => [row.id, row]))
const models = ndjson(readR1('dense.ndjson'))[0].models
const cases = protocol.cases.map(spec => {
    const turns = archive.filter(row => row.kind === 'turn' && row.case === spec.id && row.sequence === 1)
    const [a, b] = ['legacy', 'C10'].map(mode => turns.find(row => row.mode === mode))
    assert.equal(a.visible_retrieval_sha256, b.visible_retrieval_sha256)
    assert.equal(a.input, spec.query)
    assert.equal(b.diagnostics.query.used, spec.query)
    assert.equal(a.omitted_non_demo_sources + b.omitted_non_demo_sources, 0)
    const rag = b.diagnostics.rag
    assert.equal(rag.strategy, 'compact_selection')
    const available = rag.available.map(row => ({
        ...row, original_sha256: catalog.get(row.artwork_id).original_sha256,
        summary: catalog.get(row.artwork_id).summary, objects: catalog.get(row.artwork_id).objects,
        styles: catalog.get(row.artwork_id).styles, colors: catalog.get(row.artwork_id).colors,
        tags_ru: catalog.get(row.artwork_id).tags_ru, tags_en: catalog.get(row.artwork_id).tags_en,
        themes: catalog.get(row.artwork_id).themes, vision_model: catalog.get(row.artwork_id).vision_model,
    }))
    const baseline = row => ({
        status: row.status, ids: row.sources.map(source => source.artwork_id),
        server_ms: row.server_ms, composer_calls: row.diagnostics.llm_calls.composer,
        intent_calls: row.diagnostics.llm_calls.intent,
    })
    const assessedIds = [...new Set([...available.map(row => row.artwork_id), ...a.sources.map(row => row.artwork_id)])]
    assert(spec.full.every(id => assessedIds.includes(id)), spec.id)
    const labels = Object.fromEntries(assessedIds.map(id => [id, spec.full.includes(id) ? 'full' : spec.partial.includes(id) ? 'partial'
        : spec.unjudged?.includes(id) ? 'unjudged' : 'irrelevant']))
    return {
        id: spec.id, lang: spec.lang, query: spec.query, oracle: spec.oracle, labels, negative_window: Boolean(spec.negative_window),
        A: baseline(a), B: baseline(b), retrieval_sha256: b.visible_retrieval_sha256,
        r1_candidate_count: b.diagnostics.stages.assistant_visibility.count,
        available, packed: rag.facts, selection: rag.selected, archived_retrieval_ids: b.diagnostics.candidates
            .filter(row => row.retrieved).sort((left, right) => left.hybrid_rank - right.hybrid_rank).map(row => row.artwork_id),
    }
})
writeFileSync(join(output, 'frozen-inputs.json'), JSON.stringify({
    protocol_sha256: sha(protocolBytes), r1_archive_sha256: manifest.sha256['replay-paired.ndjson'],
    r1_holdout_sha256: protocolHash, chat_digest: models.find(model => model.role === 'chat').digest,
    holdout_executed: false, cases,
}, null, 2) + '\n', { flag: 'wx' })
