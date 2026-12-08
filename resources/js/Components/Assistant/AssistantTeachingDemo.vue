<script setup>
import { computed, ref } from 'vue'
import { qualificationExample, reserveExample, teachingScores } from '../../composables/assistantTeachingMath.js'

const props = defineProps({ kind: String, entry: Object, locale: String })
const en = computed(() => props.locale === 'en')
const angle = ref(45)
const radians = computed(() => angle.value * Math.PI / 180)
const vector = computed(() => ({ x: 110 + 80 * Math.cos(radians.value), y: 104 - 80 * Math.sin(radians.value) }))
const arc = computed(() => `M 146 104 A 36 36 0 0 0 ${110 + 36 * Math.cos(radians.value)} ${104 - 36 * Math.sin(radians.value)}`)
const cosine = computed(() => Math.cos(radians.value).toFixed(3))
const adjustedK = ref(null)
const actualK = computed(() => Number.isSafeInteger(props.entry?.k) && props.entry.k >= 0 ? props.entry.k : null)
const k = computed(() => adjustedK.value ?? actualK.value)
const exampleLists = [['A', 'B', 'C'], ['C', 'D', 'B']]
const ranking = computed(() => {
    if (k.value === null) return []
    const scores = new Map()
    for (const list of exampleLists) {
        list.forEach((id, index) => scores.set(id, (scores.get(id) ?? 0) + 1 / (k.value + index + 1)))
    }
    return [...scores].sort((left, right) => right[1] - left[1])
})
const reserve = ref(4)
const hybrid = Array.from({ length: 10 }, (_, index) => `H${index + 1}`)
const reserved = computed(() => reserveExample(hybrid, ['H3', 'A1', 'A2', 'A2', 'A3', 'A4'], reserve.value))
const states = ref(['supported', 'unknown', 'supported'])
const conditions = computed(() => en.value ? ['Bird present', 'Yellow background', 'One bird'] : ['Есть птица', 'Жёлтый фон', 'Одна птица'])
const statesCopy = computed(() => en.value
    ? { supported: 'Supported', unknown: 'Unknown', contradicted: 'Contradicted', confirmed: 'Confirmed', unverified: 'Conditions unresolved' }
    : { supported: 'Подтверждено', unknown: 'Неизвестно', contradicted: 'Противоречит', confirmed: 'Полное совпадение', unverified: 'Остались непроверенные условия' })
const qualification = computed(() => qualificationExample(states.value))
const gains = ref([0, 3, 1, 3, 0, 3])
const cutoff = ref(3)
const scores = computed(() => teachingScores(gains.value, cutoff.value, [cutoff.value >= 3 ? 1 / 3 : 0, 0]))
const metricNames = { precision: 'Precision', recall: 'Recall', mrr: 'MRR', ndcg: 'nDCG' }
</script>

