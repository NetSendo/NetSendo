import { computed, reactive, ref, watch } from "vue";
import { askKnowledge } from "./requests";

/**
 * The entries on the screen, which of them are ticked, and every request that changes them.
 *
 * @param {object} props  of KnowledgeBase.vue
 * @param {(event: string, ...values: any[]) => void} emit  its events: changed, moved, notify
 * @param {(key: string, values?: object) => string} t  translator
 */
export function useKnowledge(props, emit, t) {
    const entries = ref([...props.entries]);
    const filter = ref("all");

    const visible = computed(() => {
        if (props.project) return entries.value.filter((entry) => entry.project_id === props.project.id);
        if (props.shared) return entries.value.filter((entry) => (entry.project_id ?? null) === null);
        if (filter.value === "all") return entries.value;

        const wanted = filter.value === "none" ? null : filter.value;
        return entries.value.filter((entry) => (entry.project_id ?? null) === wanted);
    });

    const selectedIds = ref(new Set());
    const allSelected = computed(() => visible.value.length > 0 && selectedIds.value.size === visible.value.length);

    const toggle = (id) => {
        const next = new Set(selectedIds.value);
        if (!next.delete(id)) next.add(id);
        selectedIds.value = next;
    };

    const toggleAll = () => {
        selectedIds.value = new Set(allSelected.value ? [] : visible.value.map(({ id }) => id));
    };

    // A row that left the screen must not be deleted or moved with the ticked ones
    watch(visible, (rows) => {
        if (selectedIds.value.size === 0) return;
        selectedIds.value = new Set(rows.map(({ id }) => id).filter((id) => selectedIds.value.has(id)));
    });

    const put = (entry) => {
        entries.value = entries.value.map((other) => (other.id === entry.id ? entry : other));
    };

    const drop = (ids) => {
        entries.value = entries.value.filter(({ id }) => !ids.includes(id));
    };

    const adding = reactive({ show: false, saving: false, failure: null });

    const add = async (values) => {
        if (adding.saving) return;

        Object.assign(adding, { saving: true, failure: null });
        const { answer, failure } = await askKnowledge(
            window.axios.post(route("brain.api.knowledge.store"), values),
            t,
        );
        Object.assign(adding, { saving: false, failure });
        if (failure) return;

        entries.value = [answer, ...entries.value];
        adding.show = false;
        emit("changed");
    };

    const editing = reactive({ entry: null, saving: false, failure: null });

    const edit = (entry) => Object.assign(editing, { entry, failure: null });

    const save = async (values) => {
        if (editing.saving) return;

        const { id } = editing.entry;
        Object.assign(editing, { saving: true, failure: null });
        const { answer, failure } = await askKnowledge(
            window.axios.put(route("brain.api.knowledge.update", id), values),
            t,
        );
        editing.saving = false;

        // The form may be closed by now, or open on another entry
        const stillOpen = editing.entry?.id === id;
        if (failure) {
            if (stillOpen) editing.failure = failure;
            return;
        }

        put(answer);
        if (stillOpen) editing.entry = null;
        emit("changed");
    };

    const toggleActive = async (entry) => {
        const { answer } = await askKnowledge(
            window.axios.put(route("brain.api.knowledge.update", entry.id), { is_active: !entry.is_active }),
            t,
        );
        if (answer) put(answer);
    };

    const remove = async (id) => {
        const { failure } = await askKnowledge(window.axios.delete(route("brain.api.knowledge.destroy", id)), t);
        if (failure) return;

        drop([id]);
        emit("changed");
    };

    const deleting = reactive({ show: false, processing: false });

    const removeSelected = async () => {
        const ids = [...selectedIds.value];

        Object.assign(deleting, { show: false, processing: true });
        const { failure } = await askKnowledge(
            window.axios.post(route("brain.api.knowledge.bulk-delete"), { ids }),
            t,
        );
        deleting.processing = false;
        if (failure) return;

        drop(ids);
        selectedIds.value = new Set();
        emit("changed");
    };

    const moving = reactive({ show: false, processing: false, failure: "" });

    const askWhereToMove = () => Object.assign(moving, { show: true, failure: "" });

    /** @param {{ id: number, name: string }|null} target  null makes the entries shared */
    const moveSelected = async (target) => {
        if (moving.processing) return;

        const ids = [...selectedIds.value];

        Object.assign(moving, { processing: true, failure: "" });
        const { answer, failure } = await askKnowledge(
            window.axios.post(route("brain.api.knowledge.bulk-move"), { ids, project_id: target?.id ?? null }),
            t,
        );
        moving.processing = false;
        if (failure) {
            moving.failure = failure.fields.project_id ?? Object.values(failure.fields)[0] ?? failure.message;
            return;
        }

        entries.value = entries.value.map((entry) =>
            ids.includes(entry.id)
                ? { ...entry, project_id: target?.id ?? null, project_name: target?.name ?? null }
                : entry,
        );
        selectedIds.value = new Set();
        moving.show = false;
        emit("moved");
        emit("notify", t("brain.projects.knowledge.moved", { count: answer.moved }));
    };

    return {
        filter, visible, selectedIds, allSelected, toggle, toggleAll,
        adding, add, editing, edit, save, toggleActive, remove,
        deleting, removeSelected, moving, askWhereToMove, moveSelected,
    };
}
