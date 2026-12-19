<script setup>
import { computed, ref, watch, onBeforeUnmount } from 'vue'
import axios from 'axios'

const props = defineProps({ cards: Array, locale: String, query: String, vector: Boolean })
const emit = defineEmits(['unavailable','draft'])
const t = (ru,en) => props.locale === 'en' ? en : ru
const labels = computed(() => ({
    colors: t('Палитра','Palette'), objects: t('Объекты','Objects'), styles: t('Стиль','Style'),
    medium: t('Техника','Medium'), composition: t('Композиция','Composition'),
}))
const sources = computed(() => ({ ...labels.value, summary: t('Описание','Summary'), themes: t('Темы','Themes'),
    tags_ru: t('Теги модели на русском','Model tags in Russian'), tags_en: t('Теги модели на английском','Model tags in English') }))
const empty = computed(() => t('Нет сведений','No information'))
const content = ref(null)
const loading = ref(false)
const failed = ref(false)
const pair = computed(() => props.cards.length === 2)
const status = state => state === 'confirmed' ? t('Подтверждено','Supported')
    : ['contradicted','irrelevant'].includes(state) ? t('Противоречие','Contradiction') : t('Не проверено','Unknown')
let active
function stop() {
    active?.abort()
    loading.value = false
}
onBeforeUnmount(stop)
async function load() {
    stop()
    const request = new AbortController()
    active = request
    failed.value = false
    loading.value = true
    content.value = null
    try {
        const { data } = await axios.post('/assistant/evidence', {
            ids: props.cards.map(c => c.artwork_id), query: props.query?.slice(0,500),
        }, { signal: request.signal })
        if (!request.signal.aborted) content.value = data
    } catch (error) {
        if (request.signal.aborted) return
        failed.value = true
        if ([403,404].includes(error.response?.status)) emit('unavailable')
    } finally { if (!request.signal.aborted) loading.value = false }
}
watch(() => props.cards.map(c=>c.artwork_id).join(','), () => {
    stop()
    content.value = null
    if (pair.value) load()
}, { immediate: true })
function removeCondition(term) {
    const pattern = term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
    emit('draft', props.query.replace(new RegExp('(?<![\\p{L}\\p{N}])'+pattern+'(?![\\p{L}\\p{N}])','iu'),'').replace(/\s+/g,' ').trim())
}
</script>

<template>
    <div class="min-w-0 space-y-2 break-words p-3 text-sm [overflow-wrap:anywhere]">
        <button v-if="!pair && !loading" type="button" class="min-h-10 font-semibold text-primary"
            :aria-expanded="!!content" @click="content ? content = null : load()">{{ t('Почему подходит?', 'Why this work?') }}</button>
        <button v-if="loading" class="btn btn-sm" @click="stop">{{ t('Отменить','Cancel') }}</button>
        <button v-if="!loading && !content && (failed || pair)" class="btn btn-sm" @click="load">{{ t('Повторить проверку','Retry check') }}</button>
        <p v-if="failed" role="alert">{{ t('Не удалось подтвердить доступность источников.','Could not verify source availability.') }}</p>
        <template v-if="content">
            <template v-if="pair">
                <h3 class="text-lg font-bold">{{ t('Сравнение по анализу изображений','Visual evidence comparison') }}</h3>
                <div class="grid grid-cols-2 gap-3">
                    <a v-for="(card,i) in cards" :key="card.artwork_id" :href="card.url" class="font-bold text-primary">
                        [{{ card.number }}] {{ content.cards[i].title }} · {{ t('Каталог','Catalog') }} #{{ card.artwork_id }}
                    </a>
                </div>
                <div v-for="(row,field) in content.contrast" :key="field" class="space-y-2 border-t border-base-300 py-2">
                    <b>{{ labels[field] }}</b>
                    <p v-if="row.shared.length" class="text-primary">{{ t('Общее','Shared') }} [{{ cards[0].number }}] [{{ cards[1].number }}] · {{ row.shared.join(', ') }}</p>
                    <div class="grid grid-cols-2 gap-3">
                        <p v-for="(key,i) in ['left','right']" :key="key">[{{ cards[i].number }}] {{ row[key].join(', ') || (row.shared.length ? '—' : empty) }}</p>
                    </div>
                </div>
                <p class="text-xs opacity-75">{{ t('Различия относятся к описаниям. Пропуск признака не доказывает его отсутствие.', 'Differences refer to recorded observations. Missing information does not prove absence.') }}</p>
            </template>
            <template v-else>
                <p>{{ t('Каталог','Catalog') }} #{{ content.cards[0].id }} · {{ content.cards[0].title }}</p>
                <p>{{ t('Авторские теги','Author tags') }} · {{ content.cards[0].tags.join(', ') || empty }}</p>
                <p v-if="content.cards[0].creator">{{ t('Атрибуция при импорте','Imported attribution') }} · {{ content.cards[0].creator }}</p>
                <p v-if="vector">{{ t('Векторное сходство помогает найти кандидатов. Условия проверяются отдельно.', 'Vector similarity retrieves candidates. Conditions are checked separately.') }}</p>
                <b class="block">{{ t('Проверка по анализу изображения','Visual analysis check') }}</b>
                <p v-if="!content.cards[0].checks.length">{{ t('Для этого запроса нет отдельного разбора условий.', 'No separate condition breakdown is available.') }}</p>
                <div v-for="(c,i) in content.cards[0].checks" :key="i" class="rounded-lg bg-base-200 p-2">
                    <b>{{ c.negative ? '− ' : '' }}{{ c.term }} · {{ status(c.state) }}</b>
                    <p class="mt-1 text-xs"><span v-if="sources[c.field]">{{ sources[c.field] }} · </span>{{ c.excerpt || empty }}</p>
                    <button v-if="c.state==='insufficient_evidence' && !c.negative && query?.toLowerCase().includes(c.term.toLowerCase())"
                        class="min-h-10 text-xs font-bold text-primary" @click="removeCondition(c.term)">{{ t('Подготовить запрос без этого условия','Draft without this condition') }}</button>
                </div>
                <p v-for="(label,key) in labels" :key="key">{{ label }} · {{ content.cards[0].visual[key].join(', ') || empty }}</p>
            </template>
        </template>
    </div>
</template>
