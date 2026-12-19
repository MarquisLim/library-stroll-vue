<script setup>
import RecommendationReason from '../RecommendationReason.vue'
import { ArrowPathIcon, ArrowDownIcon, AdjustmentsHorizontalIcon, DocumentTextIcon, RectangleGroupIcon,
    MagnifyingGlassIcon, FolderPlusIcon, SparklesIcon } from '@heroicons/vue/24/outline'
import { computed, nextTick, ref, watch } from 'vue'
import AssistantEvidence from './AssistantEvidence.vue'
import AssistantArtworkCard from './AssistantArtworkCard.vue'
import AssistantExecution from './AssistantExecution.vue'
import AssistantSearchTrace from './AssistantSearchTrace.vue'
import { orderedAssistantCards, collectionSeed, assistantCardGroups, assistantQuickActions, visibleAssistantDiagnostics } from '../../composables/assistantPresentation.js'

const { reply, registry, locale, turnId, actionsEnabled, similarEnabled, pending, debug, query } = defineProps({
    reply: { type: Object, required: true }, registry: Object, locale: String, turnId: [String, Number],
    pending: Boolean, debug: Boolean, actionsEnabled: Boolean, similarEnabled: Boolean, query: String,
})
const emit = defineEmits(['retry', 'draft', 'unavailable'])

const plural = new Intl.PluralRules('ru')
const language = computed(() => reply.naturalAnswer?.locale ?? reply.locale ?? locale ?? 'ru')
const en = computed(() => language.value === 'en')
const chosen = ref([])
const compare = ref(false)
const comparisonPanel = ref()
const compared = computed(() => orderedAssistantCards(reply, language.value, chosen.value).slice(0,2))
const actions = computed(() => assistantQuickActions(reply, language.value, actionsEnabled && !pending, chosen.value))
watch(() => reply, () => { chosen.value = []; compare.value = false })
watch(chosen, () => { compare.value = false })
function inspectPair() {
    if (compared.value.length !== 2) return
    compare.value = true
    nextTick(() => comparisonPanel.value?.$el.scrollIntoView({block:'center'}))
}
function unavailable() {
    chosen.value = []
    compare.value = false
    emit('unavailable')
}
const incomplete = computed(() => reply.execution?.search?.fallbacks?.find(code =>
    ['attribute_budget', 'attribute_unavailable', 'attribute_query_unsupported'].includes(code)))
const refineHint = ref(false)
const canPrepareCollection = computed(() => actionsEnabled && !pending && reply.results?.length
    && ['new_search', 'refine_search', 'continue_search'].includes(reply.execution?.action))
