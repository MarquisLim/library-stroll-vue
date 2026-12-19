<!-- resources/js/Pages/Search/Index.vue -->
<template>
    <AppLayout :title="query ? `Поиск – ${query}` : 'Поиск'">
        <div class="p-4 bg-base-100 dark:bg-base-900 text-base-content dark:text-base-content min-h-screen">
            <!-- Заголовок -->
            <h1 class="text-2xl font-bold mb-6">
                {{ query ? `“${query}”` : 'Поиск' }}
            </h1>

            <!-- Вкладки -->
            <div class="flex space-x-6 mb-6">
                <button
                    v-for="t in tabs"
                    :key="t"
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
                Работы не найдены
            </p>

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
            <template v-if="!artworksRaw.length && !tagArtworks.length && !authors.length">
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
import { usePage, router } from '@inertiajs/vue3'
import { useArtworkActions } from '@/stores/useArtworkActions'
import AppLayout   from '@/Layouts/AppLayout.vue'
import ArtworkCard from '@/Components/Gallery/ArtworkCard.vue'
import MasonryGrid from '@/Components/MasonryGrid.vue'
import AuthorCard  from '@/Components/User/AuthorCard.vue'

const page = usePage()
const { props } = page
const query       = props.q           ?? ''
const artworksRaw = props.artworks    ?? []
const authors     = props.authors     ?? []
const tags        = props.tags        ?? []
const recommended = props.recommended ?? []
const collections = props.collections ?? []

onMounted(() => useArtworkActions().setCollections(collections))

const tagArtworks = computed(() =>
    [...new Map(tags.flatMap(t => t.artworks ?? []).map(art => [art.id, art])).values()]
)

const tabs    = ['artworks','tags','authors']
const current = computed(() => page.props.tab || (artworksRaw.length ? 'artworks'
    : tagArtworks.value.length ? 'tags' : authors.length ? 'authors' : 'artworks'))

function selectTab(tab) {
    const params = new URLSearchParams(location.search)
    if (!['image', 'video'].includes(params.get('type'))) params.delete('type')
    params.set('tab', tab)
    router.get('/search?' + params, {}, { only: ['tab'], preserveScroll: true })
}

const counts = computed(() => ({
    artworks: artworksRaw.length,
    tags:     tagArtworks.value.length,
    authors:  authors.length
}))
</script>
