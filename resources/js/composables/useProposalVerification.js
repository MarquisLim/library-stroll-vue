import { onScopeDispose, ref, watch } from 'vue'
import axios from 'axios'

export function useProposalVerification(proposal, reload) {
    const checking = ref(null)
    const observed = ref({})
    const editing = ref(false)
    let active

    function cancelVision() {
        active?.abort()
        active = null
        checking.value = null
    }

    // A late conflict must not unmount an editor with unsaved changes.
    watch(editing, pending => { if (pending) cancelVision() }, { flush: 'sync' })
    watch(() => [proposal.value?.id, proposal.value?.version], () => {
        cancelVision()
        observed.value = {}
    }, { flush: 'sync' })
    onScopeDispose(cancelVision)

    async function verify(item) {
        if (editing.value || !proposal.value) return
        cancelVision()
        const request = new AbortController()
        const { id, version } = proposal.value
        const artwork = item.artwork_id
        active = request
        checking.value = artwork
        delete observed.value[artwork]
        try {
            const { data } = await axios.post('/assistant/collections/' + id + '/verify',
                { artwork, version }, { signal: request.signal })
            if (active === request) observed.value[artwork] = data
        } catch (error) {
            if (active !== request) return
            if ([404, 409, 410].includes(error.response?.status)) {
                proposal.value = null
                await reload()
            } else {
                observed.value[artwork] = { error: true }
            }
        } finally {
            if (active === request) {
                active = null
                checking.value = null
            }
        }
    }

    return { checking, observed, editing, cancelVision, verify }
}
