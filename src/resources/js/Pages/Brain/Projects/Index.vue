<script setup>
import { computed, ref } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import ProjectAutonomy from "@/Components/Brain/Projects/ProjectAutonomy.vue";
import ProjectForm from "@/Components/Brain/Projects/ProjectForm.vue";
import { revenueText } from "@/Components/Brain/Projects/results";
import { leaveNote, takeNote } from "@/Components/Brain/Projects/nextPageNote";
import { askProjects, reloadProps } from "@/Components/Brain/Projects/requests";
import { useProjectForm } from "@/Components/Brain/Projects/useProjectForm";
import GoldNotice from "@/Components/License/GoldNotice.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CreateLink from "@/Components/Ui/CreateLink.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import Panel from "@/Components/Ui/Panel.vue";
import Toast from "@/Components/Ui/Toast.vue";
import { useLicense } from "@/Composables/useLicense";
import { useToast } from "@/Composables/useToast";

/** Brain → Projects: the owner's separate businesses, which Brain can work for. */
const props = defineProps({
    projects: { type: Array, required: true },
    // [{ id, name, from_email }]
    mailboxes: { type: Array, required: true },
    // [{ id, name, logo_url }]
    brands: { type: Array, required: true },
});

const { t, locale } = useI18n();
const { can } = useLicense();
const { toast, showToast, dismiss } = useToast({ flash: true });

const active = computed(() => props.projects.filter(({ archived }) => !archived));
const archived = computed(() => props.projects.filter((project) => project.archived));
const archiveOpen = ref(false);

const logoOf = (project) => props.brands.find(({ id }) => id === project.brand_id)?.logo_url;

/** Only what the server counts. */
const countsOf = ({ counts }) =>
    [
        { key: "knowledge", label: t("brain.projects.counts.knowledge") },
        { key: "lists", label: t("brain.projects.counts.lists") },
        { key: "mailboxes", label: t("brain.projects.counts.mailboxes") },
        { key: "offers", label: t("brain.projects.counts.offers") },
        { key: "tools", label: t("brain.projects.counts.tools") },
    ].filter(({ key }) => counts[key] !== undefined);

/** "30 days: PLN 12,400 · sends 2 of 5". An archived project has no figures. */
const resultsOf = ({ stats }) => {
    if (!stats) return "";

    const { revenue_30d: revenue, sends_this_week: count, sends_limit: limit } = stats;

    return [
        revenue.length
            ? t("brain.projects.stats.revenue", { amount: revenueText(revenue, locale.value) })
            : t("brain.projects.stats.no_sales"),
        limit === null
            ? t("brain.projects.stats.sends_unlimited", { count })
            : t("brain.projects.stats.sends", { count, limit }),
    ].join(" · ");
};

const sync = () => reloadProps("projects");

// --- A new project --------------------------------------------------------------------
const { form, errors, failure, processing, fill, save } = useProjectForm(t);
const adding = ref(false);
// From the first request until the page of the new project is there
const creating = ref(false);

const openForm = () => {
    dismiss();
    fill();
    adding.value = true;
};

/** The tab with something to suggest, or null. */
const suggestedTab = async ({ id, name, aliases }) => {
    const { answer } = await askProjects(
        window.axios.post(route("brain.api.projects.suggest"), { name, aliases, project_id: id }),
        t,
    );
    const { list = [], mailbox = [], ...products } = answer?.suggested ?? {};

    if (list.length || mailbox.length) return "resources";

    return Object.values(products).some((ids) => ids.length) ? "offer" : null;
};

const create = async () => {
    if (creating.value) return;

    creating.value = true;
    const project = await save();
    if (!project) {
        creating.value = false;
        return;
    }

    // What its name points to is ticked on the project's page, for the owner to check and save
    const tab = await suggestedTab(project);
    let opened = false;

    leaveNote(t("brain.projects.notes.created", { name: project.name }));

    router.visit(route("brain.projects.show", { id: project.id, ...(tab && { tab, suggest: 1 }) }), {
        onSuccess: () => (opened = true),
        // Told below, without the error of Inertia
        onNetworkError: () => false,
        onFinish: async () => {
            if (opened) return;

            // The project exists all the same
            creating.value = false;
            adding.value = false;
            await sync();
            showToast(takeNote());
        },
    });
};

// --- The archive ----------------------------------------------------------------------
const restoring = ref(null);

const restore = async (project) => {
    if (restoring.value) return;

    restoring.value = project.id;
    const { failure: refused } = await askProjects(
        window.axios.post(route("brain.api.projects.archive", project.id), { archived: false }),
        t,
    );
    await sync();
    restoring.value = null;

    if (refused) showToast(refused.message, false);
    else showToast(t("brain.projects.notes.restored"));
};
</script>

