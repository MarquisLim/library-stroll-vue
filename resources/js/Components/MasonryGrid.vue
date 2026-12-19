<template>
    <div class="relative p-4">
        <!-- GRID -------------------------------------------------------------->
        <div ref="grid" class="masonry-grid">
            <div class="grid-sizer"></div>

            <div v-for="it in items" :key="it.id" class="grid-item will-change-transform">
                <slot :item="it" />
            </div>
        </div>

        <!-- FOOTER ----------------------------------------------------------->
        <div class="text-center py-4">
            <div v-if="loading">
                <span class="loading loading-spinner text-primary" aria-hidden="true"></span>
                <p role="status" class="ui-muted mt-2">Загружаем работы…</p>
            </div>
            <button v-else-if="failed" data-gallery-retry class="btn" @click="loadMore">Ошибка загрузки. Повторить</button>
            <p v-else-if="noMoreItems && !items.length" class="ui-muted">Нет доступных работ</p>
            <p v-else-if="noMoreItems && loadMoreUrl" class="ui-muted text-sm">Вы посмотрели все работы. Вдохновение обязательно продолжится.</p>
        </div>

        <div ref="sentinel" class="h-px"></div>
    </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount, watch, nextTick } from 'vue'
import Masonry from 'masonry-layout'
import axios from 'axios'

const props = defineProps({
    items: { type: Array, required: true },
    loadMoreUrl: String,
    startPage: { type: Number, default: 0 },
    targetPage: { type: Number, default: 0 },
    hasMore: { type: Boolean, default: true },
    perPage: { type: Number, default: 20 },
})
const emit = defineEmits(['update:items', 'ready', 'progress'])
const grid = ref(null)
const sentinel = ref(null)
const loading = ref(false)
const failed = ref(false)
const noMoreItems = ref(!props.hasMore)
let controller, disposed = false
let page = props.startPage
let masonry, observer, resize

function layout() {
    if (!masonry) return
    masonry.reloadItems()
    masonry.layout()
}

async function loadMore() {
    if (loading.value || noMoreItems.value || !props.loadMoreUrl) return
    controller = new AbortController()
    loading.value = true
    failed.value = false
    try {
        const method = props.items[0]?.recommendation?.method
        const ids = props.items.map(item => item.id)
        const { data } = await axios.get(props.loadMoreUrl, {
            params: { page: page + 1, method, seen: method && ids.length <= 250 ? ids : undefined }, signal: controller.signal,
        })
        if (controller.signal.aborted) return
        const more = data.artworks
        const seen = new Set(ids)
        const retained = props.items.filter(item => !data.removed?.includes(item.id))
        emit('update:items', [...retained, ...more.filter(item => !seen.has(item.id))])
        page++
        noMoreItems.value = !more.length || !(data.hasMore ?? more.length >= props.perPage)
        await nextTick()
    } catch {
        if (!controller.signal.aborted) failed.value = true
    } finally {
        loading.value = false
    }
    await nextTick()
    if (!failed.value && !disposed) advance()
}

function advance() {
    emit('progress', page)
    if (page >= props.targetPage || noMoreItems.value) emit('ready', page)
    if (page < props.targetPage || sentinel.value.getBoundingClientRect().top < innerHeight) loadMore()
}

onMounted(() => {
    masonry = new Masonry(grid.value, {
        itemSelector: '.grid-item', columnWidth: '.grid-sizer',
        percentPosition: true, transitionDuration: '0s', resize: false,
    })
    // Cards reserve their media aspect ratio. Lazy images below the viewport
    // must never block layout or keyboard focus restoration.
    resize = new ResizeObserver(() => masonry?.layout())
    resize.observe(grid.value.querySelector('.grid-sizer'))
    observer = new IntersectionObserver(([entry]) => {
        if (entry.isIntersecting && !failed.value) loadMore()
    })
    observer.observe(sentinel.value)
    advance()
})
watch(() => props.items.map(item => item.id), layout, { flush: 'post' })
watch(() => props.targetPage, (next, previous) => {
    if (next < previous && page > 0 && sentinel.value.getBoundingClientRect().top >= innerHeight) {
        controller?.abort()
    }
})
onBeforeUnmount(() => {
    disposed = true
    controller?.abort()
    observer?.disconnect()
    resize?.disconnect()
    masonry?.destroy()
    masonry = null
})
</script>

<style scoped>
.grid-sizer, .grid-item { box-sizing: border-box; width: 20% }
@media (max-width: 1279px) { .grid-sizer, .grid-item { width: 25% } }
@media (max-width: 1023px) { .grid-sizer, .grid-item { width: 33.333333% } }
@media (max-width: 767px) { .grid-sizer, .grid-item { width: 50% } }
@media (max-width: 539px) { .grid-sizer, .grid-item { width: 100% } }
.grid-item { padding: 0 6px 16px }

</style>
