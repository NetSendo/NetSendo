<script setup>
import { useI18n } from "vue-i18n";

/** What can be done with the ticked entries. */
defineProps({
    count: { type: Number, required: true },
    allSelected: { type: Boolean, required: true },
    deleting: { type: Boolean, required: true },
    canMove: { type: Boolean, required: true },
});

const emit = defineEmits(["toggle-all", "move", "delete"]);

const { t } = useI18n();
</script>

<template>
    <div
        class="mb-3 flex flex-wrap items-center gap-3 rounded-xl border border-red-200 bg-red-50/50 px-4 py-3 dark:border-red-800/50 dark:bg-red-900/10"
    >
        <span class="text-sm font-medium text-slate-700 dark:text-slate-300">
            {{ t('brain.knowledge.selected_count', { count: count }) }}
        </span>
        <button
            @click="emit('toggle-all')"
            class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 transition-colors hover:bg-slate-100 dark:border-slate-600 dark:text-slate-400 dark:hover:bg-slate-700"
        >
            {{ allSelected
                ? t('brain.knowledge.deselect_all')
                : t('brain.knowledge.select_all')
            }}
        </button>
        <button
            v-if="canMove"
            @click="emit('move')"
            class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-600 transition-colors hover:bg-slate-100 dark:border-slate-600 dark:text-slate-400 dark:hover:bg-slate-700"
        >
            {{ t('brain.projects.knowledge.move') }}
        </button>
        <button
            @click="emit('delete')"
            :disabled="deleting"
            class="rounded-lg bg-red-500 px-3 py-1.5 text-xs font-medium text-white shadow-lg shadow-red-500/25 transition-all hover:bg-red-600 hover:shadow-xl disabled:opacity-50"
        >
            {{ deleting
                ? t('brain.knowledge.deleting')
                : t('brain.knowledge.delete_selected', { count: count })
            }}
        </button>
    </div>
</template>
