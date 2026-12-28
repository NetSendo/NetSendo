<script setup>
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import CallArguments from "./CallArguments.vue";
import LevelIcon from "./LevelIcon.vue";
import { askOperator } from "./requests";
import { useCallTexts } from "./useCallTexts";

/**
 * One call in a line: what was used, what was decided. Opened, it shows what was passed on and
 * what came back, as text only. A row kept with a chat message holds no content and a preview
 * only the beginning of a long result, so then the whole call is fetched, once.
 */
const props = defineProps({
    call: { type: Object, required: true },
    // With the time of the call, for a list of many
    dated: { type: Boolean, default: false },
    // Whether this user may read the content of calls now
    expandable: { type: Boolean, default: true },
});

const { t } = useI18n();
const { levels, outcomes, refusalText, when } = useCallTexts();

const open = ref(false);
const loading = ref(false);
const failure = ref("");
const whole = ref(null);

const details = computed(() => whole.value ?? props.call);
const isRow = computed(() => props.call.arguments === undefined);
const wasMade = computed(() => ["auto", "approved"].includes(props.call.outcome));
const isUnanswered = computed(() => wasMade.value && props.call.result === null && !props.call.is_error);

const fetchWhole = async () => {
    if (!open.value || whole.value || loading.value || !(isRow.value || props.call.result_truncated)) return;

    loading.value = true;
    failure.value = "";

    const { answer, failure: refused } = await askOperator(t, "get", `calls/${props.call.id}`);
    whole.value = answer;
    failure.value = refused?.message ?? "";
    loading.value = false;
};

const toggle = () => {
    open.value = !open.value;
    fetchWhole();
};

// The result of a call may come while its row is open
watch(() => props.call.result_truncated, fetchWhole);
</script>

<template>
    <!-- Relative for the hidden text below: in the scrolled chat it would make the page itself longer -->
    <div class="relative min-w-0">
        <component
            :is="expandable ? 'button' : 'div'"
            :type="expandable ? 'button' : undefined"
            :aria-expanded="expandable ? open : undefined"
            class="flex w-full min-w-0 items-start gap-2 px-4 py-2.5 text-left text-sm"
            :class="{
                'transition-colors hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-500 dark:hover:bg-slate-700/40':
                    expandable,
            }"
            @click="expandable && toggle()"
        >
            <LevelIcon :level="call.level" class="mt-1" />
            <span class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-1.5">
                <span class="min-w-0 flex-1 basis-40 wrap-anywhere font-medium text-slate-900 dark:text-white">
                    {{ call.label }}
                    <span class="sr-only">({{ levels[call.level] ?? call.level }})</span>
                    <span v-if="dated" class="block text-xs font-normal tabular-nums text-slate-600 dark:text-slate-400">
                        {{ when(call.created_at) }}
                    </span>
                </span>
                <span class="flex flex-wrap gap-1.5">
                    <StatusPill v-if="details.outside_base" tone="warning">{{ t("brain.operator.call.outside_base") }}</StatusPill>
                    <StatusPill v-if="wasMade && call.is_error" tone="danger">{{ t("brain.operator.call.error") }}</StatusPill>
                    <StatusPill v-else :tone="isUnanswered ? 'neutral' : (outcomes[call.outcome]?.tone ?? 'neutral')">
                        {{ outcomes[call.outcome]?.label ?? call.outcome }}
                    </StatusPill>
                </span>
            </span>
            <svg
                v-if="expandable"
                aria-hidden="true"
                class="mt-1 h-4 w-4 shrink-0 text-slate-500 transition-transform dark:text-slate-400"
                :class="{ 'rotate-180': open }"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                viewBox="0 0 24 24"
            >
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
            </svg>
        </component>

        <div v-if="open" class="space-y-4 px-4 pb-4 pt-1 sm:pl-10">
            <p v-if="loading" role="status" class="text-sm text-slate-600 dark:text-slate-400">{{ t("common.loading") }}</p>
            <p v-if="failure" role="alert" class="text-sm text-rose-700 dark:text-rose-300">{{ failure }}</p>

            <template v-if="!isRow || whole">
                <p v-if="call.outcome === 'refused'" class="text-sm text-slate-900 dark:text-white">
                    {{ refusalText(details.refusal_reason) }}
                </p>
                <p class="text-sm text-slate-600 dark:text-slate-400">
                    {{ t("brain.operator.call.level", { level: levels[call.level] ?? call.level }) }}
                    <template v-if="wasMade"> · {{ outcomes[call.outcome].label }}</template>
                    <template v-if="details.executed_at"> · {{ when(details.executed_at) }}</template>
                </p>

                <div>
                    <p class="mb-1.5 text-xs font-semibold text-slate-700 dark:text-slate-300">
                        {{ t("brain.operator.call.arguments") }}
                    </p>
                    <CallArguments :values="details.arguments" />
                </div>

                <div v-if="details.note">
                    <p class="mb-1.5 text-xs font-semibold text-slate-700 dark:text-slate-300">
                        {{ t("brain.operator.call.note") }}
                    </p>
                    <p class="whitespace-pre-wrap wrap-anywhere text-sm text-slate-900 dark:text-white">{{ details.note }}</p>
                </div>

                <!-- What is stored for a call that was not made is a sentence for the model -->
                <div v-if="wasMade">
                    <p class="mb-1.5 text-xs font-semibold text-slate-700 dark:text-slate-300">
                        {{ t("brain.operator.call.result") }}
                    </p>
                    <pre
                        v-if="details.result"
                        tabindex="0"
                        class="max-h-72 overflow-auto whitespace-pre-wrap wrap-anywhere rounded-xl border border-slate-200 bg-slate-50 p-3 font-mono text-xs leading-relaxed text-slate-800 dark:border-slate-700/60 dark:bg-slate-900/60 dark:text-slate-200"
                    >{{ details.result }}</pre>
                    <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.operator.call.no_result") }}</p>
                    <p v-if="details.result_truncated && !loading" class="mt-1.5 text-xs text-slate-600 dark:text-slate-400">
                        <template v-if="whole">{{ t("brain.operator.call.result_cut") }}</template>
                        <template v-else>{{ t("brain.operator.call.result_part") }}</template>
                    </p>
                </div>
            </template>
        </div>
    </div>
</template>
