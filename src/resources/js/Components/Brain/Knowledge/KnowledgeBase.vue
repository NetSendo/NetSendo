<script setup>
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import ProjectFilter from "@/Components/Brain/Projects/ProjectFilter.vue";
import AddEntryForm from "./AddEntryForm.vue";
import BulkBar from "./BulkBar.vue";
import DeleteEntriesModal from "./DeleteEntriesModal.vue";
import EditEntryModal from "./EditEntryModal.vue";
import EntriesTable from "./EntriesTable.vue";
import MoveEntriesDialog from "./MoveEntriesDialog.vue";
import ViewEntryModal from "./ViewEntryModal.vue";
import { useKnowledge } from "./useKnowledge";

/**
 * What Brain knows: the entries, the form of an entry and what can be done with the ticked ones.
 * Without a place it shows all of them. With `project` it shows what belongs to that project, with
 * `shared` what belongs to none. With neither a project nor any active one, nothing about projects
 * is shown.
 *
 * The default slot goes between the header and the entries, `title` replaces the heading.
 */
const props = defineProps({
    // As the server gives them, with project_id and project_name. Read once, then kept here
    entries: { type: Array, required: true },
    // key => name
    categories: { type: Object, required: true },
    // The active ones: [{ id, name }]
    projects: { type: Array, default: () => [] },
    // { id, name, archived }
    project: { type: Object, default: null },
    // Only the entries of no project
    shared: { type: Boolean, default: false },
    // The id of an entry to show at once, as a search result links to it
    openEntry: { type: Number, default: null },
});

const emit = defineEmits([
    // Something was added, edited or deleted
    "changed",
    "moved",
    // message
    "notify",
]);

const { t } = useI18n();

const {
    filter, visible, selectedIds, allSelected, toggle, toggleAll,
    adding, add, editing, edit, save, toggleActive, remove,
    deleting, removeSelected, moving, askWhereToMove, moveSelected,
} = useKnowledge(props, emit, t);

const withProjects = computed(() => props.project !== null || props.projects.length > 0);
const withFilter = computed(() => props.project === null && !props.shared && props.projects.length > 0);

// The server takes no new entry for an archived project
const canAdd = computed(() => !props.project?.archived);

// A new entry belongs to the project that is being looked at, or it would not show up after saving
const projectOfNew = computed(() => props.project?.id ?? (typeof filter.value === "number" ? filter.value : null));

const targets = computed(() => props.projects.filter(({ id }) => id !== props.project?.id));

const emptyText = computed(() => {
    if (props.project || typeof filter.value === "number") return t("brain.projects.knowledge.empty_project");
    if (props.shared || filter.value === "none") return t("brain.projects.knowledge.empty_shared");

    return t("brain.knowledge.empty");
});

const toggleAddForm = () => {
    adding.show = !adding.show;
    adding.failure = null;
};

const viewing = ref(visible.value.find(({ id }) => id === props.openEntry) ?? null);

const startEdit = (entry) => {
    viewing.value = null;
    edit(entry);
};
</script>

<template>
    <div class="mb-4 flex items-center justify-between">
        <h3 class="flex items-center gap-2 text-lg font-semibold text-slate-900 dark:text-white">
            <slot name="title">📚 {{ t("brain.knowledge.title") }}</slot>
            <span
                class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-500 dark:bg-slate-700 dark:text-slate-400"
            >
                {{ visible.length }}
            </span>
        </h3>
        <button
            v-if="canAdd"
            @click="toggleAddForm"
            class="rounded-lg bg-gradient-to-r from-cyan-500 to-blue-600 px-3 py-2 text-xs font-medium text-white shadow-lg shadow-cyan-500/25 transition-all hover:shadow-xl"
        >
            {{ adding.show ? t("brain.knowledge.cancel") : t("brain.knowledge.add") }}
        </button>
    </div>

    <p v-if="!canAdd" class="mb-4 text-sm text-slate-600 dark:text-slate-400">
        {{ t("brain.projects.knowledge.add_archived") }}
    </p>

    <slot />

    <AddEntryForm
        v-if="adding.show && canAdd"
        :categories="categories"
        :with-project="withProjects"
        :projects="projects"
        :project-id="projectOfNew"
        :saving="adding.saving"
        :failure="adding.failure"
        @submit="add"
    />

    <div v-if="withFilter" class="mb-3 flex">
        <ProjectFilter
            v-model="filter"
            :projects="projects"
            :all-label="t('brain.projects.knowledge.all')"
            :none-label="t('brain.projects.knowledge.shared')"
        />
    </div>

    <BulkBar
        v-if="selectedIds.size > 0"
        :count="selectedIds.size"
        :all-selected="allSelected"
        :deleting="deleting.processing"
        :can-move="withProjects"
        @toggle-all="toggleAll"
        @move="askWhereToMove"
        @delete="deleting.show = true"
    />

    <DeleteEntriesModal
        v-if="deleting.show"
        :count="selectedIds.size"
        @close="deleting.show = false"
        @confirm="removeSelected"
    />

    <MoveEntriesDialog
        v-if="withProjects"
        :show="moving.show"
        :count="selectedIds.size"
        :projects="targets"
        :processing="moving.processing"
        :failure="moving.failure"
        @close="moving.show = false"
        @submit="moveSelected"
    />

    <EntriesTable
        :entries="visible"
        :categories="categories"
        :selected-ids="selectedIds"
        :all-selected="allSelected"
        :with-project="withFilter"
        :projects="projects"
        :empty-text="emptyText"
        @toggle-all="toggleAll"
        @toggle="toggle"
        @toggle-active="toggleActive"
        @view="viewing = $event"
        @edit="startEdit"
        @delete="remove"
    />

    <ViewEntryModal
        v-if="viewing"
        :entry="viewing"
        :categories="categories"
        @close="viewing = null"
        @edit="startEdit(viewing)"
    />

    <EditEntryModal
        v-if="editing.entry"
        :key="editing.entry.id"
        :entry="editing.entry"
        :categories="categories"
        :with-project="withProjects"
        :projects="projects"
        :saving="editing.saving"
        :failure="editing.failure"
        @close="editing.entry = null"
        @submit="save"
    />
</template>
