<script setup>
import { computed, ref } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import KnowledgeBase from "@/Components/Brain/Knowledge/KnowledgeBase.vue";
import SemanticSearchPanel from "@/Components/Brain/Knowledge/SemanticSearchPanel.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import Notice from "@/Components/Ui/Notice.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SearchField from "@/Components/Ui/SearchField.vue";
import Toast from "@/Components/Ui/Toast.vue";
import { useToast } from "@/Composables/useToast";

/**
 * Brain → Knowledge base. Knowledge belongs to a project: this page starts with the contents of
 * every project and leads to the right one, where the entries are added and kept. An account
 * without projects sees the whole base at once.
 */
const props = defineProps({
    // As the server gives them, with project_id and project_name, the newest first
    entries: { type: Array, required: true },
    // key => name
    categories: { type: Object, required: true },
    // The active projects: [{ id, name }]
    projects: { type: Array, required: true },
    // { projects: [{ id, name, archived, entries, categories, titles }], shared: { entries, categories, titles } }
    contents: { type: Object, required: true },
    // { id, name, archived } of the project shown, "shared", or null for the contents
    chosen: { type: [Object, String], default: null },
    // The entry to open at once
    entry: { type: Number, default: null },
});

const { t } = useI18n();
const { toast, showToast, dismiss } = useToast();

const withProjects = computed(() => props.contents.projects.length > 0);
const shared = computed(() => props.chosen === "shared");
const project = computed(() => (props.chosen && !shared.value ? props.chosen : null));

const semantic = ref(null);
const entriesChanged = () => semantic.value?.refreshSoon();

const placeOf = (entry) => entry.project_id ?? "shared";
const linkTo = (place, entry = null) => route("brain.knowledge", entry ? { project: place, entry } : { project: place });

// --- The contents

const SHOWN_CATEGORIES = 3;

const card = (place, name, summary, extra = {}) => {
    const categories = Object.entries(summary.categories);

    return {
        place,
        name,
        entries: summary.entries,
        titles: summary.titles,
        more: summary.entries - summary.titles.length,
        categories: categories.slice(0, SHOWN_CATEGORIES).map(([key, count]) => ({ key, count, name: props.categories[key] ?? key })),
        otherCategories: Math.max(categories.length - SHOWN_CATEGORIES, 0),
        ...extra,
    };
};

const cards = computed(() => props.contents.projects.map((item) => card(item.id, item.name, item, { archived: item.archived })));
const sharedCard = computed(() => card("shared", t("brain.knowledge.shared.title"), props.contents.shared));

// --- Finding an entry wherever it is

const query = ref("");
const MAX_RESULTS = 12;

const matches = computed(() => {
    const words = query.value.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return [];

    return props.entries.filter((entry) => {
        const text = `${entry.title}\n${entry.content}`.toLocaleLowerCase();
        return words.every((word) => text.includes(word));
    });
});
const results = computed(() => matches.value.slice(0, MAX_RESULTS));

const CARD =
    "relative flex min-w-0 flex-col gap-3 rounded-2xl border bg-white p-5 transition-colors hover:border-slate-300 dark:bg-slate-800/50 dark:hover:border-slate-600";
const CARD_LINK =
    "wrap-anywhere after:absolute after:inset-0 after:rounded-2xl focus:outline-none focus-visible:after:outline focus-visible:after:outline-2 focus-visible:after:outline-indigo-500";
const BACK =
    "inline-flex min-h-10 items-center gap-1.5 rounded-lg text-sm font-medium text-indigo-700 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 dark:text-indigo-300";
</script>

