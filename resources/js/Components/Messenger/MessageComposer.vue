<template>
    <div v-if="!isBlockedByThem" class="composer border-t border-base-300 p-4 space-y-2" id="message-composer">
        <!-- Блок цитаты -->
        <div v-if="replyToLocal" class="flex items-center p-2 bg-base-200 rounded">
      <span class="text-sm truncate flex-1">
        {{ replyToLocal.body || replyToLocal.artwork?.title || replyToLocal.attachments?.[0]?.path?.split('/').pop() || 'Сообщение' }}
      </span>
            <button @click="clearReply" :disabled="sending" aria-label="Отменить ответ" class="btn btn-xs btn-ghost">
                <XMarkIcon class="w-4 h-4" />
            </button>
        </div>

        <!-- Поле ввода текста -->
        <textarea
            v-model="body"
            rows="2"
            @keydown.enter="handleEnter"
            aria-label="Сообщение"
            maxlength="10000"
            :disabled="sending"
            class="textarea textarea-bordered w-full resize-none"
            placeholder="Сообщение…"
        />

        <!-- Превью загруженных файлов -->
        <div v-if="files.length" class="flex flex-wrap gap-2">
            <div
                v-for="f in files"
                :key="f.id"
                class="flex items-center bg-base-200 rounded p-2 space-x-2 w-full sm:w-auto"
            >
                <div v-if="f.mime.startsWith('image/')" class="w-12 h-12">
                    <img :src="f.url" alt="" class="w-full h-full object-cover rounded" />
                </div>
                <div v-else class="flex items-center justify-center w-12 h-12 bg-base-300 rounded">
                    <PaperClipIcon class="w-6 h-6 text-base-content/70" />
                </div>
                <div class="flex-1 min-w-0">
                    <div class="truncate text-xs font-medium" :title="f.name">{{ f.name }}</div>
                    <div class="text-[10px] text-base-content/50">{{ formatBytes(f.size) }}</div>
                    <div class="text-[10px] text-base-content/50">{{ getFileType(f.mime) }}</div>
                </div>
                <button @click="removeFile(f.id)" :aria-label="'Убрать ' + f.name" :disabled="sending" class="self-start">
                    <XMarkIcon class="w-4 h-4 text-red-500" />
                </button>
            </div>
        </div>

        <!-- Сообщение об ошибке и прогресс-бар -->
        <div v-if="uploadError" role="alert" class="text-sm text-error">
            {{ uploadError }}
        </div>
        <div v-if="uploading" class="flex items-center gap-3">
            <progress class="progress progress-primary flex-1" :value="uploadProgress || undefined" max="100" aria-label="Загрузка вложения" />
            <button class="btn btn-ghost btn-sm" @click="upload?.abort()">Отмена</button>
        </div>

        <!-- Кнопки загрузки и отправки -->
        <div class="flex items-center gap-2 flex-wrap">
            <button class="btn btn-sm btn-ghost flex items-center gap-1" aria-label="Прикрепить файл"
                    :disabled="sending || uploading || files.length >= 20" @click="fileInput.click()">
                <PaperClipIcon class="w-5 h-5" />
                <span class="hidden sm:inline">Вложение</span>
            </button>
            <input ref="fileInput" type="file" class="hidden" @change="onFile" />
            <span class="hidden text-xs text-base-content/65 md:inline">Shift + Enter для новой строки</span>
            <button class="ml-auto btn btn-primary btn-sm flex items-center gap-1" aria-label="Отправить сообщение" @click="send" :disabled="!canSend">
                <ArrowUpTrayIcon class="w-5 h-5 rotate-45" />
                <span class="hidden sm:inline">Отправить</span>
            </button>
        </div>
    </div>

    <div v-else class="text-sm text-center text-base-content/50 py-4">
        Вы не можете отправлять сообщения, так как вас заблокировали
    </div>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { usePage } from '@inertiajs/vue3'
import {
    PaperClipIcon,
    ArrowUpTrayIcon,
    XMarkIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
    conversationId: Number,
    replyTo: { type: Object, default: null }
})
const emit = defineEmits(['sent'])

