<script setup>
import { useI18n } from "vue-i18n";
import SelectField from "@/Components/Ui/SelectField.vue";

/** The project of a new goal; null is none. */
defineProps({
    modelValue: { type: Number, default: null },
    // The active ones: [{ id, name }]
    projects: { type: Array, required: true },
});

defineEmits(["update:modelValue"]);

const { t } = useI18n();
</script>

<template>
    <div>
        <!-- The select reads out its own label -->
        <span aria-hidden="true" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ t("brain.projects.project") }}
        </span>
        <SelectField
            class="w-full"
            :model-value="modelValue ?? ''"
            :label="t('brain.projects.project')"
            @update:model-value="$emit('update:modelValue', $event === '' ? null : Number($event))"
        >
            <option value="">{{ t("brain.projects.chat.none") }}</option>
            <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
        </SelectField>
    </div>
</template>
