<script setup>
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import CallCard from "./CallCard.vue";
import CallRow from "./CallRow.vue";

/**
 * What the owner has to know in the chat whatever conversation is open: that the tools are
 * stopped, and which calls wait in the other conversations.
 */
const props = defineProps({
    // Of useOperatorState(), or null
    state: { type: Object, default: null },
    saving: { type: Boolean, default: false },
    // Whether this user may decide about calls now: not without a licence
    decides: { type: Boolean, default: false },
    // Tasks whose calls are shown in the open conversation
    shownTasks: { type: Array, default: () => [] },
    // Whether a conversation is open; without one there is room to show the calls at once
    inConversation: { type: Boolean, default: false },
});

const emit = defineEmits([
    "allow",
    // A call was decided here or elsewhere, so the state has to be read again
    "changed",
]);

const { t } = useI18n();

// Calls decided in this place: they stay as rows while others still wait
const decided = ref([]);
// What the owner chose, or null while nothing was chosen
const chosen = ref(null);

const waiting = computed(() =>
    (props.decides ? (props.state?.pending ?? []) : []).filter(
        (call) => !props.shownTasks.includes(call.task_id) && !decided.value.some(({ id }) => id === call.id),
    ),
);
const open = computed(() => chosen.value ?? !props.inConversation);

const onDecided = ({ call }) => {
    decided.value.push(call);
    emit("changed");
};
</script>

<template>
    <div
        v-if="state?.stopped || waiting.length"
        :class="
            inConversation
                ? 'max-h-[60%] [--card-room:60cqh_-_4.5rem]'
                : 'max-h-[85%] [--card-room:85cqh_-_4.5rem]'
        "
        class="shrink-0 space-y-3 overflow-y-auto border-b border-slate-200 p-4 dark:border-slate-700"
    >
        <div
            v-if="state?.stopped"
            role="status"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200"
        >
            <div class="min-w-0 flex-1 basis-60">
                <p class="font-medium">{{ t("brain.operator.stopped.title") }}</p>
                <p>{{ t("brain.operator.stopped.text") }}</p>
            </div>
            <SecondaryButton :disabled="saving" @click="$emit('allow')">{{ t("brain.operator.stopped.allow") }}</SecondaryButton>
        </div>

        <div v-if="waiting.length" class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <p class="font-medium text-slate-900 dark:text-white">
                    <template v-if="inConversation">{{ t("brain.operator.chat.waiting_elsewhere", { count: waiting.length }) }}</template>
                    <template v-else>{{ t("brain.operator.chat.waiting", { count: waiting.length }) }}</template>
                </p>
                <button
                    type="button"
                    :aria-expanded="open"
                    class="font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                    @click="chosen = !open"
                >
                    {{ open ? t("common.hide") : t("common.show") }}
                </button>
            </div>
            <template v-if="open">
                <CallCard
                    v-for="call in waiting"
                    :key="call.id"
                    :call="call"
                    :stopped="!!state?.stopped"
                    @decided="onDecided"
                    @outdated="$emit('changed')"
                />
                <ul
                    v-if="decided.length"
                    class="divide-y divide-slate-200 overflow-hidden rounded-2xl border border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
                >
                    <li v-for="call in decided" :key="call.id"><CallRow :call="call" /></li>
                </ul>
            </template>
        </div>
    </div>
</template>
