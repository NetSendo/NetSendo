<script setup>
import { computed, nextTick, onMounted, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";
import { LIMITS, addAlias, removeAlias } from "./useProjectForm";

/**
 * The fields of a project, without a frame or buttons: the dialog of a new project and the first
 * tab of its page put them in a form of their own. The state comes from useProjectForm() and is
 * changed in place, the messages of the other names included.
 */
const props = defineProps({
    form: { type: Object, required: true },
    // Field => the server's message; one of the other names is "aliases.<index>"
    errors: { type: Object, default: () => ({}) },
    mailboxes: { type: Array, required: true },
    brands: { type: Array, required: true },
    autofocus: { type: Boolean, default: false },
});

const { t } = useI18n();

const root = ref(null);
const aliasInput = ref(null);

// Counted as the server counts: characters, without the spaces around the text
const lengthOf = (text) => [...text.trim()].length;

const texts = computed(() => [
    { key: "description", rows: 5, label: t("brain.projects.form.description"), hint: t("brain.projects.form.description_hint") },
    { key: "rules", rows: 7, label: t("brain.projects.form.rules"), hint: t("brain.projects.form.rules_hint") },
]);

const aliasErrors = computed(() => [
    ...new Set(
        Object.entries(props.errors)
            .filter(([field]) => field.split(".")[0] === "aliases")
            .map(([, message]) => message),
    ),
]);

const add = () => {
    addAlias(props.form);
    aliasInput.value?.focus();
};

const remove = async (index) => {
    removeAlias(props.form, props.errors, index);
    // The button that was pressed is gone
    await nextTick();
    aliasInput.value?.focus();
};

const counterClass = (key) =>
    lengthOf(props.form[key]) > LIMITS[key] ? "text-rose-700 dark:text-rose-300" : "text-slate-600 dark:text-slate-400";

watch(
    () => props.errors,
    async () => {
        await nextTick();
        root.value?.querySelector("[aria-invalid=true]")?.focus();
    },
);

onMounted(async () => {
    if (!props.autofocus) return;

    // The dialog around the form is still hidden, and a hidden field takes no focus
    await nextTick();
    root.value?.querySelector("input")?.focus();
});
</script>

<template>
    <div ref="root" class="grid grid-cols-1 gap-5">
        <div>
            <div class="flex items-baseline justify-between gap-3">
                <label for="project-name" :class="labelClass">{{ t("brain.projects.form.name") }}</label>
                <span class="shrink-0 text-xs tabular-nums" :class="counterClass('name')">{{ lengthOf(form.name) }} / {{ LIMITS.name }}</span>
            </div>
            <input
                id="project-name"
                v-model="form.name"
                type="text"
                autocomplete="off"
                required
                :aria-invalid="!!errors.name"
                :aria-describedby="errors.name ? 'project-name-error' : undefined"
                class="mt-1"
                :class="[fieldClass, { '!border-rose-500': errors.name }]"
            />
            <p v-if="errors.name" id="project-name-error" :class="errorClass">{{ errors.name }}</p>
        </div>

        <div>
            <div class="flex items-baseline justify-between gap-3">
                <label for="project-alias" :class="labelClass">{{ t("brain.projects.form.aliases") }}</label>
                <span class="shrink-0 text-xs tabular-nums text-slate-600 dark:text-slate-400">{{ form.aliases.length }} / {{ LIMITS.aliases }}</span>
            </div>
            <ul v-if="form.aliases.length" class="mt-2 flex flex-wrap gap-2">
                <li
                    v-for="(alias, index) in form.aliases"
                    :key="alias"
                    class="flex min-w-0 max-w-full items-center gap-1 rounded-lg border bg-slate-100 py-0.5 pl-2.5 pr-0.5 text-sm text-slate-900 dark:bg-slate-700/60 dark:text-slate-100"
                    :class="errors[`aliases.${index}`] ? 'border-rose-500' : 'border-transparent'"
                >
                    <span class="min-w-0 wrap-anywhere">{{ alias }}</span>
                    <button
                        type="button"
                        :aria-label="t('brain.projects.form.alias_remove', { name: alias })"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-slate-600 transition-colors hover:bg-slate-200 hover:text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 dark:text-slate-400 dark:hover:bg-slate-600 dark:hover:text-white"
                        @click="remove(index)"
                    >
                        <svg aria-hidden="true" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" />
                        </svg>
                    </button>
                </li>
            </ul>
            <div class="mt-2 flex gap-2">
                <!-- Enter adds the name instead of sending the form -->
                <input
                    id="project-alias"
                    ref="aliasInput"
                    v-model="form.aliasDraft"
                    type="text"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    :disabled="form.aliases.length >= LIMITS.aliases"
                    :aria-invalid="aliasErrors.length > 0"
                    aria-describedby="project-alias-help"
                    class="min-w-0"
                    :class="[fieldClass, { '!border-rose-500': aliasErrors.length }]"
                    @keydown.enter.prevent="add"
                />
                <SecondaryButton class="shrink-0" :disabled="!form.aliasDraft.trim()" @click="add">{{ t("common.add") }}</SecondaryButton>
            </div>
            <div id="project-alias-help">
                <p v-for="message in aliasErrors" :key="message" :class="errorClass">{{ message }}</p>
                <p :class="hintClass">
                    {{ t("brain.projects.form.aliases_hint", { count: LIMITS.aliases, min: LIMITS.aliasMin, max: LIMITS.alias }) }}
                </p>
            </div>
        </div>

        <div v-for="text in texts" :key="text.key">
            <div class="flex items-baseline justify-between gap-3">
                <label :for="`project-${text.key}`" :class="labelClass">{{ text.label }}</label>
                <span class="shrink-0 text-xs tabular-nums" :class="counterClass(text.key)">{{ lengthOf(form[text.key]) }} / {{ LIMITS[text.key] }}</span>
            </div>
            <textarea
                :id="`project-${text.key}`"
                v-model="form[text.key]"
                :rows="text.rows"
                :aria-invalid="!!errors[text.key]"
                :aria-describedby="`project-${text.key}-help`"
                class="mt-1 resize-y"
                :class="[fieldClass, { '!border-rose-500': errors[text.key] }]"
            ></textarea>
            <div :id="`project-${text.key}-help`">
                <p v-if="errors[text.key]" :class="errorClass">{{ errors[text.key] }}</p>
                <p :class="hintClass">{{ text.hint }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <div class="min-w-0">
                <label for="project-mailbox" :class="labelClass">{{ t("brain.projects.form.mailbox") }}</label>
                <select
                    id="project-mailbox"
                    v-model="form.default_mailbox_id"
                    :aria-invalid="!!errors.default_mailbox_id"
                    aria-describedby="project-mailbox-help"
                    class="mt-1"
                    :class="[fieldClass, { '!border-rose-500': errors.default_mailbox_id }]"
                >
                    <option value="">{{ t("brain.projects.form.mailbox_none") }}</option>
                    <option v-for="mailbox in mailboxes" :key="mailbox.id" :value="mailbox.id">
                        {{ mailbox.name }} ({{ mailbox.from_email }})
                    </option>
                </select>
                <div id="project-mailbox-help">
                    <p v-if="errors.default_mailbox_id" :class="errorClass">{{ errors.default_mailbox_id }}</p>
                    <p :class="hintClass">{{ t("brain.projects.form.mailbox_hint") }}</p>
                </div>
            </div>

            <div class="min-w-0">
                <label for="project-brand" :class="labelClass">{{ t("brain.projects.form.brand") }}</label>
                <select
                    id="project-brand"
                    v-model="form.brand_id"
                    :aria-invalid="!!errors.brand_id"
                    aria-describedby="project-brand-help"
                    class="mt-1"
                    :class="[fieldClass, { '!border-rose-500': errors.brand_id }]"
                >
                    <option value="">{{ t("brain.projects.form.brand_none") }}</option>
                    <option v-for="brand in brands" :key="brand.id" :value="brand.id">{{ brand.name }}</option>
                </select>
                <div id="project-brand-help">
                    <p v-if="errors.brand_id" :class="errorClass">{{ errors.brand_id }}</p>
                    <p :class="hintClass">{{ t("brain.projects.form.brand_hint") }}</p>
                </div>
            </div>
        </div>
    </div>
</template>
