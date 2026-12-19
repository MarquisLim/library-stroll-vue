<script setup>
import {
    AcademicCapIcon, Bars3BottomLeftIcon, CalculatorIcon, ChatBubbleLeftRightIcon, ChevronRightIcon,
    CubeTransparentIcon, MagnifyingGlassIcon, ShieldCheckIcon, SparklesIcon,
} from '@heroicons/vue/24/outline'
import { computed, ref } from 'vue'
import { localized } from '../../composables/assistantPresentation.js'
import AssistantTeachingDemo from './AssistantTeachingDemo.vue'

const props = defineProps({ guide: Array, teaching: Object, locale: String, canAsk: Boolean })
const en = computed(() => props.locale === 'en')
const sectionId = ref('start')
const search = ref('')
const emit = defineEmits(['ask'])
const topic = ref(0)
const topics = {
    start: [[1, 'Первый запрос', 'First request'], [6, 'Действия с результатами', 'Result actions']],
    search: [[1, 'Поисковые методы', 'Retrieval'], [7, 'Признаки и выбор метода', 'Attributes and selection']],
    ai: [[1, 'Модели', 'Models'], [5, 'Представление данных', 'Data representation'], [9, 'Сервисы и диалог', 'Services and chat']],
    math: [[1, 'Близость и ранг', 'Similarity and rank'], [5, 'Объединение', 'Fusion'], [8, 'Проверка', 'Verification']],
    research: [[1, 'Цели', 'Goals'], [5, 'Метрики', 'Metrics'], [12, 'Эксперименты', 'Experiments']],
    architecture: [[1, 'Компоненты', 'Components'], [6, 'Индексация и доступ', 'Indexing and access']],
    limits: [[1, 'Результаты', 'Results'], [6, 'Ограничения', 'Limits'], [11, 'Примеры проверок', 'Verification examples']],
}
function inTopic(section, item) {
    const index = Number(item.id.split('-').at(-1))
    return !topic.value || topics[section.id]?.findLast(([start]) => index >= start)?.[0] === topic.value
}
const icons = {
    start: ChatBubbleLeftRightIcon, search: MagnifyingGlassIcon, ai: SparklesIcon, math: CalculatorIcon,
    research: AcademicCapIcon, architecture: CubeTransparentIcon, limits: ShieldCheckIcon,
}
const normalize = value => String(value ?? '').toLowerCase().replaceAll('ё', 'е')
const terms = computed(() => normalize(search.value).trim().split(/\s+/u).filter(Boolean))
const searching = computed(() => terms.value.length > 0)
const visible = computed(() => (props.guide ?? []).flatMap(section => {
    if (!searching.value) return section.id === sectionId.value ? [{ ...section, questions: section.questions.filter(q => inTopic(section, q)) }] : []
    const questions = section.questions.filter(question => {
        const text = normalize([
            ...Object.values(section.name), ...Object.values(question.question), ...Object.values(question.answer),
            ...Object.values(question.technical ?? {}), question.formula,
        ].join(' '))
        return terms.value.every(term => text.includes(term))
    })
    return questions.length ? [{ ...section, questions }] : []
}))
const facilities = computed(() => en.value ? [
    ['Search', ['User query', 'Understand and normalize', 'Lexical / Dense / Attribute', 'Fuse and rank', 'Verify conditions', 'Answer with sources']],
    ['Indexing', ['Image', 'Vision analysis', 'Structured metadata', 'Search text', 'Embedding', 'Qdrant']],
] : [
    ['Поиск', ['Запрос пользователя', 'Понимание и нормализация', 'Lexical / Dense / Attribute', 'Объединение и ранжирование', 'Проверка условий', 'Ответ с источниками']],
    ['Индексация', ['Изображение', 'Анализ Vision', 'Структурированные метаданные', 'Поисковый текст', 'Embedding', 'Qdrant']],
])

function select(id) {
    topic.value = 0
    sectionId.value = id
    search.value = ''
}
</script>

