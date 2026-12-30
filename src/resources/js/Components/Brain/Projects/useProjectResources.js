import { reactive } from "vue";
import { askProjects } from "./requests";

/** An option of the pickers. One picker may show several types, so its id carries the type. */
const optionsOf = (type, rows) => rows.map((row) => ({ ...row, type, id: `${type}:${row.id}` }));

const keysOf = (types, idsByType) => types.flatMap((type) => (idsByType[type] ?? []).map((id) => `${type}:${id}`));

/**
 * What belongs to a project, for the given types: reading it, changing it on the page and saving.
 *
 * `picked` holds what is ticked, saved or not; `suggested` what was ticked for the owner.
 */
export function useProjectResources(project, types, t) {
    const state = reactive({
        loading: false,
        saving: false,
        failure: "",
        refusal: "",
        // By type; null until the first answer
        options: null,
        picked: [],
        suggested: [],
        // Whether something of the other parts of the project was suggested too
        suggestedTypes: [],
    });
    let saved = [];
    // Whether a reload was asked for while one was running
    let again = false;

    const existing = (keys) => {
        const known = new Set(Object.values(state.options).flat().map(({ id }) => id));

        return keys.filter((key) => known.has(key));
    };

    const askForSuggestions = async () => {
        const { answer } = await askProjects(
            window.axios.post(route("brain.api.projects.suggest"), {
                name: project().name,
                aliases: project().aliases,
                project_id: project().id,
            }),
            t,
        );

        // They only save the owner some ticking: without an answer the pickers work as always
        return answer?.suggested ?? {};
    };

    /**
     * Reads everything again. What was ticked or unticked and not saved yet stays that way.
     * Suggestions are only for the first picture: later they would tick again what the owner refused.
     */
    const load = async ({ suggest = false } = {}) => {
        if (state.loading) {
            // The answer on its way may be older than what the reload is for
            again = true;
            return;
        }

        const first = suggest && state.options === null;
        Object.assign(state, { loading: true, failure: "" });
        const [{ answer, failure }, suggestions] = await Promise.all([
            askProjects(window.axios.get(route("brain.api.projects.resources", project().id)), t),
            first ? askForSuggestions() : {},
        ]);
        state.loading = false;

        if (again) {
            again = false;
            return load({ suggest });
        }

        if (failure) {
            state.failure = failure.message;
            return;
        }

        const added = state.picked.filter((key) => !saved.includes(key));
        const removed = saved.filter((key) => !state.picked.includes(key));

        state.options = Object.fromEntries(types.map((type) => [type, optionsOf(type, answer.options[type])]));
        saved = existing(keysOf(types, answer.assigned));

        if (first) {
            state.suggested = existing(keysOf(types, suggestions)).filter((key) => !saved.includes(key));
            state.suggestedTypes = Object.keys(suggestions).filter((type) => suggestions[type].length);
        }

        // On a later load the suggestions still ticked are among the added ones
        const ticked = [...saved, ...added, ...(first ? state.suggested : [])];
        state.picked = existing([...new Set(ticked)]).filter((key) => !removed.includes(key));
    };

    /** Whether the server took it. */
    const save = async () => {
        if (state.saving || state.loading) return false;

        Object.assign(state, { saving: true, refusal: "" });
        const sent = Object.fromEntries(
            types.map((type) => [
                type,
                state.picked.filter((key) => key.startsWith(`${type}:`)).map((key) => Number(key.split(":")[1])),
            ]),
        );
        const { answer, failure } = await askProjects(
            window.axios.put(route("brain.api.projects.resources.update", project().id), sent),
            t,
        );
        state.saving = false;

        if (failure) {
            state.refusal = failure.message || Object.values(failure.fields).join(" ");
            return false;
        }

        saved = existing(keysOf(types, answer.assigned));
        // What came from another project is here now; a connection stays in the others too
        state.options = Object.fromEntries(
            Object.entries(state.options).map(([type, options]) => [
                type,
                options.map((option) => (type !== "connection" && saved.includes(option.id) ? { ...option, project: null } : option)),
            ]),
        );
        state.picked = [...saved];
        state.suggested = [];
        state.suggestedTypes = [];

        return true;
    };

    return { state, load, save };
}
