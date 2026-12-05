import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [r1, r2c1, output] = process.argv.slice(2)
if (!output) throw Error('Pass local R1, R2C-1 and a new output directory')
const read = (dir, file) => readFileSync(join(dir, file))
const text = bytes => bytes.toString('utf8').replace(/^\uFEFF/, '')
const json = bytes => JSON.parse(text(bytes))
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const m1 = json(read(r1, 'manifest.json'))
const previous = json(read(r2c1, 'manifest.json'))
const frozen = read(r2c1, 'frozen-inputs.json')
const old = json(frozen)
const holdout = sha(read(r1, 'protocol.json'))
assert.equal(holdout, m1.protocol_sha256)
assert.equal(holdout, old.holdout_sha256)
assert.equal(holdout, text(read(r1, 'protocol.sha256')).trim())
assert.equal(previous.holdout_executed, false)
assert.equal(sha(frozen), previous.sha256['frozen-inputs.json'])
const catalog = read(r1, 'catalog.ndjson')
assert.equal(sha(catalog), m1.sha256['catalog.ndjson'])
const models = read(r1, 'dense.ndjson')
assert.equal(sha(models), m1.sha256['dense.ndjson'])
const protocolBytes = readFileSync(new URL('assistant-attribute-cases.json', import.meta.url))
const protocol = json(protocolBytes)
const originals = Object.fromEntries(text(catalog).trim().split('\n').map(JSON.parse)
    .filter(row => row.kind === 'work' && row.original_sha256).map(row => [row.id, row.original_sha256]))
const digests = Object.fromEntries(JSON.parse(text(models).split('\n')[0]).models.map(model => [model.role, model.digest]))
assert.equal(digests.chat, old.chat_digest)
writeFileSync(join(output, 'inputs.json'), JSON.stringify({
    cases: [...old.cases, ...protocol.controls], originals, digests, budget: protocol.budget,
    rag_window: protocol.rag_window, http_cases: protocol.http_cases, negative_frozen: protocol.negative_frozen,
    prior_sha256: sha(frozen), controls_sha256: sha(protocolBytes), holdout_sha256: holdout, holdout_executed: false,
}, null, 2) + '\n', { flag: 'wx' })
