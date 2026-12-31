<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import ProposalEditor from '@/Components/Assistant/ProposalEditor.vue'
import ProposalDrafts from '@/Components/Assistant/ProposalDrafts.vue'
import axios from 'axios'
import AppLayout from '@/Layouts/AppLayout.vue'

const props = defineProps({ proposalId: String })
const base = '/assistant/collections'
const form = reactive({ topic: '', size: 10, locale: 'ru', required: '', excluded: '', diverse: false })
const proposal = ref(null)
const interpretation = ref(null)
const busy = ref(false)
const error = ref('')
const t = (ru, en) => form.locale === 'en' ? en : ru
const interpreted = computed(() => interpretation.value || proposal.value?.criteria)
const count = computed(() => proposal.value?.selected.filter(Boolean).length || 0)

const checking = ref(null)
const observed = ref({})
let visionRequest
function cancelVision() {
    visionRequest?.abort()
    checking.value = null
}
onBeforeUnmount(cancelVision)
async function verify(item) {
    const id = item.artwork_id
    const version = proposal.value.version
    cancelVision()
    const request = new AbortController()
    visionRequest = request
    checking.value = id
    delete observed.value[id]
    try {
        const { data } = await axios.post(base + '/' + props.proposalId + '/verify', { artwork: id, version }, { signal: request.signal })
        if (!request.signal.aborted && proposal.value.version === version) observed.value[id] = data
    } catch (e) {
        if (!request.signal.aborted) {
            if ([404,409,410].includes(e.response?.status)) {
                observed.value = {}
                proposal.value = null
                await load()
            } else observed.value[id] = { error: true }
        }
    } finally { if (!request.signal.aborted) checking.value = null }
}

async function run(action) {
    if (busy.value) return
    busy.value = true
    error.value = ''
    try { await action() }
    catch (e) {
        error.value = e.response?.data?.errors?.conflict?.[0]
            || (e.response?.status === 410 ? t('Срок предложения истёк.', 'This proposal has expired.')
            : e.response?.status === 422 ? t('Проверьте тему и условия. До 12 признаков.', 'Check the topic and conditions. Up to 12 terms.')
            : t('Не удалось выполнить действие. Повторите попытку.', 'The request failed. Please retry.'))
    } finally { busy.value = false }
}
function load() {
    return run(async () => {
        proposal.value = (await axios.get(base + '/' + props.proposalId + '/data')).data
        Object.assign(form, proposal.value.criteria)
    })
}
function submit() {
    return run(async () => {
        const { data } = await axios.post(base, { ...form, interpret: !interpretation.value })
        if (data.id) location.assign(base + '/' + data.id)
        else interpretation.value = data
    })
}
onMounted(() => {
    if (props.proposalId) return load()
    const seed = new URLSearchParams(location.hash.slice(1))
    form.required = seed.get('required') || ''
    form.excluded = seed.get('excluded') || ''
    form.topic = seed.get('topic') || ''
    form.locale = seed.get('lang') === 'en' ? 'en' : 'ru'
    form.size = Number(form.topic.match(/\b(10|20|50)\b/)?.[0] || 10)
    if (location.hash) history.replaceState(history.state, '', location.pathname)
})
</script>