<template>
    <div v-if="kind === 'cosine_similarity'" class="space-y-3 rounded-xl border border-base-300 bg-base-200/70 p-3">
        <p class="text-xs leading-relaxed text-base-content/75">{{ en ? 'Illustration with two-dimensional vectors.' : 'Учебная схема с двумерными векторами.' }}</p>
        <svg viewBox="0 0 220 126" class="mx-auto w-full max-w-64" role="img"
             :aria-label="en ? 'Two unit vectors separated by the selected angle' : 'Два единичных вектора с выбранным углом между ними'">
            <path d="M20 104H203 M110 16V114" fill="none" stroke="currentColor" stroke-width="1" opacity=".22" />
            <path d="M110 104H190 M183 99L190 104 183 109" fill="none" stroke="currentColor" stroke-width="2" />
            <g :transform="`rotate(${-angle} 110 104)`" class="text-primary">
                <path d="M110 104H190 M183 99L190 104 183 109" fill="none" stroke="currentColor" stroke-width="2.5" />
            </g>
            <path v-if="angle > 0" :d="arc" fill="none" stroke="currentColor" opacity=".7" stroke-dasharray="3 3" />
            <text x="195" y="109" fill="currentColor" font-size="12">q</text>
            <text :x="vector.x + (angle > 90 ? -12 : 4)" :y="vector.y - 7" fill="currentColor" font-size="12" class="text-primary">d</text>
        </svg>
        <label class="block text-sm font-semibold">
            {{ en ? 'Angle' : 'Угол' }} · {{ angle }}°
            <input v-model.number="angle" type="range" min="0" max="180" class="block min-h-11 w-full accent-primary">
        </label>
        <p class="break-words font-mono text-xs leading-relaxed">cos(θ) = dot(q, d) / (norm(q) × norm(d))</p>
        <output class="block text-sm tabular-nums">cos({{ angle }}°) = {{ cosine }}</output>
        <p class="text-xs text-base-content/75">{{ en ? 'The catalog uses model embeddings. This score measures similarity.' : 'Каталог использует эмбеддинги модели. Значение измеряет сходство.' }}</p>
    </div>
    <div v-else-if="kind === 'rrf'" class="space-y-3 rounded-xl border border-base-300 bg-base-200/70 p-3">
        <p class="text-xs leading-relaxed text-base-content/75">{{ en ? 'Example with two fictional candidate lists.' : 'Учебный пример с двумя условными списками кандидатов.' }}</p>
        <p v-if="entry.formula" class="break-words font-mono text-xs">{{ entry.formula }}</p>
        <div class="grid grid-cols-2 gap-2 text-sm">
            <p>{{ en ? 'List 1' : 'Список 1' }} · {{ exampleLists[0].join(' → ') }}</p>
            <p>{{ en ? 'List 2' : 'Список 2' }} · {{ exampleLists[1].join(' → ') }}</p>
        </div>
        <template v-if="actualK !== null">
            <p class="text-sm">{{ en ? 'Configured value' : 'Значение в настройках' }} · k = {{ actualK }}</p>
            <label class="block text-sm font-semibold">
                {{ en ? 'Example value' : 'Значение в примере' }} · k = {{ k }}
                <input :value="k" type="range" min="0" :max="Math.max(120, actualK)" class="block min-h-11 w-full accent-primary"
                       @input="adjustedK = Number($event.target.value)">
            </label>
            <ol class="divide-y divide-base-300">
                <li v-for="([id, score], index) in ranking" :key="id" class="flex justify-between py-1.5 text-sm tabular-nums">
                    <span>{{ index + 1 }} · {{ id }}</span><span>{{ score.toFixed(6) }}</span>
                </li>
            </ol>
        </template>
    </div>
    <div v-else-if="kind === 'reserve'" class="space-y-3 rounded-xl border border-base-300 bg-base-200/70 p-3">
        <p class="text-xs leading-relaxed text-base-content/75">{{ en ? 'Example of an intermediate candidate window. Final cards go through qualification.' : 'Пример промежуточного окна кандидатов. Итоговые карточки проходят проверку условий.' }}</p>
        <label class="block text-sm font-semibold">
            {{ en ? 'Extra attribute candidates' : 'Дополнительные атрибутные кандидаты' }} · {{ reserve }}
            <input v-model.number="reserve" type="range" min="0" max="4" class="block min-h-11 w-full accent-primary">
        </label>
        <div class="flex flex-wrap gap-1.5" :aria-label="en ? 'Six protected Hybrid positions' : 'Шесть защищённых позиций Hybrid'">
            <span v-for="id in reserved" :key="id" class="rounded-md border px-2 py-1 text-xs font-semibold"
                  :class="id.startsWith('A') ? 'border-primary/40 bg-primary/10' : 'border-base-300 bg-base-100'">{{ id }}</span>
        </div>
    </div>
    <div v-else-if="kind === 'qualification'" class="space-y-2 rounded-xl border border-base-300 bg-base-200/70 p-3">
        <p class="text-xs">{{ en ? 'Learning example · one bird on a yellow background' : 'Учебный пример · одна птица на жёлтом фоне' }}</p>
        <label v-for="(condition, index) in conditions" :key="index" class="flex min-h-11 flex-wrap items-center justify-between gap-2 text-sm">
            {{ condition }}
            <select v-model="states[index]" class="select select-sm min-h-11">
                <option v-for="state in ['supported', 'unknown', 'contradicted']" :key="state" :value="state">{{ statesCopy[state] }}</option>
            </select>
        </label>
        <output class="block text-sm font-semibold">{{ statesCopy[qualification] }}</output>
    </div>
    <div v-else-if="Object.hasOwn(metricNames, kind)" class="space-y-3 rounded-xl border border-base-300 bg-base-200/70 p-3">
        <p class="text-xs">{{ en ? 'Learning data · change relevance labels and the cutoff.' : 'Учебные данные · измените оценки релевантности и глубину списка.' }}</p>
        <label class="block text-sm font-semibold">
            {{ en ? 'Cutoff' : 'Глубина' }} · k = {{ cutoff }}
            <input v-model.number="cutoff" type="range" min="1" max="6" class="block min-h-11 w-full accent-primary">
        </label>
        <div class="grid gap-2 sm:grid-cols-2">
            <label v-for="(_, index) in gains" :key="index" class="flex min-h-11 items-center justify-between gap-2 text-xs"
                   :class="index < cutoff ? 'font-semibold' : 'text-base-content/75'">
                <span class="shrink-0 whitespace-nowrap">{{ en ? 'Work' : 'Работа' }} {{ index + 1 }}</span>
                <select v-model.number="gains[index]" class="select select-sm min-h-11 min-w-0 flex-1">
                    <option :value="3">{{ en ? 'Full' : 'Полное' }}</option>
                    <option :value="1">{{ en ? 'Partial' : 'Частичное' }}</option>
                    <option :value="0">{{ en ? 'Irrelevant' : 'Нет' }}</option>
                </select>
            </label>
        </div>
        <p v-if="kind === 'mrr'" class="text-xs">
            {{ en ? 'The mean also includes a query with a match at rank 3 and one with no match.' : 'Среднее включает ещё два учебных запроса. У одного совпадение на третьем месте, у другого совпадений нет.' }}
        </p>
        <output class="block text-sm font-semibold">
            {{ metricNames[kind] }}{{ kind === 'mrr' ? '' : `@${cutoff}` }} =
            {{ scores[kind] === null ? (en ? 'undefined' : 'не определено') : scores[kind].toFixed(3) }}
        </output>
    </div>
</template>
