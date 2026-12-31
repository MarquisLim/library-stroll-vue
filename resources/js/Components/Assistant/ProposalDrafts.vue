<script setup>
import axios from 'axios'
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { ClockIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ locale: String })
const t = (ru, en) => props.locale === 'en' ? en : ru
const base = '/assistant/collections'
const request = new AbortController()
const items = ref([])
const page = ref(1)
const hasMore = ref(false)
const loading = ref(false)
const error = ref('')
const target = ref(null)
const dialog = ref(null)
const expiry = value => new Date(value).toLocaleString(props.locale, {
    month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
})

async function load(number = 1) {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const { data } = await axios.get(base + '/drafts', { params: { page: number }, signal: request.signal })
        items.value = data.drafts
        page.value = data.page
        hasMore.value = data.has_more
    } catch (e) {
        if ([401, 403, 419].includes(e.response?.status)) items.value = []
        error.value = t('Не удалось загрузить черновики.', 'Drafts could not be loaded.')
    } finally {
        loading.value = false
    }
}

function confirmRemoval(item) {
    target.value = item
    dialog.value.showModal()
}

async function discard() {
    if (loading.value || !target.value) return
    const { id, version } = target.value
    loading.value = true
    error.value = ''
    let changed = false
    try {
        await axios.delete(base + '/' + id, { data: { version }, signal: request.signal })
    } catch (e) {
        changed = [409, 404, 410].includes(e.response?.status)
        if (!changed) {
            error.value = t('Не удалось удалить черновик.', 'Could not discard this draft.')
            return
        }
    } finally {
        loading.value = false
        dialog.value?.close()
    }
    items.value = items.value.filter(item => item.id !== id)
    await load(items.value.length ? page.value : Math.max(1, page.value - 1))
    if (changed && !error.value) error.value = t('Черновик изменился или больше недоступен. Список обновлён.', 'The draft changed or expired. The list was refreshed.')
}

onMounted(() => load())
onBeforeUnmount(() => request.abort())
</script>

<template>
    <section v-if="items.length || error || loading || page > 1" class="rounded-3xl border border-base-300 bg-base-100 p-5 sm:p-7" :aria-busy="loading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="flex items-center gap-2 text-lg font-bold">
                <ClockIcon class="h-5 w-5 text-primary" aria-hidden="true" />
                {{ t('Продолжить подборку', 'Resume a draft') }}
            </h2>
            <span v-if="loading" role="status" class="loading loading-spinner loading-sm" :aria-label="t('Загрузка', 'Loading')" />
            <div v-if="page > 1 || hasMore" class="flex items-center gap-2 text-sm">
                <button class="btn btn-ghost" :disabled="loading || page <= 1" @click="load(page - 1)">{{ t('Назад', 'Previous') }}</button>
                {{ page }}
                <button class="btn btn-ghost" :disabled="loading || !hasMore" @click="load(page + 1)">{{ t('Дальше', 'Next') }}</button>
            </div>
        </div>
        <p v-if="error" role="alert" class="mt-3 text-sm">{{ error }}
            <button class="btn btn-ghost text-primary" :disabled="loading" @click="load(page)">{{ t('Обновить', 'Refresh') }}</button>
        </p>
        <ul class="mt-2 divide-y divide-base-300">
            <li v-for="item in items" :key="item.id" class="flex items-center gap-3">
                <a :href="base + '/' + item.id" class="min-w-0 flex-1 rounded-lg py-3 hover:text-primary">
                    <span class="line-clamp-2 break-words font-semibold">{{ item.topic }}</span>
                    <span class="ui-muted mt-1 block text-xs">
                        {{ t('Выбрано', 'Selected') }} {{ item.selected }}/{{ item.size }} ·
                        {{ t('до', 'until') }} <time :datetime="item.expires_at">{{ expiry(item.expires_at) }}</time>
                    </span>
                </a>
                <button class="ui-icon-button h-11 w-11 shrink-0 hover:text-error" :disabled="loading"
                        :aria-label="t('Удалить черновик ', 'Discard draft ') + item.topic" @click="confirmRemoval(item)">
                    <TrashIcon class="h-5 w-5" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <dialog ref="dialog" class="modal" aria-labelledby="discard-title" @close="target = null">
            <div class="modal-box">
                <h3 id="discard-title" class="text-xl font-bold">{{ t('Удалить черновик?', 'Discard this draft?') }}</h3>
                <p class="mt-3 break-words">{{ target?.topic }}</p>
                <p class="ui-muted mt-2 text-sm">{{ t('Восстановить подборку будет нельзя. Сохранённые коллекции останутся на месте.', 'This draft cannot be restored. Saved collections will stay intact.') }}</p>
                <div class="modal-action">
                    <button class="btn" autofocus :disabled="loading" @click="dialog.close()">{{ t('Отмена','Cancel') }}</button>
                    <button class="btn btn-error" :disabled="loading" @click="discard">{{ t('Удалить','Discard') }}</button>
                </div>
            </div>
        </dialog>
    </section>
</template>
