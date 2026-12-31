<script setup>
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/**
 * Whose plan it is, which mailbox its mail goes out from and which of its lists are not the
 * project's. Information only; the page gives the colour.
 */
const props = defineProps({
    // With project, sender and outside_project, each possibly empty
    plan: { type: Object, required: true },
});

const { t } = useI18n();

const lines = computed(() =>
    [
        [t("brain.projects.project"), props.plan.project],
        [t("brain.projects.plan.sender"), props.plan.sender],
        [t("brain.projects.plan.outside"), props.plan.outside_project?.join(", ")],
    ].filter(([, value]) => value),
);
</script>

<template>
    <div v-if="lines.length" class="space-y-0.5 break-words text-xs">
        <p v-for="[label, value] in lines" :key="label">{{ label }}: {{ value }}</p>
    </div>
</template>
