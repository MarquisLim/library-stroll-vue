import { computed, onScopeDispose, reactive } from 'vue'
import axios from 'axios'

export function useDraftSaves(selectedId, onSaved, versionFor = () => undefined) {
    const states = reactive(new Map())
    const sending = reactive(new Set())
    const closed = new Set()
    const current = computed(() => states.get(selectedId.value))

    function schedule(id, payload) {
        if (sending.has(id) || closed.has(id)) return
        if (!states.has(id)) states.set(id, { version: 0, saving: false, failed: false })
        const state = states.get(id)
        state.payload = payload
        state.baseVersion ??= versionFor(id)
        state.version++
        state.failed = false
        state.error = ''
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
            const { data } = await axios.patch('/studio/artworks/' + id, {
                ...state.payload, draft_only: true, draft_version: state.baseVersion,
            })
            if (states.get(id) !== state) return
            if (data.artwork.is_published) {
                state.failed = true
                state.error = 'Работа уже опубликована. Скопируйте правки перед обновлением страницы.'
                return
            }
            // A newer local edit is based on this acknowledgement even if its UI is already ahead.
            state.baseVersion = data.artwork.draft_version
            if (state.version === version) {
                onSaved(data.artwork)
                states.delete(id)
            }
        } catch (error) {
            state.failed = true
            state.error = error.response?.status === 409
                ? error.response.data.message
                : 'Не удалось сохранить правки. Текст остался в редакторе.'
        } finally {
            state.saving = false
            if (state.version !== version) flush(id)
        }
    }

    async function publish(id) {
        if (!id || states.has(id) || sending.has(id) || closed.has(id)) return false
        sending.add(id)
        try {
            await axios.post('/studio/publish/' + id, { draft_version: versionFor(id) })
            discard(id)
            return true
        } finally {
            sending.delete(id)
        }
    }

    function discard(id) {
        closed.add(id)
        clearTimeout(states.get(id)?.timer)
        states.delete(id)
    }
    function flushAll() {
        return Promise.all([...states.keys()].map(flush))
    }
    onScopeDispose(() => {
        for (const state of states.values()) clearTimeout(state.timer)
    })
    return {
        schedule, flush, flushAll, discard, publish,
        busy: id => sending.has(id) || closed.has(id),
        publishing: computed(() => sending.has(selectedId.value)),
        pending: computed(() => !!(states.size || sending.size)),
        error: computed(() => current.value?.error || ''),
        isSaving: computed(() => !!current.value?.saving),
        isDirty: computed(() => !!current.value),
        failed: computed(() => !!current.value?.failed),
        payloadFor: id => states.get(id)?.payload,
    }
}
