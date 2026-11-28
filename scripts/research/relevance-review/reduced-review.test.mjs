import assert from 'node:assert/strict';
import { once } from 'node:events';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { assessRanking, importRatings, rankingMetrics, reducedCoverage } from './human-metrics.mjs';
import { buildReducedSample, loadReducedReview } from './reduced-sample.mjs';
import { reviewServer } from './server.mjs';
import { loadStudy, loadUnified, sha256, stageRoot, studies } from './unified-data.mjs';

const dataset = loadUnified();
const { catalogs } = dataset.provenance();
const reduced = loadReducedReview(dataset);
const queues = { ...dataset.queues, reduced: reduced.queue };

test('the fixed draw reproduces 24 independent queries and exactly the union of all their top fives', t => {
    assert.deepEqual(buildReducedSample(dataset), reduced.sample);
    assert.equal(reduced.sample.queries.length, 24);
    assert.equal(reduced.queue.pairs.length, 257);
    assert.equal(new Set(reduced.sample.queries.map(query => query.group_id)).size, 24);
    const expected = new Set();
    for (const study of studies.filter(study => study.cohort === 'independent')) {
        const saved = loadStudy(stageRoot, study);
        const reference = catalogs.find(item => item.id === study.id);
        for (const lang of ['ru', 'en']) {
            const selected = reduced.sample.queries.filter(query => query.study === study.id && query.lang === lang);
            assert.equal(selected.length, 6);
            assert.equal(new Set(selected.map(query => query.stratum)).size, 6);
            for (const query of selected) {
                const { methods } = saved.queries.get(query.query_id);
                for (const order of Object.values(methods)) {
                    for (const id of order.slice(0, 5)) expected.add(reference.queries[query.query_id].artwork_to_pair[id]);
                }
            }
        }
    }
    assert.deepEqual(new Set(reduced.sample.pair_ids), expected);
    const temp = mkdtempSync(join(tmpdir(), 'review-draw-'));
    t.after(() => rmSync(temp, { recursive: true, force: true }));
    const manifest = join(temp, 'sample.json');
    const checksum = join(temp, 'sample.sha256');
    writeFileSync(manifest, '{}');
    writeFileSync(checksum, reduced.queue.fingerprint);
    assert.throws(() => loadReducedReview(dataset, manifest, checksum), /Reduced sample checksum differs/);
});

async function open(queues, stateDir) {
    const server = reviewServer({ queues, stateDir, testMode: true });
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const base = 'http://127.0.0.1:' + server.address().port;
    const reviewer = 'fixture-reviewer';
    const get = path => fetch(base + path);
    const read = async (path, kind) => {
        const response = await get(`/api/${path}?reviewer=${reviewer}&queue=${kind}`);
        assert.equal(response.status, 200);
        return response.json();
    };
    return { get, read, async put(queue, position, answer, advance) {
        const response = await fetch(base + '/api/session', { method: 'PUT', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ queue, reviewer_id: reviewer, position, answer, advance }) });
        assert.equal(response.status, 200);
        return response.json();
    }, close: () => new Promise((resolve, reject) => server.close(error => error ? reject(error) : resolve())) };
}

test('old progress is shared in both directions without duplicate grades or leaked rankings', async t => {
    const stateDir = mkdtempSync(join(tmpdir(), 'reduced-review-'));
    let service = await open(dataset.queues, stateDir);
    t.after(async () => {
        await service?.close();
        rmSync(stateDir, { recursive: true, force: true });
    });
    const fullPositions = reduced.queue.pairs.map(pair => queues.relevance.pairs.indexOf(pair));
    const outside = queues.relevance.pairs.findIndex(pair => !reduced.sample.pair_ids.includes(pair.pair_id));
    assert([fullPositions[0], fullPositions[2], outside].every(index => index >= 0));
    await service.put('relevance', outside, { position: fullPositions[0], value: 2 });
    await service.put('relevance', outside, { position: fullPositions[2], value: 'unsure' });
    await service.put('relevance', outside, { position: outside, value: 0 });
    const stateFile = join(stateDir, 'relevance', 'reviewer-fixture-reviewer.json');
    const before = readFileSync(stateFile);
    await service.close();
    service = await open(queues, stateDir);
    const initial = await service.read('session', 'reduced');
    assert.equal(initial.query_count, 24);
    assert.equal(initial.total, 257);
    assert.equal(initial.position, 1);
    assert.equal(initial.assessed, 1);
    assert.equal(initial.unsure, 1);
    assert.equal(initial.remaining, 255);
    assert.equal(initial.progress, null);
    assert.deepEqual(Object.keys(initial.pair).sort(), ['criterion', 'image_url', 'lang', 'text']);
    assert.deepEqual(Object.keys(initial.group).sort(), ['position', 'total']);
    assert.equal((await service.get('/reduced-sample.json')).status, 404);
    assert.equal((await service.get('/provenance.json')).status, 404);
    assert.deepEqual(readFileSync(stateFile), before);

    // The full queue tests all unique images. Also verify every reduced URL maps to its expected image.
    for (let offset = 0; offset < reduced.queue.pairs.length; offset += 12) {
        await Promise.all(reduced.queue.pairs.slice(offset, offset + 12).map(async (pair, index) => {
            const response = await service.get(`/image/${offset + index}?queue=reduced`);
            assert.equal(response.status, 200);
            assert.equal(sha256(Buffer.from(await response.arrayBuffer())), pair.image_sha256);
        }));
    }
    const next = await service.put('reduced', 2, { position: 1, value: 1 }, true);
    assert.equal(next.position, 3);
    assert.equal(next.assessed, 2);
    assert.equal((await service.read('session', 'relevance')).position, outside);
    await service.put('relevance', fullPositions[1]);
    assert.equal((await service.read('session', 'relevance')).rating, 1);
    await service.close();
    service = await open(queues, stateDir);
    assert.equal((await service.read('session', 'reduced')).position, 3);
    assert.equal((await service.read('session', 'relevance')).position, fullPositions[1]);
    const filtered = await service.read('export', 'reduced');
    const full = await service.read('export', 'relevance');
    assert.equal(filtered.queue_sha256, reduced.queue.fingerprint);
    assert.equal(full.queue_sha256, queues.relevance.fingerprint);
    assert.equal(filtered.kind, 'reduced');
    assert.equal(filtered.source, 'synthetic_test');
    assert.equal(filtered.ratings.length, 3);
    assert.equal(full.ratings.length, 4);
    assert(!Object.hasOwn(full, 'reduced_pair_id'));
    assert.deepEqual(filtered.ratings.map(row => row.pair_id), reduced.sample.pair_ids.slice(0, 3));
    assert.throws(() => importRatings(filtered, reduced.queue), /Expected a human export/);
    assert(!existsSync(join(stateDir, 'reduced')));
});

