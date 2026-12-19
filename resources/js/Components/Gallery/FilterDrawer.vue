<script setup>
import { computed, ref } from 'vue'
import { AdjustmentsHorizontalIcon, XMarkIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ filters: Object })
const emit = defineEmits(['apply', 'reset'])
const dialog = ref()
const draft = ref({})
const groups = [
    { key: 'category', label: 'Тип работы', options: { all: 'Все работы', images: 'Изображения', videos: 'Видео' } },
    { key: 'ai', label: 'Использование ИИ', options: { '': 'Любые', 1: 'С ИИ', 0: 'Без ИИ' } },
    { key: 'sort', label: 'Сортировка', options: { popular: 'Популярные', views: 'По просмотрам', latest: 'Сначала новые' } },
]
const count = computed(() => Number(props.filters.category !== 'all') +
    Number(props.filters.ai !== '') + Number(props.filters.sort !== 'popular'))

function open() {
    draft.value = { ...props.filters }
    dialog.value.showModal()
}
function submit() {
    dialog.value.close()
    emit('apply', draft.value)
}
</script>

<template>
    <button class="btn gap-2" aria-haspopup="dialog" @click="open">
        <AdjustmentsHorizontalIcon class="h-5 w-5" /> Фильтры
        <span v-if="count" class="badge badge-primary badge-sm">{{ count }}</span>
    </button>
    <dialog ref="dialog" class="modal modal-bottom sm:modal-middle" aria-label="Фильтры" @click.self="dialog.close()">
        <form class="modal-box w-full bg-base-100" @submit.prevent="submit">
            <div class="flex items-center justify-between">
                <h2 class="text-2xl">Фильтры</h2>
                <button type="button" aria-label="Закрыть" class="ui-icon-button" @click="dialog.close()">
                    <XMarkIcon class="h-5 w-5" />
                </button>
            </div>
            <fieldset v-for="group in groups" :key="group.key" class="mt-5">
                <legend class="mb-2 font-bold">{{ group.label }}</legend>
                <div class="flex flex-wrap gap-2">
                    <label v-for="(label, value) in group.options" :key="value"
                           class="flex cursor-pointer items-center gap-2 rounded-xl border border-base-300 px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/10">
                        <input v-model="draft[group.key]" type="radio" :name="group.key" :value="value" class="radio radio-primary radio-xs" />
                        {{ label }}
                    </label>
                </div>
            </fieldset>
            <div class="mt-7 flex flex-wrap items-center justify-end gap-2">
                <button type="button" class="btn btn-ghost mr-auto" @click="dialog.close(); emit('reset')">Сбросить</button>
                <button type="button" class="btn" @click="dialog.close()">Отмена</button>
                <button class="btn btn-primary">Применить</button>
            </div>
        </form>
    </dialog>
</template>
