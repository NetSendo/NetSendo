<script setup>
import { computed, onMounted, reactive, watch } from "vue";
import { useI18n } from "vue-i18n";
import KnowledgeBase from "@/Components/Brain/Knowledge/KnowledgeBase.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Notice from "@/Components/Ui/Notice.vue";
import Panel from "@/Components/Ui/Panel.vue";
import { askProjects } from "./requests";

/** The tab "Knowledge" of a project: what only this project knows. Loads when it is first shown. */
const props = defineProps({
    project: { type: Object, required: true },
});

const emit = defineEmits(["changed", "notify"]);

const { t } = useI18n();

const state = reactive({ loading: false, failure: "", entries: null, categories: {}, projects: [] });

const askForProjects = () => askProjects(window.axios.get(route("brain.api.projects.index", { active: 1 })), t);

const load = async () => {
    if (state.loading) return;

    Object.assign(state, { loading: true, failure: "" });
    const [knowledge, projects] = await Promise.all([
        askProjects(
            window.axios.get(route("brain.api.knowledge.index", { project: props.project.id, include_inactive: 1 })),
            t,
        ),
        askForProjects(),
    ]);
    state.loading = false;

    const failure = knowledge.failure ?? projects.failure;
    if (failure) {
        state.failure = failure.fields.project || failure.message;
        return;
    }

    // Grouped by category for the API; here the newest are first, as in the settings of Brain
    const entries = Object.values(knowledge.answer.entries)
        .flat()
        .sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at) || b.id - a.id);

    Object.assign(state, {
        entries,
        categories: knowledge.answer.categories,
        projects: projects.answer.projects,
    });
};

onMounted(load);

// Renaming, archiving and bringing back happen on this page, and change where an entry can go
watch(
    () => [props.project.name, props.project.archived],
    async () => {
        const { answer } = await askForProjects();
        if (answer) state.projects = answer.projects;
    },
);

const projects = computed(() => state.projects.map(({ id, name }) => ({ id, name })));
</script>

<template>
    <Panel>
        <KnowledgeBase
            v-if="state.entries"
            :entries="state.entries"
            :categories="state.categories"
            :projects="projects"
            :project="project"
            @changed="emit('changed')"
            @moved="emit('changed')"
            @notify="emit('notify', $event)"
        >
            <template #title>{{ t("brain.projects.tabs.knowledge") }}</template>
        </KnowledgeBase>
        <Notice v-else-if="state.failure" tone="danger">
            <p>{{ state.failure }}</p>
            <SecondaryButton class="mt-3" @click="load">{{ t("brain.projects.knowledge.retry") }}</SecondaryButton>
        </Notice>
        <p v-else role="status" class="text-sm text-slate-600 dark:text-slate-400">{{ t("common.loading") }}</p>
    </Panel>
</template>
