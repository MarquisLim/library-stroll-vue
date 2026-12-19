<script setup>
import { computed, onUnmounted, ref, watch } from 'vue'
import axios from 'axios'

const props = defineProps({
    id: Number, version: Number, revision: String, description: String, tags: Array, disabled: Boolean,
})
const emit = defineEmits(['apply'])
const loading = ref(false)
const pending = ref(null)
const selected = ref([])
const includeText = ref(false)
const error = ref('')
const additions = computed(() => pending.value?.tags.filter(tag =>
    !props.tags.some(current => current.toLowerCase() === tag.toLowerCase())) ?? [])
let controller
function discard() {
    controller?.abort()
    pending.value = null
    selected.value = []
    includeText.value = false
    loading.value = false
    error.value = ''
}
watch(() => [props.id, props.version, props.description, props.tags, props.disabled], discard, { deep: true })
onUnmounted(discard)
async function request() {
    if (loading.value || props.disabled) return
    discard()
    loading.value = true
    const active = new AbortController()
    controller = active
    try {
        const { data } = await axios.post('/studio/artworks/' + props.id + '/suggestions', {
            draft_version: props.version, revision: props.revision,
        }, { signal: active.signal })
        if (!active.signal.aborted) pending.value = data
    } catch (e) {
        if (!active.signal.aborted) error.value = e.response?.status === 409
            ? 'Работа изменилась. Скопируйте правки перед обновлением страницы.'
            : 'Подсказка недоступна. Можно продолжить вручную или повторить попытку.'
    } finally { if (!active.signal.aborted) loading.value = false }
}
function apply() {
    const result = { description: includeText.value ? pending.value.description : props.description,
        tags: [...props.tags, ...selected.value] }
    discard()
    emit('apply', result)
}
</script>

<template>
    <div class="min-w-0 space-y-3 rounded-2xl border border-primary/25 bg-primary/5 p-4 text-sm">
        <button v-if="!pending" type="button" class="btn btn-outline btn-primary h-auto min-h-11 whitespace-normal py-2"
                :disabled="disabled || loading" @click="request">
            <span v-if="loading" class="loading loading-spinner"></span>
            {{ loading ? 'Анализируем…' : error ? 'Повторить' : 'Предложить описание и теги' }}
        </button>
        <p v-if="error" role="alert">{{ error }}</p>
        <template v-if="pending">
            <div class="grid gap-4 break-words lg:grid-cols-2">
                <div class="min-w-0">
                    <b>Сейчас</b>
                    <p class="mt-2 whitespace-pre-line">{{ description || 'Без описания' }}</p>
                    <p class="mt-2">{{ tags.join(' · ') || 'Нет тегов' }}</p>
                </div>
                <div class="min-w-0">
                    <label class="flex items-center gap-2 font-semibold">
                        <input type="checkbox" v-model="includeText" class="checkbox checkbox-primary" /> Принять описание
                    </label>
                    <textarea v-model="pending.description" maxlength="5000" aria-label="Предложенное описание" class="textarea mt-2 w-full" rows="4"></textarea>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <label v-for="tag in additions" :key="tag" class="flex max-w-full items-center gap-2 rounded-xl bg-base-100 p-2">
                            <input type="checkbox" class="checkbox checkbox-sm checkbox-primary" :value="tag" v-model="selected" />
                            <span class="min-w-0 break-all">{{ tag }}</span>
                        </label>
                    </div>
                </div>
            </div>
            <p class="ui-muted">{{ pending.origin === 'metadata' ? 'Актуальный анализ изображения' : 'Новый анализ изображения' }}
                {{ pending.objects.length ? ' · ' + pending.objects.join(', ') : '' }}</p>
            <p v-if="tags.length + selected.length > 30" role="alert">Допускается до 30 тегов.</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary" @click="apply" :disabled="disabled || (!includeText && !selected.length) || tags.length + selected.length > 30">Применить выбранное</button>
                <button type="button" class="btn btn-ghost" @click="discard">Отклонить всё</button>
            </div>
        </template>
    </div>
</template>
