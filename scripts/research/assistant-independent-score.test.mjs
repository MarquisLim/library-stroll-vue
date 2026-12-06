import assert from 'node:assert/strict'
import { test } from 'node:test'
import { pairedInterval, rankingMetrics } from './assistant-independent-score.mjs'

test('precision preserves empty slots and recall is limited to the judged pool', () => {
    const result = rankingMetrics([2, 1], [1, 2, 3], { 1: 2, 2: 1, 3: 2 })
    assert.equal(result.metrics['precision@5'], 0.2)
    assert.equal(result.metrics['pooled_recall@10'], 0.5)
    assert.equal(result.metrics['hit@1'], 0)
    assert.equal(result.metrics['hit@5'], 1)
    assert.equal(result.metrics.mrr, 0.5)
    assert.ok(result.metrics['ndcg@5'] > 0 && result.metrics['ndcg@5'] < 1)
})

test('unlabeled and unsure remain distinct from irrelevance', () => {
    const result = rankingMetrics([2, 1], [1, 2, 3], { 1: 2, 2: 'unsure' })
    assert.equal(result.metrics['precision@5'], null)
    assert.equal(result.metrics['pooled_recall@20'], null)
    assert.equal(result.metrics['hit@5'], 1)
    assert.equal(result.metrics.mrr, null)
    assert.equal(result.unsure, 1)
    assert.ok(Object.values(rankingMetrics([], [1], {}).metrics).every(value => value === null))
})

test('paired confidence interval resamples the bilingual query as one cluster', () => {
    const rows = [['a-ru', 1, 0.5], ['a-en', 0.5, 0], ['b-en', 1, 0.5]]
        .flatMap(([query, d, c]) => [{ query, method: 'D', metrics: { mrr: d } }, { query, method: 'C', metrics: { mrr: c } }])
    assert.deepEqual(pairedInterval(rows, { 'a-ru': 'a', 'a-en': 'a', 'b-en': 'b' }, 'mrr', 'D', 'C'),
        { n: 3, clusters: 2, effect: 0.5, ci95: [0.5, 0.5] })
})
