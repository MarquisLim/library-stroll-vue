import { test } from 'node:test'
import assert from 'node:assert/strict'
import { effectScope, ref } from 'vue'
import axios from 'axios'
import { useDraftSaves } from '../../resources/js/composables/useDraftSaves.js'

function fixture(t) {
    const scope = effectScope()
    const id = ref(1)
    const saved = []
    const queue = scope.run(() => useDraftSaves(id, art => saved.push(art)))
    t.after(() => scope.stop())
    return { queue, id, saved }
}

test('one POST for a double click, with independent controls for draft B', async t => {
    const { queue, id } = fixture(t)
    let finish
    const post = t.mock.method(axios, 'post', () => new Promise(resolve => { finish = resolve }))
    const first = queue.publish(1)
    await queue.publish(1)
    assert.equal(post.mock.calls.length, 1)
    id.value = 2
    assert.equal(queue.publishing.value, false)
    finish({ data: {} })
    assert.equal(await first, true)
    assert.equal(id.value, 2)
})

test('publication closes the queue and late edits cannot put the artwork back', async t => {
    const { queue, saved } = fixture(t)
    let finish
    t.mock.method(axios, 'post', () => new Promise(resolve => { finish = resolve }))
    const patch = t.mock.method(axios, 'patch', async () => ({ data: { artwork: { id: 1, is_published: true } } }))
    const publishing = queue.publish(1)
    queue.schedule(1, { title: 'late event' })
    finish({ data: {} })
    await publishing
    await queue.flush(1)
    assert.equal(patch.mock.calls.length, 0)
    assert.deepEqual(saved, [])
    assert.equal(queue.isDirty.value, false)
})

test('failed publication is retryable and an old PATCH cannot revive a closed draft', async t => {
    const { queue, saved } = fixture(t)
    const post = t.mock.method(axios, 'post', async () => { throw Error('offline') })
    await assert.rejects(queue.publish(1))
    assert.equal(queue.publishing.value, false)
    post.mock.mockImplementation(async () => ({ data: {} }))
    let finish
    t.mock.method(axios, 'patch', () => new Promise(resolve => { finish = resolve }))
    queue.schedule(1, { title: 'first' })
    const write = queue.flush(1)
    assert.equal(await queue.publish(1), false)
    queue.discard(1)
    finish({ data: { artwork: { id: 1, is_published: true } } })
    await write
    assert.deepEqual(saved, [])
    assert.equal(await queue.publish(2), true)
})
