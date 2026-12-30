<script setup>
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import GoldBadge from "@/Components/License/GoldBadge.vue";
import Switch from "@/Components/Ui/Switch.vue";
import { useLicense } from "@/Composables/useLicense";
import { askProjects } from "./requests";

/**
 * "Brain works by itself" of one project, saved at once. Without the licence for background work
 * it cannot be switched on, but one left on can still be switched off.
 */
const props = defineProps({
    project: { type: Object, required: true },
});

const emit = defineEmits([
    // The server may hold another state now: the page asks for its props again
    "changed",
    // (message, success) for the page's toast
    "notify",
]);

const { t } = useI18n();
const { can, requireGold } = useLicense();

const on = ref(props.project.autonomous);
const saving = ref(false);
const licensed = computed(() => can("brain_autonomy"));

watch(
    () => props.project.autonomous,
    (value) => (on.value = value),
);

const change = async (value) => {
    if (saving.value) return;

    saving.value = true;
    on.value = value;

    const { failure } = await askProjects(
        window.axios.put(route("brain.api.projects.update", props.project.id), { autonomous: value }),
        t,
    );

    saving.value = false;
    if (failure) {
        on.value = !value;
        // A refused value has a message of its field, any other failure one of the request
        emit("notify", failure.fields.autonomous ?? failure.message, false);
    }
    emit("changed");
};
</script>

<template>
    <div class="flex items-center justify-between gap-3">
        <span class="min-w-0 text-sm font-medium text-slate-800 dark:text-slate-200">{{ t("brain.projects.autonomous.label") }}</span>
        <span class="flex shrink-0 items-center gap-2">
            <button
                v-if="!licensed"
                type="button"
                :aria-label="t('license.gating.locked_title')"
                :title="t('license.gating.locked_title')"
                class="flex min-h-8 items-center rounded-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500"
                @click="requireGold('brain_autonomy')"
            >
                <GoldBadge locked />
            </button>
            <Switch
                :model-value="on"
                :label="`${t('brain.projects.autonomous.label')}: ${project.name}`"
                :disabled="!licensed && !on"
                @update:model-value="change"
            />
        </span>
    </div>
</template>