test('metrics describe only the two independent six-query-per-language groups and keep unknowns distinct', () => {
    // Exercise the importer with a local, in-memory protocol fixture.
    const rows = [1, null].map((rating, index) => ({ pair_id: reduced.sample.pair_ids[index], rating,
        status: rating === null ? 'unsure' : 'rated', reviewer_id: 'fixture', rated_at: '2026-11-28T00:00:00Z' }));
    const data = { schema_version: 2, source: 'manual_ui', kind: 'reduced', queue_sha256: reduced.queue.fingerprint,
        reviewer_id: 'fixture', ratings: rows };
    const grades = importRatings(data, reduced.queue);
    assert.equal(grades.get(rows[0].pair_id), 1);
    assert.throws(() => importRatings(data, queues.relevance), /Expected a human export/);
    assert.throws(() => importRatings({ ...data, ratings: [...rows, rows[0]] }, reduced.queue), /Unknown or repeated/);
    const coverage = reducedCoverage(reduced, grades);
    assert.equal(coverage.query_count, 24);
    assert.equal(coverage.pair_count, 257);
    assert.deepEqual(coverage.by_language, { ru: 12, en: 12 });
    assert.equal(coverage.fully_rated_queries, 0);
    assert.equal(coverage.queries.reduce((n, query) => n + query.pairs.unsure, 0), 1);
    assert.equal(coverage.queries.reduce((n, query) => n + query.pairs.unreviewed, 0), 255);
    const report = rankingMetrics(grades, { queues, catalogs, reduced });
    assert.deepEqual(Object.keys(report), ['colbert-evaluation', 'constraints-evaluation']);
    for (const study of Object.values(report)) {
        assert.equal(study.groups.all.queries, 12);
        assert.equal(study.groups.ru.queries, 6);
        assert.equal(study.groups.en.queries, 6);
        for (const mode of Object.values(study.groups.all.methods)) {
            assert.deepEqual(Object.keys(mode.coverage), ['1', '5']);
            assert.deepEqual(mode.scores.ndcg10, { mean: null, n: 0 });
            assert.deepEqual(mode.scores.recall_known_20, { mean: null, n: 0 });
            assert.equal(mode.scores.ndcg5.n, 0);
            assert.equal(mode.scores.precision5.n, 0);
            assert.equal(mode.runtime.retrieval_ms.n, 36);
        }
    }
    const constraints = report['constraints-evaluation'].groups.all.methods;
    assert.equal(constraints['e2e-G'].runtime.query_understanding.measured_calls, 12);
    assert.equal(constraints['oracle-G'].runtime.calls_per_query.query_understanding, 0);
    assert.equal(constraints['e2e-G'].runtime.colbert_ms.n, 36);
    const prefix = [1, 2, 3, 4, 5];
    const fixture = new Map([[1, 1], [2, 2], [3, 0], [4, 0], [5, 0], [6, 2]]);
    const partial = assessRanking(prefix, fixture, { maxRank: 5, poolComplete: false });
    assert.equal(partial.scores.hit5, 1);
    assert.equal(partial.scores.ndcg5, null);
    const complete = assessRanking(prefix, fixture, { maxRank: 5, poolComplete: true });
    assert(complete.scores.ndcg5 > 0);
    assert.equal(complete.scores.recall_known_5, 0.5);
    assert.equal(complete.scores.ndcg10, null);
    assert.equal(complete.scores.precision5, 0.2);
    assert.equal(complete.scores.no_full5, 0);
    assert.deepEqual(complete.top5_counts, { full: 1, partial: 1, irrelevant: 3 });
    const missed = assessRanking([2, 3], new Map([[1, 2], [2, 0], [3, 1]]), { maxRank: 5 });
    assert.equal(missed.scores.precision5, 0);
    assert.equal(missed.scores.no_full5, 1);
});
