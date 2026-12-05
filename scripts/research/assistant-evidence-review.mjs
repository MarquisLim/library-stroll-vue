import assert from 'node:assert/strict'
import { copyFileSync, mkdirSync, readFileSync, writeFileSync, constants } from 'node:fs'
import { join } from 'node:path'
import { jsonBytes, readJson, sha256 } from './relevance-review/unified-data.mjs'

const [mode, upstream, location, leftPath, rightPath] = process.argv.slice(2)
if (!location || !['prepare','agreement'].includes(mode)) {
    throw Error('Usage: prepare <R2C-2 directory> <R2C-2R directory> | agreement <R2C-2 directory> <output> <review A> <review B>')
}
const manifest = readJson(join(upstream, 'manifest.json'))
const read = (file) => {
    const bytes = readFileSync(join(upstream, file))
    assert.equal(sha256(bytes), manifest.sha256[file], file)
    return bytes
}
const queueBytes = read('visual/queue.json')
const queue = JSON.parse(queueBytes)
const queueSha = sha256(queueBytes)
const pairs = new Map(queue.pairs.map(item => [item.pair, item]))
assert.equal(pairs.size, 1179)
assert.equal(new Set(queue.pairs.map(item => item.case)).size, 20)
assert.equal(queue.ranking_sha256, manifest.sha256['retrieval.ndjson'])
assert.equal(manifest.holdout_executed, false)

