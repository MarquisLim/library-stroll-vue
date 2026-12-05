import { computed, onMounted, ref, watch } from 'vue'

const fields = { search_profile: 'search_profiles', answer_mode: 'answer_modes' }

export function availableProfiles(registry, field) {
    const entries = registry?.[fields[field]]
    return Array.isArray(entries) ? entries.filter(item => item?.available === true && typeof item.id === 'string') : []
}

export function resolveAssistantPreferences(registry, stored = {}) {
    return Object.fromEntries(Object.keys(fields).map(field => {
        const entries = availableProfiles(registry, field)
        const saved = stored?.[field]
        const choice = saved === null || entries.some(entry => entry.id === saved)
            ? saved : entries.find(entry => entry.recommended === true)?.id ?? null
        return [field, choice]
    }))
}

export function assistantPreferencePayload(registry, stored, enabled) {
    if (!enabled) return {}
    return Object.fromEntries(Object.entries(resolveAssistantPreferences(registry, stored)).filter(([, id]) => id !== null))
}

export function useAssistantPreferences(registry, userId, enabled) {
    const stored = ref({})
    const value = computed(() => resolveAssistantPreferences(registry.value, stored.value))
    const storageKey = computed(() => userId.value ? `library-stroll.assistant-profiles.v1.${userId.value}` : null)

    function restore() {
        stored.value = {}
        if (!storageKey.value) return
        try {
            stored.value = JSON.parse(sessionStorage.getItem(storageKey.value) ?? '{}') ?? {}
        } catch {
            // A private browser session or malformed storage still allows server defaults.
        }
    }

    function select(field, id) {
        if (!enabled.value || !Object.hasOwn(fields, field)
            || (id !== null && !availableProfiles(registry.value, field).some(entry => entry.id === id))) return
        stored.value = { ...stored.value, [field]: id }
        if (!storageKey.value) return
        try {
            sessionStorage.setItem(storageKey.value, JSON.stringify(stored.value))
        } catch {
            // The selection remains active in this page.
        }
    }

    onMounted(restore)
    watch(storageKey, restore, { flush: 'sync' })
    return { value, select, payload: () => assistantPreferencePayload(registry.value, stored.value, enabled.value) }
}
