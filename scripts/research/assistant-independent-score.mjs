import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const avg = values => values.length ? values.reduce((sum, x) => sum + x, 0) / values.length : null
const unique = values => [...new Set(values)]
const grade = v => Number.isInteger(v) && v >= 0 && v <= 2
const count = (values, score) => values.filter(value => value === score).length
const conditional = (test, value) => test ? value : null
const dcg = scores => scores.reduce((sum, score, i) => sum + [0, 1, 3][score] / Math.log2(i + 2), 0)

export function rankingMetrics(ids, pool, labels) {
    const values = ids.map(id => labels[id])
    const poolScores = unique(pool).map(id => labels[id])
    const complete = poolScores.length > 0 && poolScores.every(grade)
    const observed = poolScores.some(grade)
    const ideal = [...poolScores].sort((a, b) => b - a)
    const metrics = {}
    for (const k of [5, 10]) {
        const prefix = values.slice(0, k)
        metrics['precision@' + k] = conditional(observed && prefix.every(grade), count(prefix, 2) / k)
        metrics['ndcg@' + k] = complete && dcg(ideal.slice(0, k)) > 0 && prefix.every(grade)
            ? dcg(prefix) / dcg(ideal.slice(0, k)) : null
    }
    for (const k of [1, 5, 10]) {
        const prefix = values.slice(0, k)
        metrics['hit@' + k] = prefix.includes(2) ? 1 : conditional(observed && prefix.every(grade), 0)
    }
    for (const k of [10, 20]) {
        metrics['pooled_recall@' + k] = complete && poolScores.includes(2)
            ? count(values.slice(0, k), 2) / count(poolScores, 2) : null
    }
    const hit = values.findIndex(score => score === 2)
    metrics.mrr = hit < 0 ? conditional(observed && values.every(grade), 0) : conditional(values.slice(0, hit).every(grade), 1 / (hit + 1))
    return { metrics, complete, pool_known_full: count(poolScores, 2), actual: values.length, graded: values.filter(grade).length,
        full: count(values, 2), partial: count(values, 1), irrelevant: count(values, 0),
        unsure: count(values, 'unsure'), unlabeled: count(values, undefined) }
}

function assessAgreement(left, right, map) {
    const paired = Object.entries(map).filter(([key, item]) => item.kind === 'images' && grade(left[key]) && grade(right[key]))
        .map(([key]) => [left[key], right[key]])
    if (!paired.length) return { n: 0, agreement: null, cohen_kappa: null }
    const agree = paired.filter(([a, b]) => a === b).length / paired.length
    const a = paired.map(row => row[0])
    const b = paired.map(row => row[1])
    const chance = [0, 1, 2].reduce((sum, value) => sum + count(a, value) * count(b, value) / paired.length ** 2, 0)
    return { n: paired.length, agreement: agree, cohen_kappa: chance === 1 ? null : (agree - chance) / (1 - chance) }
}

export function pairedInterval(rows, cluster, key, a, b) {
    const pairs = new Map()
    for (const row of rows) {
        const id = row.query
        if (!pairs.has(id)) pairs.set(id, {})
        pairs.get(id)[row.method] = row.metrics[key]
    }
    const clusters = new Map()
    for (const [id, methods] of pairs) {
        if (!Number.isFinite(methods[a]) || !Number.isFinite(methods[b])) continue
        const group = cluster[id]
        if (!clusters.has(group)) clusters.set(group, [])
        clusters.get(group).push(methods[a] - methods[b])
    }
    const values = [...clusters.values()]
    const effect = avg(values.flat())
    if (values.length < 2) return { n: values.flat().length, clusters: values.length, effect, ci95: null }
    let state = 541203
    const random = () => {
        state ^= state << 13
        state ^= state >>> 17
        state ^= state << 5
        return (state >>> 0) / 4294967296
    }
    const replicates = Array.from({ length: 10000 }, () =>
        avg(values.flatMap(() => values[Math.floor(random() * values.length)]))).sort((a, b) => a - b)
    return { n: values.flat().length, clusters: values.length, effect, ci95: [replicates[249], replicates[9749]] }
}

function reviewAxes(labels, map, type, knownLanguage) {
    const groups = {}
    for (const [token, item] of Object.entries(map)) {
        if (item.kind !== type) continue
        const language = type === 'queries' ? knownLanguage[item.query] : item.group.split(':')[0]
        for (const variant of item.methods ?? item.modes) {
            for (const [axis, value] of Object.entries(labels[token] ?? {})) {
                const key = language + ':' + variant + ':' + axis
                ;(groups[key] ??= []).push(value)
            }
        }
    }
    return Object.fromEntries(Object.entries(groups).map(([key, values]) => [key, {
        n: values.length, mean_of_numbered_ratings: avg(values.filter(grade)), unsure: count(values, 'unsure'), na: count(values, 'na'),
    }]))
}

