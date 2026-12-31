<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { MagnifyingGlassIcon, HashtagIcon, LinkIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import AppLayout from '@/Layouts/AppLayout.vue'
import MasonryGrid from '@/Components/MasonryGrid.vue'
import ArtworkCard from '@/Components/Gallery/ArtworkCard.vue'
import FilterDrawer from '@/Components/Gallery/FilterDrawer.vue'
import { useArtworkActions } from '@/stores/useArtworkActions'
import { useGalleryPosition } from '@/composables/useGalleryPosition'

const props = defineProps({ filters: Object, artworks: Array, topics: Array, collections: Array, hasMore: Boolean })
const defaults = { category: 'all', ai: '', tag: '', sort: 'popular', q: '', tab: 'artworks' }
const query = ref(props.filters.q)
const topicSearch = ref('')
const grid = ref()
const { targetPage, remember, restore, progress, refreshFirstPage } = useGalleryPosition(grid)
// Inertia can replay the first page from history after access or memberships change.
const items = ref(refreshFirstPage ? [] : [...props.artworks])
useArtworkActions().setCollections(props.collections)

const topics = computed(() => {
    const text = topicSearch.value.trim().toLowerCase()
    return props.topics.filter(topic => topic.name.toLowerCase().includes(text))
})
const chips = computed(() => Object.entries({
    tag: props.filters.tag && '#' + props.filters.tag,
    q: props.filters.q && '«' + props.filters.q + '»',
    category: { images: 'Изображения', videos: 'Видео' }[props.filters.category],
    ai: { 0: 'Без ИИ', 1: 'С ИИ' }[props.filters.ai],
    sort: { latest: 'Сначала новые', views: 'По просмотрам' }[props.filters.sort],
}).filter(([, label]) => label))

function params(filters) {
    return Object.fromEntries(Object.entries(filters).filter(([key, value]) => value !== defaults[key]))
}
function apply(changes) {
    router.get('/gallery', params({ ...props.filters, ...changes }))
}
const loadUrl = computed(() => '/gallery/load-more?' + new URLSearchParams(params(props.filters)))
const linkInput = ref(null)
const manualLink = ref('')
const copied = ref(false)
let resetCopy

async function copyFilters() {
    const url = new URL('/gallery', window.location.origin)
    url.search = new URLSearchParams(params(props.filters)).toString()
    clearTimeout(resetCopy)
    try {
        await navigator.clipboard.writeText(url.href)
        manualLink.value = ''
        copied.value = true
        resetCopy = setTimeout(() => { copied.value = false }, 2500)
    } catch {
        copied.value = false
        manualLink.value = url.href
        await nextTick()
        linkInput.value?.select()
    }
}
onBeforeUnmount(() => clearTimeout(resetCopy))
</script>

<template>
    <AppLayout title="Галерея">
        <div class="mx-auto max-w-screen-2xl px-4 pt-6 sm:px-8 sm:pt-10">
            <div class="mb-5 flex flex-wrap items-baseline gap-2">
                <h1 class="ui-page-title">Галерея</h1>
                <button v-if="chips.length || filters.tab === 'tags'" class="btn btn-ghost btn-sm ml-auto gap-2" @click="copyFilters">
                    <LinkIcon class="h-4 w-4" aria-hidden="true" />
                    <span aria-live="polite">{{ copied ? 'Ссылка скопирована' : 'Ссылка на выборку' }}</span>
                </button>
                <button v-if="chips.length || filters.tab === 'tags'" class="btn btn-ghost btn-sm text-primary" @click="apply(defaults)">Сбросить всё</button>
            </div>
            <label v-if="manualLink" class="block mb-4 text-sm">
                Скопируйте ссылку на галерею с выбранными фильтрами
                <input ref="linkInput" readonly class="input input-bordered mt-1 w-full" :value="manualLink" @click="$event.target.select()" />
            </label>
            <div class="flex flex-wrap items-center gap-2 sm:gap-3">
                <form role="search" class="relative w-full sm:w-auto sm:min-w-52 sm:flex-1" @submit.prevent="apply({ q: query.trim(), tab: 'artworks' })">
                    <input v-model="query" type="search" class="input w-full pr-12" maxlength="255" aria-label="Название или тег" placeholder="Название или тег" />
                    <button class="ui-icon-button absolute right-0 top-0" aria-label="Найти"><MagnifyingGlassIcon class="h-5 w-5" /></button>
                </form>
                <button class="btn" :class="{ 'btn-primary': filters.tab === 'tags' }" :aria-expanded="filters.tab === 'tags'"
                        @click="apply({ tab: filters.tab === 'tags' ? 'artworks' : 'tags' })">
                    <HashtagIcon class="h-4 w-4" />Темы
                </button>
                <FilterDrawer :filters="filters" @apply="apply" @reset="apply(defaults)" />
                <select class="select hidden w-auto md:block" aria-label="Сортировка" :value="filters.sort" @change="apply({ sort: $event.target.value })">
                    <option value="popular">Популярные</option>
                    <option value="latest">Сначала новые</option>
                    <option value="views">По просмотрам</option>
                </select>
            </div>
            <div v-if="chips.length" class="mt-3 flex flex-wrap gap-2">
                <button v-for="[key, label] in chips" :key="key" class="btn btn-sm max-w-full rounded-full bg-primary/10 text-primary"
                        :aria-label="'Убрать ' + label" @click="apply({ [key]: defaults[key] })">
                    <span class="truncate">{{ label }}</span><XMarkIcon class="h-4 w-4 shrink-0" />
                </button>
            </div>
            <section v-if="filters.tab === 'tags'" class="ui-panel mt-4 p-4" aria-label="Темы">
                <input v-model="topicSearch" type="search" class="input mb-4 w-full" placeholder="Найти тему" aria-label="Найти тему" />
                <div class="grid max-h-72 grid-cols-1 gap-2 overflow-auto sm:grid-cols-3 lg:grid-cols-5">
                    <button v-for="topic in topics" :key="topic.id" class="btn btn-ghost justify-between gap-2"
                            :class="{ 'bg-primary/10 text-primary': topic.name === filters.tag }" :aria-pressed="topic.name === filters.tag"
                            @click="apply({ tag: topic.name, tab: 'artworks' })">
                        <span class="truncate">{{ topic.name }}</span><span class="ui-muted tabular-nums">{{ topic.artworks_count }}</span>
                    </button>
                    <p v-if="!topics.length" class="ui-muted">Темы не найдены</p>
                </div>
            </section>
        </div>
        <div ref="grid" class="gallery-results mx-auto max-w-screen-2xl sm:px-4" @click.capture="remember">
            <MasonryGrid v-if="items.length || refreshFirstPage" :items="items" :start-page="refreshFirstPage ? 0 : 1"
                         :target-page="targetPage" :has-more="refreshFirstPage || hasMore"
                         :load-more-url="loadUrl" @update:items="items = $event" @ready="restore" @progress="progress">
                <template #default="{ item }"><ArtworkCard :art="item" /></template>
            </MasonryGrid>
            <div v-else class="mx-4 py-20 text-center">
                <h2 class="text-xl">Работ по этим условиям нет</h2>
                <button class="btn btn-primary mt-4" @click="apply(defaults)">Сбросить фильтры</button>
            </div>
        </div>
    </AppLayout>
</template>
