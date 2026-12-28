import { ref } from "vue";
import { useI18n } from "vue-i18n";
import { askOperator } from "./requests";

/**
 * How Brain may use the connected tools now: the mode, the switch that stops everything, the
 * limits with today's use and the calls that wait for the owner. The server's answer is the only
 * copy; the last request made decides what is shown.
 */
export function useOperatorState() {
    const { t } = useI18n();
    const state = ref(null);
    // Why the state could not be read
    const failure = ref("");
    const saving = ref(false);
    let last = 0;

    const take = async (request) => {
        const mine = ++last;
        const outcome = await request;

        if (mine === last && outcome.answer) {
            state.value = outcome.answer;
            failure.value = "";
        }

        return { ...outcome, isLast: mine === last };
    };

    const load = async () => {
        const { failure: refused, isLast } = await take(askOperator(t, "get", "state"));
        if (refused && isLast) failure.value = refused.message;
    };

    /** @returns {Promise<object|null>} why it was refused, or null once it is saved */
    const save = async (path, data) => {
        saving.value = true;
        const { failure: refused } = await take(askOperator(t, "put", path, { data }));
        saving.value = false;

        return refused;
    };

    const setStopped = (stopped) => save("stop", { stopped });

    return { state, failure, saving, load, save, setStopped };
}
