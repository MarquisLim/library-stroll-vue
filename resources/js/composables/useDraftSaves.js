import { computed, onScopeDispose, reactive } from 'vue'
import axios from 'axios'

export function useDraftSaves(selectedId, onSaved) {
    const states = reactive(new Map())
    const current = computed(() => states.get(selectedId.value))

    function schedule(id, payload) {
        if (!states.has(id)) states.set(id, { version: 0, saving: false, failed: false })
        const state = states.get(id)
        state.payload = payload
        state.version++
        state.failed = false
        clearTimeout(state.timer)
        state.timer = setTimeout(() => flush(id), 2000)
    }

    // Serialize writes per draft. A late response may acknowledge only its own version.
    async function flush(id) {
        const state = states.get(id)
        if (!state || state.saving) return
        clearTimeout(state.timer)
        const version = state.version
        state.failed = false
        state.saving = true
        try {
            const { data } = await axios.patch('/studio/artworks/' + id, state.payload)
            if (states.get(id) === state && state.version === version) {
                onSaved(data.artwork)
                states.delete(id)
            }
        } catch {
            state.failed = true
        } finally {
            state.saving = false
            if (state.version !== version) flush(id)
        }
    }

    function discard(id) {
        clearTimeout(states.get(id)?.timer)
        states.delete(id)
    }
    onScopeDispose(() => {
        for (const id of states.keys()) flush(id)
    })
    return {
        schedule, flush, discard,
        isSaving: computed(() => !!current.value?.saving),
        isDirty: computed(() => !!current.value),
        failed: computed(() => !!current.value?.failed),
        payloadFor: id => states.get(id)?.payload,
    }
}
