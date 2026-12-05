import assert from 'node:assert/strict'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, reviewId, sha256 } from './relevance-review/unified-data.mjs'

const [dir] = process.argv.slice(2)
if (!dir) throw Error('Pass the local R2C-2 directory')
const input = readJson(join(dir, 'inputs.json'))
const retrieval = readFileSync(join(dir, 'retrieval.ndjson'), 'utf8').trim().split('\n').map(JSON.parse)
assert.equal(retrieval.at(-1).kind, 'completed')
const destination = join(dir, 'visual')
mkdirSync(destination)
mkdirSync(join(destination, 'images'))
const stamp = sha256(readFileSync(join(dir, 'retrieval.ndjson')))
const pairs = []
const assets = {}
const key = {}
const priorities = {}
const answersPath = join(dir, 'answers.ndjson')
const answers = readFileSync(answersPath, 'utf8').replace(/^\uFEFF/, '').trim().split('\n').map(JSON.parse)
assert.equal(answers.at(-1).kind, 'completed')
const prior = Object.fromEntries(input.cases.map(c => [c.id, c.labels ?? {}]))
const answerCases = new Map(answers.filter(row => row.kind === 'case').map(row => [row.id, row]))
for (const row of retrieval.filter(row => row.kind === 'case')) {
    const query = { text: row.query, criterion: 'Judge every required condition from the original image.' }
    const candidateSet = new Set(Object.values(row.rankings).flat())
    const answerIds = Object.values(answerCases.get(row.id).profiles).flatMap(profile =>
        [...(profile.ranked ?? []), ...(profile.composer ?? [])].map(source => source.id))
    // Prioritize candidate-independent review of the output and the union at rank five.
    const priority = new Set([...Object.values(row.rankings).flatMap(ids => ids.slice(0, 5)), ...answerIds])
    for (const id of [...new Set([...candidateSet, ...answerIds])]) {
        const digest = input.originals[id]
        if (!digest) continue
        const asset = sha256('visual-image:'+digest).slice(0, 16)
        const pair = reviewId(query, id, digest).slice(0, 10)
        assert(!key[pair], 'Blind alias collision')
        key[pair] = { case: row.id, artwork: id, asset }
        assets[asset] = { artwork: id, sha256: digest }
        pairs.push({ case: row.id, query: query.text, pair, asset })
        if (priority.has(id) && (!prior[row.id][id] || prior[row.id][id] === 'unjudged')) (priorities[row.id] ??= []).push(pair)
    }
}
pairs.sort((a, b) => a.case.localeCompare(b.case) || a.pair.localeCompare(b.pair))
for (const list of Object.values(priorities)) list.sort()
const blinded = { ranking_sha256: stamp, pairs, prioritize_unjudged: priorities }
for (const [name, value] of Object.entries({'queue.json': blinded, 'key.local.json': { assets, key }})) {
    writeFileSync(join(destination, name), jsonBytes(value), { flag: 'wx' })
}
const escape = value => value.replace(/[&<>"']/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[character]))
const querySections = new Map()
for (const item of pairs) {
    if (!querySections.has(item.case)) querySections.set(item.case, { query: item.query, images: [] })
    querySections.get(item.case).images.push(`<figure><a href="images/${item.asset}.jpg"><img loading="lazy" src="images/${item.asset}.jpg" alt=""></a><figcaption>${item.pair}</figcaption></figure>`)
}
const html = `<!doctype html><html lang="ru"><meta charset="utf-8"><title>Визуальная оценка R2C-2</title><style>
body{max-width:1200px;margin:24px auto;font:16px system-ui;padding:0 16px} section{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px}
figure{margin:0}img{width:100%;height:180px;object-fit:contain;background:#ddd}figcaption{font-family:monospace}</style>
<h1>Визуальная оценка R2C-2</h1><p>Оцените каждый обязательный признак. Используйте full, partial, irrelevant или unjudged. Заполните копию review-template.csv.</p>
${[...querySections].map(([id, section]) => `<h2>${id} · ${escape(section.query)}</h2><section>${section.images.join('')}</section>`).join('\n')}`
writeFileSync(join(destination, 'review.html'), html, { flag: 'wx' })
writeFileSync(join(destination, 'review-template.csv'), ['case,pair,label,note', ...pairs.map(row => `${row.case},${row.pair},,`)].join('\n') + '\n', { flag: 'wx' })
console.log(JSON.stringify({ pairs: pairs.length, unique_originals: Object.keys(assets).length, priorities:
    Object.fromEntries(Object.entries(priorities).map(([id, ids]) => [id, ids.length])), digest: sha256(jsonBytes(blinded)) }))
