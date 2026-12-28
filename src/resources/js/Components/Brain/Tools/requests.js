/**
 * What the parts of the Brain tools page share when they talk to the server.
 */

/**
 * Waits for a request and never throws. The error of a failed one is not passed on: it holds the
 * whole request, so logging it would show a pasted token.
 *
 * @param {Promise<{ data: object }>} request
 * @param {(key: string) => string} t  translator
 * @returns {Promise<{ answer: object|null, failure: object|null }>} one of the two is null
 */
export async function ask(request, t) {
    try {
        return { answer: (await request).data, failure: null };
    } catch (error) {
        return { answer: null, failure: failureOf(error.response, t) };
    }
}

/**
 * Why a request failed, in the user's language: `message` for the request as a whole, `fields`
 * with the first text of each refused field. `refused` marks an answer of the module itself (the
 * tool server or its login said no), as opposed to a broken connection or a bad field.
 */
function failureOf(response, t) {
    const failure = { message: "", fields: {}, refused: false };

    if (!response) return { ...failure, message: t("brain.tools.failures.network") };

    const { status, data } = response;

    if (status === 422 && data?.errors) {
        const first = ([field, messages]) => [field, [messages].flat()[0]];
        return { ...failure, fields: Object.fromEntries(Object.entries(data.errors).map(first)) };
    }
    if (status === 422) return { ...failure, message: data?.message ?? "", refused: true };
    // Without GOLD there is nothing to add: the upgrade dialog has just opened (bootstrap.js)
    if (status === 402) return failure;
    if (status === 401 || status === 419) return { ...failure, message: t("brain.tools.failures.session") };
    if (status === 404) return { ...failure, message: t("brain.tools.failures.gone") };

    return { ...failure, message: t("common.notifications.error_occurred") };
}

/**
 * Sends the browser to the login page a tool server named. The address comes from outside, so
 * anything but a web page (a `javascript:` address, for one) is not followed.
 *
 * @returns {boolean} whether the browser is leaving
 */
export function openLoginPage(address) {
    let url;

    try {
        url = new URL(address);
    } catch {
        return false;
    }

    if (!["http:", "https:"].includes(url.protocol)) return false;

    window.location.assign(url.href);

    return true;
}
