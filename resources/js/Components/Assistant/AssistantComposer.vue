<script setup>
import { ArrowUpIcon, StopIcon } from '@heroicons/vue/24/solid'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { assistantQueryLimit } from '../../composables/useAssistantSearch.js'

const draft = defineModel({ type: String, required: true })
const props = defineProps({ pending: Boolean, canSend: Boolean, locale: String, limit: { type: Number, default: assistantQueryLimit } })
const en = computed(() => props.locale === 'en')
const emit = defineEmits(['send', 'cancel'])
const input = ref(null)
const length = computed(() => Array.from(draft.value).length)
let resizeObserver
let measuredWidth

function resize() {
    input.value.style.height = 'auto'
    input.value.style.height = `${input.value.scrollHeight}px`
}

function update(event) {
    if (event.isComposing) return
    const value = event.target.value
    const limited = Array.from(value).slice(0, props.limit).join('')
    if (limited !== value) event.target.value = limited
    draft.value = limited
}

function handleEnter(event) {
    if (event.shiftKey || event.isComposing || event.keyCode === 229) return
    event.preventDefault()
    if (!event.repeat) emit('send')
}

defineExpose({ focus: () => {
    input.value?.focus({ preventScroll: true })
    input.value?.setSelectionRange(draft.value.length, draft.value.length)
} })
onMounted(() => {
    resize()
    resizeObserver = new ResizeObserver(([{ contentRect }]) => {
        if (contentRect.width === measuredWidth) return
        measuredWidth = contentRect.width
        resize()
    })
    resizeObserver.observe(input.value)
})
onUnmounted(() => resizeObserver?.disconnect())
watch(draft, resize, { flush: 'post' })
</script>

<template>
    <form class="rounded-2xl border border-base-300 bg-base-100 p-2 shadow-[var(--ui-shadow)] focus-within:border-primary/55 sm:p-3" @submit.prevent="emit('send')">
        <label for="assistant-query" class="sr-only">{{ en ? 'Message' : 'Сообщение' }}</label>
        <textarea
            id="assistant-query"
            ref="input"
            :value="draft"
            rows="1"
            maxlength="1000"
            enterkeyhint="send"
            class="block max-h-28 min-h-11 w-full resize-none overflow-y-auto rounded-xl border-0 bg-transparent px-2.5 py-2 text-base leading-relaxed text-base-content placeholder:text-base-content/65 focus:outline-none focus:ring-0"
            :placeholder="en ? 'Describe the images you want to find…' : 'Опишите изображения, которые хотите найти…'"
            aria-describedby="assistant-query-hint"
            @input="update"
            @compositionend="update"
            @keydown.enter="handleEnter"
        ></textarea>
        <div class="flex items-end justify-between gap-1 px-0.5 pt-1 sm:px-1.5">
            <div class="min-w-0 flex-1"><slot name="tools" /></div>
            <span id="assistant-query-hint" class="sr-only">{{ length }} / {{ limit }}
                {{ en ? 'characters. Enter to send. Shift+Enter for a new line.' : 'символов. Enter отправляет сообщение. Shift+Enter добавляет строку.' }}
            </span>
            <span v-if="length >= limit * 0.9" class="hidden shrink-0 self-center text-xs tabular-nums text-base-content/75 sm:inline" aria-hidden="true">{{ length }} / {{ limit }}</span>
            <button
                v-if="pending"
                type="button"
                class="btn btn-ghost min-h-11 w-11 shrink-0 rounded-xl p-0 text-primary"
                :aria-label="en ? 'Stop waiting' : 'Отменить ожидание'"
                :title="en ? 'Stop waiting' : 'Отменить ожидание'"
                @click="emit('cancel')"
            >
                <StopIcon class="h-5 w-5" aria-hidden="true" />
            </button>
            <button v-else type="submit" class="btn btn-primary min-h-11 w-11 shrink-0 rounded-xl p-0" :disabled="!canSend"
                    :aria-label="en ? 'Send message' : 'Отправить запрос'">
                <ArrowUpIcon class="h-5 w-5" aria-hidden="true" />
            </button>
        </div>
    </form>
</template>
