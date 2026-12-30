<script setup>
import { useI18n } from "vue-i18n";

/** Whose numbers and lists the Monitor shows now. Nothing while it shows everything. */
defineProps({
    // "all", "none" or the id of a project
    filter: { type: [String, Number], required: true },
    // { id, name } of that project
    project: { type: Object, default: null },
});

const { t } = useI18n();
</script>

<template>
    <p v-if="filter !== 'all'" role="status" class="mb-4 break-words text-sm text-slate-600 dark:text-slate-400">
        {{ project ? t("brain.projects.monitor.of_project", { name: project.name }) : t("brain.projects.monitor.of_none") }}
    </p>
</template>
