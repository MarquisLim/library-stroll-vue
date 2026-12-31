<!-- resources/js/Pages/Search/Index.vue -->
<template>
    <AppLayout :title="query ? `Поиск – ${query}` : 'Поиск'">
        <div class="p-4 bg-base-100 dark:bg-base-900 text-base-content dark:text-base-content min-h-screen">
            <!-- Заголовок -->
            <h1 class="text-2xl font-bold mb-6 break-words">
                {{ query ? `“${query}”` : 'Поиск' }}
            </h1>

            <!-- Вкладки -->
            <div class="flex flex-wrap gap-x-5 gap-y-2 mb-6">
                <button
                    v-for="t in tabs"
                    :key="t"
                    :aria-pressed="current === t"
                    :class="current === t
            ? 'border-b-2 border-primary text-primary pb-1'
            : 'text-base-content/60 hover:text-base-content pb-1'"
                    @click="selectTab(t)"
                >
                    {{ t === 'artworks' ? 'Работы'
                    : t === 'tags'     ? 'Теги'
                        :                    'Авторы' }}
                    <span v-if="counts[t]" class="ml-1 text-xs text-base-content/50">
            ({{ counts[t] }})
          </span>
                </button>
            </div>

            <!-- Работы -->
            <MasonryGrid
                v-if="current === 'artworks' && artworksRaw.length"
                :items="artworksRaw"
                class="mb-8"
            >
                <template #default="{ item }">
                    <ArtworkCard :art="item" />
                </template>
            </MasonryGrid>
            <p v-else-if="current === 'artworks'" class="text-base-content/50 mb-8">
                {{ pagination.page > 1 ? 'На этой странице больше нет работ.' : 'Работы не найдены' }}
            </p>
            <nav v-if="current === 'artworks' && (lastPage > 1 || pagination.page > 1)"
                 class="flex flex-wrap items-center justify-center gap-3 mb-8" aria-label="Страницы работ">
                <Link v-if="pagination.page > 1" class="btn btn-sm"
                      :href="pageLink(pagination.page > lastPage ? 1 : pagination.page - 1)"
                      :only="['tab', 'artworks', 'pagination']">
                    {{ pagination.page > lastPage ? 'На первую страницу' : 'Назад' }}
                </Link>
                <span v-if="pagination.page <= lastPage" aria-current="page">
                    {{ pagination.page }} из {{ lastPage }}
                </span>
                <Link v-if="pagination.page < lastPage" class="btn btn-sm btn-primary"
                      :href="pageLink(pagination.page + 1)" :only="['tab', 'artworks', 'pagination']">Далее</Link>
            </nav>

            <!-- Теги -->
            <MasonryGrid
                v-if="current === 'tags' && tagArtworks.length"
                :items="tagArtworks"
                class="mb-8"
            >
                <template #default="{ item }">
                    <ArtworkCard :art="item" />
                </template>
            </MasonryGrid>
            <p v-else-if="current === 'tags'" class="text-base-content/50 mb-8">
                Нет работ по тегам
            </p>

            <!-- Авторы -->
            <template v-if="current === 'authors'">
                <div v-if="authors.length" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-4 mb-8">
                    <AuthorCard
                        v-for="a in authors"
                        :key="a.id"
                        :author="a"
                    />
                </div>
                <p v-else class="text-base-content/50 mb-8">
                    Авторы не найдены
                </p>
            </template>

            <!-- Рекомендации, если совсем ничего -->
            <template v-if="recommended.length && current === 'artworks' && !artworksRaw.length">
                <h2 class="text-xl font-semibold mb-2 mt-8">Рекомендуем</h2>
                <MasonryGrid :items="recommended">
                    <template #default="{ item }">
                        <ArtworkCard :art="item" />
                    </template>
                </MasonryGrid>
            </template>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, onMounted } from 'vue'
import { Link, usePage, router } from '@inertiajs/vue3'
import { useArtworkActions } from '@/stores/useArtworkActions'
import AppLayout   from '@/Layouts/AppLayout.vue'
import ArtworkCard from '@/Components/Gallery/ArtworkCard.vue'
import MasonryGrid from '@/Components/MasonryGrid.vue'
import AuthorCard  from '@/Components/User/AuthorCard.vue'

const page = usePage()
const { props } = page
const query       = props.q           ?? ''
const artworksRaw = computed(() => page.props.artworks ?? [])
const pagination = computed(() => page.props.pagination)
const lastPage = computed(() => Math.ceil(pagination.value.total / pagination.value.perPage))
const authors     = props.authors     ?? []
const tags        = props.tags        ?? []
const recommended = props.recommended ?? []
const collections = props.collections ?? []

onMounted(() => useArtworkActions().setCollections(collections))

const tagArtworks = computed(() =>
    [...new Map(tags.flatMap(t => t.artworks ?? []).map(art => [art.id, art])).values()]
)

const tabs    = ['artworks','tags','authors']
const current = computed(() => page.props.tab || (pagination.value.total || pagination.value.page > 1 ? 'artworks'
    : tagArtworks.value.length ? 'tags' : authors.length ? 'authors' : 'artworks'))

function pageLink(number) {
    const params = new URLSearchParams(page.url.split('?')[1])
    params.set('tab', 'artworks')
    params.set('page', String(number))
    return '/search?' + params
}

function selectTab(tab) {
    if (current.value === tab) return
    const params = new URLSearchParams(location.search)
    if (!['image', 'video'].includes(params.get('type'))) params.delete('type')
    params.set('tab', tab)
    router.get('/search?' + params, {}, { only: ['tab'], preserveScroll: true, preserveState: true })
}

const counts = computed(() => ({
    artworks: pagination.value.total,
    tags:     tagArtworks.value.length,
    authors:  authors.length
}))
</script>
