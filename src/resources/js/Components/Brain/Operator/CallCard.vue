<script>
// Of any card. The next one moves to where the decided one was, under a hand that may press twice
let decidedAt = 0;
const PAUSE_MS = 800;
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import DangerButton from "@/Components/DangerButton.vue";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { errorClass, fieldClass, labelClass } from "@/Components/Ui/fieldClass";
import CallArguments from "./CallArguments.vue";
import LevelIcon from "./LevelIcon.vue";
import { askOperator } from "./requests";
import { useCallTexts } from "./useCallTexts";

/**
 * A call that waits for the owner: what Brain wants to do, with everything it would pass on, and
 * the decision. Only these buttons decide; the call may still be refused by a rule afterwards.
 */
const props = defineProps({
    call: { type: Object, required: true },
    // The owner has stopped all tools: until they are allowed again the call can only be rejected
    stopped: { type: Boolean, default: false },
});

const emit = defineEmits([
    // { call, task } as the decision has left them
    "decided",
    // Somebody has decided before: what the page shows is out of date
    "outdated",
]);

const { t } = useI18n();
const { levels, when } = useCallTexts();

// "approve" | "reject" while the request is on its way
const deciding = ref("");
const failure = ref("");
const writing = ref(false);
const note = ref("");
const noteField = ref(null);

// What a refusal said about the tools being stopped is out of date once that changes
watch(() => props.stopped, () => (failure.value = ""));

const ApproveButton = computed(() => (props.call.level === "destructive" ? DangerButton : PrimaryButton));

const decide = async (verdict, data = {}) => {
    if (deciding.value || Date.now() - decidedAt < PAUSE_MS) return;

    deciding.value = verdict;
    failure.value = "";

    const { answer, failure: refused } = await askOperator(t, "post", `calls/${props.call.id}/${verdict}`, { data });
    deciding.value = "";

    decidedAt = Date.now();
    if (answer) emit("decided", answer);
    else if (refused.reason === "stopped") {
        // The request is kept, only the page did not know yet
        failure.value = t("brain.operator.call.stopped");
        emit("outdated");
    } else if (refused.status === 409) emit("outdated");
    else failure.value = refused.fields.note ?? refused.message;
};

const startNote = async () => {
    writing.value = true;
    await nextTick();
    noteField.value?.focus();
};

// The arguments scroll inside the card, so that its head and its buttons are on screen together:
// their height is what the scrolled area around the card (a size container, or the window) leaves
// after the rest of the card. What is below the edge is announced.
const box = ref(null);
const content = ref(null);
const hasMore = ref(false);
let watcher = null;

const measure = () => {
    if (box.value) hasMore.value = box.value.scrollHeight - box.value.scrollTop - box.value.clientHeight > 4;
};

onMounted(() => {
    watcher = new ResizeObserver(measure);
    watcher.observe(box.value);
    watcher.observe(content.value);
});
onBeforeUnmount(() => watcher.disconnect());
</script>

<template>
    <section
        data-waiting-call
        :aria-label="t('brain.operator.call.waits', { tool: call.label })"
        class="min-w-0 rounded-2xl border border-amber-300 bg-white dark:border-amber-500/40 dark:bg-slate-800"
    >
        <header class="flex flex-wrap items-center gap-2 border-b border-slate-200 px-4 py-3 dark:border-slate-700/60">
            <LevelIcon :level="call.level" />
            <h3 class="min-w-0 wrap-anywhere text-sm font-semibold text-slate-900 dark:text-white">{{ call.tool }}</h3>
            <StatusPill :tone="call.level === 'destructive' ? 'danger' : 'neutral'">
                {{ levels[call.level] ?? call.level }}
            </StatusPill>
            <StatusPill v-if="call.outside_base" tone="warning">{{ t("brain.operator.call.outside_base") }}</StatusPill>
            <p v-if="call.connection" class="basis-full wrap-anywhere text-sm text-slate-600 dark:text-slate-400">
                {{ t("brain.operator.call.connection", { name: call.connection }) }}
            </p>
        </header>

        <div
            ref="box"
            tabindex="0"
            role="group"
            :aria-label="t('brain.operator.call.arguments')"
            class="max-h-[max(7rem,min(45vh,var(--card-room,100cqh)-19.5rem))] overflow-y-auto overscroll-contain px-4 py-3 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-500"
            @scroll="measure"
        >
            <div ref="content"><CallArguments :values="call.arguments" /></div>
        </div>
        <div v-if="hasMore || call.expires_at" class="space-y-1 border-t border-slate-200 px-4 py-2 dark:border-slate-700/60">
            <p v-if="hasMore" class="text-xs font-semibold text-slate-900 dark:text-white">{{ t("brain.operator.call.more_below") }}</p>
            <p v-if="call.expires_at" class="text-xs text-slate-600 dark:text-slate-400">
                {{ t("brain.operator.call.expires", { when: when(call.expires_at) }) }}
            </p>
        </div>

        <footer class="space-y-3 border-t border-slate-200 px-4 py-3 dark:border-slate-700/60">
            <div v-if="writing">
                <label :for="`call-note-${call.id}`" :class="labelClass">{{ t("brain.operator.call.note_label") }}</label>
                <textarea
                    :id="`call-note-${call.id}`"
                    ref="noteField"
                    v-model="note"
                    rows="2"
                    maxlength="500"
                    :disabled="!!deciding"
                    class="mt-1"
                    :class="fieldClass"
                ></textarea>
            </div>

            <p v-if="failure" role="alert" class="!mt-0" :class="errorClass">{{ failure }}</p>
            <p v-else-if="stopped" :id="`call-stopped-${call.id}`" class="!mt-0 text-sm text-slate-600 dark:text-slate-400">
                {{ t("brain.operator.call.stopped") }}
            </p>

            <div class="flex flex-wrap gap-2">
                <template v-if="writing">
                    <SecondaryButton :disabled="!!deciding || !note.trim()" @click="decide('reject', { note: note.trim() })">
                        {{ deciding ? t("common.processing") : t("brain.operator.call.reject_with_this") }}
                    </SecondaryButton>
                    <SecondaryButton :disabled="!!deciding" @click="writing = false">{{ t("common.cancel") }}</SecondaryButton>
                </template>
                <template v-else>
                    <!-- Nobody approves what cannot be seen any more -->
                    <component
                        :is="ApproveButton"
                        type="button"
                        :disabled="!!deciding || stopped || call.arguments === null"
                        :aria-describedby="stopped && !failure ? `call-stopped-${call.id}` : undefined"
                        @click="decide('approve')"
                    >
                        {{ deciding === "approve" ? t("common.processing") : t("brain.operator.call.approve") }}
                    </component>
                    <SecondaryButton :disabled="!!deciding" @click="decide('reject')">
                        {{ deciding === "reject" ? t("common.processing") : t("brain.operator.call.reject") }}
                    </SecondaryButton>
                    <SecondaryButton :disabled="!!deciding" @click="startNote">
                        {{ t("brain.operator.call.reject_with_note") }}
                    </SecondaryButton>
                </template>
            </div>
        </footer>
    </section>
</template>
