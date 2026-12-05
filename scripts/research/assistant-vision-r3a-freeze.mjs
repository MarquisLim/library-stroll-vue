import assert from 'node:assert/strict'
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [audit, retrieval, prior, output] = process.argv.slice(2)
if (!output) throw Error('Pass R1, R2C-2, R2C-2F and a new R3A directory')
const verified = (dir, name) => {
    const data = readFileSync(join(dir, name))
    assert.equal(sha256(data), readJson(join(dir, 'manifest.json')).sha256[name], name)
    return data
}
const source = verified(audit, 'catalog.ndjson').toString().trim().split(/\r?\n/).map(JSON.parse).filter(row => row.kind === 'work')
const policy = readFileSync(new URL('assistant-vision-r3a-controls.json', import.meta.url))
const spec = JSON.parse(policy)
const input = JSON.parse(verified(retrieval, 'inputs.json'))
const factors = verified(prior, 'factors.ndjson')
assert.equal(sha256(readFileSync(join(audit, 'protocol.json'))), input.holdout_sha256)
assert.equal(input.holdout_executed, false)
const assets = JSON.parse(verified(retrieval, 'visual/key.local.json')).assets
const pictures = new Map(Object.entries(assets).map(([name, data]) => [data.artwork, { name: `${name}.jpg`, ...data }]))
const imageChecks = new Map(verified(retrieval, 'visual/images.sha256').toString().trim().split(/\r?\n/).map(line => line.split('  ').reverse()))
const scope = new Map(source.filter(work => work.status === 'indexed' && pictures.get(work.id)?.sha256 === work.original_sha256)
    .map(work => [work.id, { ...work, candidate: [work.summary, ...work.styles].join(' ') }]))
const strata = [
    ['photograph', 5, /\b(?:photograph|photo) of|\b(?:wildlife|close-up|black-and-white) photograph/i],
    ['drawing', 5, /\b(?:drawing|sketch|charcoal|pen and ink)\b/i],
    ['painting', 5, /\b(?:painting|watercolou?r|oil on canvas)\b/i],
    ['print', 5, /\b(?:engraving|etching|woodcut|lithograph|printmaking)\b/i],
    ['illustration', 5, /\b(?:digital (?:art|illustration|artwork)|illustration)\b/i],
    ['render', 4, /\b(?:3d render|cgi|3d model|digital render|computer.generated)\b/i],
    ['ambiguous', 4, /\b(?:photorealism|photorealistic|realistic rendering)\b/i],
    ['background', 3, /\b(?:solid|plain|blurred|uniform) (?:\w+ )?background\b/i],
    ['background_multicolor', 3, /\bbackground\b.{0,90}\b(?:red|white|blue|green|black|gray|yellow|brown)\b.{0,30}\b(?:red|white|blue|green|black|gray|yellow|brown)\b/i],
    ['relation', 4, /\b(?:beside|to the left of|to the right of|beneath|above|behind|spans|spanning)\b/i],
]
const candidates = [...scope.values()].sort((a,b) => sha256(`${spec.seed}:${a.original_sha256}`).localeCompare(sha256(`${spec.seed}:${b.original_sha256}`)))
const assigned = new Map(spec.anchors.map(id => [id, 'diagnostic']))
for (const [stratum, count, pattern] of strata) {
    for (const row of candidates.filter(row => !assigned.has(row.id) && pattern.test(row.candidate)).slice(0,count)) assigned.set(row.id,stratum)
}
assert(assigned.size >= 40 && assigned.size <= 60)
const samples = [...assigned].map(([id,stratum]) => {
    const row = scope.get(id)
    const picture = pictures.get(id)
    return { id, stratum, alias: sha256(`${spec.seed}:review:${row.original_sha256}`).slice(0,12), original_sha256: row.original_sha256,
        archived_metadata_sha256: sha256(jsonBytes(Object.fromEntries(['summary','objects','themes','colors','styles','tags_ru','tags_en','vision_model']
            .map(key => [key, row[key]])))), preview: picture.name, preview_sha256: imageChecks.get(picture.name) }
}).sort((a,b) => a.alias.localeCompare(b.alias))
assert.equal(new Set(samples.map(row => row.alias)).size,samples.length)
const frozen = { version: 1, base: 'b166531e7abd7f11cf3a81bc1b46284b5284c33f', controls_sha256: sha256(policy),
    holdout_sha256: input.holdout_sha256, holdout_executed: false, factors_sha256: sha256(factors),
    sample_frame: scope.size, strata: Object.fromEntries(['diagnostic', ...strata.map(row => row[0])].map(name => [name, samples.filter(row => row.stratum === name).length])),
    samples, controls: spec.conditions }
mkdirSync(output)
const packet = join(output,'review','packet')
mkdirSync(join(packet,'images'), { recursive: true })
const write = (dir, name, data) => writeFileSync(join(dir,name), jsonBytes(data), { flag: 'wx' })
for (const row of samples) {
    const image = join(retrieval,'visual','images',row.preview)
    assert.equal(sha256(readFileSync(image)),row.preview_sha256)
    copyFileSync(image, join(packet,'images',row.alias+'.jpg'))
}
const queue = samples.map(row => ({ alias:row.alias, image:`images/${row.alias}.jpg` }))
const queueHash = sha256(jsonBytes(queue))
write(output,'frozen.json',frozen)
write(packet,'queue.json',queue)
write(packet,'ratings-template.json',{ queue_sha256:queueHash, reviewer:'', independent_human:false,
    ratings:Object.fromEntries(queue.map(row=>[row.alias,{ visual_type:'', background:{ colors:[], appearance:'' },
        primary:[], secondary:[], object_colors:[], count:[], directed_relations:[], explicit_absence:[], note:'' }])) })
write(join(output,'review'),'status.json',{ status:'pending_independent_human_review', submissions:0, count:queue.length, queue_sha256:queueHash })
writeFileSync(join(packet,'review.html'), `<!doctype html><html lang="ru"><meta charset="utf-8"><title>Визуальная разметка</title>
<style>body{font:16px system-ui;margin:20px}section{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px}figure{margin:0}img{width:100%;height:190px;object-fit:contain;background:#eee}</style>
<h1>Визуальная разметка</h1><p>Оценивайте изображение без метаданных. Для формата используйте photo, painting, drawing, engraving, illustration, render или unknown. Формат самого изображения и изображённый внутри предмет фиксируйте отдельно. Укажите фон, основные и дополнительные объекты, цвета, количество и направленные связи. Неясные признаки отмечайте unknown. Для отрицания указывайте область, которую можно проверить. Заполните собственную копию ratings-template.json до обсуждения с другим оценщиком.</p>
<section>${queue.map(row=>`<figure><a href="${row.image}"><img src="${row.image}" loading="lazy" alt=""></a><figcaption>${row.alias}</figcaption></figure>`).join('\n')}</section>`, { flag:'wx' })
console.log(JSON.stringify({ sample_frame:scope.size, strata:frozen.strata, queue_sha256:queueHash, count:samples.length }))
