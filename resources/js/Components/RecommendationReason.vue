<script setup>
import { computed } from 'vue'

const props = defineProps({ reason: Object, locale: String })
const en = computed(() => (props.locale || document.documentElement.lang).startsWith('en'))
const labels = {
    vector: ['Векторный поиск по метаданным', 'Metadata vector search'],
    tag: ['Общий тег', 'Shared tag'], title: ['По названию', 'Title match'],
    popularity: ['По популярности', 'Popularity'],
    tags: ['Теги авторов', 'Creator tags'], colors: ['Цвет', 'Color'], styles: ['Стиль', 'Style'],
    objects: ['Объекты', 'Objects'], medium: ['Техника', 'Medium'], composition: ['Композиция', 'Composition'],
}
const label = key => labels[key]?.[Number(en.value)]
</script>

<template>
    <section v-if="reason" class="my-2 space-y-1 rounded-xl bg-base-200 p-3 text-xs leading-relaxed [overflow-wrap:anywhere]">
        <h4 class="font-bold">{{ label(reason.method) }}</h4>
        <p v-if="reason.method === 'vector'">
            {{ en ? 'Observations below do not measure vector weights.' : 'Наблюдения ниже не показывают вклад в оценку сходства.' }}
        </p>
        <p v-for="entry in reason.shared" :key="entry.field + entry.value">
            {{ en ? 'Shared' : 'Общее' }} · {{ label(entry.field) }} · {{ entry.value }}
        </p>
        <p v-if="reason.difference">
            {{ en ? 'Different descriptions' : 'Различия в описаниях' }} · {{ label(reason.difference.field) }}
            <span class="block">① {{ reason.difference.left }}</span>
            <span class="block">② {{ reason.difference.right }}</span>
        </p>
        <p v-if="reason.difference || reason.shared.some(item => item.field !== 'tags')" class="text-base-content/75">
            {{ en ? 'Visual details from image analysis' : 'Визуальные признаки по анализу изображения' }}
        </p>
        <div class="flex flex-wrap gap-x-4 font-semibold text-primary">
            <a :href="`/artworks/${reason.anchor_id}`" class="inline-flex min-h-11 items-center underline">① {{ en ? 'Original' : 'Исходная' }} #{{ reason.anchor_id }}</a>
            <a :href="`/artworks/${reason.target_id}`" class="inline-flex min-h-11 items-center underline">② {{ en ? 'Match' : 'Похожая' }} #{{ reason.target_id }}</a>
        </div>
    </section>
</template>
