<script setup>
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import { errorClass } from "@/Components/Ui/fieldClass";
import { isArchived } from "./entry";

/** The project of an entry in its form; null is shared knowledge. */
const props = defineProps({
    modelValue: { type: Number, default: null },
    // The active ones: [{ id, name }]
    projects: { type: Array, required: true },
    // Where the entry is now. An archived project is offered only to an entry that is in it
    current: { type: Object, default: null },
    error: { type: String, default: "" },
});

const emit = defineEmits(["update:modelValue"]);

const { t } = useI18n();

const chosen = computed({
    get: () => props.modelValue,
    set: (id) => emit("update:modelValue", id),
});

const archived = computed(() => (isArchived(props.current?.id, props.projects) ? props.current : null));
</script>

<template>
    <div class="min-w-0">
        <label class="block text-xs font-medium text-slate-600 dark:text-slate-400">
            {{ t("brain.projects.project") }}
            <select
                v-model="chosen"
                :aria-invalid="!!error"
                class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-normal text-slate-900 dark:border-slate-600 dark:bg-slate-700 dark:text-white"
            >
                <option :value="null">{{ t("brain.projects.knowledge.shared") }}</option>
                <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
                <option v-if="archived" :value="archived.id">
                    {{ archived.name }} ({{ t("brain.projects.knowledge.archived") }})
                </option>
            </select>
        </label>
        <p v-if="error" :class="errorClass">{{ error }}</p>
    </div>
</template>
