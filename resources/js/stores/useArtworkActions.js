// resources/js/stores/useArtworkActions.js

import { defineStore } from 'pinia'
import { ref } from 'vue'
import axios from 'axios'
import { usePage } from '@inertiajs/vue3'

export const useArtworkActions = defineStore('artworkActions', () => {
    /* state */
    const collections       = ref([])
    const showSelector      = ref(false)
    const saving = ref(false)
    const saveError = ref('')
    let selectionRequest
    const selectedArt       = ref(null)
    // toast как объект { visible, message, type }
    const toast             = ref({ visible: false, message: '', type: 'success' })
    const showCreateModal   = ref(false)
    const pageData          = usePage()
    const showAuthModal     = ref(false)
    const pendingAction     = ref(null)

    // Вспомогательная переменная для управления таймаутом
    let toastTimeout = null

    /* helpers */
    function notify(txt, type = 'success') {
        // Если уже висит таймаут, очищаем, чтобы новый показ был полноценным
        if (toastTimeout) {
            clearTimeout(toastTimeout)
        }
        toast.value = { visible: true, message: txt, type }
        toastTimeout = setTimeout(() => {
            toast.value.visible = false
            toastTimeout = null
        }, 3000)
    }

    function requireAuth(cb) {
        if (!pageData.props.auth?.user) {
            pendingAction.value = cb
            showAuthModal.value = true
            return false
        }
        return true
    }

    /* public actions */
    function setCollections(list) {
        collections.value = list
    }

    async function toggleLike(art) {
        if (!requireAuth(() => toggleLike(art))) return

        // сохраняем предыдущие значения, чтобы откатить при ошибке
        const prevCount  = art.likes_count
        const prevLiked  = art.liked_by_user

        // оптимистично переключаем локальное состояние
        art.liked_by_user = !prevLiked
        art.likes_count   = prevLiked ? prevCount - 1 : prevCount + 1
        notify(art.liked_by_user ? 'Лайкнуто' : 'Лайк удален', 'success')

        try {
            const { data } = await axios.post(`/artworks/${art.id}/like`)
            // синхронизируем с авторитетными данными с сервера
            art.likes_count   = data.likes_count
            art.liked_by_user = data.liked
        } catch (e) {
            // откатываем на предыдущие значения
            art.likes_count   = prevCount
            art.liked_by_user = prevLiked
            notify('Не удалось поставить/убрать лайк', 'error')
        }
    }

    async function openSelector(art) {
        if (!requireAuth(() => openSelector(art)) || saving.value) return
        // Page props can be older than changes made from the detail page.
        selectionRequest?.abort()
        selectionRequest = new AbortController()
        try {
            const { data } = await axios.get('/artworks/' + art.id + '/collections', { signal: selectionRequest.signal })
            collections.value = data.collections
            art.in_collections = data.in_collections
            selectedArt.value = art
            saveError.value = ''
            showSelector.value = true
        } catch (error) {
            if (!axios.isCancel(error)) notify('Не удалось загрузить коллекции. Попробуйте ещё раз.', 'error')
        }
    }

    function onAuthSuccess() {
        showAuthModal.value = false
        if (pendingAction.value) {
            pendingAction.value()
            pendingAction.value = null
        }
    }

    async function saveToCollections(ids) {
        if (saving.value) return
        saving.value = true
        saveError.value = ''
        const art = selectedArt.value
        try {
            const { data } = await axios.post('/artworks/' + art.id + '/add-to-collection', { collections: ids })
            art.in_collections = data.in_collections
            showSelector.value = false
            notify('Коллекции обновлены')
        } catch {
            saveError.value = 'Не удалось сохранить. Проверьте соединение и повторите попытку.'
        } finally {
            saving.value = false
        }
    }

    function openCreateModal()  { showCreateModal.value = true }
    function closeCreateModal() { showCreateModal.value = false }

    function addNewCollection(col) {
        collections.value.push(col)
        notify('Коллекция создана', 'success')
        closeCreateModal()
    }

    return {
        collections,
        showAuthModal,
        showSelector,
        saving,
        saveError,
        selectedArt,
        toast,
        showCreateModal,
        setCollections,
        toggleLike,
        openSelector,
        onAuthSuccess,
        requireAuth,
        saveToCollections,
        openCreateModal,
        addNewCollection,
        closeCreateModal,
        notify,
    }
})
