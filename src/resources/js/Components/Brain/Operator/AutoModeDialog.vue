<script setup>
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import FormDialog from "@/Components/Ui/FormDialog.vue";

/**
 * Asks before Brain is allowed to act without asking. Only the button of this dialog sends the
 * confirmation; closing it leaves the mode as it was.
 */
const props = defineProps({
    show: { type: Boolean, required: true },
    limits: { type: Object, required: true },
    // (path, data) => why it was refused, or null: of useOperatorState()
    save: { type: Function, required: true },
});

const emit = defineEmits(["close", "saved"]);

const { t, locale } = useI18n();

const processing = ref(false);
const failure = ref("");

watch(
    () => props.show,
    () => (failure.value = ""),
);

const number = (value) => new Intl.NumberFormat(locale.value).format(value);

const rows = computed(() => [
    { label: t("brain.operator.limits.daily_sends"), value: props.limits.daily_sends },
    { label: t("brain.operator.limits.daily_changes"), value: props.limits.daily_changes },
    { label: t("brain.operator.limits.daily_irreversible"), value: props.limits.daily_irreversible },
    { label: t("brain.operator.limits.recipients_per_message"), value: props.limits.recipients_per_message },
]);

const confirm = async () => {
    if (processing.value) return;

    processing.value = true;
    failure.value = "";
    const refused = await props.save("settings", { mode: "auto", confirm_auto: true });
    processing.value = false;

    if (refused) failure.value = refused.message || Object.values(refused.fields)[0] || "";
    else emit("saved");
};
</script>

<template>
    <FormDialog
        :show="show"
        danger
        max-width="lg"
        :title="t('brain.operator.auto.title')"
        :processing="processing"
        :submit-label="t('brain.operator.auto.confirm')"
        :processing-label="t('common.processing')"
        :toast="failure ? { message: failure, success: false } : null"
        @close="$emit('close')"
        @submit="confirm"
    >
        <ul class="list-disc space-y-2 pl-5 text-sm text-slate-900 dark:text-white">
            <li>{{ t("brain.operator.auto.acts") }}</li>
            <li>{{ t("brain.operator.auto.steered") }}</li>
            <li>{{ t("brain.operator.auto.responsible") }}</li>
        </ul>

        <h3 class="mt-5 text-sm font-semibold text-slate-900 dark:text-white">{{ t("brain.operator.auto.limits") }}</h3>
        <dl class="mt-2 divide-y divide-slate-200 text-sm dark:divide-slate-700/60">
            <div v-for="row in rows" :key="row.label" class="flex items-baseline justify-between gap-4 py-2">
                <dt class="min-w-0 text-slate-600 dark:text-slate-400">{{ row.label }}</dt>
                <dd class="font-medium tabular-nums text-slate-900 dark:text-white">{{ number(row.value) }}</dd>
            </div>
        </dl>
    </FormDialog>
</template>
