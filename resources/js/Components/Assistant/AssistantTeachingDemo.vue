<script setup>
import { computed, ref } from 'vue'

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
            <span v-for="index in 6" :key="index" class="rounded-md border border-base-300 bg-base-100 px-2 py-1 text-xs font-semibold">H{{ index }}</span>
            <span v-for="index in reserve" :key="index" class="rounded-md border border-primary/40 bg-primary/10 px-2 py-1 text-xs font-semibold text-primary">A{{ index }}</span>
        </div>
    </div>
</template>
