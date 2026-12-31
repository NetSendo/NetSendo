import { computed, onMounted, ref } from "vue";
import { router, usePage } from "@inertiajs/vue3";
import axios from "axios";
import { reloadProps } from "./requests";

/**
 * The one choice of project in the Monitor: everything, one project, or what has none. It lives in
 * the address too (`?project=<id>|none`), and every load of the page goes through `get`.
 *
 * @param {() => { id: number, name: string }[]} projects  the active ones
 * @param {() => void} reload  loads the page's data again, for the new choice
 */
export function useMonitorProject(projects, reload) {
    const inAddress = new URL(usePage().url, window.location.origin).searchParams.get("project");

    // The id of an active project as a number; anything unknown in the address means everything
    const known = (value) =>
        value === "none" && projects().length ? value : (projects().find(({ id }) => String(id) === String(value))?.id ?? "all");

    // "all", "none" or an id
    const filter = ref(known(inAddress));
    const chosen = computed(() => projects().find(({ id }) => id === filter.value) ?? null);
    const params = computed(() => (filter.value === "all" ? {} : { project: filter.value }));

    const writeAddress = (onFinish) =>
        router.replace({
            url: route("brain.monitor", params.value, false),
            preserveState: true,
            preserveScroll: true,
            onFinish,
        });

    /** @param {() => void} [written]  called once the address holds the choice */
    const choose = (value, written) => {
        if (value === filter.value) return;

        filter.value = value;
        writeAddress(written);
        reload();
    };

    /**
     * The answer for the choice of now. One that comes after the choice has changed never arrives:
     * the request sent for the new choice owns the data and its spinner.
     */
    const get = async (url, more = {}) => {
        const asked = filter.value;

        try {
            const { data } = await axios.get(url, { params: { ...more, ...params.value } });
            if (asked === filter.value) return data;
        } catch (error) {
            if (asked === filter.value) {
                if (error.response?.status !== 422 || asked === "all") throw error;

                // Archived or deleted since the page was opened. The props are asked for at the
                // address of the page, so it must not hold the old project any more
                choose("all", () => reloadProps("projects"));
            }
        }

        return new Promise(() => {});
    };

    onMounted(() => {
        if (inAddress !== null && filter.value === "all") writeAddress();
    });

    return { filter, chosen, params, choose, get };
}
