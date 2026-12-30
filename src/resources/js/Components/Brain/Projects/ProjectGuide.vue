<script setup>
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";

/** The chapter of the Brain guide about projects, in the look of the guide's other cards. */
const { t } = useI18n();

const parts = computed(() => [
    { title: t("brain.guide.projects_state_title"), text: t("brain.guide.projects_state_text") },
    { title: t("brain.guide.projects_defaults_title"), text: t("brain.guide.projects_defaults_text") },
    { title: t("brain.guide.projects_sender_title"), text: t("brain.guide.projects_sender_text") },
    { title: t("brain.guide.projects_limit_title"), text: t("brain.guide.projects_limit_text") },
    { title: t("brain.guide.projects_work_title"), text: t("brain.guide.projects_work_text") },
    { title: t("brain.guide.projects_results_title"), text: t("brain.guide.projects_results_text") },
]);
</script>

<template>
    <div>
        <h3 class="mb-1 text-lg font-semibold text-gray-800 dark:text-gray-100">📁 {{ t("brain.guide.projects_title") }}</h3>
        <p class="mb-4 max-w-3xl text-sm text-gray-600 dark:text-gray-300">{{ t("brain.guide.projects_intro") }}</p>
        <div class="grid gap-4 sm:grid-cols-2">
            <div
                v-for="part in parts"
                :key="part.title"
                class="rounded-2xl border bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800"
            >
                <h4 class="font-semibold text-gray-900 dark:text-white">{{ part.title }}</h4>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ part.text }}</p>
            </div>
        </div>
        <Link
            :href="route('brain.projects.index')"
            class="mt-4 inline-block rounded-lg border border-cyan-500 px-4 py-2 text-sm font-semibold text-cyan-700 hover:bg-cyan-50 dark:text-cyan-400 dark:hover:bg-cyan-950/30"
        >
            {{ t("brain.guide.projects_link") }}
        </Link>
    </div>
</template>
