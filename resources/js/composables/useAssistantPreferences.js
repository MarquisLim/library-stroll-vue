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
            ? saved : entries.find(entry => entry.recommended === true && !entry.experimental)?.id ?? null
        return [field, choice]
    }))
}

export function resolveSemanticPolicy(registry, saved) {
    return registry?.open_semantics === true && (saved == null || saved === 'open-v1')
}

export function assistantPreferencePayload(registry, stored, enabled) {
    if (!enabled) return {}
    return {
        ...Object.fromEntries(Object.entries(resolveAssistantPreferences(registry, stored)).filter(([, id]) => id !== null)),
        ...(resolveSemanticPolicy(registry, stored?.semantic_policy) ? {
            semantic_policy: stored?.semantic_policy == null && registry?.auto?.semantic_policy === 'auto-v1' ? 'auto-v1' : 'open-v1',
        } : {}),
    }
}

export function migrateAssistantPreferences(previous, legacyPolicy) {
    const settings = { ...previous }
    if (legacyPolicy === 'open-v1') settings.semantic_policy = 'open-v1'
    else if (settings.search_profile === null && settings.answer_mode === null) settings.semantic_policy = 'strict'
    else delete settings.semantic_policy
    return settings
}

export function useAssistantPreferences(registry, userId, enabled) {
    const stored = ref({})
    const value = computed(() => resolveAssistantPreferences(registry.value, stored.value))
    const oldKey = computed(() => userId.value ? `library-stroll.assistant-profiles.v1.${userId.value}` : null)
    const storageKey = computed(() => userId.value ? `library-stroll.assistant-profiles.v2.${userId.value}` : null)
    const openSemantics = computed(() => enabled.value && resolveSemanticPolicy(registry.value, stored.value.semantic_policy))
    const explicit = computed(() => stored.value)

    function restore() {
        stored.value = {}
        if (!storageKey.value) return
        try {
            const saved = localStorage.getItem(storageKey.value)
            if (saved !== null) {
                stored.value = JSON.parse(saved) ?? {}
                return
            }
        } catch {
            // Legacy settings can still be restored when local storage is unavailable.
        }
        let previous = {}
        let legacyPolicy
        try {
            previous = JSON.parse(sessionStorage.getItem(oldKey.value) ?? '{}')
        } catch {
            // A stored open policy can still be restored independently.
        }
        try {
            legacyPolicy = localStorage.getItem(`${oldKey.value}.semantic-policy`)
        } catch {
            // Browser storage can be disabled.
        }
        const migrated = migrateAssistantPreferences(previous, legacyPolicy)
        if (Object.keys(migrated).length) save(migrated)
    }

    function save(settings) {
        stored.value = settings
        if (!storageKey.value) return
        try {
            localStorage.setItem(storageKey.value, JSON.stringify(settings))
        } catch {
            // The selection stays active until the page closes.
        }
    }

    function select(field, id) {
        if (!enabled.value) return
        if (field === 'reset') {
            save({})
        } else if (field === 'baseline' && registry.value?.server_preset?.id === 'grounded-v1') {
            save({ search_profile: null, answer_mode: null, semantic_policy: 'strict' })
        } else if (field === 'semantic_policy') {
            if (id === 'auto-v1' && registry.value?.auto?.semantic_policy === id) {
                const { semantic_policy, ...rest } = stored.value
                save(rest)
            } else if (registry.value?.open_semantics === true && ['open-v1', 'strict'].includes(id)) {
                save({ ...stored.value, semantic_policy: id })
            }
        } else if (Object.hasOwn(fields, field) && (id === null || availableProfiles(registry.value, field).some(entry => entry.id === id))) {
            save({ ...stored.value, [field]: id })
        } else if (field === 'search_profile' && id === 'auto') {
            const { search_profile, semantic_policy, ...rest } = stored.value
            save(rest)
        }
    }

    onMounted(restore)
    watch(storageKey, restore, { flush: 'sync' })
    return { value, explicit, select, openSemantics,
        payload: () => assistantPreferencePayload(registry.value, stored.value, enabled.value) }
}
