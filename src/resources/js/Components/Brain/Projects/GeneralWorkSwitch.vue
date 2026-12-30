<script setup>
import { useI18n } from "vue-i18n";
import Switch from "@/Components/Ui/Switch.vue";

/** Whether Brain also looks for work outside the projects by itself. The page saves it with the schedule. */
defineProps({
    modelValue: { type: Boolean, required: true },
});

defineEmits(["update:modelValue"]);

const { t } = useI18n();
</script>

<template>
    <div class="flex items-start gap-3">
        <Switch
            :model-value="modelValue"
            :label="t('brain.projects.monitor.general_work')"
            @update:model-value="$emit('update:modelValue', $event)"
        />
        <div class="min-w-0">
            <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ t("brain.projects.monitor.general_work") }}</p>
            <p class="mt-0.5 max-w-prose text-xs text-gray-600 dark:text-gray-400">{{ t("brain.projects.monitor.general_work_hint") }}</p>
        </div>
    </div>
</template>
