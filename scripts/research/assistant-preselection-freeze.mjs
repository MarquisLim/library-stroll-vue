import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [r1, r2a, r2b, output] = process.argv.slice(2)
if (!output) throw Error('Pass local R1, R2A, R2B and a new output directory')
const sha = value => createHash('sha256').update(value).digest('hex')
const read = (dir, name) => readFileSync(join(dir, name))
const utf8 = bytes => bytes.toString('utf8').replace(/^\uFEFF/, '')
const json = bytes => JSON.parse(utf8(bytes))
const rows = bytes => utf8(bytes).trim().split('\n').map(JSON.parse)
const verified = (dir, name, manifest) => {
    const bytes = read(dir, name)
    assert.equal(sha(bytes), manifest.sha256[name], name)
    return bytes
}
const m1 = json(read(r1, 'manifest.json'))
const m2a = json(read(r2a, 'manifest.json'))
const m2b = json(read(r2b, 'manifest.json'))
const frozenBytes = verified(r2a, 'frozen-inputs.json', m2a)
const frozen = json(frozenBytes)
const baseline = rows(verified(r2b, 'benchmark.ndjson', m2b))
const catalog = new Map(rows(verified(r1, 'catalog.ndjson', m1)).filter(row => row.kind === 'work').map(row => [row.id, row]))
const replay = rows(verified(r1, 'replay-paired.ndjson', m1))
const dense = rows(verified(r1, 'dense.ndjson', m1))
const protocolBytes = readFileSync(new URL('assistant-preselection-cases.json', import.meta.url))
const protocol = json(protocolBytes)
// Compare the existing checksum without loading the holdout prompts.
const holdoutSha = utf8(verified(r1, 'protocol.sha256', m1)).trim()
assert.equal(holdoutSha, sha(verified(r1, 'protocol.json', m1)))
assert.equal(holdoutSha, m2b.holdout_sha256)
assert.equal(holdoutSha, frozen.r1_holdout_sha256)
assert.equal(sha(frozenBytes), m2b.frozen_r2a_sha256)
assert.equal(m2b.holdout_executed, false)
const snapshotFields = ['summary', 'objects', 'styles', 'colors', 'tags_ru', 'tags_en', 'themes', 'vision_model', 'original_sha256']
const source = (artwork_id, index) => {
    const work = catalog.get(artwork_id)
    assert(work?.original_sha256, 'missing public demo original')
    return { artwork_id, source_ref: `s${index + 1}`, ...Object.fromEntries(snapshotFields.map(field => [field, work[field]])) }
}
const cases = frozen.cases.map(caseData => {
    const { id, available, archived_retrieval_ids: ids } = caseData
    assert.deepEqual(available.map(row => row.artwork_id), ids.slice(0, available.length))
    const row = baseline.find(row => row.kind === 'parser' && row.id === id)
    const trace = replay.find(row => row.kind === 'turn' && row.case === id && row.mode === 'C10').diagnostics
    const added = protocol.extension_full[id] ?? []
    assert(added.every(artwork => ids.indexOf(artwork) >= available.length))
    // Redacted non-demo works can leave holes in s1–s10. Never fill a hole or overwrite an archived reference.
    const candidates = [...available, ...ids.slice(available.length).map((artwork, index) => source(artwork, 10 + index))]
    assert.equal(new Set(candidates.map(row => row.source_ref)).size, candidates.length)
    assert(candidates.every(row => /^s(?:[1-9]|1\d|20)$/.test(row.source_ref)))
    return { ...caseData, depth: available.length, available: candidates,
        extended_labels: { ...caseData.labels, ...Object.fromEntries(added.map(artwork => [artwork, 'full'])) },
        structure: row.results.C.structure, baseline: row.results.C.qualification.canonical.shown,
        baseline_states: row.results.C.qualification.canonical.states,
        parse_calls: row.results.C.llm_calls, parse_ms: row.results.C.model_ms + row.results.C.rules_ms,
        archived_composer_ms: trace.stages.composer?.ms ?? null,
        archived_server_ms: caseData.B.server_ms,
    }
})
const controls = protocol.controls.map(control => ({
    ...control, depth: control.ordered.length, available: control.ordered.map(source),
    labels: Object.fromEntries(control.ordered.map(id => [id, control.full.includes(id) ? 'full' :
        control.partial.includes(id) ? 'partial' : 'irrelevant'])),
}))
const funnels = ['D07', 'D08', 'C10'].map(id => {
    const caseData = cases.find(row => row.id === id)
    const trace = replay.find(row => row.kind === 'turn' && row.case === id && row.mode === 'C10').diagnostics
    return { id, metadata_catalog_size: catalog.size, confirmed_in_catalog: (id === 'D08' ? [292] : [292, 344]).map(artwork => {
        const shallow = trace.candidates.find(row => row.artwork_id === artwork)
        const deep = dense.find(row => row.case === id)?.rows.find(row => row.id === artwork)
        const rank = caseData.available.findIndex(row => row.artwork_id === artwork) + 1
        return { artwork, dense_rank: deep?.rank ?? shallow?.dense_rank ?? null,
            dense_observed: Boolean(deep || shallow?.dense_rank), hybrid_rank: shallow?.hybrid_rank ?? null,
            rag_top10_rank: rank > 0 && rank <= caseData.depth ? rank : null, rag_top20_rank: rank || null,
            archived_composer_selected: caseData.selection.some(item => item.artwork_id === artwork),
            r2b_shown: caseData.baseline.some(item => item.id === artwork) }
    }) }
})
writeFileSync(join(output, 'frozen-inputs.json'), JSON.stringify({
    cases, controls, funnels, chat_digest: frozen.chat_digest, holdout_sha256: holdoutSha, holdout_executed: false,
    development_sha256: sha(protocolBytes), r2a_sha256: sha(frozenBytes), r2b_sha256: m2b.sha256['benchmark.ndjson'],
}, null, 2) + '\n', { flag: 'wx' })
