<script setup>
import { ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import { errorClass, fieldClass, hintClass, labelClass } from "@/Components/Ui/fieldClass";

/** Where the ticked entries go: an active project, or shared knowledge. */
const props = defineProps({
    show: { type: Boolean, required: true },
    count: { type: Number, required: true },
    // [{ id, name }]
    projects: { type: Array, required: true },
    processing: { type: Boolean, required: true },
    // Why the last move was refused
    failure: { type: String, default: "" },
});

const emit = defineEmits([
    "close",
    // { id, name }, or null for shared
    "submit",
]);

const { t } = useI18n();

const SHARED = "shared";
const target = ref("");
// Kept while the dialog closes: by then nothing is ticked any more
const moved = ref(0);

watch(
    () => props.show,
    (show) => {
        if (!show) return;
        target.value = "";
        moved.value = props.count;
    },
);

const submit = () =>
    emit("submit", target.value === SHARED ? null : props.projects.find(({ id }) => id === target.value));
</script>

<template>
    <FormDialog
        :show="show"
        max-width="md"
        :title="t('brain.projects.knowledge.move')"
        :processing="processing"
        :submit-disabled="target === ''"
        :submit-label="t('brain.projects.knowledge.move_submit')"
        :processing-label="t('brain.projects.knowledge.moving')"
        @close="emit('close')"
        @submit="submit"
    >
        <p class="text-sm tabular-nums text-slate-600 dark:text-slate-400">
            {{ t("brain.knowledge.selected_count", { count: moved }) }}
        </p>
        <label for="knowledge-move-target" class="mt-4" :class="labelClass">{{ t("brain.projects.knowledge.move_target") }}</label>
        <select
            id="knowledge-move-target"
            v-model="target"
            :aria-invalid="!!failure"
            aria-describedby="knowledge-move-help"
            class="mt-1"
            :class="[fieldClass, { '!border-rose-500': failure }]"
        >
            <option value="" disabled>{{ t("brain.projects.knowledge.move_choose") }}</option>
            <option :value="SHARED">{{ t("brain.projects.knowledge.shared") }}</option>
            <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
        </select>
        <div id="knowledge-move-help">
            <p v-if="failure" role="alert" :class="errorClass">{{ failure }}</p>
            <p :class="hintClass">{{ t("brain.projects.knowledge.shared_hint") }}</p>
        </div>
    </FormDialog>
</template>
