import { reactive, ref } from "vue";
import { askProjects } from "./requests";

/** The limits of BrainProjectController::validated(). */
export const LIMITS = { name: 80, aliases: 10, aliasMin: 2, alias: 80, description: 2000, rules: 3000 };

const blank = () => ({
    name: "",
    aliases: [],
    // Typed as another name, but not added to the list yet
    aliasDraft: "",
    description: "",
    rules: "",
    default_mailbox_id: "",
    brand_id: "",
});

/** Moves the typed name to the list, unless it is there already. */
export const addAlias = (form) => {
    const alias = form.aliasDraft.trim();
    const known = form.aliases.some((other) => other.toLowerCase() === alias.toLowerCase());

    if (alias && !known) form.aliases.push(alias);
    form.aliasDraft = "";
};

/**
 * Takes a name off the list. The server's messages point at places in the list, so the message of
 * this name goes with it and those of the names after it move up by one.
 *
 * `errors` is changed in place: a new object would mean a new answer, and move the focus.
 */
export const removeAlias = (form, errors, index) => {
    form.aliases.splice(index, 1);

    const old = Object.entries(errors).filter(([field]) => field.split(".")[0] === "aliases");

    old.forEach(([field]) => delete errors[field]);
    old.forEach(([field, message]) => {
        // NaN for a message about the whole list, which has just changed
        const place = Number(field.split(".")[1]);

        if (place < index) errors[field] = message;
        if (place > index) errors[`aliases.${place - 1}`] = message;
    });
};

/** The server calls one of the other names "aliases.0"; the reader knows the field by its label. */
const readable = (fields, t) =>
    Object.fromEntries(
        Object.entries(fields).map(([field, message]) => [
            field,
            field.startsWith("aliases") ? message.replace(field, t("brain.projects.form.aliases")) : message,
        ]),
    );

/**
 * The state of ProjectForm and its saving, for the dialog of a new project and for the page of
 * an existing one.
 */
export function useProjectForm(t) {
    const form = reactive(blank());
    const errors = ref({});
    // Why the last save failed, when no field is to blame
    const failure = ref("");
    const processing = ref(false);

    /** Starts over: with the project's values, or empty for a new one. */
    const fill = (project = null, { mailboxes = [], brands = [] } = {}) => {
        // A mailbox or brand that is gone cannot be chosen, and sending it would refuse the save
        const offered = (options, id) => (options.some((option) => option.id === id) ? id : "");

        errors.value = {};
        failure.value = "";
        Object.assign(form, blank());
        if (!project) return;

        Object.assign(form, {
            name: project.name,
            aliases: [...project.aliases],
            description: project.description ?? "",
            rules: project.rules ?? "",
            default_mailbox_id: offered(mailboxes, project.default_mailbox_id),
            brand_id: offered(brands, project.brand_id),
        });
    };

    /** The saved project, or null when the server refused it. */
    const save = async (id = null) => {
        if (processing.value) return null;

        addAlias(form);
        processing.value = true;
        errors.value = {};
        failure.value = "";

        const data = {
            name: form.name,
            aliases: form.aliases,
            description: form.description,
            rules: form.rules,
            default_mailbox_id: form.default_mailbox_id || null,
            brand_id: form.brand_id || null,
        };
        const result = await askProjects(
            id === null
                ? window.axios.post(route("brain.api.projects.store"), data)
                : window.axios.put(route("brain.api.projects.update", id), data),
            t,
        );

        processing.value = false;
        errors.value = readable(result.failure?.fields ?? {}, t);
        failure.value = result.failure?.message ?? "";

        return result.answer?.project ?? null;
    };

    return { form, errors, failure, processing, fill, save };
}
