<script setup>
import { ArrowUpRightIcon, BuildingLibraryIcon, GlobeAltIcon, PhotoIcon, SparklesIcon, ViewfinderCircleIcon } from '@heroicons/vue/24/outline'
import { computed } from 'vue'

const props = defineProps({ locale: String, contextual: Boolean, similar: Boolean })
defineEmits(['choose'])
const en = computed(() => props.locale === 'en')

const examples = [
    { ru: ['По содержанию', 'Найди изображения птиц у воды'], en: ['By content', 'Find images of birds by water'], icon: ViewfinderCircleIcon },
    { ru: ['Цвет и композиция', 'Найди птицу на жёлтом фоне'], en: ['Color and composition', 'Find a bird on a yellow background'], icon: PhotoIcon },
    { ru: ['Стиль и техника', 'Найди акварельные пейзажи'], en: ['Style and medium', 'Find watercolor landscapes'], icon: GlobeAltIcon },
    { ru: ['По названию', 'Найди Still Life with Peaches'], en: ['By title', 'Find Still Life with Peaches'], icon: BuildingLibraryIcon },
    { ru: ['По автору', 'Найди работы Ренуара'], en: ['By artist', 'Find works by Renoir'], icon: BuildingLibraryIcon },
]
const followups = computed(() => props.contextual ? [
    { ru: ['Описание работы', 'Опиши работу #1'], en: ['Describe a work', 'Describe image #1'], enabled: true },
    { ru: ['Сравнение работ', 'Сравни работы #1 и #2'], en: ['Compare works', 'Compare images #1 and #2'], enabled: true },
    { ru: ['Похожие работы', 'Найди похожие по метаданным на работу #1'], en: ['Similar works', 'Find metadata matches for image #1'], enabled: props.similar },
    { ru: ['Контекстное уточнение', 'Только на зелёном фоне'], en: ['Refine in conversation', 'Only on a green background'], enabled: true },
].filter(item => item.enabled) : [])
const text = example => en.value ? example.en : example.ru
</script>

<template>
    <section class="mx-auto my-auto w-full max-w-[38rem] py-4 text-center sm:py-8" aria-labelledby="assistant-welcome">
        <div class="mx-auto grid h-14 w-14 place-items-center rounded-2xl border border-primary/15 bg-primary/10 text-primary sm:h-[4.25rem] sm:w-[4.25rem]" aria-hidden="true">
            <SparklesIcon class="h-8 w-8" />
        </div>
        <h2 id="assistant-welcome" class="mt-4 text-[1.65rem] font-extrabold leading-tight tracking-tight sm:mt-6 sm:text-4xl">
            {{ en ? 'What would you like to find?' : 'Что хотите найти?' }}
        </h2>
        <p class="mx-auto mt-3 max-w-lg text-sm leading-relaxed text-base-content/70 sm:text-base">
            {{ en ? 'Describe a subject, theme or visual detail to search the collection.' : 'Ищите в коллекции по объектам, темам и визуальным деталям.' }}
        </p>
        <ul class="mt-6 grid grid-cols-2 gap-2 text-left sm:mt-8 sm:gap-3" :aria-label="en ? 'Example queries' : 'Примеры запросов'">
            <li v-for="example in examples" :key="example.en[0]" class="min-w-0">
                <button
                    type="button"
                    class="group flex min-h-[3.25rem] w-full items-center gap-2 rounded-xl border border-base-300 bg-base-100 px-3 py-2.5 text-left transition-colors hover:border-primary/45 hover:text-primary sm:gap-3 sm:px-4"
                    @click="$emit('choose', text(example)[1])"
                >
                    <component :is="example.icon" class="h-4 w-4 shrink-0 text-primary sm:h-5 sm:w-5" aria-hidden="true" />
                    <span class="min-w-0 flex-1 text-xs font-bold leading-snug sm:text-sm">{{ text(example)[0] }}</span>
                    <ArrowUpRightIcon class="hidden h-3.5 w-3.5 shrink-0 text-base-content/45 group-hover:text-primary sm:block" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <details v-if="followups.length" class="mt-4 rounded-xl border border-base-300 bg-base-100 px-3 text-left">
            <summary class="min-h-11 cursor-pointer py-3 text-sm font-semibold">{{ en ? 'Examples for after the first search' : 'Примеры для продолжения поиска' }}</summary>
            <p class="mb-2 text-xs text-base-content/75">
                {{ en ? 'Use these after an answer with cards.' : 'Используйте после ответа с карточками.' }}
            </p>
            <ul class="space-y-2 pb-3">
                <li v-for="example in followups" :key="example.en[0]">
                    <button type="button" class="min-h-11 w-full rounded-lg bg-base-200 px-3 py-2 text-left text-xs hover:bg-primary/10"
                            @click="$emit('choose', text(example)[1])">
                        <span class="block font-semibold">{{ text(example)[0] }}</span>
                        <span>{{ text(example)[1] }}</span>
                    </button>
                </li>
            </ul>
        </details>
    </section>
</template>
