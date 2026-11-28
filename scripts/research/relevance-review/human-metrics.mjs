import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadReducedReview } from './reduced-sample.mjs';
import { jsonBytes, loadStudy, loadUnified, priorities, readJson, reviewId, sha256, stageRoot, stages,
    studies, textKey, unifiedDirectory } from './unified-data.mjs';

export function importRatings(data, queue) {
    assert(data?.schema_version === 2 && data.source === 'manual_ui' && data.kind === queue.kind
        && data.queue_sha256 === queue.fingerprint && typeof data.reviewer_id === 'string'
        && /^[a-z0-9][a-z0-9_-]{0,39}$/.test(data.reviewer_id)
        && Array.isArray(data.ratings), 'Expected a human export for this frozen queue');
    const allowed = new Set(queue.pairs.map(pair => pair.pair_id));
    const ratings = new Map();
    for (const row of data.ratings) {
        assert(allowed.has(row.pair_id) && !ratings.has(row.pair_id), 'Unknown or repeated assessment pair');
        const values = queue.kind === 'conditions' ? [0, 2, null] : [0, 1, 2, null];
        assert(values.includes(row.rating) && (row.rating === null ? row.status === 'unsure' : row.status === 'rated')
            && row.reviewer_id === data.reviewer_id && typeof row.rated_at === 'string' && Number.isFinite(Date.parse(row.rated_at)),
        'Invalid human assessment');
        ratings.set(row.pair_id, row.rating);
    }
    return ratings;
}

const sum = numbers => numbers.reduce((a, b) => a + b, 0);
const mean = numbers => numbers.length ? sum(numbers) / numbers.length : null;
const finite = Number.isFinite;
const depths = [1, 5, 10, 20, 50];
const dcg = grades => sum(grades.map((grade, offset) => (2 ** grade - 1) / Math.log2(offset + 2)));
const quantile = (sorted, p) => {
    const index = p * (sorted.length - 1);
    return sorted[Math.floor(index)] + (sorted[Math.ceil(index)] - sorted[Math.floor(index)]) * (index % 1);
};

function countStatus(grades) {
    const rated = grades.filter(finite).length;
    const unsure = grades.filter(value => value === null).length;
    return { returned: grades.length, rated, unsure, unreviewed: grades.length - rated - unsure };
}

export function assessRanking(ids, grades, { maxRank = 50, poolComplete = true } = {}) {
    const observedDepths = depths.filter(k => k <= maxRank);
    const heads = Object.fromEntries(observedDepths.map(k => [k, ids.slice(0, k).map(id => grades.get(id))]));
    const coverage = Object.fromEntries(observedDepths.map(k => [k, countStatus(heads[k])]));
    const complete = k => coverage[k]?.returned > 0 && coverage[k].rated === coverage[k].returned;
    const known = [...grades.values()].filter(finite).sort((a, b) => b - a);
    const knownFull = known.filter(grade => grade === 2).length;
    const ndcg = k => {
        if (!complete(k) || !poolComplete) return null;
        const ideal = dcg(known.slice(0, k));
        return ideal > 0 ? dcg(heads[k]) / ideal : null;
    };
    const hit = k => complete(k) ? Number(heads[k].includes(2)) : null;
    const top5 = ids.slice(0, 5);
    const first = heads[5].indexOf(2);
    const top5Counts = { full: heads[5].filter(x => x === 2).length, partial: heads[5].filter(x => x === 1).length,
        irrelevant: heads[5].filter(x => x === 0).length };
    const recall = k => complete(k) && poolComplete && knownFull ? heads[k].filter(value => value === 2).length / knownFull : null;
    return {
        scores: { ndcg5: ndcg(5), ndcg10: ndcg(10), hit1: hit(1), hit5: hit(5),
            mrr5: complete(5) ? (first < 0 ? 0 : 1 / (first + 1)) : null,
            precision5: complete(5) ? top5Counts.full / 5 : null,
            no_full5: complete(5) ? Number(first < 0) : null,
            ...Object.fromEntries(depths.slice(1).map(k => ['recall_known_' + k, recall(k)])) },
        coverage, known_full: knownFull, confirmed_full_top5: top5Counts.full, top5_counts: top5Counts,
        ...(maxRank === 5 ? { top5: top5.map((artwork_id, i) => ({ artwork_id, rating: heads[5][i] })) } : {}),
    };
}

function bootstrap(differences) {
    if (differences.length < 2) return null;
    let state = 5410301;
    const randomIndex = () => {
        state ^= state << 13;
        state ^= state >>> 17;
        state ^= state << 5;
        return (state >>> 0) % differences.length;
    };
    const draws = Array.from({ length: 10000 }, () => mean(differences.map(() => differences[randomIndex()])));
    draws.sort((a, b) => a - b);
    return [quantile(draws, 0.025), quantile(draws, 0.975)];
}

