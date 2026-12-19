<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { LockClosedIcon, GlobeAltIcon, XMarkIcon, PlusIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
    art: Object, collections: Array, selectedCollections: Array,
    saving: Boolean, error: String,
})
const emit = defineEmits(['close', 'selected', 'createCollection'])
const dialog = ref()
const filter = ref('')
const selected = ref([...(props.selectedCollections ?? [])])
const visible = computed(() => props.collections.filter(col =>
    col.name.toLowerCase().includes(filter.value.trim().toLowerCase())
))

// Creating a collection adds a choice to this draft without writing the artwork.
watch(() => props.collections.map(col => col.id), (ids, before) => {
    for (const id of ids) {
        if (!before.includes(id)) {
            selected.value.push(id)
            filter.value = ''
        }
    }
})
function close() {
    if (!props.saving) emit('close')
}
onMounted(() => dialog.value.showModal())
</script>

<template>
    <dialog ref="dialog" class="modal modal-bottom sm:modal-middle" aria-labelledby="selector-title"
            @cancel.prevent="close" @click.self="close">
        <form class="modal-box flex w-full max-h-[88dvh] flex-col gap-4 bg-base-100 p-5 text-base-content sm:max-w-md"
              @submit.prevent="emit('selected', selected)">
            <div class="flex items-start gap-3">
                <img v-if="art?.thumb_url && !art.is_adult" :src="art.thumb_url" alt="" class="h-14 w-14 rounded-xl object-cover" />
                <div class="min-w-0 flex-1">
                    <h2 id="selector-title" class="text-xl">Сохранить в коллекции</h2>
                    <p v-if="art" class="ui-muted mt-1 truncate text-sm">{{ art.title || 'Без названия' }}</p>
                </div>
                <button type="button" class="ui-icon-button" aria-label="Закрыть" :disabled="saving" @click="close">
                    <XMarkIcon class="h-5 w-5" />
                </button>
            </div>
            <input v-if="collections.length" v-model="filter" type="search" aria-label="Найти коллекцию"
                   placeholder="Найти коллекцию" class="input w-full shrink-0" />
            <div class="overflow-y-auto overscroll-contain">
                <label v-for="col in visible" :key="col.id"
                       class="flex cursor-pointer items-center gap-3 rounded-xl p-3 hover:bg-base-200 has-[:checked]:bg-primary/10">
                    <input type="checkbox" class="checkbox checkbox-primary" v-model="selected" :value="col.id" :disabled="saving" />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-semibold">{{ col.name }}</span>
                        <span class="ui-muted mt-1 flex items-center gap-1 text-xs">
                            <component :is="col.is_private ? LockClosedIcon : GlobeAltIcon" class="h-3 w-3" />
                            {{ col.is_private ? 'Только для вас' : 'Публичная' }}
                        </span>
                    </span>
                </label>
                <p v-if="!visible.length" class="ui-muted py-4 text-center">{{ collections.length ? 'Ничего не найдено' : 'Создайте первую коллекцию' }}</p>
            </div>
            <button type="button" class="btn btn-ghost shrink-0 text-primary" :disabled="saving" @click="emit('createCollection')">
                <PlusIcon class="h-4 w-4" />Создать коллекцию
            </button>
            <p v-if="error" role="alert" class="text-sm text-error">{{ error }}</p>
            <div class="flex shrink-0 items-center justify-between gap-2 border-t border-base-300 pt-4">
                <span class="ui-muted text-sm" aria-live="polite">Выбрано {{ selected.length }}</span>
                <button class="btn btn-primary" :disabled="saving || !collections.length">{{ saving ? 'Сохраняем…' : 'Сохранить' }}</button>
            </div>
        </form>
    </dialog>
</template>
