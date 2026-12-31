<?php

namespace App\Services\Phone;

use App\Models\User;
use libphonenumber\PhoneNumberUtil;

/**
 * The country whose numbers an account writes without a country code: what the account
 * owner chose, otherwise the country of the owner's time zone. An account that set
 * neither has none, and nothing here falls back to a country of its own.
 */
final class PhoneCountry
{
    /** Key in `users.settings` of the account owner; an ISO 3166-1 alpha-2 code */
    public const SETTING = 'default_phone_country';

    /** Panel languages that belong to one country. German, Spanish and English name several. */
    private const COUNTRY_OF_LOCALE = ['pl' => 'PL'];

    public static function forUser(?User $user): ?string
    {
        $owner = $user?->getAdminUser();

        if (! $owner) {
            return null;
        }

        return self::normalize($owner->settings[self::SETTING] ?? null)
            ?? self::fromTimezone($owner->timezone);
    }

    public static function forUserId(?int $userId): ?string
    {
        return $userId === null ? null : self::forUser(User::find($userId));
    }

    /**
     * The country a time zone lies in: `Europe/Warsaw` is Poland. UTC, offsets and old
     * aliases name none.
     */
    public static function fromTimezone(?string $timezone): ?string
    {
        if (blank($timezone)) {
            return null;
        }

        try {
            $location = (new \DateTimeZone($timezone))->getLocation();
        } catch (\Throwable) {
            return null;
        }

        return self::normalize($location['country_code'] ?? null);
    }

    /**
     * The one country a panel language belongs to, for an account set up before anybody
     * could choose: Polish is Poland. A language of several countries names none.
     */
    public static function fromLocale(?string $locale): ?string
    {
        return self::COUNTRY_OF_LOCALE[strtolower((string) $locale)] ?? null;
    }

    /**
     * The account's country with its dial code, as the pages of the panel are told it.
     *
     * @return array{code: string|null, dial: string|null}
     */
    public static function describe(?User $user): array
    {
        $country = self::forUser($user);

        return ['code' => $country, 'dial' => self::dialCode($country)];
    }

    /**
     * `+48` for PL; null for what is not a country.
     */
    public static function dialCode(?string $country): ?string
    {
        $country = self::normalize($country);

        return $country === null
            ? null
            : '+'.PhoneNumberUtil::getInstance()->getCountryCodeForRegion($country);
    }

    /**
     * Every country an account can choose, with its dial code, in the order of the codes.
     *
     * @return list<array{code: string, dial: string}>
     */
    public static function options(): array
    {
        $util = PhoneNumberUtil::getInstance();
        $regions = $util->getSupportedRegions();
        sort($regions);

        return array_map(
            fn (string $region) => ['code' => $region, 'dial' => '+'.$util->getCountryCodeForRegion($region)],
            $regions
        );
    }

    /**
     * The code in upper case when it names a country with a numbering plan, otherwise null.
     */
    public static function normalize(mixed $code): ?string
    {
        if (! is_string($code)) {
            return null;
        }

        $code = strtoupper(trim($code));

        return PhoneNumberUtil::getInstance()->getCountryCodeForRegion($code) > 0 ? $code : null;
    }
}