const constraintBases = { E: 'A', F: 'B', G: 'D' };
const planned = family => family === 'colbert'
    ? [['A', 'B'], ['C', 'B'], ['D20', 'B'], ['E20', 'B'], ['F20', 'B'],
        ['D20', 'A'], ['E20', 'C'], ['F20', 'C'], ['F20', 'E20']]
    : [['B', 'A'], ['C', 'A'], ['D', 'A'], ['D', 'B'], ['D', 'C'], ['e2e-F', 'A'], ['e2e-G', 'A'],
        ...['oracle', 'e2e'].flatMap(source => Object.entries(constraintBases).map(([method, base]) => [source + '-' + method, base]))];

function savedRuntime(row, mode) {
    if (row.runs) return row.runs[mode].map(run => ({ total_ms: run.ms, colbert_ms: run.rerank?.ms,
        fallback: run.rerank?.fallback_reason }));
    if (row.baselines[mode]) return row.baselines[mode].map(run => ({ total_ms: run.ms, colbert_ms: run.colbert_ms }));
    const [source, name] = mode.split('-');
    const baseline = row.baselines[constraintBases[name]];
    const queryMs = source === 'e2e' ? row.extraction.ms : 0;
    return row.trials[source]['20/0.5'][name].map((run, index) => ({ total_ms: baseline[index].ms + run.ms + queryMs,
        colbert_ms: baseline[index].colbert_ms, constraint_ms: run.ms, fallback: run.fallback }));
}

function summarizeRuntime(rows, mode) {
    const repeats = rows.flatMap(row => row.runtime[mode]);
    const times = by => {
        const sorted = by.filter(finite).sort((a, b) => a - b);
        return { n: sorted.length, p50: sorted.length ? quantile(sorted, 0.5) : null,
            p95: sorted.length ? quantile(sorted, 0.95) : null };
    };
    const retrieval = times(repeats.map(row => row.total_ms));
    const colbert = times(repeats.map(row => row.colbert_ms));
    const constraints = times(repeats.map(row => row.constraint_ms));
    const fallbacks = {};
    for (const { fallback } of repeats) {
        if (fallback) fallbacks[fallback] = (fallbacks[fallback] ?? 0) + 1;
    }
    return { retrieval_ms: retrieval, colbert_ms: colbert, constraint_ms: constraints, fallbacks,
        calls_per_query: { dense_embedding: 1, colbert: Number(colbert.n > 0), query_understanding: Number(mode.startsWith('e2e-')) },
        ...(mode.startsWith('e2e-') ? { query_understanding: { measured_calls: sum(rows.map(row => row.extraction.llm_calls)),
            latency_ms: times(rows.map(row => row.extraction.ms)) } } : {}) };
}

function summarize(rows, modes, family) {
    const { scores, coverage: observed } = rows[0].methods[modes[0]];
    const keys = Object.keys(scores);
    const score = (row, mode, key) => row.methods[mode].scores[key];
    return {
        queries: rows.length,
        methods: Object.fromEntries(modes.map(mode => {
            const methods = rows.map(row => row.methods[mode]);
            const entries = Object.fromEntries(keys.map(key => {
                const samples = rows.map(row => score(row, mode, key)).filter(finite);
                return [key, { mean: mean(samples), n: samples.length }];
            }));
            const coverage = Object.fromEntries(Object.keys(observed).map(k => [k, Object.fromEntries(
                ['returned', 'rated', 'unsure', 'unreviewed'].map(field => [field, sum(methods.map(row => row.coverage[k][field]))]),
            )]));
            const top5Counts = Object.fromEntries(['full', 'partial', 'irrelevant']
                .map(grade => [grade, sum(methods.map(method => method.top5_counts[grade]))]));
            return [mode, { scores: entries, coverage, confirmed_full_top5: top5Counts.full, top5_counts: top5Counts,
                ...(rows[0].runtime ? { runtime: summarizeRuntime(rows, mode) } : {}) }];
        })),
        paired: Object.fromEntries(planned(family).filter(pair => pair.every(mode => modes.includes(mode))).map(([candidate, baseline]) => [
            candidate + ' vs ' + baseline,
            Object.fromEntries(keys.map(key => {
                const paired = rows.map(row => [row.id, score(row, candidate, key), score(row, baseline, key)])
                    .filter(([, left, right]) => finite(left) && finite(right));
                const differences = paired.map(([, left, right]) => left - right);
                const improved = paired.filter((_, i) => differences[i] > 1e-12).map(([id]) => id);
                const worsened = paired.filter((_, i) => differences[i] < -1e-12).map(([id]) => id);
                return [key, { n: differences.length, delta: mean(differences), ci95: bootstrap(differences),
                    improved, worsened, unchanged: differences.length - improved.length - worsened.length }];
            })),
        ])),
    };
}