const body = ref('')
const files = ref([])
const uploadProgress = ref(0)
const uploadError = ref(null)
const fileInput = ref(null)
const uploading = ref(false)
let upload
onBeforeUnmount(() => upload?.abort())
const replyToLocal = ref(null)
const sending = ref(false)

const conversation = usePage().props.conversation
const authId = usePage().props.auth.user.id

const otherUser = computed(() =>
    conversation?.users?.find(u => u.id !== authId)
)
const isBlockedByThem = computed(() =>
    conversation?.type === 'dialog' && otherUser.value?.has_blocked_me === true
)
const canSend = computed(() => !sending.value && !uploading.value && !isBlockedByThem.value
    && (!!body.value.trim() || files.value.length > 0))

// Слежка за replyTo из родителя
watch(
    () => props.replyTo,
    newMsg => {
        replyToLocal.value = newMsg
        if (newMsg) {
            const composer = document.getElementById('message-composer')
            if (composer) composer.scrollIntoView({ behavior: 'smooth', block: 'end' })
        }
    },
    { immediate: true }
)

function clearReply() {
    replyToLocal.value = null
    emit('sent', null)
}

function handleEnter(event) {
    if (event.shiftKey || event.isComposing || event.keyCode === 229) return
    event.preventDefault()
    if (!event.repeat) send()
}

async function send() {
    if (!canSend.value) return
    uploadError.value = ''
    sending.value = true
    try {
        const { data: msg } = await axios.post(
            `/messenger/conversations/${props.conversationId}/messages`, {
                body: body.value,
                reply_to_id: replyToLocal.value?.id || null,
                attachments: files.value.map(f => f.id)
            }
        )

        body.value = ''
        files.value = []
        replyToLocal.value = null
        emit('sent', msg)
    } catch (e) {
        uploadError.value = e.response?.status === 403
            ? 'Отправка в этот чат недоступна.'
            : e.response?.status === 422
                ? 'Проверьте текст и вложения. Уже использованный файл нужно прикрепить заново.'
                : 'Отправка не подтверждена. Проверьте переписку перед повтором.'
    } finally {
        sending.value = false
    }
}

async function onFile(e) {
    uploadError.value = null
    uploadProgress.value = 0

    const file = e.target.files[0]
    e.target.value = ''
    if (!file || sending.value || uploading.value || files.value.length >= 20) return

    const maxBytes = 20 * 1024 * 1024
    if (file.size > maxBytes) {
        uploadError.value = 'Файл превышает 20 МБ'
        return
    }

    const fd = new FormData()
    fd.append('file', file)
    upload = new AbortController()
    uploading.value = true

    try {
        const response = await axios.post(
            '/messenger/attachments',
            fd,
            {
                signal: upload.signal,
                onUploadProgress: progressEvent => {
                    if (progressEvent.total) {
                        uploadProgress.value = Math.round((progressEvent.loaded * 100) / progressEvent.total)
                    }
                }
            }
        )

        files.value.push({ ...response.data, name: file.name })
    } catch (err) {
        if (axios.isCancel(err)) return
        if (err.response?.data?.errors?.file?.length) {
            uploadError.value = err.response.data.errors.file[0]
        } else {
            uploadError.value = 'Ошибка при загрузке'
        }
    } finally {
        uploading.value = false
        uploadProgress.value = 0
    }
}

function removeFile(id) {
    files.value = files.value.filter(f => f.id !== id)
}

function getFileType(mime) {
    return mime.split('/')[1] || mime
}

function formatBytes(bytes) {
    if (bytes === 0) return '0 B'
    const k = 1024
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB']
    const i = Math.floor(Math.log(bytes) / Math.log(k))
    return `${(bytes / Math.pow(k, i)).toFixed(2)} ${sizes[i]}`
}
</script>

<style scoped>
/* В мобильной версии нам важно, чтобы превью красиво сжимались */
@media (max-width: 640px) {
    .composer .flex-wrap > div {
        flex: 1 1 100%;
    }
}
</style>
