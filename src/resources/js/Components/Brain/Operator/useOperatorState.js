import { ref } from "vue";
import { useI18n } from "vue-i18n";
import { askOperator } from "./requests";

/**
 * How Brain may use the connected tools now: the mode, the switch that stops everything, the
 * limits with today's use and the calls that wait for the owner. The server's answer is the only
 * copy: what a save answers is always shown, and a read that overlaps a save is dropped.
 *
 * @param {() => object} params  `{ project }` narrows the waiting calls to one project of Brain, or to "none"
 */
export function useOperatorState(params = () => ({})) {
    const { t } = useI18n();
    const state = ref(null);
    // Why the state could not be read
    const failure = ref("");
    const saving = ref(false);
    let reads = 0;
    // Counted at the start and at the end of a save, so a read notices either
    let writes = 0;
    let missed = false;

    const load = async () => {
        const mine = ++reads;
        const before = writes;
        const { answer, failure: refused } = await askOperator(t, "get", "state", { params: params() });

        if (mine !== reads) return;
        // Read while something was being saved: it may tell how things were before
        if (saving.value) {
            missed = true;
            return;
        }
        if (before !== writes) return load();

        if (answer) state.value = answer;
        failure.value = refused?.message ?? "";
    };

    /** @returns {Promise<object|null>} why it was refused, or null once it is saved */
    const save = async (path, data) => {
        writes++;
        saving.value = true;
        const { answer, failure: refused } = await askOperator(t, "put", path, { data });
        saving.value = false;
        writes++;

        if (answer) {
            state.value = answer;
            failure.value = "";
        } else if (missed) {
            load();
        }
        missed = false;

        return refused;
    };

    const setStopped = (stopped) => save("stop", { stopped });

    return { state, failure, saving, load, save, setStopped };
}
