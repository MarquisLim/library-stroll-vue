import assert from 'node:assert/strict'
import { test } from 'node:test'
import { collectionSeed, assistantCardGroups, assistantQuickActions, executionView, visibleAssistantDiagnostics } from '../../resources/js/composables/assistantPresentation.js'
import { assistantError, ragReply } from '../../resources/js/composables/assistantReplies.js'
import { createRenderer, ref } from 'vue'
import { useAssistantPreferences, assistantPreferencePayload, availableProfiles, migrateAssistantPreferences, resolveAssistantPreferences } from '../../resources/js/composables/useAssistantPreferences.js'

const registry = {
    search_profiles: [
        { id: 'intelligent', available: true, recommended: true },
        { id: 'lexical', available: true },
        { id: 'dense', available: false },
    ],
    answer_modes: [{ id: 'deterministic', recommended: true, available: true }, { id: 'planned', available: false }],
}

test('keeps appended media and background edits out of excluded collection terms', () => {
    assert.deepEqual(Object.fromEntries(collectionSeed('Два человека без очков, фотографии', 'ru')),
        { topic: 'Два человека', required: 'фотографии', excluded: 'очков', lang: 'ru' })
    assert.deepEqual(Object.fromEntries(collectionSeed('Lakes without people, boats, on a blue background', 'en')),
        { topic: 'Lakes', required: 'on a blue background', excluded: 'people, boats', lang: 'en' })
})

test('restores only the current account preferences and respects revoked server capabilities', () => {
    const memory = new Map()
    const previous = Object.getOwnPropertyDescriptor(globalThis, 'localStorage')
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: {
        getItem: key => memory.get(key) ?? null,
        setItem: (key, value) => memory.set(key, value),
    } })
    const user = ref(101)
    const enabled = ref(true)
    const capabilities = ref(structuredClone(registry))
    let preferences
    const renderer = createRenderer({ createComment: () => ({}), insert() {}, remove() {} })
    const app = renderer.createApp({ setup() {
        preferences = useAssistantPreferences(capabilities, user, enabled)
        return () => null
    } })
    try {
        app.mount({})
        preferences.select('search_profile', 'lexical')
        user.value = 102
        assert.equal(preferences.payload().search_profile, 'intelligent')
        user.value = 101
        assert.equal(preferences.payload().search_profile, 'lexical')
        capabilities.value.search_profiles[1].available = false
        assert.equal(preferences.payload().search_profile, 'intelligent')
        enabled.value = false
        assert.deepEqual(preferences.payload(), {})
    } finally {
        app.unmount()
        if (previous) Object.defineProperty(globalThis, 'localStorage', previous)
        else delete globalThis.localStorage
    }
})

test('keeps the effective refinement query and distinguishes unavailable parsing', () => {
    const refinement = ragReply({ status: 'insufficient_evidence', applied_query: 'птица, фиолетовый фон' })
    assert.equal(refinement.appliedQuery, 'птица, фиолетовый фон')
    assert.match(ragReply({ status: 'query_processing_unavailable' }).message, /временно недоступен/)
    assert.match(ragReply({ status: 'query_processing_failed' }).message, /надёжно разобрать/)
})

test('lists server-enabled profiles and restores valid session choices', () => {
    assert.deepEqual(availableProfiles(registry, 'search_profile').map(row => row.id), ['intelligent', 'lexical'])
    assert.deepEqual(resolveAssistantPreferences(registry), { search_profile: 'intelligent', answer_mode: 'deterministic' })
    assert.deepEqual(resolveAssistantPreferences(registry, { search_profile: 'lexical', answer_mode: 'planned' }),
        { search_profile: 'lexical', answer_mode: 'deterministic' })
    assert.equal(resolveAssistantPreferences({ search_profiles: [{ id: 'dense', available: false, recommended: true }] }).search_profile, null)
})

test('the server-default selection omits each reset field and stateless search gets no profiles', () => {
    assert.deepEqual(assistantPreferencePayload(registry, { search_profile: null, answer_mode: 'deterministic' }, true),
        { answer_mode: 'deterministic' })
    assert.deepEqual(assistantPreferencePayload(registry, { search_profile: null, answer_mode: null }, true), {})
    assert.deepEqual(assistantPreferencePayload(registry, { search_profile: 'lexical' }, false), {})
})

