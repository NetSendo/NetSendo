/**
 * Why a request about the ChatGPT plan failed, as a sentence for the user. Only a 422 brings its
 * own: a 403 comes empty, and the texts of the others are in English or name a status.
 *
 * @param {{ status: number, data: object }|undefined} response  undefined when no answer came
 * @param {(key: string) => string} t  translator
 */
export function planFailure(response, t) {
    switch (response?.status) {
        case undefined:
            return t("ai.plan.errors.network");
        case 401:
        case 419:
            return t("ai.plan.errors.session");
        case 403:
            return t("ai.plan.errors.admin_only");
        case 404:
            return t("ai.plan.errors.switched_off");
        case 429:
            return t("ai.plan.errors.too_many");
        case 422:
            return response.data?.message || t("ai.plan.errors.general");
        default:
            return t("ai.plan.errors.general");
    }
}
