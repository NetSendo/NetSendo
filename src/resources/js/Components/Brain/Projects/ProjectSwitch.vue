<script setup>
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import SelectField from "@/Components/Ui/SelectField.vue";

/** The project a conversation works in: recognised by Brain, chosen by hand, or none by choice. */
const props = defineProps({
    // The active ones: [{ id, name }]
    projects: { type: Array, required: true },
    // "auto", "none" or the id of a project
    modelValue: { type: [String, Number], default: "auto" },
    // The project the conversation is in now: { id, name } or null
    recognised: { type: Object, default: null },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(["update:modelValue"]);

const { t } = useI18n();

// A project archived since it was chosen is shown, but cannot be chosen again
const archived = computed(() =>
    props.recognised?.id === props.modelValue && !props.projects.some(({ id }) => id === props.modelValue)
        ? props.recognised
        : null,
);

// A select gives back text, and the page compares ids as numbers
const choose = (value) =>
    emit("update:modelValue", props.projects.find(({ id }) => String(id) === value)?.id ?? value);

const field = ref(null);

const open = () => {
    const select = field.value.$el;
    select.focus();
    try {
        select.showPicker?.();
    } catch {
        // Not every browser opens the list for a script; the focus shows where it is
    }
};

defineExpose({ open });
</script>

<template>
    <div class="flex min-w-0 max-w-72 items-center gap-2">
        <span aria-hidden="true" class="text-xs font-medium text-slate-600 dark:text-slate-400">
            {{ t("brain.projects.project") }}
        </span>
        <SelectField
            ref="field"
            class="min-w-0 field-sizing-content truncate disabled:cursor-not-allowed disabled:opacity-60"
            :model-value="modelValue"
            :label="t('brain.projects.project')"
            :disabled="disabled"
            @update:model-value="choose"
        >
            <option value="auto">
                {{
                    recognised
                        ? t("brain.projects.chat.automatic_in", { name: recognised.name })
                        : t("brain.projects.chat.automatic")
                }}
            </option>
            <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
            <option v-if="archived" :value="archived.id" disabled hidden>{{ archived.name }}</option>
            <option value="none">{{ t("brain.projects.chat.none") }}</option>
        </SelectField>
    </div>
</template>
