import { createHash } from 'node:crypto'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const output = process.argv[2] ?? 'storage/app/ai-stage-05-04/5.4-2d-3'
const read = path => JSON.parse(readFileSync(path, 'utf8').replace(/^\uFEFF/, ''))
const hash = bytes => createHash('sha256').update(bytes).digest('hex')
const protocolPath = new URL('assistant-independent-protocol.json', import.meta.url)
const protocol = read(protocolPath)
const catalog = read(join(output, 'catalog-before.json'))
const vector = read(join(output, 'vector-before.json'))
const profiles = Object.entries(protocol.profiles)
if (JSON.stringify(catalog.preset) !== JSON.stringify(protocol.preset) ||
    profiles.some(([, profile]) => !catalog.profiles.includes(profile)) ||
    !['deterministic', 'adaptive', 'planned'].every(mode => catalog.modes.includes(mode))) {
    throw new Error('Frozen configuration does not expose the requested comparison.')
}
mkdirSync(join(output, 'routes'), { recursive: true })
const write = (name, value, exclusive = false) => writeFileSync(join(output, name), JSON.stringify(value, null, 2) + '\n',
    exclusive ? { flag: 'wx' } : {})
const cases = protocol.cases.flatMap(row => ['ru', 'en'].map(language => ({
    id: row.id + '-' + language,
    pair: row.id,
    group: row.group,
    language,
    query: row[language].replace('{title}', catalog.fixed_title_target.title),
    previous: row['pre_' + language] ?? null,
    criteria: row['criterion_' + language],
})))
if (new Set(cases.map(row => row.query)).size !== cases.length) throw new Error('Duplicate query text.')
const frozen = {
    commit: protocol.commit, preset: protocol.preset, seed: protocol.seed,
    protocol_sha256: hash(readFileSync(protocolPath)), roster_sha256: catalog.roster_sha256,
    vector_before_sha256: hash(readFileSync(join(output, 'vector-before.json'))),
    model_digests: vector.model_digests, frozen_utc: new Date().toISOString(),
    profiles: protocol.profiles, pool_depth: protocol.pool_depth, cases, final_holdout_executed: false,
}
write('frozen.json', frozen, true)
write('frozen.sha256.json', { sha256: hash(readFileSync(join(output, 'frozen.json'))) }, true)
const sessions = cases.flatMap((row, i) => {
    const offset = (i + protocol.seed) % profiles.length
    return [...profiles.slice(offset), ...profiles.slice(0, offset)].map(([method, profile]) => {
        const id = row.id + ':' + method
        return [
            ...(row.previous ? [[id + ':setup', row.previous, profile, 'deterministic', id]] : []),
            [id, row.query, profile, 'deterministic', id],
        ]
    })
})
const perActor = Math.min(12, catalog.caps.history)
for (let i = 0; i < sessions.length; i += perActor) {
    write(`routes/main-${String(i / perActor + 1).padStart(2, '0')}.json`, sessions.slice(i, i + perActor).flat())
}
write('routes/temperature.json', Array.from({ length: 6 }, (_, i) => [
    [`dense-${i}`, cases.find(row => row.id === '01-en').query, 'dense', 'deterministic', 'dense-' + i],
    [`intent-${i}`, cases.find(row => row.id === '02-en').query, 'intelligent', 'deterministic', 'intent-' + i],
]).flat())
for (const [worker, profile] of [['hybrid', 'hybrid'], ['intelligent', 'intelligent']]) {
    const workload = ['01-en', '05-ru', '11-en'].map((id, i) =>
        [id + ':' + worker, cases.find(row => row.id === id).query, profile, 'deterministic', i])
    write(`routes/parallel-${worker}.json`, [...workload,
        ...workload.map(([id, query, profile, mode, group]) => [id + ':repeat', query, profile, mode, group + 3])])
}
const responseTurns = {
    ru: [
        ['start', 'Найди изображения птиц у воды'],
        ['describe', 'Опиши первую работу'],
        ['compare', 'Сравни первую и вторую работы'],
        ['refine', 'А теперь на жёлтом фоне'],
        ['continue', 'Покажи ещё'],
    ],
    en: [
        ['start', 'Find images of birds by water'],
        ['describe', 'Describe the first image'],
        ['compare', 'Compare the first and second images'],
        ['refine', 'Now on a yellow background'],
        ['continue', 'Show more'],
    ],
}
write('routes/answers.json', Object.entries(responseTurns).flatMap(([language, queries]) =>
    ['deterministic', 'adaptive', 'planned'].flatMap(mode => queries.map(([id, query]) =>
        [language + ':' + id + ':' + mode, query, 'intelligent', mode, language + ':' + mode]))))
console.log(JSON.stringify({ sha256: hash(readFileSync(join(output, 'frozen.json'))), queries: cases.length, sessions: sessions.length }))
