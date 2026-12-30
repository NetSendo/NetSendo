<?php

namespace App\Services\Sms;

use App\Services\Phone\PhoneNumberNormalizer;

/**
 * The number an SMS goes to, read the same way for every provider: with the country
 * of the account when the number does not say its own. Each provider only chooses
 * between the two spellings its API takes.
 */
final class SmsRecipient
{
    /** The code a provider's result carries when the number could not be placed. */
    public const INVALID_NUMBER = 'INVALID_NUMBER';

    /**
     * `+48600100200`, or null when it cannot be told which number is meant.
     */
    public static function e164(string $to, ?string $country): ?string
    {
        return PhoneNumberNormalizer::toE164($to, $country);
    }

    /**
     * The same number without the plus, `48600100200`, for the APIs that take digits.
     */
    public static function digits(string $to, ?string $country): ?string
    {
        $e164 = self::e164($to, $country);

        return $e164 === null ? null : substr($e164, 1);
    }

    /**
     * What a provider answers, without asking its API, for a number that could not be
     * placed. The text goes to logs, webhooks and the panel, so it leaves the number out.
     */
    public static function refusal(string $to, ?string $country): SmsResult
    {
        return SmsResult::failure(self::reason($to, $country), self::INVALID_NUMBER);
    }

    /**
     * Splits the recipients of one call into the numbers that can be sent to and the
     * answers for the rest, both keyed by the recipient as it was given.
     *
     * @param  string[]  $recipients
     * @return array{0: array<string, string>, 1: array<string, SmsResult>}
     */
    public static function sort(array $recipients, ?string $country): array
    {
        $readable = [];
        $refused = [];

        foreach ($recipients as $recipient) {
            $e164 = self::e164((string) $recipient, $country);

            if ($e164 === null) {
                $refused[$recipient] = self::refusal((string) $recipient, $country);
            } else {
                $readable[$recipient] = $e164;
            }
        }

        return [$readable, $refused];
    }

    private static function reason(string $to, ?string $country): string
    {
        if (PhoneNumberNormalizer::hasCountryCode($to)) {
            return 'The phone number is not a complete international number.';
        }

        if ($country === null) {
            return 'The phone number has no country code and the account has no default country for phone numbers. '
                .'Write the number with its country code (for example +48) or choose the default country in your profile.';
        }

        return "The phone number has no country code and is not a valid number in {$country}, "
            .'the default country for phone numbers of this account. Write the number with its country code.';
    }
}