function draftAction(action) {
    if (action.id === 'compare') return inspectPair()
    refineHint.value = action.id === 'refine'
    emit('draft', action.query)
}
function draftSimilar(number) {
    emit('draft', en.value ? `Find metadata matches for image #${number}` : `Найди похожие по метаданным на работу #${number}`)
}
function prepareCollection() {
    location.assign('/assistant/collections#' + collectionSeed(reply.appliedQuery || query || '', language.value))
}
const trace = computed(() => visibleAssistantDiagnostics(reply, debug))
const actionIcons = { continue: ArrowDownIcon, refine: AdjustmentsHorizontalIcon, describe: DocumentTextIcon, compare: RectangleGroupIcon }
const groupNotes = computed(() => ({
    confirmed: en.value ? 'The available evidence supports the required conditions.' : 'Доступные сведения подтверждают обязательные условия.',
    possible: en.value ? 'Some required details still need verification.' : 'Подтверждена только часть обязательных условий.',
    unverified: en.value ? 'These works are suggestions based on similarity.' : 'Подборка по сходству поисковых метаданных.',
    fallback: en.value ? 'These works are search candidates.' : 'Показаны кандидаты поисковой выдачи.',
}))
const evidence = computed(() => {
    const grouped = new Map()
    for (const item of reply.fragments ?? []) {
        const number = item.source.number
        const group = grouped.get(number) ?? { excerpts: [], match: null }
        if (!group.excerpts.includes(item.text)) group.excerpts.push(item.text)
        if (item.match === 'supported' || (item.match === 'partial' && !group.match)) group.match = item.match
        grouped.set(number, group)
    }
    return grouped
})
const sourceId = number => `assistant-source-${turnId}-${number}`
function focusSource(number) {
    document.getElementById(sourceId(number))?.focus()
}
const cardGroups = computed(() => assistantCardGroups(reply, language.value))
const noun = { one: 'работа', few: 'работы', many: 'работ', other: 'работ' }
const summary = computed(() => {
    if (incomplete.value && !reply.results?.length) return en.value
        ? 'No verified results in the checked portion.' : 'В проверенной части выдачи нет подтверждённых результатов.'
    if (reply.naturalAnswer) return reply.naturalAnswer.intro
    if (reply.message && ['ok', 'no_results', 'insufficient_evidence', 'search_fallback'].includes(reply.status)) return reply.message
    switch (reply.status) {
        case 'success': {
            const count = reply.results.length
            return `${plural.select(count) === 'one' ? 'Найдена' : 'Найдено'} ${count} ${noun[plural.select(count)]} по вашему запросу.`
        }
        case 'pending': return en.value ? 'Preparing the reply…' : 'Готовим ответ…'
        case 'no_results': return 'Поиск не вернул доступных изображений. Попробуйте переформулировать запрос.'
        case 'empty': return 'Подходящих работ не найдено. Попробуйте другие слова или более общий запрос.'
        case 'search_fallback': return reply.sourceStatus === 'none'
            ? 'Этот ход завершился поиском. Карточки поисковой выдачи в истории не сохраняются.'
            : 'Не удалось подготовить ответ со ссылками. Показаны результаты поиска без проверки соответствия.'
        case 'insufficient_evidence': return 'Сведений о найденных работах недостаточно для ответа. Попробуйте уточнить визуальную деталь.'
        case 'ok': return reply.fragments.length ? '' : (en.value ? 'Verified excerpts are unavailable.' : 'Подтверждённых фрагментов сейчас нет.')
        case 'cancelled': return 'Ожидание отменено.'
        default: return reply.message
    }
})
</script>

