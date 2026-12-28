<script setup>
import { ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import { useLimitTexts } from "./useLimitTexts";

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

const { t } = useI18n();
const { groups, number } = useLimitTexts();

const processing = ref(false);
const failure = ref("");

watch(
    () => props.show,
    () => (failure.value = ""),
);

// The mode may be on by the time the answer comes, so the window waits for it
const close = () => {
    if (!processing.value) emit("close");
};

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
        @close="close"
        @submit="confirm"
    >
        <ul class="list-disc space-y-2 pl-5 text-sm text-slate-900 dark:text-white">
            <li>{{ t("brain.operator.auto.acts") }}</li>
            <li>{{ t("brain.operator.auto.steered") }}</li>
            <li>{{ t("brain.operator.auto.responsible") }}</li>
        </ul>

        <h3 class="mt-5 text-sm font-semibold text-slate-900 dark:text-white">{{ t("brain.operator.auto.limits") }}</h3>
        <div v-for="group in groups" :key="group.title" class="mt-3">
            <h4 class="text-xs font-semibold text-slate-700 dark:text-slate-300">{{ group.title }}</h4>
            <dl class="divide-y divide-slate-200 text-sm dark:divide-slate-700/60">
                <div v-for="field in group.fields" :key="field.key" class="flex items-baseline justify-between gap-4 py-1.5">
                    <dt class="min-w-0 text-slate-600 dark:text-slate-400">{{ field.label }}</dt>
                    <dd class="font-medium tabular-nums text-slate-900 dark:text-white">{{ number(limits[field.key]) }}</dd>
                </div>
            </dl>
        </div>
    </FormDialog>
</template>