function run(root, files) {
    const read = (path) => JSON.parse(readFileSync(path, 'utf8').replace(/^\uFEFF/, ''))
    const frozen = read(join(root, 'frozen.json'))
    const tech = read(join(root, 'technical.json'))
    const { queue_sha256, mappings } = read(join(root, 'private', 'reviewer-map.json'))
    const reviewers = files.map(read)
    const languages = Object.fromEntries(frozen.cases.map(q => [q.id, q.language]))
    const clusters = Object.fromEntries(frozen.cases.map(q => [q.id, q.pair]))
    if (unique(reviewers.map(item => item.reviewer)).length !== reviewers.length) throw new Error('Duplicate reviewer.')
    const results = {}
    for (const { reviewer, queue_sha256: digest, labels } of reviewers) {
        if (digest !== queue_sha256 || !/^[a-z0-9][a-z0-9_-]{0,31}$/.test(reviewer) || !labels
            || typeof labels !== 'object' || Array.isArray(labels)) throw new Error('Mismatched or invalid review export.')
        const qrels = {}
        for (const [key, rating] of Object.entries(labels)) {
            const item = mappings[key]
            if (!item) throw new Error('Unknown review item ' + key)
            if (item.kind === 'images') {
                if (!grade(rating) && rating !== 'unsure') throw new Error('Invalid image grade.')
                ;(qrels[item.query] ??= {})[item.artwork] = rating
            } else {
                const axes = item.kind === 'queries' ? ['intent', 'objects', 'required', 'type', 'direction', 'negation', 'unadded', 'multilingual', 'context']
                    : ['natural', 'useful', 'grounded', 'language', 'citations', 'complete']
                if (!rating || typeof rating !== 'object' || Array.isArray(rating)
                    || Object.entries(rating).some(([axis, value]) => !axes.includes(axis) || (!grade(value) && !['na', 'unsure'].includes(value)))) {
                    throw new Error('Invalid rubric score.')
                }
            }
        }
        const rows = []
        const errors = []
        for (const query of frozen.cases) {
            const labels = qrels[query.id] ?? {}
            for (const [method, row] of Object.entries(tech.queries[query.id])) {
                for (const stage of ['candidates', 'final']) {
                    if (stage === 'candidates' && (query.group === 'exact_title' || row.effective === null)) continue
                    const evaluation = rankingMetrics(row[stage], tech.pool[query.id], labels)
                    const supported = stage === 'final' ? row.final.filter(id => row.qualifications[id]?.state === 'supported' || row.effective === 'exact_title') : []
                    const falseSupported = supported.filter(id => [0, 1].includes(labels[id])).length
                    const falseNegative = stage === 'final' ? tech.pool[query.id].filter(id => labels[id] === 2 && !row.final.includes(id)) : []
                    const refusal = stage === 'final' && row.final.length === 0 && ['no_confirmed_matches', 'insufficient_evidence', 'no_results'].includes(row.status)
                        ? evaluation.complete ? Number(evaluation.pool_known_full === 0) : null : null
                    rows.push({ query: query.id, language: query.language, group: query.group, method, stage, ...evaluation,
                        false_supported: falseSupported, supported_graded: supported.filter(id => grade(labels[id])).length,
                        known_full_missed: falseNegative.length, scoped_refusal_correct: refusal })
                    for (const artwork of falseNegative) {
                        const trace = row.trace[artwork]
                        let code = null
                        if (row.status === 'query_processing_failed') code = 'C'
                        else if (row.status === 'query_processing_unavailable' || row.status === 'qualification_unavailable') code = 'H'
                        else if (!row.candidates.includes(artwork)) code = trace ? 'B' : 'A'
                        else if (!row.qualifications[artwork] && row.checked !== null) code = 'B'
                        errors.push({ query: query.id, method, artwork, code, needs_fact_review: code === null,
                            trace: trace?.exclusion ?? null, qualification: row.qualifications[artwork] ?? null })
                    }
                }
            }
        }
        const summaries = []
        for (const method of Object.keys(frozen.profiles)) for (const stage of ['candidates', 'final']) for (const language of ['ru', 'en', 'all']) {
            const scoped = rows.filter(row => row.group !== 'exact_title' && row.method === method && row.stage === stage &&
                (language === 'all' || row.language === language))
            if (!scoped.length) continue
            const metrics = Object.fromEntries(Object.keys(scoped[0].metrics).map(name => {
                const values = scoped.map(row => row.metrics[name]).filter(Number.isFinite)
                return [name, { n: values.length, mean: avg(values) }]
            }))
            const sum = field => scoped.reduce((total, row) => total + row[field], 0)
            const rated = sum('graded')
            summaries.push({ method, stage, language, queries: scoped.length, metrics, numeric_coverage: rated,
                positions: sum('actual'), unsure: sum('unsure'), unlabeled: sum('unlabeled'),
                shares_among_graded: rated ? { full: sum('full') / rated, partial: sum('partial') / rated, irrelevant: sum('irrelevant') / rated } : null,
                false_supported: sum('false_supported'), supported_graded: sum('supported_graded'), known_full_missed: sum('known_full_missed'),
                refusal_accuracy: avg(scoped.map(row => row.scoped_refusal_correct).filter(Number.isFinite)) })
        }
        const comparisons = ['candidates', 'final'].map(stage => ({
            stage, method: 'D', reference: 'C', metric: 'ndcg@5',
            ...pairedInterval(rows.filter(row => row.group !== 'exact_title' && row.stage === stage), clusters, 'ndcg@5', 'D', 'C'),
        }))
        results[reviewer] = { summaries, comparisons, rows, errors,
            queries: reviewAxes(labels, mappings, 'queries', languages), answers: reviewAxes(labels, mappings, 'answers', languages) }
    }
    const agreement = reviewers.length === 2 ? assessAgreement(reviewers[0].labels, reviewers[1].labels, mappings) : null
    writeFileSync(join(root, 'human-metrics.json'), JSON.stringify({ queue_sha256, agreement, reviewers: results,
        note: 'Recall and refusals cover the judged pool. Without ratings there are no measured relevance scores.' }, null, 2) + '\n')
}

if (process.argv[1]?.endsWith('assistant-independent-score.mjs')) {
    if (!process.argv[3]) throw new Error('Supply the artifact directory and at least one real review JSON export.')
    run(process.argv[2], process.argv.slice(3))
}
