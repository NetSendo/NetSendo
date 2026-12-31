<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import ProjectKnowledge from "@/Components/Brain/Projects/ProjectKnowledge.vue";
import ProjectProfile from "@/Components/Brain/Projects/ProjectProfile.vue";
import ProjectResources from "@/Components/Brain/Projects/ProjectResources.vue";
import ProjectResults from "@/Components/Brain/Projects/ProjectResults.vue";
import { takeNote } from "@/Components/Brain/Projects/nextPageNote";
import { askProjects, reloadProps } from "@/Components/Brain/Projects/requests";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Notice from "@/Components/Ui/Notice.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import SegmentedControl from "@/Components/Ui/SegmentedControl.vue";
import Toast from "@/Components/Ui/Toast.vue";
import { useToast } from "@/Composables/useToast";

/** Brain → Projects → one project. The open tab is the `tab` of the address. */
const props = defineProps({
    project: { type: Object, required: true },
    tab: { type: String, required: true },
    // [{ id, name, from_email }]
    mailboxes: { type: Array, required: true },
    // [{ id, name, logo_url }]
    brands: { type: Array, required: true },
    // The project was just made: tick what its name points to
    suggest: { type: Boolean, default: false },
    // [{ id, title, progress }] and [{ id, title, status, created_at }], for the tab of results
    goals: { type: Array, required: true },
    plans: { type: Array, required: true },
});

const { t } = useI18n();
const { toast, showToast, dismiss } = useToast({ flash: true });

const logo = computed(() => props.brands.find(({ id }) => id === props.project.brand_id)?.logo_url);

const tabs = computed(() => [
    { value: "profile", label: t("brain.projects.tabs.profile") },
    { value: "knowledge", label: t("brain.projects.tabs.knowledge") },
    { value: "resources", label: t("brain.projects.tabs.resources") },
    { value: "offer", label: t("brain.projects.tabs.offer") },
    { value: "tools", label: t("brain.projects.tabs.tools") },
    { value: "results", label: t("brain.projects.tabs.results") },
]);

const RESOURCE_TABS = ["resources", "offer", "tools"];

const showAddress = (tab) => {
    // Changes the address and the prop without asking the server. Not a new entry in the history:
    // going Back to one builds the page again, and what was typed in the form would be lost
    router.replace({
        url: route("brain.projects.show", { id: props.project.id, tab }, false),
        props: (page) => ({ ...page, tab }),
        preserveState: true,
        preserveScroll: true,
    });
};

const openTab = (tab) => {
    if (tab === props.tab) return;

    showAddress(tab);
    // Sales get their project in the background, so the figures are asked for again
    if (tab === "results") reloadProps("project", "goals", "plans");
};

// What a tab shows is asked for when it is first opened, and stays on the way back
const opened = reactive(new Set());

watch(
    () => props.tab,
    (tab) => opened.add(tab),
    { immediate: true },
);

const tabRow = ref(null);

// On a phone the row scrolls, and the open tab may be outside of it
const showOpenTab = async () => {
    await nextTick();
    tabRow.value?.querySelector("[aria-pressed=true]")?.scrollIntoView({ block: "nearest", inline: "nearest" });
};

watch(() => props.tab, showOpenTab);
onMounted(showOpenTab);
onMounted(() => showToast(takeNote()));

const sync = () => reloadProps("project");

const resourcesSaved = async () => {
    await sync();
    // Opening this address again must not tick what the owner has just unticked
    if (props.suggest) showAddress(props.tab);
};

const archiving = ref(false);

const archive = async (archived) => {
    if (archiving.value) return;

    archiving.value = true;
    const { failure } = await askProjects(
        window.axios.post(route("brain.api.projects.archive", props.project.id), { archived }),
        t,
    );
    await sync();
    archiving.value = false;

    if (failure) showToast(failure.message, false);
    else showToast(archived ? t("brain.projects.notes.archived") : t("brain.projects.notes.restored"));
};
</script>

<template>
    <Head :title="project.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <img v-if="logo" :src="logo" alt="" class="h-9 w-9 shrink-0 rounded-lg bg-white object-contain" />
                <PageHeader :title="project.name" class="min-w-0 flex-1 gap-y-2">
                    <Link
                        :href="route('brain.projects.index')"
                        class="inline-flex min-h-10 items-center gap-1.5 rounded-xl border border-slate-300 px-3.5 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 dark:border-slate-600 dark:text-slate-200 dark:hover:bg-slate-700/60"
                    >
                        <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                            <path d="M15 19l-7-7 7-7" />
                        </svg>
                        {{ t("brain.projects.title") }}
                    </Link>
                </PageHeader>
            </div>
        </template>

        <div class="mx-auto grid max-w-5xl grid-cols-1 gap-4">
            <Notice v-if="project.archived" tone="warning" :title="t('brain.projects.archived.notice_title')">
                <p>{{ t("brain.projects.archived.notice_text") }}</p>
                <SecondaryButton class="mt-3" :disabled="archiving" @click="archive(false)">
                    {{ t("brain.projects.archived.restore") }}
                </SecondaryButton>
            </Notice>

            <div ref="tabRow" class="min-w-0">
                <SegmentedControl
                    :model-value="tab"
                    :options="tabs"
                    :label="t('brain.projects.tabs.label')"
                    @update:model-value="openTab"
                />
            </div>

            <!-- Only hidden on the other tabs, so that what was typed is still there on the way back -->
            <ProjectProfile
                v-show="tab === 'profile'"
                :project="project"
                :mailboxes="mailboxes"
                :brands="brands"
                :archiving="archiving"
                @changed="sync"
                @notify="showToast"
                @archive="archive"
            />

            <ProjectKnowledge
                v-if="opened.has('knowledge')"
                v-show="tab === 'knowledge'"
                :project="project"
                @changed="sync"
                @notify="showToast"
            />

            <template v-for="part in RESOURCE_TABS" :key="part">
                <ProjectResources
                    v-if="opened.has(part)"
                    v-show="tab === part"
                    :project="project"
                    :part="part"
                    :title="tabs.find(({ value }) => value === part).label"
                    :suggest="suggest"
                    @changed="resourcesSaved"
                    @notify="showToast"
                />
            </template>

            <ProjectResults
                v-if="opened.has('results')"
                v-show="tab === 'results'"
                :project="project"
                :goals="goals"
                :plans="plans"
                @changed="sync"
                @goals-changed="reloadProps('goals')"
                @notify="showToast"
            />
        </div>

        <Toast :toast="toast" @close="dismiss" />
    </AuthenticatedLayout>
</template>
