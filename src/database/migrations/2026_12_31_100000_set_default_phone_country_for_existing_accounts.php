<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use libphonenumber\PhoneNumberUtil;

/**
 * Until now every account read a nine-digit phone number as a Polish one. The country
 * is now a setting of the account (`default_phone_country` in the owner's settings),
 * with the country of the owner's time zone standing in while nothing is chosen.
 *
 * An account that existed before keeps what it had: Poland is written into its settings
 * unless its time zone lies in another country and it holds no nine-digit number that
 * relied on the Polish reading. Such an account takes its time zone's country, so a
 * German or Brazilian account starts reading its national numbers correctly.
 */
return new class extends Migration
{
    private const SETTING = 'default_phone_country';

    public function up(): void
    {
        $owners = DB::table('users')->whereNull('admin_user_id')->orderBy('id')->get(['id', 'timezone', 'settings']);

        foreach ($owners as $owner) {
            $settings = json_decode((string) $owner->settings, true);
            $settings = is_array($settings) ? $settings : [];

            if ($this->isCountry($settings[self::SETTING] ?? null)) {
                continue;
            }

            $ofTimezone = $this->countryOfTimezone($owner->timezone);

            if ($ofTimezone !== null && $ofTimezone !== 'PL' && ! $this->holdsNineDigitNumbers($owner->id)) {
                // The time zone's country applies; drop a value that names no country
                if (array_key_exists(self::SETTING, $settings)) {
                    unset($settings[self::SETTING]);
                    $this->save($owner->id, $settings);
                }

                continue;
            }

            $settings[self::SETTING] = 'PL';
            $this->save($owner->id, $settings);
        }
    }

    public function down(): void
    {
        // The setting may have been changed by the owner since: nothing is taken back.
    }

    private function save(int $ownerId, array $settings): void
    {
        DB::table('users')->where('id', $ownerId)->update([
            'settings' => $settings === [] ? null : json_encode($settings),
        ]);
    }

    /**
     * Whether a contact of the account (the owner's or a team member's) has a phone
     * number of nine digits and no country code: the numbers that went out as +48….
     */
    private function holdsNineDigitNumbers(int $ownerId): bool
    {
        $digits = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')";

        return DB::table('subscribers')
            ->whereIn('user_id', DB::table('users')->where('id', $ownerId)->orWhere('admin_user_id', $ownerId)->select('id'))
            ->whereNotNull('phone')
            ->where('phone', 'not like', '+%')
            ->where('phone', 'not like', '00%')
            ->whereRaw("LENGTH({$digits}) = 9")
            ->exists();
    }

    private function countryOfTimezone(?string $timezone): ?string
    {
        if ($timezone === null || trim($timezone) === '') {
            return null;
        }

        try {
            $country = (new DateTimeZone($timezone))->getLocation()['country_code'] ?? null;
        } catch (Throwable) {
            return null;
        }

        return $this->isCountry($country) ? strtoupper($country) : null;
    }

    private function isCountry(mixed $code): bool
    {
        return is_string($code)
            && PhoneNumberUtil::getInstance()->getCountryCodeForRegion(strtoupper(trim($code))) > 0;
    }
};
