<script setup>
import { useI18n } from "vue-i18n";

/** The project of a row in a list that mixes projects, on a line of its own. Nothing for a row without one. */
defineProps({
    name: { type: String, default: null },
});

const { t } = useI18n();
</script>

<template>
    <!-- No width of its own: a long name must not push the rest of the row out of its card -->
    <div v-if="name" class="mt-1 flex w-0 min-w-full">
        <span
            :title="`${t('brain.projects.project')}: ${name}`"
            class="truncate rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700 dark:bg-indigo-500/10 dark:text-indigo-300"
        >
            <span class="sr-only">{{ t("brain.projects.project") }}: </span>{{ name }}
        </span>
    </div>
</template>
