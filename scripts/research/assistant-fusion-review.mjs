import assert from 'node:assert/strict'
import { constants, copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, reviewId, sha256 } from './relevance-review/unified-data.mjs'

const [archive, output] = process.argv.slice(2)
if (!output) throw Error('Pass R2C-2 and the R2C-2F output directory')
const manifest = readJson(join(archive, 'manifest.json'))
const verified = file => {
    const bytes = readFileSync(join(archive, file))
    assert.equal(sha256(bytes), manifest.sha256[file])
    return bytes
}
const inputs = JSON.parse(verified('inputs.json'))
const key = JSON.parse(verified('visual/key.local.json'))
const scans = new Map(verified('visual/images.sha256').toString().trim().split(/\r?\n/).map(line => line.split('  ').reverse()))
const metrics = readJson(join(output, 'metrics.json'))
const list = metrics.attribute_unpooled.map(value => {
    const [id, artwork] = value.split(':')
    const query = inputs.cases.find(row => row.id === id).query
    const digest = inputs.originals[artwork]
    const source = sha256('visual-image:'+digest).slice(0,16)+'.jpg'
    assert.equal(key.assets[source.slice(0,16)].artwork, Number(artwork))
    const alias = reviewId({ text: query, criterion: 'Judge every required condition from the original image.' }, Number(artwork), digest).slice(0,10)
    assert(!key.key[alias])
    return { query, alias, source, artwork: Number(artwork), id }
}).sort((a,b) => a.alias.localeCompare(b.alias))
const pairs = list.map(({ query, alias }) => ({ query, alias, image: `images/${alias}.jpg` }))
const queue = { pairs, historical_queue_sha256: metrics.review.queue_sha256 }
const hash = sha256(jsonBytes(queue))
const packet = join(output, 'review', 'supplement')
mkdirSync(packet, { recursive: true })
mkdirSync(join(packet, 'images'))
for (const { alias, source } of list) {
    const image = join(archive, 'visual', 'images', source)
    assert.equal(sha256(readFileSync(image)), scans.get(source))
    copyFileSync(image, join(packet, 'images', alias+'.jpg'), constants.COPYFILE_EXCL)
}
const write = (path, data) => writeFileSync(path, jsonBytes(data), { flag: 'wx' })
write(join(output, 'review', 'supplement-key.local.json'), Object.fromEntries(list.map(row => [row.alias, { case: row.id, artwork: row.artwork }])))
write(join(packet, 'queue.json'), queue)
write(join(packet, 'ratings-template.json'), { queue_sha256: hash, reviewer: '', independent_human: false,
    ratings: Object.fromEntries(pairs.map(row => [row.alias, { label: '', note: '' }])) })
const escape = text => text.replace(/[&<>]/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' })[char])
writeFileSync(join(packet, 'review.html'), `<!doctype html><html lang="ru"><meta charset="utf-8"><title>Визуальная оценка</title>
<h1>Визуальная оценка</h1><p>Заполните отдельную копию ratings-template.json. Оценки: full, partial, irrelevant, unjudged.
Full требует подтверждения всех условий. Partial означает, что основной объект виден и часть условий неопределима.
Irrelevant означает другой объект или противоречие. Unjudged оставляйте для изображения, которое нельзя надёжно оценить.</p>
${pairs.map(row => `<figure><figcaption>${escape(row.query)} · ${row.alias}</figcaption><a href="${row.image}"><img src="${row.image}" width="320" alt=""></a></figure>`).join('\n')}`, { flag: 'wx' })
write(join(output, 'review', 'status.json'), { status: 'pending_independent_human_review', submissions: 0, pairs: pairs.length, queue_sha256: hash })