export function rankingMetrics(ratings, { queues, catalogs, reduced }, root = stageRoot) {
    const reviewPairs = new Map(queues.relevance.pairs.map(pair => [pair.pair_id, pair]));
    const sampleIds = reduced ? new Set(reduced.sample.pair_ids) : null;
    const selectedStudies = reduced ? studies.filter(study => study.cohort === 'independent') : studies;
    return Object.fromEntries(selectedStudies.map(study => {
        const source = loadStudy(root, study);
        const reference = catalogs.find(item => item.id === study.id);
        assert.equal(source.rank_sha256, reference.rank_sha256, 'Saved ranking checksum differs');
        assert.equal(source.queue_sha256, reference.queue_sha256, 'Original queue checksum differs');
        let modes;
        const selected = reduced?.sample.queries.filter(query => query.study === study.id);
        const entries = selected ? selected.map(({ query_id, group_id, lang }) => {
            const entry = source.queries.get(query_id);
            assert(entry && entry.query.lang === lang && reference.queries[query_id]?.group_id === group_id,
                'Selected query does not match saved rankings');
            return [query_id, entry];
        }) : [...source.queries];
        const rows = entries.map(([id, { query, methods, row }]) => {
            const orderedModes = Object.keys(methods).sort();
            modes ??= orderedModes;
            assert.deepEqual(orderedModes, modes);
            const mapping = reference.queries[id];
            assert.equal(mapping.group_id, sha256(textKey(query)));
            if (sampleIds) {
                assert(Object.values(methods).every(ids => ids.slice(0, reduced.sample.max_rank)
                    .every(id => sampleIds.has(mapping.artwork_to_pair[id]))), 'Reduced queue omits a top-ranked pair');
            }
            const labels = [];
            const grades = new Map();
            for (const [artwork, pairId] of Object.entries(mapping.artwork_to_pair)) {
                const entry = reviewPairs.get(pairId);
                assert(entry && entry.group_id === mapping.group_id && pairId === reviewId(query, Number(artwork), entry.image_sha256),
                    'Human pair cannot be projected onto the saved rankings');
                if (sampleIds && !sampleIds.has(pairId)) continue;
                labels.push(ratings.get(pairId));
                if (ratings.has(pairId)) grades.set(Number(artwork), ratings.get(pairId));
            }
            const options = reduced ? { maxRank: reduced.sample.max_rank, poolComplete: labels.every(finite) } : undefined;
            return { id, language: query.lang, methods: Object.fromEntries(Object.entries(methods)
                .map(([mode, ids]) => [mode, assessRanking(ids, grades, options)])),
                ...(reduced ? { runtime: Object.fromEntries(orderedModes.map(mode => [mode, savedRuntime(row, mode)])),
                    ...(row.extraction ? { extraction: { ms: row.extraction.ms, llm_calls: row.extraction.llm_calls,
                        fallback: row.extraction.fallback_reason, tokens: row.extraction.tokens } } : {}) } : {}) };
        });
        return [study.id, { cohort: study.cohort, rank_sha256: source.rank_sha256, groups: {
            all: summarize(rows, modes, study.family),
            ru: summarize(rows.filter(row => row.language === 'ru'), modes, study.family),
            en: summarize(rows.filter(row => row.language === 'en'), modes, study.family),
        }, rows }];
    }));
}

export function reducedCoverage({ sample, queue }, ratings) {
    const queries = sample.queries.map(({ study, query_id: id, lang: language, stratum, group_id }) => ({ study, id, language, stratum,
        pairs: countStatus(queue.pairs.filter(pair => pair.group_id === group_id).map(pair => ratings.get(pair.pair_id))) }));
    return { seed: sample.seed, sha256: queue.fingerprint, query_count: queries.length, pair_count: queue.pairs.length,
        by_language: Object.fromEntries(['ru', 'en'].map(lang => [lang, queries.filter(query => query.language === lang).length])),
        by_study: Object.fromEntries(Object.keys(sample.source).map(study => [study, queries.filter(query => query.study === study).length])),
        max_rank: sample.max_rank, fully_rated_queries: queries.filter(query => query.pairs.rated === query.pairs.returned).length,
        queries_with_review: queries.filter(query => query.pairs.rated + query.pairs.unsure > 0).length, queries,
        limitations: [
            'Stratified sample of independent queries, with one query per study × language × stratum. Study means are exploratory, with 12 queries per study before missing or unsure grades and six per study-language group.',
            'nDCG and recall require determinate grades for the entire union for a query. Recall@5 uses known grade-2 matches within the pooled top five only. Deeper metrics are unavailable.',
            'Paired percentile intervals describe query resampling within this reduced sample. With one query per stratum they cannot estimate within-stratum variance or provide population-level coverage.',
        ] };
}

