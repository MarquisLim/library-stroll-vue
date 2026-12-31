<script setup>
import { computed, ref } from 'vue'
import axios from 'axios'

const props = defineProps({ proposal: Object, disabled: Boolean })
const emit = defineEmits(['conflict', 'busy'])
const t = (ru, en) => props.proposal.criteria.locale === 'en' ? en : ru
const target = ref(null)
const fields = ref([])
const privacy = ref(true)
const preview = ref(null)
const busy = ref(false)
const error = ref('')
const labels = computed(() => ({
    name: t('Название','Name'), description: t('Описание','Description'),
    tags: t('Теги','Tags'), is_private: t('Видимость','Visibility'),
}))
const groups = computed(() => ({
    new: t('Добавятся','To add'), existing: t('Уже добавлены','Already included'),
    unavailable: t('Недоступны по номеру в списке','Unavailable positions'),
}))
function reset() {
    preview.value = null
    error.value = ''
}
function changeTarget() {
    reset()
    fields.value = []
    privacy.value = props.proposal.collections.find(c => c.id === target.value)?.is_private ?? true
}
async function submit(confirm) {
    if (busy.value || props.disabled) return
    busy.value = true
    emit('busy', true)
    error.value = ''
    const url = '/assistant/collections/' + props.proposal.id
    const params = { target: target.value, fields: fields.value, private: privacy.value, version: props.proposal.version }
    try {
        if (!confirm) {
            preview.value = (await axios.post(url + '/preview', params)).data
        } else {
            const { data } = await axios.post(url + '/confirm', {
                ...params, key: preview.value.key, token: preview.value.token,
            })
            location.assign('/collections/' + data.collection_id)
        }
    } catch (e) {
        const status = e.response?.status
        if (status === 409) {
            const data = e.response.data
            if (data.proposal) emit('conflict', data.proposal)
            preview.value = data.preview || null
            error.value = t('Данные изменились. Проверьте состав и подтвердите заново.', 'Data changed. Review before confirming again.')
        } else if (status === 410) {
            reset()
            error.value = t('Срок черновика истёк. Начните новую подборку.', 'This draft expired. Start a new draft.')
        } else if (status === 404 || status === 422) {
            reset()
            error.value = t('Проверьте название и доступ к коллекции.', 'Check the name and collection access.')
        } else error.value = t('Ответ не получен. Повторите запрос.', 'No response. Retry the request.')
    } finally {
        busy.value = false
        emit('busy', false)
    }
}
</script>

<template>
    <fieldset class="grid min-w-0 gap-4 rounded-3xl border border-primary/25 bg-base-100 p-5" :disabled="disabled || busy">
        <h3 class="text-xl font-bold">{{ t('Сохранение коллекции','Save collection') }}</h3>
        <label>{{ t('Куда добавить работы','Destination') }}
            <select v-model="target" class="select mt-1 w-full" @change="changeTarget">
                <option :value="null">{{ t('Новая коллекция','New collection') }}</option>
                <option v-for="c in proposal.collections" :value="c.id" :key="c.id">{{ c.name }} {{ c.is_private ? '🔒' : '' }}</option>
            </select>
        </label>
        <div v-if="target" class="space-y-2">
            <p>{{ t('Изменить только отмеченные поля','Update only checked fields') }}</p>
            <div class="flex flex-wrap gap-4">
                <label v-for="(label,key) in labels" :key="key" class="flex items-center gap-2">
                    <input type="checkbox" class="checkbox checkbox-primary" :value="key" v-model="fields" @change="reset" />{{ label }}
                </label>
            </div>
        </div>
        <label v-if="!target || fields.includes('is_private')" class="flex items-center gap-2">
            <input type="checkbox" class="toggle toggle-primary" v-model="privacy" @change="reset" />
            {{ t('Приватная коллекция','Private collection') }}
        </label>
        <p v-if="error" role="alert" class="text-error">{{ error }}</p>
        <button class="btn btn-outline justify-self-start" @click="submit(false)">{{ t('Предпросмотр','Preview') }}</button>
        <span v-if="busy" class="loading loading-spinner"></span>
        <div v-if="preview" class="space-y-3 break-words rounded-2xl bg-base-200 p-4">
            <b>{{ preview.changes.name ?? preview.current?.name }} ·
                {{ (preview.changes.is_private ?? preview.current?.is_private) ? t('Приватная','Private') : t('Публичная','Public') }}</b>
            <p>{{ 'description' in preview.changes ? preview.changes.description : preview.current?.description }}</p>
            <p>{{ (preview.changes.tags ?? preview.current?.tags)?.join(', ') }}</p>
            <div v-for="(label,key) in groups" :key="key">
                <p class="font-semibold">{{ label }} · {{ preview[key].length }}</p>
                <p class="text-sm">{{ preview[key].map(row => key==='unavailable' ? row : row.title).join(' · ') }}</p>
            </div>
            <button v-if="preview.key && !preview.unavailable.length" class="btn btn-primary h-auto min-h-12 whitespace-normal py-2"
                    @click="submit(true)">{{ t('Подтвердить сохранение', 'Confirm save') }} · {{ proposal.selected.length }}</button>
            <p v-else-if="preview.unavailable.length">{{ t('Удалите или замените недоступные работы.', 'Remove or replace unavailable works.') }}</p>
        </div>
    </fieldset>
</template>