<template>
    <div class="space-y-4 p-4 sm:p-5">
        <label class="flex min-h-11 items-center gap-2 rounded-xl border border-base-300 px-3 focus-within:border-primary">
            <MagnifyingGlassIcon class="h-4 w-4 shrink-0 text-primary" aria-hidden="true" />
            <input v-model="search" type="search" class="min-h-11 min-w-0 flex-1 border-0 bg-transparent px-0 text-base outline-none focus:ring-0"
                   :aria-label="en ? 'Search help questions' : 'Поиск по вопросам'"
                   :placeholder="en ? 'Search questions, topics or formulas' : 'Найти вопрос, термин или формулу'">
        </label>
        <nav class="flex flex-wrap gap-1.5" :aria-label="en ? 'Guide sections' : 'Разделы справки'">
            <button v-for="section in guide" :key="section.id" type="button"
                    class="inline-flex min-h-11 items-center gap-1.5 rounded-xl border px-2.5 text-left text-xs font-semibold hover:bg-primary/10"
                    :class="!searching && sectionId === section.id ? 'border-primary/50 bg-primary/10 text-primary' : 'border-base-300'"
                    :aria-pressed="!searching && sectionId === section.id" @click="select(section.id)">
                <component :is="icons[section.id] ?? Bars3BottomLeftIcon" class="h-4 w-4 shrink-0" aria-hidden="true" />
                {{ localized(section.name, locale) }}
            </button>
        </nav>
        <nav v-if="!searching" class="flex flex-wrap gap-1" :aria-label="en ? 'Topics' : 'Темы'">
            <button v-for="[id, ru, english] in [[0, 'Все вопросы', 'All questions'], ...(topics[sectionId] ?? [])]"
                    :key="id" type="button" class="btn btn-sm min-h-11" :class="topic === id ? 'btn-primary' : 'btn-ghost'"
                    :aria-pressed="topic === id" @click="topic = id">{{ en ? english : ru }}</button>
        </nav>
        <p v-if="!visible.length" role="status" class="rounded-xl bg-base-200 px-4 py-3 text-sm">
            {{ en ? 'No matching questions. Try a shorter term.' : 'Вопросов с таким текстом нет. Попробуйте более короткий термин.' }}
        </p>
        <section v-for="section in visible" :key="section.id" class="space-y-2 min-w-0">
            <h3 class="text-base font-bold">{{ localized(section.name, locale) }}</h3>
            <template v-if="section.id === 'architecture' && !searching">
                <div v-for="[name, steps] in facilities" :key="name" class="rounded-xl border border-base-300 p-3">
                    <h4 class="mb-2 text-sm font-semibold">{{ name }}</h4>
                    <ol class="grid gap-1.5 sm:grid-cols-3 lg:grid-cols-6">
                        <li v-for="step in steps" :key="step" class="flex min-w-0 items-center gap-1 rounded-lg bg-base-200 px-2 py-2 text-xs [overflow-wrap:anywhere]">
                            <ChevronRightIcon class="h-3 w-3 shrink-0 text-primary" aria-hidden="true" />
                            {{ step }}
                        </li>
                    </ol>
                </div>
                <p class="text-xs text-base-content/75">
                    {{ en ? 'The selected method determines which branches run. Indexing happens independently of the conversation.' : 'Ветки запускаются по выбранному методу. Индексация работает отдельно от диалога.' }}
                </p>
            </template>
            <details v-for="item in section.questions" :key="item.id" class="rounded-xl border border-base-300 bg-base-100 [overflow-wrap:anywhere]">
                <summary class="min-h-11 cursor-pointer px-3 py-3 text-sm font-semibold hover:bg-primary/5">{{ localized(item.question, locale) }}</summary>
                <div class="space-y-3 px-3 pb-3 text-sm leading-relaxed">
                    <p>{{ localized(item.answer, locale) }}</p>
                    <details v-if="item.technical || item.formula || item.demo || item.notes?.example" class="rounded-lg bg-base-200/70 px-3">
                        <summary class="min-h-11 cursor-pointer py-3 text-xs font-semibold text-primary">{{ en ? 'Details and examples' : 'Подробности и примеры' }}</summary>
                        <div class="space-y-3 pb-3">
                            <p v-if="item.technical">{{ localized(item.technical, locale) }}</p>
                            <p v-if="item.formula && !['rrf', 'cosine_similarity'].includes(item.demo)" class="font-mono text-xs">{{ item.formula }}</p>
                            <p v-if="item.notes?.example">{{ localized(item.notes.example, locale) }}</p>
                            <p v-if="item.notes?.limit">{{ localized(item.notes.limit, locale) }}</p>
                            <AssistantTeachingDemo v-if="item.demo" :kind="item.demo" :entry="teaching?.[item.demo] ?? item" :locale="locale" />
                        </div>
                    </details>
                    <button v-if="canAsk" type="button" class="btn btn-outline btn-sm mr-3 min-h-11"
                            @click="emit('ask', localized(item.question, locale))">
                        {{ en ? 'Ask the assistant' : 'Спросить ассистента' }}
                    </button>
                    <a :href="section.document" target="_blank" rel="noopener noreferrer"
                       class="inline-flex min-h-11 items-center text-xs font-semibold text-primary underline">
                        {{ en ? 'Project report (Russian)' : 'Отчёт проекта' }}
                    </a>
                </div>
            </details>
        </section>
    </div>
</template>