if (mode === 'prepare') {
    const destination = join(location, 'review')
    const packet = join(destination, 'packet')
    const imageHashes = new Map(read('visual/images.sha256').toString('utf8').trim().split(/\r?\n/).map(line => {
        const [digest, name] = line.split('  ')
        assert.match(name, /^[0-9a-f]{16}\.jpg$/)
        return [name, digest]
    }))
    read('visual/ratings.local.json')
    mkdirSync(destination)
    mkdirSync(packet)
    mkdirSync(join(packet, 'images'))
    for (const asset of new Set(queue.pairs.map(row => row.asset))) {
        assert.match(asset, /^[0-9a-f]{16}$/)
        const name = asset+'.jpg'
        const original = join(upstream, 'visual', 'images', name)
        assert.equal(sha256(readFileSync(original)), imageHashes.get(name), name)
        copyFileSync(original, join(packet, 'images', name), constants.COPYFILE_EXCL)
    }
    // Regenerate the simple viewer from the pinned queue, without the archive's priority flags and answer keys.
    const escape = value => value.replace(/[&<>"']/g, c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' })[c])
    const groups = new Map()
    for (const entry of queue.pairs) {
        if (!groups.has(entry.case)) groups.set(entry.case, [])
        groups.get(entry.case).push(entry)
    }
    const html = `<!doctype html><html lang="ru"><meta charset="utf-8"><title>Визуальная оценка</title>
<style>body{margin:24px auto;max-width:1200px;padding:0 16px;font:16px system-ui}section{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px}figure{margin:0}img{width:100%;height:170px;object-fit:contain;background:#ddd}figcaption{font-family:monospace}</style>
<h1>Визуальная оценка</h1><p>Правила и формат файла оценок находятся в protocol.json. Нажмите на изображение, чтобы рассмотреть детали.</p>
${[...groups].map(([id, items]) => `<h2>${id} · ${escape(items[0].query)}</h2><section>${items.map(item =>
        `<figure><a href="images/${item.asset}.jpg"><img loading="lazy" src="images/${item.asset}.jpg" alt=""></a><figcaption>${item.pair}</figcaption></figure>`
    ).join('')}</section>`).join('\n')}`
    const protocol = {
        version: 1, queue_sha256: queueSha, case_count: 20, pair_count: pairs.size, frozen_cases: 11, development_controls: 9,
        common_pairs: 'Use all pairs in the same immutable queue. Explicitly mark undecidable images unjudged.',
        independence: 'Two people review separate copies before discussing any pair. Share only this packet. Use distinct pseudonyms.',
        rubric: {
            full: 'The visible subject and every hard constraint are established. Use the intended relation and target, not the overall palette.',
            partial: 'The primary subject or target is visibly present and at least one required detail remains uncertain.',
            irrelevant: 'The wrong subject is depicted or a required detail is visibly contradicted.',
            unjudged: 'The image or request cannot be judged reliably. For an explicit exclusion, assess visibility in the depicted scene only.',
        },
        format: 'Distinguish photographs, illustrations and realistic renderings using the picture. Leave visually ambiguous provenance unjudged.',
        disagreement: 'Preserve original ratings. Record a separate resolution after paired review by alias. Use quadratic weighted Cohen kappa on jointly judged pairs.',
    }
    writeFileSync(join(packet, 'review.html'), html, { flag: 'wx' })
    writeFileSync(join(packet, 'protocol.json'), jsonBytes(protocol), { flag: 'wx' })
    writeFileSync(join(packet, 'ratings-template.json'), jsonBytes({
        queue_sha256: queueSha, reviewer: '', independent_human: false,
        ratings: Object.fromEntries([...pairs.keys()].map(pair => [pair, { label: '', note: '' }])),
    }), { flag: 'wx' })
    writeFileSync(join(destination, 'status.json'), jsonBytes({
        status: 'pending_independent_human_review', submissions: 0, queue_sha256: queueSha, pairs: pairs.size,
    }), { flag: 'wx' })
    console.log(JSON.stringify({ verified_pairs: pairs.size, verified_images: imageHashes.size, queue_sha256: queueSha }))
} else {
    assert(leftPath && rightPath)
    const left = readJson(leftPath)
    const right = readJson(rightPath)
    const grade = { irrelevant: 0, partial: 1, full: 2 }
    const label = (submission, alias) => submission.ratings[alias]?.label ?? ''
    for (const submission of [left, right]) {
        assert(submission.independent_human === true && typeof submission.reviewer === 'string' && submission.reviewer.trim() !== '')
        assert.equal(submission.queue_sha256, queueSha)
        for (const [alias, rating] of Object.entries(submission.ratings)) {
            assert(pairs.has(alias) && ['', 'unjudged', ...Object.keys(grade)].includes(rating.label) && typeof rating.note === 'string')
        }
    }
    assert.notEqual(left.reviewer.trim(), right.reviewer.trim())
    const report = (group) => {
        const matrix = Array.from({ length: 3 }, () => Array(3).fill(0))
        let same = 0
        let matched = 0
        for (const item of group) {
            const a = grade[label(left, item.pair)]
            const b = grade[label(right, item.pair)]
            if (a === undefined || b === undefined) continue
            matrix[a][b]++
            matched++
            if (a === b) same++
        }
        const weight = (i,j) => ((i-j)/2)**2
        const sum = values => values.reduce((a,b) => a+b, 0)
        const observed = sum(matrix.flatMap((row,i) => row.map((count,j) => count * weight(i,j))))
        const expected = matched === 0 ? 0 : sum(matrix.flatMap((row,i) =>
            row.map((_,j) => sum(row) * sum(matrix.map(r => r[j])) * weight(i,j) / matched)))
        return { pairs: group.length, jointly_judged: matched, exact_agreement: same, matrix,
            quadratic_kappa: expected ? 1 - observed / expected : null }
    }
    const disagreements = queue.pairs.flatMap(item => {
        const [a,b] = [label(left, item.pair), label(right, item.pair)]
        return a !== b ? [{ case: item.case, alias: item.pair, left: a || null, right: b || null }] : []
    })
    writeFileSync(location, jsonBytes({ queue_sha256: queueSha, all: report(queue.pairs),
        frozen: report(queue.pairs.filter(row => !row.case.startsWith('N'))),
        controls: report(queue.pairs.filter(row => row.case.startsWith('N'))), disagreements }), { flag: 'wx' })
}
