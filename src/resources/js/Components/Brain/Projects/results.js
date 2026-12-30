/** The figures of a project as the owner reads them. */

const money = ({ amount, currency }, locale) => {
    try {
        return new Intl.NumberFormat(locale, { style: "currency", currency, maximumFractionDigits: 0 }).format(amount);
    } catch {
        // A gateway or shop may report a code the browser does not take
        return `${Math.round(amount)} ${currency}`;
    }
};

/** One figure for each currency; nothing is converted. Empty when there was no money. */
export const revenueText = (revenue, locale) => (revenue ?? []).map((one) => money(one, locale)).join(" + ");
