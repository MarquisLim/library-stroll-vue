<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import ProposalCheckout from './ProposalCheckout.vue'
import axios from 'axios'

const props = defineProps({ proposal: Object })
const emit = defineEmits(['updated', 'pending'])
const t = (ru, en) => props.proposal.criteria.locale === 'en' ? en : ru
const url = '/assistant/collections/' + props.proposal.id
const ids = computed(() => props.proposal.selected.map(row => row?.artwork_id))
const fields = row => ({ name: row?.name || '', description: row?.description || '', tags: row?.tags?.join(', ') || '' })
const draft = ref(fields(props.proposal.editor))
const suggestion = ref(null)
const replacing = ref(null)
const busy = ref(false)
const checkingOut = ref(false)
const locked = computed(() => busy.value || checkingOut.value)
const dirty = ref(false)
const pending = computed(() => dirty.value || locked.value)
const tags = computed(() => draft.value.tags.split(',').map(s => s.trim()).filter(Boolean))
const tagError = computed(() => {
    const values = tags.value
    if (values.length > 12) return t('Оставьте до 12 тегов.', 'Keep up to 12 tags.')
    if (values.some(tag => Array.from(tag).length > 60)) return t('Сократите каждый тег до 60 символов.', 'Limit each tag to 60 characters.')
    if (new Set(values.map(tag => tag.toLowerCase())).size !== values.length) {
        return t('Уберите повторяющиеся теги.', 'Remove duplicate tags.')
    }
    return ''
})
const error = ref('')
const notice = ref('')
const request = new AbortController()
let timer, dragged
watch(() => props.proposal.version, () => {
    draft.value = fields(props.proposal.editor)
    replacing.value = suggestion.value = null
})
function leave(event) {
    if (!dirty.value && !busy.value) return
    event.preventDefault()
    event.returnValue = ''
}
window.addEventListener('beforeunload', leave)
watch(pending, value => emit('pending', value), { flush: 'sync' })
// Inertia visits stay in the current document and do not trigger beforeunload.
const stopVisit = router.on('before', event => {
    if (!pending.value) return
    if (window.confirm(t('В редакторе есть незавершённые изменения. Уйти со страницы?',
        'There are pending changes in the editor. Leave this page?'))) return
    event.preventDefault()
    if (dirty.value && !locked.value) save()
})
onBeforeUnmount(() => {
    stopVisit()
    clearTimeout(timer)
    request.abort()
    window.removeEventListener('beforeunload', leave)
})
function queue() {
    dirty.value = true
    notice.value = ''
    error.value = ''
    clearTimeout(timer)
    timer = setTimeout(() => save(), 900)
}
async function save(selection = ids.value, applied = false) {
    if (locked.value || tagError.value) return false
    clearTimeout(timer)
    error.value = ''
    busy.value = true
    try {
        const { data } = await axios.patch(url, {
            ...draft.value, tags: tags.value,
            version: props.proposal.version, selection: selection.filter(Boolean), applied,
        }, { signal: request.signal })
        emit('updated', data)
        replacing.value = suggestion.value = null
        dirty.value = false
        notice.value = t('Черновик сохранён', 'Draft saved')
        return true
    } catch (e) {
        error.value = e.response?.status === 410
            ? t('Срок черновика истёк. Скопируйте правки и создайте новую подборку.', 'This draft expired. Copy your edits and start a new draft.')
            : e.response?.status === 409
            ? t('Состав или версия изменились. Скопируйте правки и обновите страницу.', 'The version changed. Copy edits and reload.')
            : t('Не удалось сохранить. Проверьте поля и повторите действие.', 'Save failed. Check fields and retry.')
    } finally { busy.value = false }
}
function move(from, to) {
    if (from == null || from === to) return
    const selection = [...ids.value]
    selection.splice(to, 0, selection.splice(from, 1)[0])
    save(selection).then(async ok => {
        await nextTick()
        if (ok) document.getElementById('pick-' + to)?.focus()
    })
}
function replace(id) {
    const selection = [...ids.value]
    selection[replacing.value] = id
    save(selection)
}
async function suggest(model) {
    if (dirty.value && !await save()) return
    await nextTick()
    busy.value = true
    error.value = ''
    try {
        const { data } = await axios.post(url + '/suggestion', { model, version: props.proposal.version }, { signal: request.signal })
        suggestion.value = data
    } catch { error.value = t('Подсказка недоступна. Поля можно заполнить вручную.', 'Suggestion unavailable. Edit manually.') }
    finally { busy.value = false }
}
function apply() {
    draft.value = fields(suggestion.value)
    dirty.value = true
    save(ids.value, true)
}
</script>

