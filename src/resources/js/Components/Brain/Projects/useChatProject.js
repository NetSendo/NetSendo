import { computed, ref } from "vue";
import { ask } from "@/Components/Brain/Tools/requests";

/**
 * The project of the open conversation, of the one about to start, and the filter of the list.
 * An account without projects sends and asks for nothing about them.
 *
 * @param {object} page  what the chat page shares
 * @param {() => { id: number, name: string }[]} page.projects  the active ones
 * @param {import("vue").Ref<object[]>} page.conversations  the list
 * @param {import("vue").Ref<number|null>} page.activeId  the open conversation
 * @param {import("vue").Ref<boolean>} page.isNew  whether "New conversation" was clicked
 * @param {() => Promise<Error|undefined>} page.reloadList  gives back the error of a failed request
 * @param {(message: string) => void} page.onRefused
 * @param {(key: string) => string} t  translator
 */
export function useChatProject({ projects, conversations, activeId, isNew, reloadList, onRefused }, t) {
    // "all", "none" or an id
    const filter = ref("all");
    // What the first message of a new conversation carries: "auto", "none" or an id
    const picked = ref("auto");
    // Of the open conversation: { id, choice, project }. Kept apart from the list, which may not hold it
    const open = ref(null);
    // A choice on its way to the server: { id, value }
    const pending = ref(null);

    const switching = computed(() => pending.value !== null);

    const switchValue = computed(() => {
        if (!open.value) return picked.value;
        if (pending.value?.id === open.value.id) return pending.value.value;

        return open.value.choice === "manual" ? (open.value.project?.id ?? "none") : "auto";
    });
    const recognised = computed(() => open.value?.project ?? null);

    const pickFromFilter = () => {
        picked.value = filter.value === "all" ? "auto" : filter.value;
    };

    // With nothing open and nothing picked the server goes on with the last conversation. A picked
    // project must not land on that one, which is not on the screen.
    const startsNew = computed(() => isNew.value || (activeId.value === null && picked.value !== "auto"));

    /** What a message sent now says about the project. Only a new conversation gets one this way. */
    const projectToSend = () =>
        projects().length && activeId.value === null && startsNew.value ? { project: picked.value } : {};

    const listParams = () => (filter.value === "all" ? {} : { project: filter.value });

    const write = (id, choice, project) => {
        const row = conversations.value.find((conversation) => conversation.id === id);
        if (row) Object.assign(row, { project_choice: choice, project });
        if (activeId.value === id) open.value = { id, choice, project };
    };

    /** A conversation was opened: a row of the list, or the answer of the server. */
    const showProjectOf = (conversation) => {
        if (conversation?.id !== activeId.value) return;
        open.value = { id: conversation.id, choice: conversation.project_choice, project: conversation.project };
    };

    const startNew = () => {
        open.value = null;
        pickFromFilter();
    };

    /** An answer came, with a decision about the project or without one. */
    const answered = (id, decision) => {
        if (!projects().length || !id) return;
        if (decision) {
            write(id, decision.choice, decision.id ? { id: decision.id, name: decision.name } : null);
            return;
        }
        if (open.value?.id === id) return;

        // An answer that failed says nothing, but the conversation is open from now on
        const row = conversations.value.find((conversation) => conversation.id === id);
        if (row) showProjectOf(row);
        else write(id, picked.value === "auto" ? "auto" : "manual", projects().find((project) => project.id === picked.value) ?? null);
    };

    /** @returns {Promise<boolean>} whether the conversation is in the chosen project now */
    const choose = async (value) => {
        const id = activeId.value;

        if (id === null) {
            picked.value = value;
            return true;
        }
        if (switching.value) return false;

        pending.value = { id, value };
        const { answer, failure } = await ask(
            window.axios.put(`/brain/api/conversations/${id}`, { project: value }),
            t,
        );
        if (answer) write(id, answer.project_choice, answer.project);
        pending.value = null;

        if (failure) {
            onRefused(
                failure.status === 404
                    ? t("brain.projects.chat.conversation_gone")
                    : failure.fields.project || failure.message,
            );
            return false;
        }

        // It may belong to the filtered list now, or not any more
        if (filter.value !== "all") reloadList();

        return true;
    };

    const filterBy = async (value) => {
        const before = { filter: filter.value, picked: picked.value };

        filter.value = value;
        if (activeId.value === null) pickFromFilter();

        const error = await reloadList();
        if (!error || filter.value !== value) return;

        filter.value = before.filter;
        if (activeId.value === null) picked.value = before.picked;
        onRefused(t(error.response?.status === 422 ? "brain.projects.failures.gone" : "common.notifications.error_occurred"));
    };

    return {
        filter, filterBy, listParams, switchValue, recognised, switching, choose,
        startsNew, projectToSend, showProjectOf, startNew, answered,
    };
}
