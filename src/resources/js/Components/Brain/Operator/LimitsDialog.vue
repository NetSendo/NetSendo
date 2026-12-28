<script setup>
import { computed, reactive, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";

/** How much Brain may do with the connected tools in a day, in one message and in one task. */
const props = defineProps({
    show: { type: Boolean, required: true },
    // { limits, defaults, used_today } of the operator's state
    state: { type: Object, required: true },
    // (path, data) => why it was refused, or null: of useOperatorState()
    save: { type: Function, required: true },
});

const emit = defineEmits(["close", "saved"]);

const { t, locale } = useI18n();

const groups = computed(() => [
    {
        title: t("brain.operator.limits.daily"),
        fields: [
            { key: "daily_tasks", label: t("brain.operator.limits.daily_tasks"), used: "tasks" },
            { key: "daily_sends", label: t("brain.operator.limits.daily_sends"), used: "sends" },
            { key: "daily_changes", label: t("brain.operator.limits.daily_changes"), used: "changes" },
            { key: "daily_irreversible", label: t("brain.operator.limits.daily_irreversible"), used: "irreversible" },
        ],
    },
    {
        title: t("brain.operator.limits.message"),
        fields: [{ key: "recipients_per_message", label: t("brain.operator.limits.recipients_per_message") }],
    },
    {
        title: t("brain.operator.limits.task"),
        fields: [
            { key: "task_rounds", label: t("brain.operator.limits.task_rounds") },
            { key: "task_calls", label: t("brain.operator.limits.task_calls") },
            { key: "task_minutes", label: t("brain.operator.limits.task_minutes") },
            { key: "task_tokens", label: t("brain.operator.limits.task_tokens") },
        ],
    },
]);

const values = reactive({});
const errors = ref({});
const failure = ref("");
const note = ref("");
const processing = ref(false);

const number = (value) => new Intl.NumberFormat(locale.value).format(value);

const fill = (limits) => Object.entries(limits).forEach(([key, value]) => (values[key] = String(value)));

const clearMessages = () => {
    errors.value = {};
    failure.value = "";
    note.value = "";
};

watch(
    () => props.show,
    (show) => {
        if (!show) return;

        clearMessages();
        fill(props.state.limits);
    },
    { immediate: true },
);

const restore = () => {
    clearMessages();
    fill(props.state.defaults);
    note.value = t("brain.operator.limits.restored");
};

/** The server names a limit by its key ("limits.daily sends"); the owner knows it by its label. */
const named = (fields) =>
    Object.fromEntries(
        Object.entries(fields).map(([path, message]) => {
            const key = path.replace("limits.", "");
            const label = groups.value.flatMap((group) => group.fields).find((field) => field.key === key)?.label;

            return [path, label ? message.replace(`limits.${key.replaceAll("_", " ")}`, () => `“${label}”`) : message];
        }),
    );

const submit = async () => {
    if (processing.value) return;

    clearMessages();

    // Only what was changed: a limit never touched goes on following the default of the installation
    const changed = Object.entries(values).filter(([key, value]) => value.trim() !== String(props.state.limits[key]));
    if (changed.length === 0) return emit("close");

    processing.value = true;
    const refused = await props.save("settings", {
        limits: Object.fromEntries(changed.map(([key, value]) => [key, value.trim()])),
    });
    processing.value = false;

    if (!refused) return emit("saved");

    errors.value = named(refused.fields);
    failure.value = refused.message;
};
</script>

<template>
    <FormDialog
        :show="show"
        max-width="xl"
        :title="t('brain.operator.limits.title')"
        :processing="processing"
        :errors="Object.values(errors)"
        :toast="failure ? { message: failure, success: false } : null"
        :note="note"
        @close="$emit('close')"
        @submit="submit"
    >
        <p class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.operator.limits.intro") }}</p>

        <fieldset v-for="group in groups" :key="group.title" :disabled="processing" class="mt-5 min-w-0">
            <legend class="text-sm font-semibold text-slate-900 dark:text-white">{{ group.title }}</legend>
            <div class="mt-3 grid grid-cols-1 gap-x-5 gap-y-4 sm:grid-cols-2">
                <div v-for="field in group.fields" :key="field.key" class="flex min-w-0 flex-col">
                    <label :for="`limit-${field.key}`" :class="labelClass">{{ field.label }}</label>
                    <input
                        :id="`limit-${field.key}`"
                        v-model="values[field.key]"
                        type="text"
                        inputmode="numeric"
                        autocomplete="off"
                        :aria-invalid="!!errors[`limits.${field.key}`]"
                        :aria-describedby="`limit-${field.key}-help`"
                        class="mt-1 tabular-nums"
                        :class="[fieldClass, { '!border-rose-500': errors[`limits.${field.key}`] }]"
                    />
                    <div :id="`limit-${field.key}-help`">
                        <p v-if="errors[`limits.${field.key}`]" :class="errorClass">{{ errors[`limits.${field.key}`] }}</p>
                        <p v-if="field.used" class="tabular-nums" :class="hintClass">
                            {{ t("brain.operator.limits.used", { count: number(state.used_today[field.used]) }) }}
                        </p>
                    </div>
                </div>
            </div>
        </fieldset>

        <button
            type="button"
            :disabled="processing"
            class="mt-5 text-sm font-medium text-indigo-600 hover:text-indigo-500 disabled:opacity-60 dark:text-indigo-400 dark:hover:text-indigo-300"
            @click="restore"
        >
            {{ t("brain.operator.limits.restore") }}
        </button>
    </FormDialog>
</template>
