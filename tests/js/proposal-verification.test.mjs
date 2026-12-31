import { test } from 'node:test'
import assert from 'node:assert/strict'
import { effectScope, ref } from 'vue'
import axios from 'axios'
import { useProposalVerification } from '../../resources/js/composables/useProposalVerification.js'

test('a stale image check cannot discard an edit or attach observations to another revision', async t => {
    const requests = []
    t.mock.method(axios, 'post', (url, body, { signal }) => new Promise((resolve, reject) => {
        requests.push({ signal, resolve, reject })
    }))
    const scope = effectScope()
    t.after(() => scope.stop())
    const proposal = ref({ id: 'draft', version: 1 })
    const reload = t.mock.fn()
    const editor = scope.run(() => useProposalVerification(proposal, reload))
    const item = { artwork_id: 8 }
    const first = editor.verify(item)
    editor.editing.value = true
    assert.equal(requests[0].signal.aborted, true)
    await editor.verify(item)
    assert.equal(requests.length, 1)
    editor.editing.value = false
    const second = editor.verify(item)
    requests[0].reject({ response: { status: 409 } })
    await first
    assert.equal(editor.checking.value, 8)
    assert.equal(reload.mock.callCount(), 0)
    proposal.value.version++
    requests[1].resolve({ data: { summary: 'outdated' } })
    await second
    assert.deepEqual(editor.observed.value, {})
    assert.equal(editor.checking.value, null)
    const third = editor.verify(item)
    requests[2].reject({ response: { status: 410 } })
    await third
    assert.equal(reload.mock.callCount(), 1)
    assert.equal(proposal.value, null)
})