export function conditionMetrics(ratings, dataset, root = stageRoot) {
    const evidenceFile = join(root, stages.constraints, 'metrics-evaluation.json');
    assert.equal(sha256(readFileSync(evidenceFile)), dataset.manifest.evidence_source_sha256, 'Condition evidence checksum differs');
    const evidence = readJson(evidenceFile).evidence;
    const key = row => JSON.stringify([row.query_id, row.condition, row.artwork_id]);
    const byKey = new Map(Object.entries(dataset.provenance().conditions).map(([id, row]) => [key(row), id]));
    const states = ['confirmed', 'contradicted', 'insufficient_evidence'];
    const actualState = { 2: states[0], 0: states[1], null: states[2] };
    assert.deepEqual(new Set(byKey.values()), new Set(dataset.queues.conditions.pairs.map(pair => pair.pair_id)));
    const results = Object.fromEntries(['oracle', 'e2e'].map(mode => {
        const matrix = Object.fromEntries(states.map(state => [state, Object.fromEntries(states.map(other => [other, 0]))]));
        const seen = new Set();
        for (const row of evidence[mode].details) {
            const id = byKey.get(key(row));
            assert(id && !seen.has(id) && states.includes(row.actual), 'Condition evidence does not match the queue');
            seen.add(id);
            if (ratings.has(id)) matrix[actualState[ratings.get(id)]][row.actual]++;
        }
        assert.equal(seen.size, byKey.size);
        const scores = Object.fromEntries(states.map(state => {
            const tp = matrix[state][state];
            const observed = sum(Object.values(matrix[state]));
            const predicted = sum(states.map(other => matrix[other][state]));
            return [state, { precision: predicted ? tp / predicted : null, recall: observed ? tp / observed : null,
                f1: observed + predicted ? 2 * tp / (observed + predicted) : null }];
        }));
        return [mode, { confusion: matrix, scores,
            accuracy: ratings.size ? sum(states.map(state => matrix[state][state])) / ratings.size : null }];
    }));
    return { reviewed: ratings.size, unsure: [...ratings.values()].filter(value => value === null).length,
        unreviewed: byKey.size - ratings.size, comparisons: results };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const input = process.argv[2];
    const [, , , option, destination] = process.argv;
    if (!input || (option === undefined ? process.argv.length !== 3 : option !== '--output-dir' || !destination || process.argv.length !== 5)) {
        throw new Error('Usage: node human-metrics.mjs <human-review-export.json> [--output-dir directory]');
    }
    const dataset = loadUnified();
    const data = readJson(input);
    assert(['conditions', 'relevance', 'reduced'].includes(data.kind), 'Unknown assessment kind');
    const reduced = data.kind === 'reduced' ? loadReducedReview(dataset) : undefined;
    const queue = reduced?.queue ?? dataset.queues[data.kind];
    const ratings = importRatings(data, queue);
    assert(ratings.size > 0, 'The export does not contain any human assessments yet');
    const digest = sha256(readFileSync(input));
    const metrics = data.kind === 'conditions' ? conditionMetrics(ratings, dataset, stageRoot)
        : rankingMetrics(ratings, { queues: dataset.queues, catalogs: dataset.provenance().catalogs, reduced });
    const byPriority = Object.fromEntries(priorities.map(priority => {
        const entries = queue.pairs.filter(pair => pair.priority === priority);
        return [priority, countStatus(entries.map(pair => ratings.get(pair.pair_id)))];
    }));
    const report = { schema_version: 1, source: 'manual_ui', kind: data.kind, reviewer_id: data.reviewer_id,
        queue_sha256: queue.fingerprint, export_sha256: digest,
        coverage: countStatus(queue.pairs.map(pair => ratings.get(pair.pair_id))),
        ...(data.kind === 'relevance' ? { by_priority: byPriority } : {}),
        ...(reduced ? { sample: reducedCoverage(reduced, ratings) } : {}), metrics };
    const output = destination ?? join(reduced ? join(stageRoot, '5.4-1d-3a-r') : unifiedDirectory, 'human-metrics');
    mkdirSync(output, { recursive: true });
    const file = join(output, `${data.kind}-${data.reviewer_id}-${digest.slice(0, 12)}.json`);
    writeFileSync(file, jsonBytes(report), { flag: 'wx' });
    console.log(file);
}