<template>
    <Head :title="t('brain.knowledge.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :title="t('brain.knowledge.title')" :subtitle="t('brain.knowledge.subtitle')" />
        </template>

        <div class="mx-auto grid max-w-5xl grid-cols-1 gap-4">
            <!-- An account without projects: the whole base, as it always was -->
            <template v-if="!withProjects">
                <Notice tone="info" :title="t('brain.knowledge.no_projects.title')">
                    <p>{{ t("brain.knowledge.no_projects.text") }}</p>
                    <Link :href="route('brain.projects.index')" :class="BACK">{{ t("brain.knowledge.no_projects.open") }}</Link>
                </Notice>
                <Panel>
                    <KnowledgeBase
                        :entries="entries"
                        :categories="categories"
                        :open-entry="entry"
                        @changed="entriesChanged"
                        @notify="showToast"
                    />
                </Panel>
            </template>

            <!-- The contents: every project and what it knows -->
            <template v-else-if="chosen === null">
                <Panel :title="t('brain.knowledge.contents.title')">
                    <p class="max-w-3xl text-sm text-slate-600 dark:text-slate-400">{{ t("brain.knowledge.contents.text") }}</p>
                    <div class="mt-4 flex">
                        <SearchField v-model="query" :placeholder="t('brain.knowledge.search.placeholder')" />
                    </div>

                    <div v-if="query.trim()" class="mt-4" aria-live="polite">
                        <p class="text-sm text-slate-600 dark:text-slate-400">
                            {{
                                matches.length > results.length
                                    ? t("brain.knowledge.search.first", { shown: results.length, count: matches.length })
                                    : t("brain.knowledge.search.found", { count: matches.length })
                            }}
                        </p>
                        <ul v-if="results.length" class="mt-2 divide-y divide-slate-200 dark:divide-slate-700/60">
                            <li v-for="found in results" :key="found.id" class="relative flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
                                <Link
                                    :href="linkTo(placeOf(found), found.id)"
                                    class="min-w-0 flex-1 basis-56 wrap-anywhere text-sm font-medium text-slate-900 after:absolute after:inset-0 hover:underline focus:outline-none focus-visible:underline dark:text-white"
                                >
                                    {{ found.title }}
                                </Link>
                                <span class="shrink-0 text-sm text-slate-600 dark:text-slate-400">
                                    {{ found.project_name ?? t("brain.knowledge.shared.title") }} · {{ categories[found.category] ?? found.category }}
                                </span>
                            </li>
                        </ul>
                    </div>
                </Panel>

                <ul v-if="!query.trim()" class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <li
                        v-for="item in [...cards, sharedCard]"
                        :key="item.place"
                        :class="[
                            CARD,
                            item.place === 'shared'
                                ? 'border-dashed border-slate-300 dark:border-slate-600'
                                : 'border-slate-200 dark:border-slate-700/60',
                        ]"
                    >
                        <div class="flex min-w-0 items-start justify-between gap-3">
                            <h2 class="min-w-0 text-base font-semibold text-slate-900 dark:text-white">
                                <!-- The link covers the card -->
                                <Link :href="linkTo(item.place)" :class="CARD_LINK">{{ item.name }}</Link>
                            </h2>
                            <span
                                class="shrink-0 rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium tabular-nums text-slate-700 dark:bg-slate-700 dark:text-slate-200"
                            >
                                {{ t("brain.knowledge.contents.entries", { count: item.entries }) }}
                            </span>
                        </div>

                        <p v-if="item.place === 'shared'" class="text-sm text-slate-600 dark:text-slate-400">
                            {{ t("brain.knowledge.shared.text") }}
                        </p>
                        <p v-else-if="item.archived" class="text-sm text-slate-600 dark:text-slate-400">
                            {{ t("brain.knowledge.contents.archived") }}
                        </p>

                        <ul v-if="item.titles.length" class="grid gap-1 text-sm text-slate-700 dark:text-slate-300">
                            <li v-for="(title, index) in item.titles" :key="index" class="truncate">{{ title }}</li>
                            <li v-if="item.more > 0" class="text-slate-600 dark:text-slate-400">
                                {{ t("brain.knowledge.contents.more", { count: item.more }) }}
                            </li>
                        </ul>
                        <p v-else-if="item.place !== 'shared'" class="text-sm text-slate-600 dark:text-slate-400">
                            {{ t("brain.knowledge.contents.empty") }}
                        </p>

                        <ul v-if="item.categories.length" class="mt-auto flex flex-wrap gap-1.5">
                            <li
                                v-for="category in item.categories"
                                :key="category.key"
                                class="rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-400"
                            >
                                {{ category.name }} <span class="tabular-nums">{{ category.count }}</span>
                            </li>
                            <li v-if="item.otherCategories" class="px-1 py-0.5 text-xs text-slate-600 dark:text-slate-400">
                                +{{ item.otherCategories }}
                            </li>
                        </ul>
                    </li>
                </ul>
            </template>

            <!-- One place: the knowledge of a project, or what belongs to none -->
            <template v-else>
                <nav :aria-label="t('brain.knowledge.contents.title')">
                    <Link :href="route('brain.knowledge')" :class="BACK">
                        <span aria-hidden="true">←</span> {{ t("brain.knowledge.contents.title") }}
                    </Link>
                </nav>
                <Panel>
                    <KnowledgeBase
                        :key="shared ? 'shared' : project.id"
                        :entries="entries"
                        :categories="categories"
                        :projects="projects"
                        :project="project"
                        :shared="shared"
                        :open-entry="entry"
                        @changed="entriesChanged"
                        @moved="entriesChanged"
                        @notify="showToast"
                    >
                        <template #title>
                            {{ shared ? t("brain.knowledge.shared.title") : t("brain.knowledge.of_project", { name: project.name }) }}
                        </template>
                        <p v-if="shared" class="mb-4 max-w-3xl text-sm text-slate-600 dark:text-slate-400">
                            {{ t("brain.knowledge.shared.hint") }}
                        </p>
                    </KnowledgeBase>
                </Panel>
                <p v-if="project && !project.archived" class="text-sm text-slate-600 dark:text-slate-400">
                    <Link :href="route('brain.projects.show', { id: project.id })" :class="BACK">
                        {{ t("brain.knowledge.to_project", { name: project.name }) }}
                    </Link>
                </p>
            </template>

            <SemanticSearchPanel ref="semantic" />
        </div>

        <Toast :toast="toast" @close="dismiss" />
    </AuthenticatedLayout>
</template>
