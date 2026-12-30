/** The figures of a project as the owner reads them. */

const money = ({ amount, currency }, locale, exact) => {
    // Exact means to the cent; a whole amount needs no zeros
    const places = exact && !Number.isInteger(amount) ? 2 : 0;
    const digits = { minimumFractionDigits: places, maximumFractionDigits: places };

    try {
        return new Intl.NumberFormat(locale, { style: "currency", currency, ...digits }).format(amount);
    } catch {
        // A gateway or shop may report a code the browser does not take
        return `${amount.toLocaleString(locale, digits)} ${currency}`;
    }
};

/**
 * One figure for each currency; nothing is converted. Empty when there was no money.
 * Rounded to whole units unless `exact`: the card of a project has room for a round figure only.
 */
export const revenueText = (revenue, locale, { exact = false } = {}) =>
    (revenue ?? []).map((one) => money(one, locale, exact)).join(" + ");
