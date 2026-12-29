<script setup>
import { computed, onMounted, ref } from "vue";
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Notice from "@/Components/Ui/Notice.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SegmentedControl from "@/Components/Ui/SegmentedControl.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import AutoModeDialog from "./AutoModeDialog.vue";
import LimitsDialog from "./LimitsDialog.vue";
import { useOperatorState } from "./useOperatorState";

/**
 * How Brain uses the connected tools: whether it asks first, its limits, what waits for the
 * owner, and the button that stops everything at once. Without a licence only stopping is left.
 */
const props = defineProps({
    licensed: { type: Boolean, required: true },
});

// notify: (message, success) for the page's toast
const emit = defineEmits(["notify"]);

const { t } = useI18n();
const { state, failure, saving, load, save, setStopped } = useOperatorState();

const linkClass =
    "font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300";

const modes = computed(() => [
    { value: "approval", label: t("brain.operator.mode.approval") },
    { value: "auto", label: t("brain.operator.mode.auto") },
]);

const status = computed(() => {
    const { available, stopped, unavailable_reason: reason } = state.value;

    if (stopped) return { tone: "danger", label: t("brain.operator.bar.stopped") };
    if (available) return { tone: "success", label: t("brain.operator.bar.available") };
    if (reason === "no_tools") return { tone: "neutral", label: t("brain.operator.bar.no_tools") };

    return { tone: "neutral", label: t("brain.operator.bar.unavailable") };
});

const askingAuto = ref(false);
const editingLimits = ref(false);

const tell = (refused, message) => {
    if (!refused) emit("notify", message, true);
    else if (refused.message) emit("notify", refused.message, false);
};

const chooseMode = async (mode) => {
    if (saving.value || mode === state.value.mode) return;

    if (mode === "auto") askingAuto.value = true;
    else tell(await save("settings", { mode }), t("brain.operator.notes.approval_on"));
};

const onAuto = () => {
    askingAuto.value = false;
    emit("notify", t("brain.operator.notes.auto_on"), true);
};

const onLimits = () => {
    editingLimits.value = false;
    emit("notify", t("brain.operator.notes.limits_saved"), true);
};

const toggleStopped = async () => {
    const stopped = !state.value?.stopped;
    tell(await setStopped(stopped), stopped ? t("brain.operator.notes.stopped") : t("brain.operator.notes.allowed"));
};

onMounted(load);

defineExpose({ load, inDialog: computed(() => askingAuto.value || editingLimits.value) });
</script>

<template>
    <Panel>
        <template #title>
            {{ t("brain.operator.bar.title") }}
            <StatusPill v-if="state" :tone="status.tone">{{ status.label }}</StatusPill>
        </template>
        <template #actions>
            <SecondaryButton v-if="state && licensed" @click="editingLimits = true">{{ t("brain.operator.limits.button") }}</SecondaryButton>
            <!-- One click, never a question: a switch for emergencies, there even when the state cannot be read -->
            <SecondaryButton
                v-if="!state?.stopped"
                :disabled="saving"
                class="!border-rose-300 !text-rose-700 hover:!bg-rose-50 dark:!border-rose-500/40 dark:!text-rose-300 dark:hover:!bg-rose-500/10"
                @click="toggleStopped"
            >
                <svg aria-hidden="true" class="h-3 w-3" viewBox="0 0 12 12" fill="currentColor"><rect width="12" height="12" rx="2" /></svg>
                {{ t("brain.operator.bar.stop") }}
            </SecondaryButton>
        </template>

        <div v-if="!state" class="flex flex-wrap items-center gap-3 text-sm">
            <template v-if="failure">
                <p role="alert" class="text-slate-900 dark:text-white">{{ failure }}</p>
                <SecondaryButton @click="load">{{ t("common.refresh") }}</SecondaryButton>
            </template>
            <p v-else role="status" class="text-slate-600 dark:text-slate-400">{{ t("common.loading") }}</p>
        </div>

        <div v-else class="space-y-4">
            <Notice v-if="state.stopped" tone="danger" :title="t('brain.operator.stopped.title')">
                <p>{{ t("brain.operator.stopped.text") }}</p>
                <SecondaryButton class="mt-3" :disabled="saving" @click="toggleStopped">
                    {{ t("brain.operator.stopped.allow") }}
                </SecondaryButton>
            </Notice>

            <div v-if="licensed" class="space-y-2">
                <SegmentedControl
                    :model-value="state.mode"
                    :options="modes"
                    :label="t('brain.operator.mode.label')"
                    @update:model-value="chooseMode"
                />
                <p class="max-w-3xl text-sm text-slate-600 dark:text-slate-400">
                    <template v-if="state.mode === 'auto'">{{ t("brain.operator.mode.auto_text") }}</template>
                    <template v-else>{{ t("brain.operator.mode.approval_text") }}</template>
                    {{ t("brain.operator.mode.new_tasks") }}
                </p>
            </div>

            <p v-if="licensed && state.pending.length" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                <StatusPill tone="warning">{{ t("brain.operator.bar.pending", { count: state.pending.length }) }}</StatusPill>
                <Link :href="route('brain.index')" :class="linkClass">{{ t("brain.operator.bar.to_chat") }}</Link>
            </p>

            <p v-if="licensed && state.dry_run" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-slate-600 dark:text-slate-400">
                <StatusPill tone="info">{{ t("brain.operator.bar.dry_run") }}</StatusPill>
                <span class="min-w-0">{{ t("brain.operator.bar.dry_run_text") }}</span>
                <Link :href="route('brain.settings')" :class="linkClass">{{ t("brain.operator.bar.to_settings") }}</Link>
            </p>
        </div>

        <template v-if="state">
            <AutoModeDialog
                :show="askingAuto"
                :limits="state.limits"
                :save="save"
                @close="askingAuto = false"
                @saved="onAuto"
            />
            <LimitsDialog
                :show="editingLimits"
                :state="state"
                :save="save"
                @close="editingLimits = false"
                @saved="onLimits"
            />
        </template>
    </Panel>
</template>