<template>
    <div class="flex min-w-0 items-start gap-3 sm:gap-4">
        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary sm:h-10 sm:w-10" aria-hidden="true">
            <SparklesIcon class="h-4 w-4 sm:h-5 sm:w-5" />
        </span>
        <div class="min-w-0 flex-1 pt-1 sm:pt-2" :lang="language">
            <div v-if="summary" role="status" class="flex items-center gap-2 text-sm font-semibold leading-relaxed sm:text-base">
                <span v-if="reply.status === 'pending'" class="loading loading-spinner loading-xs shrink-0 text-primary" aria-hidden="true"></span>
                <p class="min-w-0 whitespace-pre-line [overflow-wrap:anywhere]" :class="{ 'font-normal': reply.conversationAnswer }">{{ summary }}</p>
            </div>
            <div v-if="incomplete" role="status" class="my-3 rounded-xl bg-warning/10 p-3 text-sm">
                {{ incomplete === 'attribute_budget'
                    ? (en ? 'The time limit interrupted the visual check.' : 'Проверка визуальных условий прервана по лимиту времени.')
                    : incomplete === 'attribute_unavailable'
                        ? (en ? 'The attribute service is unavailable.' : 'Сервис проверки признаков недоступен.')
                        : (en ? 'Some conditions could not be interpreted.' : 'Не все условия удалось разобрать.') }}
                {{ en ? 'The results may be incomplete.' : 'Выдача может быть неполной.' }}
                <button v-if="query" class="btn btn-sm mt-1" type="button" :disabled="pending"
                    @click="emit('draft', reply.appliedQuery || query)">{{ en ? 'Prepare retry' : 'Подготовить повтор' }}</button>
            </div>
            <div v-if="reply.conversationAnswer?.origin === 'model'" class="mt-1 text-xs text-base-content/65">
                {{ en ? 'General knowledge · model answer' : 'Общие знания · ответ модели' }}
            </div>
            <p v-for="source in reply.conversationAnswer?.sources ?? []" :key="source.url" class="mt-1 text-sm">
                <a :href="source.url" class="link link-primary inline-flex min-h-11 items-center" target="_blank" rel="noopener noreferrer">
                    {{ source.title }}
                </a>
            </p>
            <p v-if="reply.appliedQuery" class="mt-2 text-sm text-base-content/80 [overflow-wrap:anywhere]">
                {{ en ? 'Searched with the updated conditions' : 'Поиск с уточнёнными условиями' }} · {{ reply.appliedQuery }}
                <span class="block">{{ en ? 'Start a new chat for an independent search.' : 'Для отдельного поиска начните новый чат.' }}</span>
            </p>
            <p v-if="reply.sourceStatus === 'partial' || reply.sourceStatus === 'unavailable'" class="my-2 rounded-lg border border-base-300 bg-base-100 px-2.5 py-2 text-xs font-semibold">
                {{ reply.sourceStatus === 'partial'
                    ? (en ? 'Some earlier sources are no longer available.' : 'Часть прежних источников больше недоступна.')
                    : (en ? 'Earlier sources can no longer be verified.' : 'Прежние источники больше нельзя подтвердить.') }}
            </p>
            <div v-if="reply.naturalAnswer" class="mt-2 space-y-2 text-sm leading-relaxed sm:text-base" :lang="reply.naturalAnswer.locale">
                <p v-for="(claim, index) in reply.naturalAnswer.claims" :key="index" class="[overflow-wrap:anywhere]">
                    {{ claim.text }}
                    <a v-for="source in claim.sources" :key="source.number" :href="`#${sourceId(source.number)}`"
                       :aria-label="`${en ? 'Go to source' : 'К источнику'} ${source.number}`"
                       class="ml-1 inline-flex min-h-6 items-center rounded-md bg-primary/10 px-1.5 align-baseline text-xs font-bold text-primary hover:bg-primary/20"
                       @click.prevent="focusSource(source.number)">
                        [{{ source.number }}]
                    </a>
                </p>
                <p v-if="reply.naturalAnswer.limitation" class="border-l-2 border-base-300 pl-3 text-sm text-base-content/80">{{ reply.naturalAnswer.limitation }}</p>
                <p v-if="reply.contextNotice && reply.contextNotice !== summary && reply.contextNotice !== reply.naturalAnswer.limitation"
                   class="text-sm text-base-content/80">{{ reply.contextNotice }}</p>
            </div>
            <ul v-else-if="reply.fragments?.length" class="mt-2 space-y-2.5 text-sm leading-relaxed sm:text-base"
                :aria-label="en ? 'Verified excerpts' : 'Подтверждённые фрагменты'">
                <li v-for="(fragment, index) in reply.fragments" :key="index" class="whitespace-pre-wrap [overflow-wrap:anywhere]">
                    {{ fragment.text }}
                    <a :href="`#${sourceId(fragment.source.number)}`" :aria-label="`${en ? 'Go to source' : 'К источнику'} ${fragment.source.number}`"
                       class="ml-1 inline-flex min-h-6 items-center rounded-md bg-primary/10 px-1.5 align-baseline text-xs font-bold text-primary hover:bg-primary/20"
                       @click.prevent="focusSource(fragment.source.number)">
                        [{{ fragment.source.number }}]
                    </a>
                </li>
            </ul>
            <div v-for="group in cardGroups" :key="group.id" class="mt-4 border-t border-base-300/70 pt-4">
                <h3 v-if="group.heading" class="text-sm font-semibold">{{ group.heading }}</h3>
                <p v-if="groupNotes[group.id]" class="mb-2 mt-1 text-xs text-base-content/75">{{ groupNotes[group.id] }}</p>
                <ul class="grid gap-3 sm:grid-cols-2" :class="{ 'xl:grid-cols-3': group.cards[0].number }" :aria-label="group.heading ?? (en ? 'Works' : 'Найденные работы')">
                    <li v-for="artwork in group.cards" :id="artwork.number ? sourceId(artwork.number) : undefined"
                        :key="`${artwork.artwork_id}-${artwork.number ?? ''}`" :tabindex="artwork.number ? -1 : undefined"
                        class="min-w-0 scroll-mt-4 rounded-2xl focus:outline focus:outline-2 focus:outline-primary">
                        <AssistantArtworkCard :artwork="artwork" :locale="language"
                                              :match="evidence.get(artwork.number)?.match"
                                              :excerpts="evidence.get(artwork.number)?.excerpts">
                            <template v-if="similarEnabled && actionsEnabled && artwork.number" #actions>
                                <button type="button" class="flex min-h-11 items-center gap-2 self-start rounded-lg px-2 text-left text-xs font-semibold text-primary hover:bg-primary/10"
                                        :aria-label="en ? `Find similar by metadata for image #${artwork.number}` : `Найти похожие по метаданным на работу №${artwork.number}`"
                                        :disabled="pending" @click="draftSimilar(artwork.number)">
                                    <MagnifyingGlassIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ en ? 'Similar by metadata' : 'Похожие по метаданным' }}
                                </button>
                            </template>
                        </AssistantArtworkCard>
                        <RecommendationReason :reason="artwork.recommendation" :locale="language" />
                        <div class="rounded-b-xl bg-base-100">
                            <label v-if="artwork.number && reply.results.length > 1" class="flex min-h-11 items-center gap-2 px-3 text-sm">
                                <input v-model="chosen" class="checkbox checkbox-sm checkbox-primary" type="checkbox" :value="artwork.number"
                                    :disabled="chosen.length === 2 && !chosen.includes(artwork.number)" />
                                {{ en ? 'Compare' : 'Сравнить' }} №{{ artwork.number }}
                            </label>
                            <AssistantEvidence :cards="[artwork]" :locale="language" :query="reply.appliedQuery || query"
                                :vector="reply.execution?.search?.branches?.some(b => ['dense','similar'].includes(b.id) && b.status==='completed')"
                                @draft="emit('draft',$event)" @unavailable="unavailable" />
                        </div>
                    </li>
                </ul>
            </div>
            <button v-if="chosen.length === 2 && !actions.some(a=>a.id==='compare')" type="button" class="btn btn-primary mt-3"
                @click="inspectPair">{{ en ? 'Compare selected' : 'Сравнить выбранные' }}</button>
            <button
                v-if="reply.status === 'error' || reply.status === 'cancelled'"
                type="button"
                class="btn btn-ghost mt-1 min-h-11 gap-2 rounded-xl px-2.5 text-sm text-primary"
                :disabled="pending"
                @click="$emit('retry')"
            >
                <ArrowPathIcon class="h-4 w-4" aria-hidden="true" />
                Повторить запрос
            </button>
            <div v-if="actions.length || canPrepareCollection" class="mt-3 flex flex-wrap gap-1.5" :aria-label="en ? 'Follow-up suggestions' : 'Действия с результатами'">
                <button v-for="action in actions" :key="action.id" type="button"
                        class="inline-flex min-h-11 items-center gap-1.5 rounded-xl border border-base-300 bg-base-100 px-2.5 text-left text-xs font-semibold text-primary hover:border-primary/50 hover:bg-primary/5"
                        @click="draftAction(action)">
                    <component :is="actionIcons[action.id]" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ action.label }}
                </button>
                <button v-if="canPrepareCollection" type="button"
                        class="inline-flex min-h-11 items-center gap-1.5 rounded-xl border border-base-300 bg-base-100 px-2.5 text-left text-xs font-semibold text-primary hover:border-primary/50"
                        @click="prepareCollection">
                    <FolderPlusIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ en ? 'Build a collection' : 'Собрать коллекцию' }}
                </button>
            </div>
            <p v-if="refineHint && actionsEnabled" class="mt-2 text-xs text-base-content/75">
                {{ en ? 'Add a color, background, style, or count.' : 'Добавьте цвет, фон, стиль или количество.' }}
            </p>
            <AssistantEvidence ref="comparisonPanel" v-if="(compare || reply.execution?.action === 'compare_previous') && compared.length === 2"
                class="mt-3 rounded-xl border border-primary/30 bg-base-100" :cards="compared" :locale="language" @unavailable="unavailable" />
            <AssistantExecution v-if="reply.execution" :debug="debug" :execution="reply.execution" :registry="registry" :locale="language" :result-count="reply.results?.length" />
            <AssistantSearchTrace v-if="trace" :trace="trace" :execution="reply.execution" :registry="registry" :locale="language" />
        </div>
    </div>
</template>
