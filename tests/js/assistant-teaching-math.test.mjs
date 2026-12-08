import assert from 'node:assert/strict'
import { test } from 'node:test'
import { qualificationExample, reserveExample, teachingScores } from '../../resources/js/composables/assistantTeachingMath.js'

test('reserve protects six positions, skips duplicates, and fills the window', () => {
    assert.deepEqual(reserveExample([1,2,3,4,5,6,7,8,9,10], [1,11,11,12], 4),
        [1,2,3,4,5,6,11,12,7,8])
})

test('Strict only confirms all supported conditions', () => {
    assert.equal(qualificationExample(['supported', 'unknown']), 'unverified')
    assert.equal(qualificationExample(['supported', 'contradicted']), 'contradicted')
    assert.equal(qualificationExample(['supported', 'supported']), 'confirmed')
})

test('teaching metrics use fixed cutoffs, known misses, and the independent ideal ordering', () => {
    const scores = teachingScores([0,3,1,3,0,3], 3, [1 / 3, 0])
    assert.equal(scores.precision, 1 / 3)
    assert.equal(scores.recall, 1 / 3)
    assert.equal(scores.mrr, (1 / 2 + 1 / 3) / 3)
    assert.equal(scores.ndcg, (3 / Math.log2(3) + 1 / 2) / (3 + 3 / Math.log2(3) + 3 / 2))
    assert.deepEqual(teachingScores([0,0], 2, []), { precision: 0, recall: null, mrr: 0, ndcg: null })
})
