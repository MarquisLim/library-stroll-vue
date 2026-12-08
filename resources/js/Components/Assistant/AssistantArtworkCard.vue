<script setup>
import { ArrowUpRightIcon, PhotoIcon } from '@heroicons/vue/24/outline'
import { Link } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import { assistantPreviewUrl } from '../../composables/assistantReplies.js'

const props = defineProps({ artwork: { type: Object, required: true }, locale: String, match: String, excerpts: Array })
const previewUrl = ref('')
const unavailable = ref(false)
const loaded = ref(false)
watch(() => props.artwork, artwork => {
    loaded.value = false
    unavailable.value = false
    previewUrl.value = assistantPreviewUrl(artwork.artwork_id)
}, { immediate: true })

function imageEvent(event, success) {
    if (event.target.dataset.preview !== previewUrl.value) return
    loaded.value = success
    unavailable.value = !success
}
</script>

<template>
    <div class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-base-300 bg-base-100">
    <Link
        :href="artwork.url"
        class="group relative flex min-w-0 flex-col transition-colors hover:bg-primary/5 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
    >
        <div class="relative flex h-36 w-full items-center justify-center overflow-hidden border-b border-base-300/70 bg-base-200 sm:h-40">
            <img
                v-if="!unavailable"
                :src="previewUrl"
                :key="previewUrl"
                :data-preview="previewUrl"
                alt=""
                loading="lazy"
                decoding="async"
                class="absolute inset-0 h-full w-full object-contain"
                :class="{ 'opacity-0': !loaded }"
                @load="imageEvent($event, true)"
                @error="imageEvent($event, false)"
            >
            <span v-if="!loaded" class="flex flex-col items-center gap-1 px-2 text-center text-xs text-base-content/75">
                <PhotoIcon class="h-6 w-6" aria-hidden="true" />
                <span v-if="unavailable">{{ locale === 'en' ? 'Preview unavailable' : 'Превью недоступно' }}</span>
            </span>
            <span v-if="artwork.number" class="absolute left-2 top-2 grid h-8 w-8 place-items-center rounded-lg border border-base-300 bg-base-100 text-sm font-bold text-primary"
                  :aria-label="`${locale === 'en' ? 'Source' : 'Источник'} ${artwork.number}`">{{ artwork.number }}</span>
        </div>
        <span class="flex min-w-0 flex-1 items-start gap-3 p-3">
            <span class="min-w-0 flex-1">
                <span class="block text-sm font-bold leading-snug [overflow-wrap:anywhere]">{{ artwork.title || (locale === 'en' ? 'Untitled' : 'Без названия') }}</span>
                <span v-if="match" class="mt-1.5 inline-block rounded-md bg-base-200 px-1.5 py-0.5 text-xs font-semibold">
                    {{ match === 'supported' ? (locale === 'en' ? 'Verified match' : 'Подтверждённое совпадение')
                        : (locale === 'en' ? 'Partial match' : 'Частичное совпадение') }}
                </span>
                <span class="mt-1 block text-xs font-semibold text-base-content/75 group-hover:text-primary">{{ locale === 'en' ? 'Open work' : 'Открыть работу' }}</span>
            </span>
            <ArrowUpRightIcon class="mt-1 h-4 w-4 shrink-0 text-primary" aria-hidden="true" />
        </span>
    </Link>
    <details v-if="excerpts?.length" class="border-t border-base-300/60 px-2.5 text-xs">
        <summary class="min-h-11 cursor-pointer py-3 font-semibold text-primary">{{ locale === 'en' ? 'Evidence excerpt' : 'Выдержка из источника' }}</summary>
        <ul class="space-y-1 pb-2 leading-relaxed [overflow-wrap:anywhere]">
            <li v-for="excerpt in excerpts" :key="excerpt">{{ excerpt }}</li>
        </ul>
    </details>
    <div v-if="$slots.actions" class="border-t border-base-300/60 px-1.5 py-0.5">
        <slot name="actions" />
    </div>
    </div>
</template>
