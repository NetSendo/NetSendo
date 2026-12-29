<script setup>
import { useI18n } from "vue-i18n";
import SelectField from "@/Components/Ui/SelectField.vue";

/** Narrows a list to one project of Brain, or to what has no project. An account without projects sees nothing. */
const props = defineProps({
    // [{ id, name }]
    projects: { type: Array, required: true },
    // "all", "none" or the id of a project
    modelValue: { type: [String, Number], default: "all" },
    allLabel: { type: String, required: true },
    noneLabel: { type: String, required: true },
});

const emit = defineEmits(["update:modelValue"]);

const { t } = useI18n();

// A select gives back text, and the pages compare ids as numbers
const choose = (value) =>
    emit("update:modelValue", props.projects.find(({ id }) => String(id) === value)?.id ?? value);
</script>

<template>
    <SelectField
        v-if="projects.length"
        :model-value="modelValue"
        :label="t('brain.projects.project')"
        @update:model-value="choose"
    >
        <option value="all">{{ allLabel }}</option>
        <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
        <option value="none">{{ noneLabel }}</option>
    </SelectField>
</template>