test('Auto uses the available open policy, while baseline omits it', () => {
    const server = { ...registry, open_semantics: true }
    const saved = { semantic_policy: 'open-v1' }
    assert.deepEqual(assistantPreferencePayload(server, {}, true), {
        search_profile: 'intelligent', answer_mode: 'deterministic', semantic_policy: 'open-v1',
    })
    assert.deepEqual(assistantPreferencePayload(server, {
        search_profile: null, answer_mode: null, semantic_policy: 'strict',
    }, true), {})
    assert.equal(assistantPreferencePayload(server, { search_profile: 'lexical' }, true).semantic_policy, 'open-v1')
    assert.equal(assistantPreferencePayload(server, saved, true).semantic_policy, 'open-v1')
    assert.equal(assistantPreferencePayload(registry, saved, true).semantic_policy, undefined)
    assert.equal(assistantPreferencePayload(server, { semantic_policy: 'unknown' }, true).semantic_policy, undefined)
    assert.deepEqual(assistantPreferencePayload(server, saved, false), {})
    const unified = { ...server, auto: { semantic_policy: 'auto-v1', version: '1' } }
    assert.equal(assistantPreferencePayload(unified, {}, true).semantic_policy, 'auto-v1')
    assert.equal(assistantPreferencePayload(unified, saved, true).semantic_policy, 'open-v1')
})

test('restores a conversation reply and only links documented project sources', () => {
    const title = 'What is RRF?'
    const url = 'https://github.com/MarquisLim/library-stroll-vue/blob/docker/docs/ru/ai-stage-05-04-retrieval-fusion.md'
    const response = ragReply({ result_status: 'informational', conversation_answer: {
        text: 'Uses reciprocal ranks.', origin: 'documentation', sources: [{ title, url }, { title, url: 'javascript:alert(1)' }],
    } }, true)
    assert.equal(response.message, 'Uses reciprocal ranks.')
    assert.deepEqual(response.conversationAnswer.sources, [{ title, url }])
})

test('migrates separate legacy open policy and preserves explicit server defaults', () => {
    assert.deepEqual(migrateAssistantPreferences({ search_profile: 'lexical' }, 'open-v1'), {
        search_profile: 'lexical', semantic_policy: 'open-v1',
    })
    assert.deepEqual(migrateAssistantPreferences({ search_profile: null, answer_mode: null }, null), {
        search_profile: null, answer_mode: null, semantic_policy: 'strict',
    })
    assert.deepEqual(migrateAssistantPreferences({}, null), {})
})

test('groups confirmed, possible and unverified sources on live and restored turns', () => {
    const sources = ['confirmed', 'possible', 'unverified'].map((match_group, index) => {
        const id = index + 1
        return { source_ref: `s${id}`, artwork_id: id, title: 'Card', url: `/artworks/${id}`, position: id, match_group }
    })
    const live = assistantCardGroups(ragReply({ status: 'ok', sources }), 'en')
    const saved = assistantCardGroups(ragReply({ result_status: 'ok', source_status: 'partial', sources }, true), 'en')
    assert.deepEqual(live, saved)
    assert.deepEqual(live.map(group => [group.id, group.cards[0].number]), [['confirmed', 1], ['possible', 2], ['unverified', 3]])
    const fallback = ragReply({ status: 'search_fallback', sources: [sources[2]],
        execution: { schema_version: 1, action: 'new_search', search: { fallbacks: ['adaptive_unverified'] } } })
    assert.equal(assistantQuickActions(fallback, 'en', true)[0].id, 'continue')
    assert.equal(assistantCardGroups(fallback, 'en')[0].id, 'unverified')
})

test('execution uses actual methods and turn metrics without borrowing teaching values', () => {
    const view = executionView({
        schema_version: 1, server_preset: { id: 'grounded-v1' }, action: 'continue_search', ms: 0,
        search: { requested_profile: 'intelligent', effective_profile: 'hybrid', changed_from: 'lexical',
            fusion: [{ stage: 'base', method: 'rrf', k: 47 }], qualification: { evaluated: 8, unconfirmed_conditions: 16 },
            branches: [{ id: 'attribute', status: 'unavailable' }], fallbacks: ['attribute_budget', '/internal/debug'] },
        answer: { requested_mode: 'planned', effective_mode: 'deterministic', llm_calls: null, fallback: 'answer_planner_unavailable' },
    }, { ...registry, teaching: { rrf: { k: 60 } } }, 'en')
    assert.equal(view.searchName, 'Hybrid')
    assert.equal(view.answerName, 'Fast')
    assert.match(view.change, /Text → Intelligent/)
    assert.deepEqual(view.fallback, ['Some works could not be checked in time. Base results may not match all conditions.',
        'The planner was unavailable. Fast mode produced the answer.'])
    assert.deepEqual(Object.fromEntries(view.details), { 'Server preset': 'grounded-v1', 'Turn action': 'Continue search', 'Processing time': '0 ms' })
    assert.equal(Object.fromEntries(view.searchDetails)['Rank fusion'], 'Hybrid RRF (k = 47)')
    assert.equal(Object.fromEntries(view.searchDetails)['Unconfirmed condition checks'], '16')
    assert.equal(Object.fromEntries(view.searchDetails).Admitted, undefined)
    assert.equal(Object.fromEntries(view.answerDetails)['Model calls for planning'], 'Count unconfirmed')
    assert.equal(Object.fromEntries(view.answerDetails)['Planning requests'], undefined)
})

