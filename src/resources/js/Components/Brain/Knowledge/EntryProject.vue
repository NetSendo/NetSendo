<script setup>
import { useI18n } from "vue-i18n";
import { isArchived } from "./entry";

/** The project of an entry in a row of the table. */
defineProps({
    entry: { type: Object, required: true },
    // The active ones: [{ id, name }]
    projects: { type: Array, required: true },
});

const { t } = useI18n();
</script>

<template>
    <div class="flex max-w-48 flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
        <template v-if="entry.project_id == null">{{ t("brain.projects.knowledge.shared") }}</template>
        <template v-else>
            <span class="min-w-0 break-words font-medium text-slate-700 dark:text-slate-300">{{ entry.project_name }}</span>
            <span
                v-if="isArchived(entry.project_id, projects)"
                class="whitespace-nowrap rounded-full bg-slate-100 px-2 py-0.5 text-slate-600 dark:bg-slate-700 dark:text-slate-300"
            >
                {{ t("brain.projects.knowledge.archived") }}
            </span>
        </template>
    </div>
</template>
