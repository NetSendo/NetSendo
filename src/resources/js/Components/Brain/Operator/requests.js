import { ask } from "@/Components/Brain/Tools/requests";

/**
 * Asks one of the routes under `/brain/operator` and never throws, like `ask()`. A call may hold
 * numbers too long for JavaScript, so the answer is read by readJson().
 *
 * @param {(key: string) => string} t  translator
 * @param {string} method
 * @param {string} path  after `/brain/operator/`
 * @param {{ data?: object, params?: object }} options
 */
export async function askOperator(t, method, path, options = {}) {
    const { answer, failure } = await ask(
        window.axios({ method, url: `/brain/operator/${path}`, transformResponse: [readJson], ...options }),
        t,
    );

    if (failure?.status === 403) {
        failure.message =
            failure.reason === "no_licence"
                ? t("brain.operator.failures.no_licence")
                : t("brain.operator.failures.not_owner");
    }
    if (failure?.status === 404) {
        failure.message =
            failure.reason === "switched_off"
                ? t("brain.operator.failures.switched_off")
                : t("brain.operator.failures.gone");
    }

    return { answer, failure };
}

/**
 * JSON with whole numbers JavaScript would round (long ids) kept as they were written: the owner
 * approves what is shown, so it has to be what will be sent.
 */
export function readJson(text) {
    try {
        return JSON.parse(text, (key, value, context) =>
            typeof value === "number" && Number.isInteger(value) && !Number.isSafeInteger(value)
                ? (context?.source ?? value)
                : value,
        );
    } catch {
        // An error page, not an answer of these routes
        return text;
    }
}
