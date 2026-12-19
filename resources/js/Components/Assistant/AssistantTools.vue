<script setup>
import {
    AdjustmentsHorizontalIcon, BoltIcon, BookOpenIcon, ChevronDownIcon, CheckIcon,
    MagnifyingGlassIcon, SparklesIcon, Square3Stack3DIcon, LanguageIcon, XMarkIcon,
} from '@heroicons/vue/24/outline'
import { computed, nextTick, ref } from 'vue'
import { localized, profileName } from '../../composables/assistantPresentation.js'
import { availableProfiles } from '../../composables/useAssistantPreferences.js'
import AssistantGuide from './AssistantGuide.vue'

const props = defineProps({
    registry: Object, selection: Object, explicit: Object, enabled: Boolean, pending: Boolean, locale: String,
    debug: Boolean, debugAvailable: Boolean,
})
const emit = defineEmits(['select', 'update:debug', 'ask'])
const en = computed(() => props.locale === 'en')
const dialog = ref(null)
const heading = ref(null)
const panel = ref(null)
let opener, question
let guideScroll = 0
const search = computed(() => availableProfiles(props.registry, 'search_profile'))
const auto = computed(() => props.explicit?.search_profile !== null
    && !search.value.some(entry => entry.id === props.explicit?.search_profile)
    && (!props.registry?.auto || props.explicit?.semantic_policy == null))
const answers = computed(() => availableProfiles(props.registry, 'answer_mode'))
const ordinary = computed(() => search.value.filter(entry => ['hybrid', 'dense', 'lexical'].includes(entry.id)))
const research = computed(() => search.value.filter(entry => ['intelligent', 'attribute_rrf'].includes(entry.id)))
const hasSettings = computed(() => props.enabled && (search.value.length || answers.value.length) || props.debugAvailable)
const guideLabel = computed(() => en.value ? 'Assistant guide' : 'Справочный центр')
const searchLabel = computed(() => auto.value ? (en.value ? 'Auto' : 'Авто')
    : profileName(props.selection?.search_profile, props.registry, props.locale) ?? (en.value ? 'Server settings' : 'Настройки сервера'))
const icons = { hybrid: Square3Stack3DIcon, dense: MagnifyingGlassIcon, lexical: LanguageIcon }

async function open(id, event) {
    if (dialog.value.open || (id === 'settings' && props.pending)) return
    opener = event.currentTarget
    panel.value = id
    await nextTick()
    if (!dialog.value?.isConnected) return
    dialog.value.showModal()
    heading.value?.focus()
    dialog.value.scrollTop = id === 'guide' ? guideScroll : 0
}

function restoreFocus() {
    panel.value = null
    if (question) emit('ask', question)
    else opener?.focus()
    question = null
}

function select(field, value) {
    if (!props.pending) emit('select', field, value)
}
</script>

