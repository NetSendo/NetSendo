/**
 * An amount in its own currency, without cents when it has none. Nothing is ever converted:
 * each currency is stated on its own.
 */
export const formatMoney = (amount, currency, locale) => {
    const value = Number(amount) || 0;
    const places = Number.isInteger(value) ? 0 : 2;
    const digits = { minimumFractionDigits: places, maximumFractionDigits: places };

    try {
        return new Intl.NumberFormat(locale, { style: "currency", currency, ...digits }).format(value);
    } catch {
        // A gateway or shop may report a code the browser does not take
        return `${value.toLocaleString(locale, digits)} ${currency}`;
    }
};

/** Several currencies side by side: "1 200 zł + 300 €". */
export const joinMoney = (rows, locale) =>
    rows.map(({ amount, currency }) => formatMoney(amount, currency, locale)).join(" + ");