test('informational and old turns avoid invented search stages and adaptive runs can be deterministic', () => {
    const old = ragReply({ result_status: 'ok', source_status: 'none' }, true)
    assert.equal(executionView(old.execution, registry, 'ru'), null)
    const view = executionView({
        schema_version: 1, action: 'informational',
        search: { requested_profile: null, effective_profile: null, branches: [] },
        answer: { requested_mode: 'adaptive', effective_mode: 'deterministic', llm_calls: 0 },
    }, registry, 'ru')
    assert.equal(view.noSearch, true)
    assert.deepEqual(view.searchDetails, [])
    assert.deepEqual(view.fallback, [])
    assert.ok(view.plannerTransition)
    assert.equal(Object.fromEntries(view.answerDetails)['Вызовы модели для планирования'], '0')
    const sparse = executionView({ schema_version: 1 }, registry, 'en')
    assert.equal(sparse.noSearch, false)
    assert.deepEqual(sparse.searchDetails, [])
})

test('context actions target available cards with their original positions', () => {
    const reply = { status: 'ok', sourceStatus: 'partial', execution: { action: 'continue_search' },
        results: [
            { number: 3, artwork_id: 7, title: 'Bird', url: '/artworks/7' },
            { number: 4, artwork_id: 8, title: null, url: '/artworks/8' },
        ] }
    const actions = assistantQuickActions(reply, 'ru', true)
    assert.deepEqual(actions.map(action => action.id), ['continue', 'describe', 'compare', 'refine'])
    assert.equal(actions[2].query, 'Сравни работы #3 и #4')
    assert.deepEqual(assistantQuickActions({ ...reply, results: reply.results.slice(0, 1) }, 'en', true).map(action => action.id),
        ['continue', 'describe', 'refine'])
    assert.deepEqual(assistantQuickActions({ ...reply, sourceStatus: 'unavailable' }, 'ru', true), [])
    assert.deepEqual(assistantQuickActions(reply, 'ru', false), [])
    assert.deepEqual(assistantQuickActions({ ...reply, execution: { action: 'describe_previous' } }, 'ru', true).map(action => action.id), ['describe', 'compare'])
})

test('detailed diagnostics require an enabled view and a diagnostic payload', () => {
    const diagnostics = { candidates: [{ artwork_id: 17, dense_score: 0.81 }] }
    assert.equal(visibleAssistantDiagnostics({ diagnostics }, false), null)
    assert.equal(visibleAssistantDiagnostics({ execution: { schema_version: 1 } }, true), null)
    assert.equal(visibleAssistantDiagnostics({ diagnostics }, true), diagnostics)
})

test('deduplicates grounded citations and preserves notices plus the legacy fragment', () => {
    const fragment = { source_ref: 's1', fact_ref: 'f3', text: 'Bird by the river', match: 'supported' }
    const claim = { text: 'A bird by water.', sources: ['s1', 's1'] }
    const reply = ragReply({
        status: 'ok', context_notice: 'details_limited',
        sources: [{ source_ref: 's1', artwork_id: 1, title: 'Bird', url: '/artworks/1' }],
        answer: [fragment, fragment],
        natural_answer: { version: 'grounded-v1', locale: 'en', intro: 'One image.', claims: [claim, claim], limitation: 'Limited evidence.' },
    }, false, 'Find birds')
    assert.equal(reply.fragments.length, 1)
    assert.equal(reply.naturalAnswer.claims.length, 1)
    assert.equal(reply.naturalAnswer.claims[0].sources.length, 1)
    assert.match(reply.contextNotice, /metadata/)
    assert.equal(reply.naturalAnswer.limitation, 'Limited evidence.')
    assert.doesNotMatch(assistantError({ response: { status: 422, data: { errors: { 'payload.answer_mode': ['secret-data'] } } } }), /secret-data/)
})

test('visual order drives actions, while chosen source numbers survive partial history', () => {
    for (const lang of ['ru','en']) {
        const reply = { status:'ok', sourceStatus:'partial', execution:{ action:'continue_search' },
            results:['possible','unverified','confirmed'].map((matchGroup,i)=>({
                number:i+1, artwork_id:i+11, url:'/artworks/'+(i+11), title:'Image', matchGroup,
            })) }
        const actions = selection => assistantQuickActions(reply, lang, true, selection)
        assert.deepEqual(assistantCardGroups(reply,lang).flatMap(g=>g.cards.map(c=>c.number)),[3,1,2])
        assert.match(actions()[1].query,/#3$/)
        assert.match(actions()[2].query,/#3 .*#1$/)
        assert.match(actions([2,3])[2].query,/#2 .*#3$/)
        reply.results.pop()
        assert.equal(actions([2,3]).some(a=>a.id==='compare'),false)
        reply.results.pop()
        assert.equal(actions().some(a=>a.id==='compare'),false)
    }
})