<template>
    <div v-if="hasSettings || registry?.guide" class="flex min-w-0 flex-wrap items-center gap-1">
        <button v-if="hasSettings" type="button" :disabled="pending" aria-haspopup="dialog" :aria-expanded="panel === 'settings'"
                class="inline-flex min-h-11 max-w-full items-center gap-2 rounded-xl border border-base-300 px-2.5 text-left text-xs font-semibold hover:border-primary/50 focus-visible:outline-2 focus-visible:outline-primary"
                @click="open('settings', $event)">
            <AdjustmentsHorizontalIcon class="h-4 w-4 shrink-0 text-primary" aria-hidden="true" />
            <span class="min-w-0 break-words">{{ en ? 'Search' : 'Поиск' }} · {{ searchLabel }}</span>
            <ChevronDownIcon class="h-3 w-3 shrink-0" aria-hidden="true" />
        </button>
        <button v-if="registry?.guide" type="button" aria-haspopup="dialog" :aria-expanded="panel === 'guide'"
                class="inline-grid h-11 w-11 shrink-0 place-items-center rounded-xl text-base-content/75 hover:bg-primary/10 focus-visible:outline-2 focus-visible:outline-primary"
                :aria-label="guideLabel" :title="guideLabel" @click="open('guide', $event)">
            <BookOpenIcon class="h-5 w-5" aria-hidden="true" />
        </button>

        <Teleport to="body">
            <dialog ref="dialog" aria-labelledby="assistant-tools-title"
                    class="fixed inset-x-0 bottom-0 top-auto mx-auto mb-0 mt-auto max-h-[min(88dvh,52rem)] w-full overflow-y-auto overscroll-contain rounded-t-3xl border border-base-300 bg-base-100 pb-safe-b text-base-content shadow-2xl backdrop:bg-base-content/45 sm:inset-y-0 sm:my-auto sm:w-[calc(100%-2rem)] sm:rounded-2xl"
                    :class="panel === 'guide' ? 'max-w-3xl' : 'max-w-lg'"
                    @scroll="panel === 'guide' && (guideScroll = $event.target.scrollTop)" @close="restoreFocus" @click.self="dialog.close()">
                <div class="min-w-0">
                    <header class="sticky top-0 z-10 flex items-center justify-between gap-3 border-b border-base-300 bg-base-100 px-4 py-2 sm:px-5">
                        <h2 id="assistant-tools-title" ref="heading" tabindex="-1" class="text-lg font-extrabold outline-none">
                            {{ panel === 'guide' ? guideLabel : (en ? 'Assistant settings' : 'Настройки ассистента') }}
                        </h2>
                        <button type="button" class="btn btn-ghost min-h-11 w-11 shrink-0 rounded-xl p-0"
                                :aria-label="en ? 'Close' : 'Закрыть'" @click="dialog.close()">
                            <XMarkIcon class="h-5 w-5" aria-hidden="true" />
                        </button>
                    </header>
                    <AssistantGuide v-if="registry?.guide" v-show="panel === 'guide'" :can-ask="!!selection && !pending"
                                    @ask="value => { question = value; dialog.close() }" :guide="registry.guide" :teaching="registry.teaching" :locale="locale" />
                    <div v-if="panel === 'settings'" class="space-y-5 p-4 sm:p-5">
                        <fieldset v-if="enabled && search.length" :disabled="pending" class="space-y-2">
                            <legend class="mb-2 font-bold">{{ en ? 'Search method' : 'Метод поиска' }}</legend>
                            <button type="button" class="flex min-h-11 w-full items-center gap-3 rounded-xl border border-base-300 px-3 py-2 text-left hover:bg-primary/5"
                                    :aria-pressed="auto" @click="select('search_profile', 'auto')">
                                <SparklesIcon class="h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-bold">{{ en ? 'Auto' : 'Авто' }}</span>
                                    <span class="block text-xs text-base-content/75">{{ registry?.open_semantics
                                        ? (en ? 'Recommended method with open understanding.' : 'Рекомендуемый метод с расширенным разбором.')
                                        : (en ? 'Uses the recommended method available on this server.' : 'Использует рекомендуемый метод, доступный на сервере.') }}</span>
                                </span>
                                <CheckIcon v-if="auto" class="h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                            </button>
                            <button v-for="entry in ordinary" :key="entry.id" type="button"
                                    class="flex min-h-11 w-full items-center gap-3 rounded-xl border border-base-300 px-3 py-2 text-left hover:bg-primary/5"
                                    :aria-pressed="!auto && selection.search_profile === entry.id" @click="select('search_profile', entry.id)">
                                <component :is="icons[entry.id]" class="h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-bold">{{ localized(entry.name, locale) }}</span>
                                    <span class="block text-xs text-base-content/75">{{ localized(entry.description, locale) }}</span>
                                </span>
                                <CheckIcon v-if="!auto && selection.search_profile === entry.id" class="h-5 w-5 shrink-0 text-primary" aria-hidden="true" />
                            </button>
                        </fieldset>
                        <fieldset v-if="enabled && answers.length" :disabled="pending">
                            <legend class="mb-1 flex items-center gap-2 font-bold">
                                <BoltIcon class="h-4 w-4 text-primary" aria-hidden="true" />{{ en ? 'Answer mode' : 'Режим ответа' }}
                            </legend>
                            <p class="mb-2 text-xs text-base-content/75">
                                {{ en ? 'This controls how the answer is written. A planning mode alone does not guarantee better query understanding.' : 'Режим определяет, как составляется ответ. Планирование само по себе не гарантирует более точный разбор запроса.' }}
                            </p>
                            <label v-for="entry in answers" :key="entry.id" class="flex min-h-11 items-start gap-2 py-1.5 text-sm">
                                <input type="radio" name="assistant-answer" class="radio radio-sm radio-primary mt-0.5"
                                       :checked="selection.answer_mode === entry.id" @change="select('answer_mode', entry.id)">
                                <span>{{ profileName(entry.id, registry, locale) }}
                                    <span class="block text-xs text-base-content/75">{{ localized(entry.description, locale) }}</span>
                                </span>
                            </label>
                        </fieldset>
                        <details v-if="(enabled && (research.length || registry?.open_semantics || explicit?.search_profile === null)) || debugAvailable"
                                 class="rounded-xl border border-base-300 px-3 py-1">
                            <summary class="min-h-11 cursor-pointer py-3 text-sm font-semibold">{{ en ? 'Research settings' : 'Исследовательские настройки' }}</summary>
                            <fieldset :disabled="pending" class="space-y-2 pb-3">
                                <template v-if="enabled">
                                    <label v-for="entry in research" :key="entry.id" class="flex min-h-11 items-start gap-2 py-1 text-sm">
                                        <input type="radio" name="assistant-research-method" class="radio radio-sm radio-primary mt-0.5"
                                               :checked="!auto && selection.search_profile === entry.id" @change="select('search_profile', entry.id)">
                                        <span>{{ entry.id === 'intelligent' ? 'Intelligent' : 'Attribute RRF' }}
                                            <span class="block text-xs text-base-content/75">{{ localized(entry.description, locale) }}</span>
                                        </span>
                                    </label>
                                    <button v-if="registry?.server_preset?.id === 'grounded-v1'" type="button"
                                            class="btn btn-ghost min-h-11 justify-start text-left text-sm"
                                            :aria-pressed="explicit?.semantic_policy === 'strict' && explicit?.search_profile === null"
                                            @click="select('baseline', null)">
                                        {{ en ? 'Server baseline' : 'Серверный baseline' }} · {{ registry.server_preset.version }}
                                    </button>
                                    <label v-if="registry?.open_semantics" class="flex min-h-11 flex-wrap items-center justify-between gap-2 text-sm">
                                        {{ en ? 'Query understanding and qualification' : 'Разбор и квалификация' }}
                                        <select class="select select-sm max-w-full min-h-11" :value="explicit?.semantic_policy ?? registry.auto?.semantic_policy ?? 'open-v1'"
                                                @change="select('semantic_policy', $event.target.value)">
                                            <option v-if="registry.auto" value="auto-v1">Auto</option>
                                            <option value="open-v1">{{ en ? 'Open understanding' : 'Расширенный разбор' }}</option>
                                            <option value="strict">{{ en ? 'Strict qualification' : 'Строгая квалификация' }}</option>
                                        </select>
                                    </label>
                                </template>
                                <label v-if="debugAvailable" class="flex min-h-11 items-center gap-2 text-sm">
                                    <input type="checkbox" class="checkbox checkbox-sm checkbox-primary" :checked="debug"
                                           @change="emit('update:debug', $event.target.checked)">
                                    {{ en ? 'Research diagnostics' : 'Исследовательская диагностика' }}
                                </label>
                            </fieldset>
                        </details>
                        <button v-if="enabled && (search.length || answers.length)" type="button" :disabled="pending"
                                class="btn btn-ghost min-h-11 w-full rounded-xl" @click="select('reset', null)">
                            {{ en ? 'Restore recommended settings' : 'Восстановить рекомендуемые настройки' }}
                        </button>
                    </div>
                </div>
            </dialog>
        </Teleport>
    </div>
</template>
