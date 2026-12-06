<script setup>
import { ArrowPathIcon, SparklesIcon } from '@heroicons/vue/24/outline'
import { computed } from 'vue'
import AssistantArtworkCard from './AssistantArtworkCard.vue'
import AssistantExecution from './AssistantExecution.vue'
import AssistantSearchTrace from './AssistantSearchTrace.vue'
import { assistantQuickActions, visibleAssistantDiagnostics } from '../../composables/assistantPresentation.js'

const { reply, registry, locale, turnId, actionsEnabled, pending, debug } = defineProps({
    reply: { type: Object, required: true }, registry: Object, locale: String, turnId: [String, Number],
    pending: Boolean, debug: Boolean, actionsEnabled: Boolean,
})
defineEmits(['retry', 'draft'])

const plural = new Intl.PluralRules('ru')
const language = computed(() => reply.naturalAnswer?.locale ?? reply.locale ?? locale ?? 'ru')
const en = computed(() => language.value === 'en')
const actions = computed(() => assistantQuickActions(reply, language.value, actionsEnabled && !pending))
const trace = computed(() => visibleAssistantDiagnostics(reply, debug))
const candidates = computed(() => new Map((trace.value?.candidates ?? []).map(row => [row.artwork_id, row])))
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
const cardGroups = computed(() => {
    const possible = reply.possibleResults ?? []
    const numbers = new Set(possible.map(card => card.number))
    const groups = []
    for (const card of reply.results ?? []) {
        const heading = numbers.has(card.number) ? reply.possibleHeading : null
        if (groups.at(-1)?.heading !== heading) groups.push({ cards: [], heading })
        groups.at(-1).cards.push(card)
    }
    return groups
})
const noun = { one: 'работа', few: 'работы', many: 'работ', other: 'работ' }
const summary = computed(() => {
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
                <p>{{ summary }}</p>
            </div>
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
            <div v-for="(group, index) in cardGroups" :key="index" class="mt-4 border-t border-base-300/70 pt-4">
                <p v-if="group.heading" class="mb-2 text-sm font-semibold">{{ group.heading }}</p>
                <ul class="grid gap-3 sm:grid-cols-2" :class="{ 'xl:grid-cols-3': group.cards[0].number }" :aria-label="group.heading ?? (en ? 'Works' : 'Найденные работы')">
                    <li v-for="artwork in group.cards" :id="artwork.number ? sourceId(artwork.number) : undefined"
                        :key="`${artwork.artwork_id}-${artwork.number ?? ''}`" :tabindex="artwork.number ? -1 : undefined"
                        class="min-w-0 scroll-mt-4 rounded-2xl focus:outline focus:outline-2 focus:outline-primary">
                        <AssistantArtworkCard :artwork="artwork" :locale="language"
                                              :match="evidence.get(artwork.number)?.match"
                                              :excerpts="reply.naturalAnswer ? evidence.get(artwork.number)?.excerpts : undefined"
                                              :diagnostics="candidates.get(artwork.artwork_id)" />
                    </li>
                </ul>
            </div>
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
            <div v-if="actions.length" class="mt-3 flex flex-wrap gap-1.5" :aria-label="en ? 'Follow-up suggestions' : 'Действия с результатами'">
                <button v-for="action in actions" :key="action.id" type="button"
                        class="min-h-11 rounded-xl border border-base-300 bg-base-100 px-2.5 text-xs font-semibold text-primary hover:border-primary/50 hover:bg-primary/5"
                        @click="$emit('draft', action.query)">{{ action.label }}</button>
            </div>
            <AssistantExecution v-if="reply.execution" :execution="reply.execution" :registry="registry" :locale="language" />
            <AssistantSearchTrace v-if="trace" :trace="trace" />
        </div>
    </div>
</template>
