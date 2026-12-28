import { onBeforeUnmount, onMounted, reactive, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import { askOperator } from "./requests";

const EVERY_MS = 3000;
const GIVE_UP_MS = 15 * 60 * 1000;
const ENDED = ["completed", "failed", "stopped"];
// Asking again would give the same answer: signed out, no licence, not the owner, gone
const FINAL_REFUSALS = [401, 402, 403, 404, 419];

export const hasEnded = (task) => ENDED.includes(task?.status);

/**
 * Follows the tasks shown in a conversation until they end. The server is asked only while the
 * page can be seen, and for at most 15 minutes in a row; `overdue` says that it is no longer asked.
 *
 * @param {import("vue").Ref<number[]>} ids  the tasks on the page whose answer is not there yet
 * @param {(id: number) => void} onEnded  called once for each task that has ended while followed
 */
export function useOperatorTasks(ids, onEnded) {
    const { t } = useI18n();
    const tasks = reactive({});
    const failures = reactive({});
    const overdue = ref(false);

    // Tasks whose end the page knows about
    const told = new Set();
    // Task id => how many times it has been set, so that a slow answer does not undo a newer one
    const changes = {};
    let mounted = true;
    let round = 0;
    let timer = null;
    let until = 0;

    const put = (task) => {
        tasks[task.id] = task;
        changes[task.id] = (changes[task.id] ?? 0) + 1;

        if (!hasEnded(task) || told.has(task.id)) return;

        told.add(task.id);
        onEnded(task.id);
    };

    const load = async (id) => {
        const before = changes[id];
        const { answer, failure } = await askOperator(t, "get", `tasks/${id}`);

        if (!mounted || changes[id] !== before) return;
        if (answer) put(answer);
        else if (FINAL_REFUSALS.includes(failure.status)) failures[id] = failure.message;
    };

    const followed = () => ids.value.filter((id) => !hasEnded(tasks[id]) && !(id in failures));

    const ask = async () => {
        clearTimeout(timer);
        const mine = ++round;

        if (!mounted || document.hidden || followed().length === 0) return;
        if (Date.now() > until) {
            overdue.value = true;
            return;
        }

        await Promise.all(followed().map(load));

        if (mine === round) timer = setTimeout(ask, EVERY_MS);
    };

    const follow = () => {
        overdue.value = false;
        until = Date.now() + GIVE_UP_MS;
        ask();
    };

    /** On the owner's wish: also a task that was given up on is asked about again. */
    const refresh = () => {
        ids.value.forEach((id) => delete failures[id]);
        follow();
    };

    /** The task as a decision about one of its calls has left it. */
    const update = (task) => {
        put(task);
        follow();
    };

    /** The page already shows the answer of this task, so its end is no news. */
    const markAnswered = (id) => told.add(id);

    const onVisibility = () => {
        if (!document.hidden) follow();
    };

    // The list is made anew with every change of the messages; only other tasks matter
    watch(() => ids.value.join(), follow, { immediate: true });
    onMounted(() => document.addEventListener("visibilitychange", onVisibility));
    onBeforeUnmount(() => {
        mounted = false;
        clearTimeout(timer);
        document.removeEventListener("visibilitychange", onVisibility);
    });

    return { tasks, failures, overdue, refresh, update, markAnswered };
}
