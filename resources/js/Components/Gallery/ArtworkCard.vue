<template>
    <article ref="rootEl" class="ui-artwork-card group relative bg-base-100"
             @mouseenter="hover = true" @mouseleave="hover = false"
             @touchstart="mobileHover = true" @touchend="mobileHover = false">
        <div class="relative overflow-hidden bg-base-200" :style="{ paddingBottom: aspectRatio + '%' }">
            <div v-if="adultHidden" class="absolute inset-0 flex flex-col items-center justify-center gap-3 p-3 text-center">
                <p class="font-semibold">Материал для взрослых</p>
                <button class="btn btn-primary btn-sm" @click="revealAdult">Показать</button>
            </div>
            <template v-else>
                <div v-if="!loaded && !failed && thumbOrOriginal" class="skeleton absolute inset-0" />
                <video v-if="showVideo" :poster="thumbOrOriginal" :src="previewSrc" preload="metadata"
                       muted autoplay loop playsinline class="absolute inset-0 h-full w-full object-cover" @loadeddata="onLoad" />
                <img v-else-if="thumbOrOriginal && !failed" :src="thumbOrOriginal" alt="" loading="lazy"
                     class="absolute inset-0 h-full w-full object-cover motion-safe:transition-transform motion-safe:duration-500 md:group-hover:scale-[1.025]"
                     @load="onLoad" @error="failed = true" />
                <span v-else class="ui-muted absolute inset-0 grid place-items-center text-sm">Нет превью</span>
                <span v-if="art.video_duration_formatted" class="absolute bottom-2 right-2 rounded-lg bg-black/60 px-2 py-1 text-xs text-white">
                    {{ art.video_duration_formatted }}
                </span>
            </template>
            <span v-if="draft" class="badge absolute left-2 top-2">Черновик</span>
        </div>
        <div class="p-3">
            <a :href="adultHidden ? undefined : draft ? '/studio' : '/artworks/' + art.id"
               :data-work="adultHidden ? undefined : art.id"
               class="block truncate font-bold after:absolute after:inset-0" :class="{ 'after:hidden': adultHidden }"
               :title="art.title">{{ art.title || 'Без названия' }}</a>
            <div class="ui-muted mt-1 flex items-center gap-2 text-xs">
                <span class="mr-auto truncate">{{ art.user?.name }}</span>
                <EyeIcon class="h-4 w-4" aria-label="Просмотры" />{{ art.views_count || 0 }}
            </div>
            <div class="relative mt-3 flex items-center justify-between gap-1">
                <button class="btn btn-ghost btn-sm px-1.5" :aria-pressed="!!art.liked_by_user"
                        aria-label="Нравится" @click="toggleLike(art)">
                    <HeartIcon class="h-5 w-5" :class="{ 'fill-current text-error': art.liked_by_user }" />
                    {{ art.likes_count || 0 }}
                </button>
                <button class="btn btn-sm px-2" :class="art.in_collections?.length ? 'bg-primary/10 text-primary' : 'btn-primary'"
                        @click="saveToCollection">
                    <BookmarkIcon class="h-4 w-4" :class="{ 'fill-current': art.in_collections?.length }" />
                    {{ art.in_collections?.length ? 'Сохранено' : 'Сохранить' }}
                </button>
            </div>
        </div>
    </article>
</template>

<script setup>
import { BookmarkIcon, EyeIcon, HeartIcon } from '@heroicons/vue/24/outline'
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { useArtworkActions } from '@/stores/useArtworkActions'

const props = defineProps({ art: Object })
const { toggleLike, openSelector } = useArtworkActions()
const adultConfirmed = ref(sessionStorage.getItem('adult-content-confirmed') === 'true')
const adultHidden = computed(() => !!props.art.is_adult && !adultConfirmed.value)

function revealAdult() {
    sessionStorage.setItem('adult-content-confirmed', 'true')
    adultConfirmed.value = true
}

const failed = ref(false)
const loaded = ref(false)
function onLoad() { loaded.value = true }

const aspectRatio = computed(() => {
    const w = props.art.thumb_width || 1
    const h = props.art.thumb_height || 1
    return (h / w) * 100 // padding-bottom %
})

/* ------------------------ Ховер / мобильный режим ---------------------- */
const hover = ref(false)
const mobileHover = ref(false)
const inView = ref(false)
const isMobile = ref(false)
const rootEl = ref(null)

function updateIsMobile() {
    isMobile.value = window.matchMedia('(max-width: 767px)').matches
}
updateIsMobile()
window.addEventListener('resize', updateIsMobile)

let observer
onMounted(() => {
    if (isVideo.value && 'IntersectionObserver' in window) {
        observer = new IntersectionObserver(
            entries => entries.forEach(e => (inView.value = e.isIntersecting)),
            { threshold: 0.6 }
        )
        if (rootEl.value) observer.observe(rootEl.value)
    }
})
onBeforeUnmount(() => {
    observer && observer.disconnect()
    window.removeEventListener('resize', updateIsMobile)
})

/* ------------------------ Видео / превью ------------------------------- */
const isVideo = computed(() => props.art.type === 'video')
const previewExists = computed(() => !!props.art.preview_url)
const showVideo = computed(() => {
    if (adultHidden.value || !isVideo.value || !previewExists.value) return false
    return isMobile.value ? mobileHover.value || inView.value : hover.value
})

/* ------------------------ URL-ы медиа ---------------------------------- */
const thumbOrOriginal = computed(() => {
    const m = props.art.media?.[0]
    if (!m) return null
    return props.art.thumb_url
        ? `${props.art.thumb_url}?v=${m.updated_at}`
        : `${m.original_url}?v=${m.updated_at}`
})
const previewSrc = computed(() =>
    previewExists.value ? `${props.art.preview_url}?v=${props.art.media[0].updated_at}` : null
)

/* -- Действия «лайк / коллекция» -- */
function saveToCollection() {
    openSelector(props.art)
}
const draft = computed(() => !props.art.is_published)
</script>
