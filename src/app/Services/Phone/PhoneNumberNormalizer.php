<?php

namespace App\Services\Phone;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Turns a stored or typed phone number into E.164 (`+48600100200`). The one place that
 * decides which country a number without a country code belongs to: the country it is
 * given, never a country of its own.
 */
final class PhoneNumberNormalizer
{
    /** A plus or the international 00, also behind an opening bracket: `(+48) 600…` */
    private const COUNTRY_CODE_MARK = '/^\s*\(?\s*(\+|00)/';

    /** A plus and 7 to 15 digits, the first not a zero */
    private const E164_DIGITS = '/^[1-9]\d{6,14}$/';

    /**
     * @param  string|null  $country  ISO 3166-1 alpha-2 code of the account's default country,
     *                                or null when it is not known
     * @return string|null the number with a plus and digits only; null when it cannot be read
     *                     without guessing
     */
    public static function toE164(?string $number, ?string $country): ?string
    {
        $number = trim((string) $number);

        if ($number === '') {
            return null;
        }

        if (preg_match(self::COUNTRY_CODE_MARK, $number, $mark) === 1) {
            return self::written($number, $mark[1]);
        }

        $country = PhoneCountry::normalize($country);

        if ($country === null) {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();
        $national = self::valid($util, $number, $country);
        $international = self::valid($util, '+'.preg_replace('/\D/', '', $number), null);

        // Both readings hold for some digits: German landline patterns fit nearly anything,
        // 4915112345678 included. Text messages go to mobiles, so the reading that is a
        // mobile wins; otherwise the account's own country does.
        if ($national && $international && ! self::isMobile($util, $national) && self::isMobile($util, $international)) {
            $national = null;
        }

        $read = $national ?? $international;

        return $read ? $util->format($read, PhoneNumberFormat::E164) : null;
    }

    /**
     * Whether the number says its own country: it starts with a plus or with 00.
     */
    public static function hasCountryCode(?string $number): bool
    {
        return preg_match(self::COUNTRY_CODE_MARK, (string) $number) === 1;
    }

    /**
     * A number that carries its country code is read without the account's country: what is
     * not a digit goes, 00 becomes the plus, and a zero in brackets, `+49 (0) 151…`, is left
     * out as it is when dialling from abroad.
     *
     * The same holds for the prefix dialled at home when it follows the country code,
     * `+49 0151…`: the panel's phone field saves the chosen country code and what was typed.
     * The numbering plan tells such a prefix from a zero that belongs to the number
     * (`+39 06…`). A number the plan does not know keeps every digit.
     */
    private static function written(string $number, string $mark): ?string
    {
        $digits = preg_replace('/\D/', '', preg_replace('/\(\s*0\s*\)/', '', $number));

        if ($mark === '00') {
            $digits = substr($digits, 2);
        }

        if (preg_match(self::E164_DIGITS, $digits) !== 1) {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();
        $known = self::valid($util, '+'.$digits, null);

        return $known ? $util->format($known, PhoneNumberFormat::E164) : '+'.$digits;
    }

    private static function valid(PhoneNumberUtil $util, string $number, ?string $country): ?PhoneNumber
    {
        try {
            $parsed = $util->parse($number, $country);
        } catch (NumberParseException) {
            return null;
        }

        return $util->isValidNumber($parsed) ? $parsed : null;
    }

    private static function isMobile(PhoneNumberUtil $util, PhoneNumber $number): bool
    {
        return in_array($util->getNumberType($number), [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE], true);
    }
}