<template>
    <Head :title="t('brain.projects.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :title="t('brain.projects.title')" :subtitle="t('brain.projects.subtitle')">
                <CreateLink @click="openForm">{{ t("brain.projects.new") }}</CreateLink>
            </PageHeader>
        </template>

        <div class="mx-auto grid max-w-5xl grid-cols-1 gap-4">
            <GoldNotice
                v-if="active.length && !can('brain_autonomy')"
                feature="brain_autonomy"
                :message="t('brain.projects.autonomous.locked')"
            />

            <Panel v-if="active.length === 0" :title="t('brain.projects.title')" flush>
                <EmptyState
                    :title="archived.length ? t('brain.projects.empty.archived_title') : t('brain.projects.empty.title')"
                    :description="t('brain.projects.empty.text')"
                >
                    <CreateLink @click="openForm">{{ t("brain.projects.new") }}</CreateLink>
                </EmptyState>
            </Panel>

            <ul v-else class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <li
                    v-for="project in active"
                    :key="project.id"
                    class="relative flex min-w-0 flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-5 transition-colors hover:border-slate-300 dark:border-slate-700/60 dark:bg-slate-800/50 dark:hover:border-slate-600"
                >
                    <div class="flex min-w-0 items-center gap-3">
                        <img v-if="logoOf(project)" :src="logoOf(project)" alt="" class="h-9 w-9 shrink-0 rounded-lg bg-white object-contain" />
                        <h2 class="min-w-0 text-base font-semibold text-slate-900 dark:text-white">
                            <!-- The link covers the card; the switch lies above it -->
                            <Link
                                :href="route('brain.projects.show', project.id)"
                                class="line-clamp-2 wrap-anywhere after:absolute after:inset-0 after:rounded-2xl focus:outline-none focus-visible:after:outline focus-visible:after:outline-2 focus-visible:after:outline-indigo-500"
                            >
                                {{ project.name }}
                            </Link>
                        </h2>
                    </div>
                    <p v-if="project.description" class="line-clamp-2 wrap-anywhere text-sm text-slate-600 dark:text-slate-400">
                        {{ project.description }}
                    </p>
                    <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.no_description") }}</p>

                    <ul class="mt-auto flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600 dark:text-slate-400">
                        <li v-for="count in countsOf(project)" :key="count.key">
                            {{ count.label }}
                            <span class="font-medium tabular-nums text-slate-900 dark:text-white">{{ project.counts[count.key] }}</span>
                        </li>
                    </ul>

                    <ProjectAutonomy
                        :project="project"
                        class="relative z-10 border-t border-slate-200 pt-3 dark:border-slate-700/60"
                        @changed="sync"
                        @notify="showToast"
                    />
                    <p v-if="resultsOf(project)" class="text-sm tabular-nums text-slate-600 dark:text-slate-400">{{ resultsOf(project) }}</p>
                </li>
            </ul>

            <Panel v-if="archived.length">
                <button
                    type="button"
                    :aria-expanded="archiveOpen"
                    aria-controls="archived-projects"
                    class="-m-2 flex items-center gap-2 rounded-lg p-2 text-left text-sm font-medium text-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 dark:text-slate-200"
                    @click="archiveOpen = !archiveOpen"
                >
                    <svg
                        aria-hidden="true"
                        class="h-4 w-4 shrink-0 transition-transform"
                        :class="archiveOpen ? 'rotate-90' : ''"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        viewBox="0 0 24 24"
                    >
                        <path d="M9 5l7 7-7 7" />
                    </svg>
                    {{ t("brain.projects.archived.title") }}
                    <span class="tabular-nums text-slate-600 dark:text-slate-400">{{ archived.length }}</span>
                </button>
                <ul
                    v-show="archiveOpen"
                    id="archived-projects"
                    class="mt-4 divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
                >
                    <li
                        v-for="project in archived"
                        :key="project.id"
                        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3 last:pb-0"
                    >
                        <Link
                            :href="route('brain.projects.show', project.id)"
                            class="min-w-0 wrap-anywhere text-sm font-medium text-slate-900 hover:text-indigo-600 dark:text-white dark:hover:text-indigo-400"
                        >
                            {{ project.name }}
                        </Link>
                        <SecondaryButton :disabled="restoring !== null" @click="restore(project)">
                            {{ t("brain.projects.archived.restore") }}
                        </SecondaryButton>
                    </li>
                </ul>
            </Panel>
        </div>

        <FormDialog
            :show="adding"
            max-width="2xl"
            :title="t('brain.projects.new')"
            :processing="processing || creating"
            :submit-label="t('brain.projects.create')"
            :errors="[...new Set(Object.values(errors))]"
            :toast="failure ? { message: failure, success: false } : null"
            @close="adding = false"
            @submit="create"
        >
            <ProjectForm :form="form" :errors="errors" :mailboxes="mailboxes" :brands="brands" autofocus />
        </FormDialog>

        <Toast :toast="toast" @close="dismiss" />
    </AuthenticatedLayout>
</template>
