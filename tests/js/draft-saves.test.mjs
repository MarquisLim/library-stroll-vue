import { test } from 'node:test'
import assert from 'node:assert/strict'
import { effectScope, ref } from 'vue'
import axios from 'axios'
import { useDraftSaves } from '../../resources/js/composables/useDraftSaves.js'

test('draft switches and out-of-order responses keep the latest edit for each ID', async t => {
    const requests = []
    t.mock.method(axios, 'patch', (url, data) => new Promise(resolve => {
        requests.push({ url, data, resolve: () => resolve({ data: { artwork: data } }) })
    }))
    const id = ref(1)
    const scope = effectScope()
    const saved = []
    const writes = scope.run(() => useDraftSaves(id, data => saved.push(data.title)))
    t.after(() => scope.stop())

    writes.schedule(1, { title: 'A' })
    const first = writes.flush(1)
    id.value = 2
    writes.schedule(2, { title: 'B' })
    const second = writes.flush(2)
    id.value = 1
    writes.schedule(1, { title: 'A2' })
    assert.deepEqual(requests.map(r => r.url), ['/studio/artworks/1', '/studio/artworks/2'])
    requests[1].resolve()
    await second
    assert.equal(writes.isDirty.value, true)
    requests[0].resolve()
    await first
    assert.equal(writes.isSaving.value, true)
    assert.equal(requests[2].data.title, 'A2')
    requests[2].resolve()
    await Promise.resolve()
    assert.deepEqual(saved, ['B', 'A2'])
    assert.equal(writes.isDirty.value, false)
})

test('retry keeps the failed payload and blocks publishing until success', async t => {
    const patch = t.mock.method(axios, 'patch', async () => { throw new Error('offline') })
    const scope = effectScope()
    const writes = scope.run(() => useDraftSaves(ref(4), () => {}))
    t.after(() => scope.stop())
    writes.schedule(4, { title: 'Draft' })
    await writes.flush(4)
    assert.equal(writes.failed.value, true)
    assert.equal(writes.isDirty.value, true)
    assert.equal(writes.payloadFor(4).title, 'Draft')
    patch.mock.mockImplementation(async (_, artwork) => ({ data: { artwork } }))
    await writes.flush(4)
    assert.equal(writes.failed.value, false)
    assert.equal(writes.isDirty.value, false)
})
