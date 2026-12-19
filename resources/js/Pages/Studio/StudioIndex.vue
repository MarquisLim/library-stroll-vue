<script setup>
import { computed, ref, onMounted, onBeforeUnmount, watch } from 'vue'
import { usePage, Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import { useDraftSaves } from '@/composables/useDraftSaves'

import DashboardLayout from '@/Layouts/DashboardLayout.vue'
import WorkspaceHeader from '@/Components/Workspace/WorkspaceHeader.vue'

defineOptions({ layout: DashboardLayout })
import StudioDraftList from '@/Components/Studio/StudioDraftList.vue'
import StudioDraftForm from '@/Components/Studio/StudioDraftForm.vue'
import CollectionSelector from '@/Components/Collections/CollectionSelector.vue'
import CreateCollectionModal from '@/Components/Collections/CreateCollectionModal.vue'
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import { useArtworkActions } from '@/stores/useArtworkActions'

// initial data
const { drafts: initialDrafts, collections: initialCollections } = usePage().props
const drafts = ref([...initialDrafts])
const collections = ref([...initialCollections])
const tagSuggestions = ref([])
const collectionSuggestions = ref([])

// artwork store
const artworkStore = useArtworkActions()

// constants
const MAX_SIZE = 20 * 1024 * 1024 // 20MB

// UI state
const showList = ref(true)
const showCollectionModal = ref(false)
const showCreateCollectionModal = ref(false)
const showCreateModal = ref(false)
const confirmingDraftDeletion = ref(false)

// draft form state
const selectedDraftId = ref(null)
const title = ref('')
const description = ref('')
const is_adult = ref(false)
const has_ai = ref(false)
const is_private = ref(false)
const allow_download = ref(true)
const allow_comments = ref(true)
const tags = ref([])
const selectedCollections = ref([])
const previewUrl = ref(null)
const fileType = ref(null)

// file upload state
const tempFile = ref(null)
const uploadTarget = ref(null)
const isUploading = computed(() => uploadTarget.value !== null)
const replacing = computed(() => isUploading.value && uploadTarget.value === selectedDraftId.value)
const deleting = ref(null)
const uploadProgress = ref(0)

const versionFor = id => drafts.value.find(d => d.id === id)?.draft_version ?? 0
const { schedule, flush, flushAll, discard, isSaving, isDirty, failed, payloadFor,
    publish, publishing, busy, pending, error: saveError } = useDraftSaves(selectedDraftId, updateDraftInLocal, versionFor)
const locked = computed(() => publishing.value || replacing.value || (deleting.value && deleting.value === selectedDraftId.value))
const hasPending = () => pending.value || isUploading.value || deleting.value
function preventUnload(event) {
    if (!hasPending()) return
    event.preventDefault()
    event.returnValue = ''
}
const stopVisit = router.on('before', event => {
    if (!hasPending()) return
    if (!window.confirm('Есть незавершённые изменения. Уйти со страницы? Выберите «Отмена», чтобы остаться и сохранить текст.')) {
        event.preventDefault()
        flushAll()
    }
})
onMounted(() => window.addEventListener('beforeunload', preventUnload))
onBeforeUnmount(() => {
    stopVisit()
    window.removeEventListener('beforeunload', preventUnload)
})
const deleteId = ref(null)
let hydrating = false

// Capture values synchronously, before a different draft can populate the form.
watch([title, description, is_adult, has_ai, is_private, allow_download, allow_comments, tags, selectedCollections], () => {
    if (hydrating || !selectedDraftId.value || locked.value) return
    schedule(selectedDraftId.value, {
        title: title.value, description: description.value,
        is_adult: is_adult.value, has_ai: has_ai.value, is_private: is_private.value,
        allow_download: allow_download.value, allow_comments: allow_comments.value,
        tags: [...tags.value], collections: [...selectedCollections.value],
    })
}, { deep: true, flush: 'sync' })

// helper to update local drafts array
function updateDraftInLocal(artwork) {
    if (artwork.is_published || busy(artwork.id)) return
    const idx = drafts.value.findIndex(d => d.id === artwork.id)
    if (idx > -1) drafts.value.splice(idx, 1, artwork)
    else drafts.value.push(artwork)
}

// select a draft
function selectDraft(draftId) {
    const original = drafts.value.find(d => d.id === draftId)
    const pending = payloadFor(draftId)
    const draft = pending ? { ...original, ...pending } : original
    if (draftId !== selectedDraftId.value) flush(selectedDraftId.value)
    if (draft) {
        hydrating = true
        selectedDraftId.value = draftId
        tagSuggestions.value = []
        title.value = draft.title || ''
        description.value = draft.description || ''
        is_adult.value = !!draft.is_adult
        has_ai.value = !!draft.has_ai
        is_private.value = !!draft.is_private
        allow_download.value = !!draft.allow_download
        allow_comments.value = !!draft.allow_comments
        tags.value = pending ? [...pending.tags] : draft.tags?.map(t => t.name) || []
        selectedCollections.value = pending ? [...pending.collections] : draft.collections?.map(c => c.id) || []
        previewUrl.value = draft.media?.[0]?.original_url || null
        fileType.value = determineFileType(previewUrl.value)
        hydrating = false
    } else {
        resetFields()
    }
}

// determine file type
function determineFileType(url) {
    if (!url) return null
    const ext = url.split('.').pop().toLowerCase()
    if (['jpg','jpeg','png','gif'].includes(ext)) return 'image'
    if (['mp4','mov','avi','webm'].includes(ext)) return 'video'
    return 'other'
}

// create new draft via file drop
function onDropFileCreate(e) {
    const file = e.dataTransfer.files[0]
    if (validateFile(file)) tempFile.value = file
}
const createFileInput = ref(null)
function browseFileCreate() { createFileInput.value.click() }
function onFileChangeCreate(e) {
    const file = e.target.files[0]
    if (validateFile(file)) tempFile.value = file
}
async function createArtFromFile() {
    if (!tempFile.value || isUploading.value) return
    const previous = selectedDraftId.value
    uploadTarget.value = 'new'
    uploadProgress.value = 0
    const formData = new FormData()
    formData.append('file', tempFile.value)
    try {
        const res = await axios.post('/studio/upload-file', formData, {
            onUploadProgress: ev => (uploadProgress.value = Math.round(ev.loaded / ev.total * 100))
        })
        artworkStore.notify(res.data.message)
        updateDraftInLocal(res.data.artwork)
        if (selectedDraftId.value === previous) selectDraft(res.data.artwork.id)
        showCreateModal.value = false
        tempFile.value = null
    } catch (err) {
        artworkStore.notify(err.response?.data?.message || 'Ошибка загрузки файла', 'error')
    } finally {
        uploadTarget.value = null
        uploadProgress.value = 0
    }
}

// delete draft
async function destroyDraft() {
    confirmingDraftDeletion.value = false
    const id = deleteId.value
    if (busy(id) || uploadTarget.value === id || deleting.value) return
    if (payloadFor(id)) {
        await flush(id)
        if (payloadFor(id) || busy(id)) return
    }
    deleting.value = id
    try {
        const res = await axios.delete('/studio/draft/' + id, { data: { draft_version: versionFor(id) } })
        discard(id)
        artworkStore.notify(res.data.message)
        drafts.value = drafts.value.filter(d => d.id !== id)
        if (selectedDraftId.value === id) resetFields()
    } catch (err) {
        artworkStore.notify(err.response?.data?.message || 'Ошибка удаления', 'error')
    } finally {
        deleting.value = null
    }
}

// publish draft
async function publishDraft() {
    const id = selectedDraftId.value
    if (!id || isDirty.value || locked.value) return
    try {
        if (!await publish(id)) return
        artworkStore.notify('Работа опубликована')
        drafts.value = drafts.value.filter(d => d.id !== id)
        if (selectedDraftId.value === id) resetFields()
    } catch (err) {
        artworkStore.notify(err.response?.data?.error || err.response?.data?.message || 'Ошибка публикации', 'error')
    }
}

// upload file to existing draft
async function uploadFile(file) {
    if (isUploading.value || locked.value || !validateFile(file)) return
    const id = selectedDraftId.value
    if (id && payloadFor(id)) {
        await flush(id)
        if (payloadFor(id) || busy(id) || isUploading.value || selectedDraftId.value !== id) {
            artworkStore.notify('Завершите сохранение текста и повторите загрузку.', 'info')
            return
        }
    }
    uploadTarget.value = id ?? 'new'
    uploadProgress.value = 0
    const formData = new FormData()
    formData.append('file', file)
    if (id) {
        formData.append('draftId', id)
        formData.append('draft_version', versionFor(id))
    }
    try {
        const res = await axios.post('/studio/upload-file', formData, {
            onUploadProgress: ev => (uploadProgress.value = Math.round(ev.loaded / ev.total * 100))
        })
        artworkStore.notify(res.data.message)
        updateDraftInLocal(res.data.artwork)
        if (selectedDraftId.value === id) selectDraft(res.data.artwork.id)
    } catch (err) {
        artworkStore.notify(err.response?.data?.message || 'Ошибка загрузки файла', 'error')
    } finally {
        uploadTarget.value = null
        uploadProgress.value = 0
    }
}

// reorder drafts
async function reorderDrafts(newOrder) {
    try {
        const res = await axios.post('/studio/reorder-drafts', { draft_order: newOrder })
        artworkStore.notify(res.data.message)
    } catch (err) {
        artworkStore.notify('Ошибка обновления порядка', 'error')
    }
}

// tag/collection handlers
function addTag(tagName) {
    if (!tags.value.includes(tagName)) tags.value.push(tagName)
}
function searchTags(query) {
    axios
        .get(`/studio/search-tags?query=${encodeURIComponent(query)}`)
        .then(res => {
            tagSuggestions.value = res.data.tags.map(t => t.name)
        })
        .catch(err => console.error(err))
}

function searchCollections(query) {
    axios
        .get(`/studio/search-collections?query=${encodeURIComponent(query)}`)
        .then(res => {
            collectionSuggestions.value = res.data.collections
        })
        .catch(err => console.error(err))
}

// collection created
function collectionCreated(col) {
    collections.value.push(col)
    artworkStore.notify('Коллекция создана')
    showCreateCollectionModal.value = false
}

// file validation
function validateFile(file) {
    if (!file) return false
    if (file.size > MAX_SIZE) {
        artworkStore.notify('Файл превышает 20 МБ', 'error')
        return false
    }
    return true
}

// reset fields
function resetFields() {
    selectedDraftId.value = null
    title.value = ''
    description.value = ''
    is_adult.value = false
    has_ai.value = false
    is_private.value = false
    allow_download.value = true
    allow_comments.value = true
    tags.value = []
    selectedCollections.value = []
    previewUrl.value = null
    fileType.value = null
}

const errorMessages = ref([])

// initialize store collections
onMounted(() => {
    artworkStore.setCollections(collections.value)
})
</script>
<template>
    <div class="workspace-page"><Head title="Студия — новая работа" />
<WorkspaceHeader eyebrow="Ваша студия" title="Создавайте в своём ритме" description="Загрузите работу, добавьте её историю и поделитесь своим взглядом на мир." />
        <div class="min-w-0 text-base-content">
            <!-- mobile toggle -->
            <button class="btn btn-ghost mb-4 md:hidden flex items-center gap-2" @click="showList = !showList">
                <component :is="showList ? ChevronLeftIcon : ChevronRightIcon" class="w-5 h-5" />
                <span>{{ showList ? 'Скрыть список' : 'Показать список' }}</span>
            </button>

            <div class="flex min-w-0 flex-col gap-5 xl:flex-row">
                <!-- draft list -->
                <aside v-show="showList" class="w-full shrink-0 flex flex-col xl:w-60">
                    <button @click="showCreateModal = true" class="btn btn-primary w-full mb-4">
                        Новая работа
                    </button>
                    <StudioDraftList
                        :drafts="drafts"
                        :selected-draft-id="selectedDraftId"
                        @selectDraft="selectDraft"
                        @confirmDeleteDraft="id => { if (!busy(id) && uploadTarget !== id) { deleteId = id; confirmingDraftDeletion = true } }"
                        @reorderDrafts="reorderDrafts"
                    />
                </aside>

                <!-- edit form -->
                <section aria-label="Редактор работы" class="ui-panel min-w-0 w-full p-5 sm:p-7 flex-1 relative">
                    <StudioDraftForm
                        :selectedDraftId="selectedDraftId"
                        :draftVersion="versionFor(selectedDraftId)"
                        :validateFile="validateFile"
                        :previewUrl="previewUrl"
                        :fileType="fileType"
                        :title="title"
                        :description="description"
                        :is_adult="is_adult"
                        :has_ai="has_ai"
                        :is_private="is_private"
                        :allow_download="allow_download"
                        :allow_comments="allow_comments"
                        :tags="tags"
                        :tagSuggestions="tagSuggestions"
                        :collectionSuggestions="collectionSuggestions"
                        :collections="collections"
                        :isUploading="replacing"
                        :locked="!!locked"
                        :publishing="publishing"
                        :saveError="saveError"
                        :uploadProgress="uploadProgress"
                        :errorMessages="errorMessages"
                        :isDirty="isDirty"
                        :isSaving="isSaving"
                        :saveFailed="failed"
                        @retry="flush(selectedDraftId)"
                        @uploadFile="uploadFile"
                        @publish="publishDraft"
                        @destroyDraft="destroyDraft"
                        @update:title="val => title = val"
                        @update:description="val => description = val"
                        @update:is_adult="val => is_adult = val"
                        @update:has_ai="val => has_ai = val"
                        @update:is_private="val => is_private = val"
                        @update:allow_download="val => allow_download = val"
                        @update:allow_comments="val => allow_comments = val"
                        @tagsUpdated="val => tags = val"
                        @searchTags="searchTags"
                        @searchCollections="searchCollections"
                        @update:showCollectionModal="showCollectionModal = $event"
                    />

                </section>
            </div>

            <!-- create modal -->
            <div v-if="showCreateModal" class="modal modal-open workspace-dialog">
                <div class="modal-box bg-base-100 text-base-content">
                    <h3 class="font-bold text-lg">Создать искусство</h3>
                    <p class="my-2 text-base-content/70">Загрузите файл для нового черновика:</p>
                    <div class="studio-dropzone relative !min-h-48"
                         @drop.prevent="onDropFileCreate" @dragover.prevent @click="browseFileCreate">
                        <input type="file" ref="createFileInput" class="hidden" @change="onFileChangeCreate" />
                        <p v-if="!tempFile">Перетащите файл или нажмите</p>
                        <p v-else>Выбран файл: {{ tempFile.name }}</p>
                        <p v-if="errorMessages.length" class="text-error mt-2">{{ errorMessages[0] }}</p>
                        <progress v-if="isUploading" class="progress w-full progress-primary mt-4"
                                  :value="uploadProgress" max="100" />
                    </div>
                    <div class="modal-action">
                        <button class="btn" @click="showCreateModal = false" :disabled="isUploading">Отмена</button>
                        <button class="btn btn-primary" @click="createArtFromFile" :disabled="!tempFile || isUploading">
                            Создать
                        </button>
                    </div>
                </div>
            </div>

            <!-- delete confirm -->
            <div v-if="confirmingDraftDeletion" class="modal modal-open workspace-dialog">
                <div class="modal-box bg-base-100 text-base-content">
                    <h3 class="font-bold text-lg">Удалить черновик?</h3>
                    <p class="text-base-content/70">Вы уверены?</p>
                    <div class="modal-action">
                        <button class="btn" @click="confirmingDraftDeletion = false">Отмена</button>
                        <button class="btn btn-error" @click="destroyDraft">Удалить</button>
                    </div>
                </div>
            </div>

            <!-- teleported modals -->
            <Teleport to="body">
                <CollectionSelector
                    v-if="showCollectionModal"
                    :collections="collections"
                    :selected-collections="selectedCollections"
                    @selected="val => { selectedCollections = val; showCollectionModal = false }"
                    @close="showCollectionModal = false"
                    @createCollection="showCreateCollectionModal = true"
                />
                <CreateCollectionModal
                    v-if="showCreateCollectionModal"
                    @created="collectionCreated"
                    @close="showCreateCollectionModal = false"
                />
            </Teleport>
        </div>
    </div>
</template>
