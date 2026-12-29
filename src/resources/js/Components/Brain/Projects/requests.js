import { router } from "@inertiajs/vue3";
import { ask } from "@/Components/Brain/Tools/requests";

/** `ask` with the wording of projects: here a missing thing is always a project. */
export async function askProjects(request, t) {
    const { answer, failure } = await ask(request, t);

    if (failure?.status === 404) failure.message = t("brain.projects.failures.gone");

    return { answer, failure };
}

/** Asks the server for the page's props again and waits for them. */
export const reloadProps = (...names) =>
    new Promise((resolve) => {
        router.reload({
            // With `flash`, or the message of the last redirect would be shown again
            only: [...names, "license", "flash"],
            onNetworkError: () => false,
            onFinish: resolve,
        });
    });
