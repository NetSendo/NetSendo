/**
 * What the phone field shows for a saved number, and what it saves for a typed one.
 *
 * A number is never given a country code it did not have: only a number that says
 * its country (it starts with "+" or "00") is split into the country and the rest.
 * A number saved without one is shown whole, with no country chosen, and stays as
 * it is until the user changes it.
 */

/** A plus or the international 00, also behind an opening bracket: "(+48) 600…" */
const COUNTRY_CODE_MARK = /^\s*\(?\s*(\+|00)\s*/;

/** "🇵🇱" for "PL" */
export function flagOf(code) {
    return /^[A-Za-z]{2}$/.test(code ?? "")
        ? String.fromCodePoint(...[...code.toUpperCase()].map((letter) => 0x1f1e6 + letter.charCodeAt(0) - 65))
        : "";
}

/**
 * The countries of the field with the account's own country among them.
 *
 * @param {Array<{code: string, name: string, dial: string, flag: string}>} countries
 * @param {{code: ?string, dial: ?string}|null} account  the account's country and dial code
 * @param {(code: string) => string} nameOf
 */
export function withAccountCountry(countries, account, nameOf = (code) => code) {
    if (!account?.code || !account?.dial || countries.some((country) => country.code === account.code)) {
        return countries;
    }

    return [
        { code: account.code, name: nameOf(account.code), dial: account.dial, flag: flagOf(account.code) },
        ...countries,
    ];
}

/**
 * @param {?string} value  the number as saved
 * @param {Array<{code: string, dial: string}>} countries
 * @param {{code: string, dial: string}|null} startOn  the country an empty field starts on
 * @returns {{country: object|null, number: string}}
 */
export function splitPhone(value, countries, startOn = null) {
    const text = (value ?? "").toString().trim();

    if (text === "") {
        return { country: startOn, number: "" };
    }

    const mark = text.match(COUNTRY_CODE_MARK);

    if (!mark) {
        return { country: null, number: text };
    }

    const afterMark = text.slice(mark[0].length);
    const matching = countries.filter((country) => afterMark.startsWith(country.dial.slice(1)));

    if (matching.length === 0) {
        return { country: null, number: text };
    }

    // +1 is several countries and +358 is not +35: the longest code wins, and among
    // countries that share it the account's own.
    const longest = Math.max(...matching.map((country) => country.dial.length));
    const sharing = matching.filter((country) => country.dial.length === longest);
    const country = sharing.find((candidate) => candidate.code === startOn?.code) ?? sharing[0];

    return { country, number: afterMark.slice(longest - 1).replace(/^[\s)\-.]+/, "") };
}

/**
 * @param {{dial: string}|null} country
 * @param {?string} number  what the field holds
 * @returns {string} what is saved
 */
export function joinPhone(country, number) {
    const typed = (number ?? "").toString().trim();

    if (typed === "" || !country || COUNTRY_CODE_MARK.test(typed)) {
        return typed;
    }

    return `${country.dial} ${typed}`;
}
