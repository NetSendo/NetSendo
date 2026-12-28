<script setup>
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import CallCard from "./CallCard.vue";
import CallRow from "./CallRow.vue";
import { askOperator } from "./requests";
import { hasEnded } from "./useOperatorTasks";

/**
 * A task Brain is working on, under its message in the chat: the calls made so far, a card for
 * each one that waits for the owner, and the way to stop it.
 */
const props = defineProps({
    // Null until it has been read for the first time
    task: { type: Object, default: null },
    // Why the task cannot be read any more
    failure: { type: String, default: "" },
    // The page has stopped asking about it
    overdue: { type: Boolean, default: false },
    // The owner has stopped all tools
    stopped: { type: Boolean, default: false },
});

const emit = defineEmits([
    // The task as the server has just given it
    "changed",
    // It has to be read again
    "refresh",
]);

const { t } = useI18n();

const linkClass =
    "font-medium text-indigo-600 hover:text-indigo-500 disabled:opacity-60 dark:text-indigo-400 dark:hover:text-indigo-300";

const ended = computed(() => hasEnded(props.task));
const waits = (call) => call.outcome === "pending" && !ended.value;
const made = computed(() => (props.task?.calls ?? []).filter((call) => !waits(call)));
const waiting = computed(() => (props.task?.calls ?? []).filter(waits));

const stopping = ref(false);
const stopFailure = ref("");

const stop = async () => {
    stopping.value = true;
    stopFailure.value = "";

    const { answer, failure } = await askOperator(t, "post", `tasks/${props.task.id}/stop`);
    stopping.value = false;

    if (answer) emit("changed", answer);
    else stopFailure.value = failure.message;
};
</script>

<template>
    <div class="space-y-2">
        <ul
            v-if="made.length"
            :aria-label="t('brain.operator.task.calls')"
            class="divide-y divide-slate-200 overflow-hidden rounded-2xl border border-slate-200 bg-white dark:divide-slate-700/60 dark:border-slate-700/60 dark:bg-slate-800"
        >
            <li v-for="call in made" :key="call.id"><CallRow :call="call" /></li>
        </ul>

        <CallCard
            v-for="call in waiting"
            :key="call.id"
            :call="call"
            :stopped="stopped"
            @decided="$emit('changed', $event.task)"
            @outdated="$emit('refresh')"
        />

        <div
            v-if="failure || (task && !ended)"
            class="flex flex-wrap items-center gap-x-4 gap-y-1 px-1 text-sm text-slate-600 dark:text-slate-400"
        >
            <p v-if="failure" role="alert" class="text-rose-700 dark:text-rose-300">{{ failure }}</p>
            <p v-else-if="overdue">{{ t("brain.operator.task.overdue") }}</p>
            <p v-else role="status" class="flex items-center gap-2">
                <span
                    v-if="task.status === 'running'"
                    aria-hidden="true"
                    class="h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-indigo-600 border-t-transparent motion-reduce:animate-none dark:border-indigo-400 dark:border-t-transparent"
                ></span>
                <template v-if="task.status === 'running'">{{ t("brain.operator.task.running") }}</template>
                <template v-else>{{ t("brain.operator.task.waiting") }}</template>
            </p>

            <button v-if="failure || overdue" type="button" :class="linkClass" @click="$emit('refresh')">
                {{ t("common.refresh") }}
            </button>
            <button v-if="task && !ended" type="button" :disabled="stopping" :class="linkClass" @click="stop">
                {{ stopping ? t("brain.operator.task.stopping") : t("brain.operator.task.stop") }}
            </button>
            <p v-if="stopFailure" role="alert" class="basis-full text-rose-700 dark:text-rose-300">{{ stopFailure }}</p>
        </div>
    </div>
</template>
