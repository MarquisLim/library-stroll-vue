<script setup>
import { ChevronDownIcon, ListBulletIcon } from '@heroicons/vue/24/outline'
import { computed } from 'vue'
import { executionView } from '../../composables/assistantPresentation.js'

const props = defineProps({ execution: Object, registry: Object, locale: String, debug: Boolean, resultCount: Number })
const en = computed(() => props.locale === 'en')
const view = computed(() => executionView(props.execution, props.registry, props.locale))
</script>

<template>
    <details v-if="view" class="group mt-3 min-w-0 rounded-xl border border-base-300 bg-base-100/80">
        <summary class="flex min-h-11 cursor-pointer list-none flex-wrap items-center gap-x-2 gap-y-1 px-3 py-2 text-sm [&::-webkit-details-marker]:hidden">
            <ListBulletIcon class="h-4 w-4 shrink-0 text-primary" aria-hidden="true" />
            <span class="min-w-0 flex-1 font-semibold">{{ en ? 'How this answer was produced' : 'Как получен ответ' }}</span>
            <span v-if="view.searchName || view.answerName" class="min-w-0 max-w-full text-xs text-base-content/75">
                {{ [view.searchName, view.answerName].filter(Boolean).join(' · ') }}
            </span>
            <ChevronDownIcon class="h-4 w-4 shrink-0 text-base-content/75 group-open:rotate-180" aria-hidden="true" />
        </summary>
        <div class="space-y-3 border-t border-base-300 p-3 text-sm [overflow-wrap:anywhere]">
            <p v-if="view.change" class="font-semibold text-primary">{{ view.change }}</p>
            <ul v-if="view.fallback.length" class="space-y-1 rounded-lg bg-base-200 px-3 py-2">
                <li v-for="reason in view.fallback" :key="reason">{{ reason }}</li>
            </ul>
            <p v-if="view.noSearch" class="text-base-content/75">{{ en ? 'This turn did not run a search.' : 'В этом ходе поиск не запускался.' }}</p>
            <dl v-if="debug && view.details.length" class="grid gap-x-4 gap-y-1 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <template v-for="([label, value]) in view.details" :key="label">
                    <dt class="text-base-content/75">{{ label }}</dt><dd class="font-semibold">{{ value }}</dd>
                </template>
            </dl>
            <dl v-if="view.overviewSearch.length || (!view.noSearch && Number.isInteger(resultCount))"
                class="grid gap-x-4 gap-y-1 border-t border-base-300 pt-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <template v-for="([label, value]) in view.overviewSearch" :key="label">
                    <dt class="text-base-content/75">{{ label }}</dt><dd class="font-semibold">{{ value }}</dd>
                </template>
                <template v-if="!view.noSearch && Number.isInteger(resultCount)">
                    <dt class="text-base-content/75">{{ en ? 'Works shown' : 'Показано работ' }}</dt><dd class="font-semibold">{{ resultCount }}</dd>
                </template>
            </dl>
            <p v-if="!view.noSearch && !view.fallback.length" class="text-xs opacity-75">
                {{ en ? 'Open the sources to check details or refine your request.' : 'Откройте источники для проверки деталей или уточните запрос.' }}
            </p>
            <p v-if="view.plannerTransition" class="text-base-content/75">{{ view.plannerTransition }}</p>
        </div>
    </details>
</template>
