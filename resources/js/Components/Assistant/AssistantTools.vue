<script setup>
import {
    AdjustmentsHorizontalIcon, BoltIcon, BookOpenIcon, ChevronDownIcon, CheckIcon,
    MagnifyingGlassIcon, SparklesIcon, Square3Stack3DIcon, LanguageIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'
import { computed, nextTick, ref } from 'vue'
import { localized, profileName } from '../../composables/assistantPresentation.js'
import { availableProfiles } from '../../composables/useAssistantPreferences.js'
import AssistantTeachingDemo from './AssistantTeachingDemo.vue'

const props = defineProps({ registry: Object, selection: Object, enabled: Boolean, pending: Boolean, locale: String })
const emit = defineEmits(['select'])
const en = computed(() => props.locale === 'en')
const dialog = ref(null)
const heading = ref(null)
const panel = ref(null)
const opener = ref(null)
const icons = {
    intelligent: SparklesIcon, hybrid: Square3Stack3DIcon, dense: MagnifyingGlassIcon, lexical: LanguageIcon,
    attribute_rrf: AdjustmentsHorizontalIcon, deterministic: BoltIcon, adaptive: AdjustmentsHorizontalIcon, planned: Square3Stack3DIcon,
}
const fields = computed(() => [
    { id: 'search_profile', label: en.value ? 'Search' : 'Поиск', icon: MagnifyingGlassIcon },
    { id: 'answer_mode', label: en.value ? 'Answer' : 'Ответ', icon: BoltIcon },
].map(field => ({ ...field, entries: availableProfiles(props.registry, field.id) }))
    .filter(field => props.enabled && field.entries.length))
const selectedField = computed(() => fields.value.find(field => field.id === panel.value))
const title = computed(() => panel.value === 'guide' ? (en.value ? 'Search and answer guide' : 'Как работают поиск и ответы')
    : selectedField.value?.id === 'search_profile' ? (en.value ? 'Search method' : 'Метод поиска')
        : (en.value ? 'Answer mode' : 'Режим ответа'))
const defaults = computed(() => en.value ? 'Server defaults' : 'Настройки сервера')
const guideLabel = computed(() => en.value ? 'Search and answer guide' : 'Справка о поиске и ответах')
const topics = ['lexical', 'dense', 'cosine_similarity', 'hybrid', 'rrf', 'attribute', 'reserve', 'f2', 'strict', 'ranked', 'deterministic', 'adaptive', 'planned']
const demos = ['cosine_similarity', 'rrf', 'reserve']
const topicByProfile = { intelligent: 'reserve', hybrid: 'hybrid', dense: 'dense', lexical: 'lexical', attribute_rrf: 'rrf' }
const name = id => profileName(id, props.registry, props.locale)

async function open(id, event) {
    if (dialog.value.open || (id !== 'guide' && props.pending)) return
    opener.value = event.currentTarget
    panel.value = id
    await nextTick()
    if (!dialog.value?.isConnected || dialog.value.open) return
    dialog.value.showModal()
    heading.value?.focus()
}

function close() {
    dialog.value?.close()
}

function restoreFocus() {
    panel.value = null
    opener.value?.focus()
}

function choose(id) {
    if (props.pending || !selectedField.value) return
    emit('select', selectedField.value.id, id)
    close()
}
</script>

<template>
    <div v-if="fields.length || registry?.teaching" class="flex min-w-0 flex-wrap items-center gap-1">
        <button v-for="field in fields" :key="field.id" type="button"
                class="inline-flex min-h-11 max-w-full items-center gap-1.5 rounded-xl border border-base-300 bg-base-200/55 px-2 text-xs font-semibold hover:border-primary/50 hover:text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary disabled:opacity-55 sm:px-2.5"
                :disabled="pending" aria-haspopup="dialog" :aria-expanded="panel === field.id"
                :aria-label="`${field.label} · ${name(selection[field.id]) || defaults}`" @click="open(field.id, $event)">
            <component :is="field.icon" class="h-4 w-4 shrink-0 text-primary" aria-hidden="true" />
            <span class="hidden shrink-0 text-base-content/70 md:inline">{{ field.label }}</span>
            <span class="min-w-0 break-words text-left">{{ name(selection[field.id]) || defaults }}</span>
            <ChevronDownIcon class="h-3 w-3 shrink-0" aria-hidden="true" />
        </button>
        <button v-if="registry?.teaching" type="button"
                class="inline-grid h-11 w-11 shrink-0 place-items-center rounded-xl text-base-content/75 hover:bg-primary/10 hover:text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                :aria-label="guideLabel" aria-haspopup="dialog" :aria-expanded="panel === 'guide'" @click="open('guide', $event)">
            <BookOpenIcon class="h-5 w-5" aria-hidden="true" />
        </button>

        <Teleport to="body">
            <dialog ref="dialog" aria-labelledby="assistant-tools-title"
                    class="fixed inset-x-0 bottom-0 top-auto mx-auto mb-0 mt-auto max-h-[min(82dvh,42rem)] w-full max-w-lg overflow-y-auto overscroll-contain rounded-t-3xl border border-base-300 bg-base-100 pb-safe-b text-base-content shadow-2xl backdrop:bg-base-content/45 sm:inset-y-0 sm:my-auto sm:w-[calc(100%-2rem)] sm:rounded-2xl"
                    @close="restoreFocus" @click.self="close">
                <div class="min-w-0 p-4 sm:p-5">
                    <header class="sticky top-0 z-10 -mx-4 -mt-4 mb-3 flex items-center justify-between gap-3 border-b border-base-300 bg-base-100 px-4 pb-2 pt-4 sm:-mx-5 sm:-mt-5 sm:px-5 sm:pt-5">
                        <h2 id="assistant-tools-title" ref="heading" tabindex="-1" class="text-lg font-extrabold leading-tight outline-none">{{ title }}</h2>
                        <button type="button" class="btn btn-ghost min-h-11 w-11 shrink-0 rounded-xl p-0"
                                :aria-label="en ? 'Close' : 'Закрыть'" @click="close">
                            <XMarkIcon class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </header>
                    <template v-if="selectedField">
                        <p v-if="selectedField.id === 'answer_mode'" class="mb-3 text-sm leading-relaxed text-base-content/75">
                            {{ en ? 'Planning changes how verified claims are presented. Search uses the selected search method.' : 'Планирование меняет подачу проверенных утверждений. Поиск использует отдельно выбранный метод.' }}
                        </p>
                        <ul class="space-y-2">
                            <li v-for="entry in selectedField.entries" :key="entry.id" class="rounded-xl border border-base-300">
                                <button type="button" class="flex min-h-11 w-full items-start gap-2.5 rounded-xl p-3 text-left hover:bg-primary/5"
                                        :aria-pressed="selection[selectedField.id] === entry.id" :disabled="pending" @click="choose(entry.id)">
                                    <component :is="icons[entry.id] || AdjustmentsHorizontalIcon" class="mt-0.5 h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-bold">{{ name(entry.id) }}</span>
                                        <span class="mt-0.5 block text-xs leading-relaxed text-base-content/80">{{ localized(entry.description, locale) }}</span>
                                        <span v-if="entry.recommended || entry.experimental" class="mt-1.5 inline-block rounded-md bg-base-200 px-1.5 py-0.5 text-xs font-semibold">
                                            {{ entry.recommended ? (en ? 'Recommended' : 'Рекомендуется') : (en ? 'Experimental' : 'Экспериментальный') }}
                                        </span>
                                    </span>
                                    <CheckIcon v-if="selection[selectedField.id] === entry.id" class="h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                                </button>
                                <details class="mx-3 mb-1 border-t border-base-300">
                                    <summary class="min-h-11 cursor-pointer py-3 text-xs font-semibold text-primary">{{ en ? 'Technical details' : 'Технические подробности' }}</summary>
                                    <p class="pb-2 text-xs leading-relaxed text-base-content/80">
                                        <span class="block font-semibold">{{ entry.technical_name }}</span>
                                        {{ localized(registry.teaching?.[topicByProfile[entry.id] ?? entry.id]?.technical, locale) }}
                                    </p>
                                </details>
                            </li>
                        </ul>
                        <button type="button" class="btn btn-ghost mt-3 min-h-11 w-full justify-between rounded-xl px-3 text-sm"
                                :aria-pressed="selection[selectedField.id] === null" :disabled="pending" @click="choose(null)">
                            {{ defaults }}
                            <CheckIcon v-if="selection[selectedField.id] === null" class="h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                        </button>
                    </template>
                    <div v-else-if="panel === 'guide'" class="divide-y divide-base-300">
                        <template v-for="id in topics" :key="id">
                            <details v-if="registry.teaching[id]" class="py-1">
                                <summary class="min-h-11 cursor-pointer py-2">
                                    <span class="text-sm font-bold">{{ localized(registry.teaching[id].name, locale) }}</span>
                                    <span class="ml-4 mt-1 block text-sm text-base-content/75">{{ localized(registry.teaching[id].summary, locale) }}</span>
                                </summary>
                                <div class="space-y-3 pb-3 pl-4 text-sm leading-relaxed">
                                    <p>{{ localized(registry.teaching[id].technical, locale) }}</p>
                                    <AssistantTeachingDemo v-if="demos.includes(id)" :kind="id" :entry="registry.teaching[id]" :locale="locale" />
                                </div>
                            </details>
                        </template>
                    </div>
                </div>
            </dialog>
        </Teleport>
    </div>
</template>