<template>
    <AppLayout :title="t('Собрать коллекцию', 'Build a collection')">
        <main class="mx-auto max-w-6xl space-y-5 px-4 pb-32 pt-6 sm:px-8 sm:pt-10">
            <nav class="flex flex-wrap justify-between gap-3 text-sm font-semibold text-primary">
                <a href="/assistant">← {{ t('Ассистент', 'Assistant') }}</a>
                <a v-if="proposalId" :href="base">{{ t('Мои черновики', 'My drafts') }}</a>
            </nav>
            <header class="space-y-2">
                <h1 class="text-3xl font-bold tracking-tight">{{ t('Собрать коллекцию', 'Build a collection') }}</h1>
                <p v-if="proposal" class="ui-muted text-sm">{{ t('Черновик доступен до', 'Draft available until') }}
                    <time :datetime="proposal.expires_at">{{ new Date(proposal.expires_at).toLocaleString(form.locale) }}</time>
                </p>
                <p v-else class="ui-muted text-sm">{{ t('Только изображения · Приватный черновик на 24 часа', 'Images only · Private draft for 24 hours') }}</p>
            </header>
            <p v-if="error" role="alert" class="rounded-xl bg-error/10 p-4">{{ error }}
                <button v-if="proposalId && !proposal" class="btn btn-sm" @click="load">{{ t('Повторить', 'Retry') }}</button>
            </p>
            <form v-if="!proposalId || proposal" class="rounded-3xl border border-base-300 bg-base-100 p-5 sm:p-7"
                  @submit.prevent="submit" @input="interpretation = null; error = ''">
                <fieldset :disabled="busy" class="grid min-w-0 gap-4 sm:grid-cols-2">
                    <label class="sm:col-span-2">{{ t('Тема', 'Topic') }}
                        <input v-model="form.topic" class="input mt-1 w-full" required maxlength="500"
                            :placeholder="t('Собери 10 разных горных озёр без людей', 'Collect 10 different mountain lakes without people')" />
                    </label>
                    <label>{{ t('Язык', 'Language') }}
                        <select v-model="form.locale" class="select mt-1 w-full"><option value="ru">Русский</option><option value="en">English</option></select>
                    </label>
                    <label>{{ t('Количество работ', 'Number of works') }}
                        <select v-model.number="form.size" class="select mt-1 w-full"><option v-for="n in [10,20,50]" :key="n">{{ n }}</option></select>
                    </label>
                    <label>{{ t('Обязательно', 'Required') }}
                        <input v-model="form.required" class="input mt-1 w-full" maxlength="300" :placeholder="t('Через запятую', 'Comma-separated')" />
                    </label>
                    <label>{{ t('Исключить', 'Exclude') }}
                        <input v-model="form.excluded" class="input mt-1 w-full" maxlength="300" :placeholder="t('Например, люди', 'For example, people')" />
                    </label>
                    <label class="flex items-center gap-3 sm:col-span-2"><input type="checkbox" v-model="form.diverse" class="toggle toggle-primary" />{{ t('Предпочитать разнообразие', 'Prefer variety') }}</label>
                    <div v-if="interpretation" class="space-y-2 break-words rounded-xl bg-primary/10 p-4 sm:col-span-2">
                        <b>{{ t('Проверим условия', 'Conditions to verify') }} · {{ interpreted.size }}</b>
                        <p>+ {{ interpreted.must.join(' · ') }}</p>
                        <p v-if="interpreted.avoid.length">− {{ interpreted.avoid.join(' · ') }}</p>
                        <p class="text-sm">{{ t('Отсутствие признака нужно подтвердить явно.', 'Absence requires explicit evidence.') }}</p>
                    </div>
                    <button class="btn btn-primary justify-self-start">
                        <span v-if="busy" class="loading loading-spinner"></span>
                        {{ interpretation ? t('Подобрать работы', 'Find works') : t('Проверить условия', 'Review conditions') }}
                    </button>
                </fieldset>
            </form>
            <ProposalDrafts v-if="!proposalId" :locale="form.locale" />
            <p v-if="busy" role="status" class="text-sm">{{ t('Обрабатываем запрос…', 'Working…') }}</p>
            <section v-if="proposal" class="space-y-4">
                <h2 class="text-2xl font-bold">{{ t('Подходят', 'Matches') }} {{ count }} {{ t('из', 'of') }} {{ proposal.criteria.size }}</h2>
                <p class="ui-muted text-sm">
                    {{ t('Кандидаты', 'Candidates') }} {{ proposal.metrics.ranked }}/{{ proposal.metrics.budget }} ·
                    {{ t('Дубли', 'Duplicates') }} {{ proposal.metrics.duplicates }} ·
                    {{ t('Противоречия', 'Conflicts') }} {{ proposal.metrics.contradicted }} ·
                    {{ t('Мало данных', 'Insufficient evidence') }} {{ proposal.metrics.unknown }}
                </p>
                <p v-if="proposal.metrics.limited" role="status" class="rounded-xl bg-warning/15 p-3">{{ t('Векторный поиск недоступен. Проверены текстовые совпадения.', 'Vector search unavailable. Only text matches checked.') }}</p>
                <p v-if="count < proposal.criteria.size" class="text-sm">{{ t('Подтверждены не все условия или не хватило доступных работ. Уточните запрос выше.', 'Not enough verified works. Adjust the conditions above.') }}</p>
                <a v-if="proposal.editor?.saved_id" class="btn btn-primary" :href="'/collections/' + proposal.editor.saved_id">
                    {{ t('Открыть сохранённую коллекцию', 'Open saved collection') }}
                </a>
                <p v-else-if="proposal.outdated" role="alert">{{ t('Правила проверки изменились. Проверьте условия и повторите подбор.', 'Verification rules changed. Review the conditions and run again.') }}</p>
                <ProposalEditor v-else-if="proposal.metrics.confirmed" :key="proposal.id" :proposal="proposal" @updated="proposal = $event" />
                <details v-if="proposal.possible.length" class="rounded-2xl bg-base-100 p-5">
                    <summary class="cursor-pointer font-semibold">{{ t('Возможные совпадения вне подборки', 'Unverified works outside selection') }} · {{ proposal.possible.length }}</summary>
                    <div v-for="item in proposal.possible" :key="item.artwork_id" class="mt-3 text-sm">
                        <a :href="item.url" class="link">{{ item.title }}</a> · {{ t('Не подтверждено', 'Unverified') }}
                        {{ item.checks.filter(c => c.state === 'unknown').map(c => (c.kind === 'avoid' ? '− ' : '') + c.term).join(', ') }}
                        <div class="mt-2">
                            <button v-if="checking === item.artwork_id" class="btn btn-sm" @click="cancelVision">{{ t('Отменить','Cancel') }}</button>
                            <button v-else class="btn btn-sm btn-outline" :disabled="!!checking" @click="verify(item)">{{ t('Проверить по изображению','Check image') }}</button>
                            <p v-if="observed[item.artwork_id]?.error" role="alert">{{ t('Проверка недоступна. Повторите позже (до трёх запросов в минуту).','Check unavailable. Retry later (three per minute).') }}</p>
                            <div v-else-if="observed[item.artwork_id]" class="mt-2 break-words rounded-xl bg-base-200 p-3">
                                <b>{{ t('Вывод модели · отдельно от данных каталога','Model observation · separate from catalog data') }}</b>
                                <p>{{ observed[item.artwork_id].summary }}</p>
                                <p v-for="c in observed[item.artwork_id].checks" :key="c.kind+c.term">
                                    {{ c.kind === 'avoid' ? '− ' : '+ ' }}{{ c.term }} · {{ c.state === 'confirmed' ? t('Подтверждено','Supported') : c.state === 'contradicted' ? t('Противоречие','Conflict') : t('Мало данных','Unknown') }}
                                </p>
                            </div>
                        </div>
                    </div>
                </details>
            </section>
        </main>
    </AppLayout>
</template>