<template>
    <div class="space-y-5">
        <div class="space-y-5" :inert="checkingOut">
        <div class="flex flex-wrap items-center gap-2">
            <button v-for="key in ['first','mmr']" :key="key" class="btn btn-sm" :disabled="busy || !!tagError" @click="save(proposal.orders[key])">
                {{ key === 'first' ? t('По релевантности','By relevance') : t('Разнообразие · MMR','Diversity · MMR') }}
                · {{ proposal.orders.diversity[key] ?? '—' }}
            </button>
            <p class="ui-muted text-xs">{{ t('Число показывает среднее различие фактов. Кнопка заново выберет работы из резерва.', 'Mean distance between facts. Buttons rebuild the selection from all verified works.') }}</p>
        </div>
        <p v-if="error" role="alert" class="rounded-xl bg-error/10 p-3">{{ error }}</p>
        <p role="status" class="text-sm text-primary">
            {{ busy ? t('Обновляем…', 'Updating…') : dirty ? t('Есть несохранённые изменения', 'Unsaved changes') : notice }}
            <a v-if="tagError" href="#proposal-tags" class="link">{{ t('Исправить теги','Fix tags') }}</a>
        </p>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" :aria-busy="busy">
            <article v-for="(item,i) in proposal.selected" :key="item ? 'work'+item.artwork_id : 'missing'+i"
                     :id="'pick-'+i" tabindex="-1" class="min-w-0 scroll-mt-24 overflow-hidden rounded-2xl border border-base-300 bg-base-100"
                     :draggable="!busy && !tagError" @dragstart="dragged=i" @dragend="dragged=null" @dragover.prevent @drop.prevent="move(dragged,i)">
                <template v-if="item">
                    <img :src="item.image" alt="" loading="lazy" decoding="async" draggable="false" class="h-44 w-full object-cover" />
                    <div class="space-y-2 break-words p-4 pb-1">
                        <a :href="item.url" class="font-bold text-primary" target="_blank" rel="noopener">{{ i + 1 }}. {{ item.title || t('Без названия','Untitled') }} ↗</a>
                        <p class="text-sm">{{ item.summary }}</p>
                        <p class="text-xs font-semibold text-primary">✓ {{ item.checks.map(c => (c.kind === 'avoid' ? t('без ', 'without ') : '') + c.term).join(' · ') }}</p>
                    </div>
                </template>
                <p v-else class="p-4">{{ t('Недоступно. Удалите или замените.', 'Unavailable. Remove or replace.') }}</p>
                <fieldset :disabled="busy || !!tagError" class="flex flex-wrap gap-1 p-3">
                    <button class="btn btn-square btn-sm" :disabled="i===0" :aria-label="t('Раньше','Earlier')" @click="move(i,i-1)">↑</button>
                    <button class="btn btn-square btn-sm" :disabled="i===ids.length-1" :aria-label="t('Позже','Later')" @click="move(i,i+1)">↓</button>
                    <button class="btn btn-sm" :disabled="!proposal.reserve.length" @click="replacing = replacing===i ? null : i">{{ t('Заменить','Replace') }}</button>
                    <button class="btn btn-sm btn-ghost text-error" @click="save(ids.filter((_,j)=>j!==i))">{{ t('Удалить','Remove') }}</button>
                    <div v-if="replacing===i" class="max-h-64 w-full overflow-y-auto rounded-xl bg-base-200 p-2">
                        <button v-for="row in proposal.reserve" :key="row.artwork_id" class="flex w-full items-center gap-2 rounded-lg p-2 text-left text-sm hover:bg-base-100" @click="replace(row.artwork_id)">
                            <img :src="row.image" loading="lazy" class="h-14 w-14 rounded-lg object-cover" alt="" />{{ row.title }}
                        </button>
                    </div>
                </fieldset>
            </article>
        </div>
        <details v-if="proposal.reserve.length && ids.length < proposal.criteria.size" class="rounded-2xl border border-base-300 bg-base-100 p-4">
            <summary class="cursor-pointer font-semibold">{{ t('Добавить из резерва', 'Add from reserve') }} · {{ proposal.reserve.length }}</summary>
            <div class="mt-3 grid max-h-72 gap-2 overflow-y-auto sm:grid-cols-2">
                <button v-for="row in proposal.reserve" :key="row.artwork_id" :disabled="busy || !!tagError"
                        class="flex min-w-0 items-center gap-3 rounded-xl p-2 text-left hover:bg-base-200"
                        @click="save([...ids, row.artwork_id])">
                    <img :src="row.image" loading="lazy" alt="" class="h-14 w-14 shrink-0 rounded-lg object-cover" />
                    <span class="min-w-0 flex-1 break-words text-sm">{{ row.title || t('Без названия','Untitled') }}</span>
                    <span class="font-semibold text-primary">{{ t('Добавить', 'Add') }}</span>
                </button>
            </div>
        </details>
        <fieldset :aria-busy="busy" class="grid min-w-0 gap-4 rounded-3xl border border-base-300 bg-base-100 p-5">
            <h3 class="text-xl font-bold">{{ t('Оформление','Collection details') }}</h3>
            <p v-if="proposal.editor?.stale" class="text-sm">{{ t('Состав изменился. Проверьте оформление.', 'Selection changed. Review the details.') }}</p>
            <label>{{ t('Название','Name') }}<input class="input mt-1 w-full" :readonly="busy" v-model="draft.name" maxlength="255" @input="queue" /></label>
            <label>{{ t('Описание','Description') }}<textarea class="textarea mt-1 w-full" :readonly="busy" v-model="draft.description" maxlength="2000" @input="queue"></textarea></label>
            <label>{{ t('Теги через запятую','Comma-separated tags') }} · {{ tags.length }}/12
                <input id="proposal-tags" class="input mt-1 w-full scroll-mt-24" :readonly="busy" v-model="draft.tags" @input="queue"
                       :aria-invalid="!!tagError" :aria-describedby="tagError ? 'proposal-tag-error' : undefined" />
            </label>
            <p v-if="tagError" id="proposal-tag-error" role="alert" class="text-sm text-error">{{ tagError }}</p>
            <div class="flex flex-wrap gap-2">
                <button class="btn" :disabled="busy || !!tagError" @click="save()">{{ t('Сохранить черновик','Save draft') }}</button>
                <button class="btn btn-ghost" :disabled="busy || !!tagError || !ids.length" @click="suggest(false)">{{ t('Шаблон','Template') }}</button>
                <button class="btn btn-ghost" :disabled="busy || !!tagError || !ids.length" @click="suggest(true)">{{ t('Предложение модели','Model suggestion') }}</button>
            </div>
            <div v-if="suggestion" class="space-y-2 rounded-xl bg-base-200 p-4">
                <b>{{ suggestion.method === 'model' ? t('Модель','Model') : t('Шаблон','Template') }} · {{ suggestion.name }}</b>
                <p>{{ suggestion.description }}</p><p>{{ suggestion.tags.join(', ') }}</p>
                <button class="btn btn-primary" :disabled="busy" @click="apply">{{ t('Применить к черновику','Apply to draft') }}</button>
            </div>
        </fieldset>
        </div>
        <ProposalCheckout v-if="ids.length" :key="proposal.version" :proposal="proposal" :disabled="dirty || busy"
                          @busy="checkingOut = $event"
                          @conflict="row => emit('updated', row)" />
    </div>
</template>
