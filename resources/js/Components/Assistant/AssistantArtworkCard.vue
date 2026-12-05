<script setup>
import { ArrowUpRightIcon, PhotoIcon } from '@heroicons/vue/24/outline'
import { Link } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import { assistantPreviewUrl } from '../../composables/assistantReplies.js'

const props = defineProps({ artwork: { type: Object, required: true }, diagnostics: Object, locale: String, match: String, excerpts: Array })
const metadataLabels = {
    summary: 'Vision Summary', objects: 'Objects', themes: 'Themes', styles: 'Styles', colors: 'Colors',
    mood: 'Mood', tags_ru: 'Tags RU', tags_en: 'Tags EN', analysis_source: 'Источник анализа',
}
const score = (value, precision) => Number.isFinite(value) ? value.toFixed(precision) : '—'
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
    <div class="flex h-full min-w-0 flex-col">
    <Link
        :href="artwork.url"
        class="group relative flex flex-col overflow-hidden rounded-2xl border border-base-300 bg-base-100 transition-colors hover:border-primary/60 hover:bg-primary/5"
        :class="diagnostics ? 'shrink-0' : 'flex-1'"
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
    <details v-if="excerpts?.length" class="mt-1 rounded-lg bg-base-100 px-2.5 text-xs">
        <summary class="min-h-11 cursor-pointer py-3 font-semibold text-primary">{{ locale === 'en' ? 'Evidence excerpt' : 'Выдержка из источника' }}</summary>
        <ul class="space-y-1 pb-2 leading-relaxed [overflow-wrap:anywhere]">
            <li v-for="excerpt in excerpts" :key="excerpt">{{ excerpt }}</li>
        </ul>
    </details>
    <div v-if="diagnostics" class="mt-1.5 rounded-xl border border-base-300 bg-base-100 px-3 py-2 text-xs">
        <dl class="grid grid-cols-[1fr_auto] gap-x-2 gap-y-1 tabular-nums">
            <dt>Dense Score</dt><dd>{{ score(diagnostics.dense_score, 3) }}</dd>
            <dt>Dense Rank</dt><dd>{{ diagnostics.dense_rank ?? '—' }}</dd>
            <dt>Lexical Rank</dt><dd>{{ diagnostics.lexical_rank ?? '—' }}</dd>
            <dt>Hybrid Rank</dt><dd>{{ diagnostics.hybrid_rank ?? '—' }}</dd>
            <dt>RRF Score</dt><dd>{{ score(diagnostics.rrf_score, 6) }}</dd>
        </dl>
        <details class="mt-2 border-t border-base-300 pt-1">
            <summary class="cursor-pointer py-1.5 font-semibold">Метаданные работы</summary>
            <dl v-if="diagnostics.metadata" class="space-y-1 [overflow-wrap:anywhere]">
                <div v-for="(label, key) in metadataLabels" :key="key">
                    <dt class="font-semibold">{{ label }}</dt>
                    <dd>{{ (Array.isArray(diagnostics.metadata[key]) ? diagnostics.metadata[key].join(', ') : diagnostics.metadata[key]) || '—' }}</dd>
                </div>
            </dl>
            <p v-else>Снимок метаданных недоступен.</p>
        </details>
    </div>
    </div>
</template>
