<?php

namespace App\Services\Erasure;

/**
 * Finds phone numbers inside stored text. The database narrows the rows down with
 * likePatterns(), mentionedIn() decides.
 */
final class PhoneMatcher
{
    /** How many last digits name a number, whatever country code stands before them */
    private const TAIL = 9;

    /** What may stand between the digits of one number. `+` is a space in a query string */
    private const GAP = '[ \-.()+]*';

    /** @param  array<int, string>  $numbers  digits only */
    public function __construct(private readonly array $numbers) {}

    public static function tail(string $number): string
    {
        return substr(preg_replace('/\D/', '', $number), -self::TAIL);
    }

    /** @return array<int, string> for `column LIKE ?`; they only find candidates */
    public function likePatterns(): array
    {
        return array_map(
            fn (string $number) => '%'.implode('%', str_split(self::tail($number))).'%',
            $this->numbers,
        );
    }

    /**
     * The text for a log line, without the number. Wider than mentionedIn() in one point: a
     * country code of one digit counts without its plus too.
     * Of a database error only the driver's own message is taken.
     */
    public static function hide(\Throwable|string $text, string $phone): string
    {
        if ($text instanceof \Throwable) {
            $text = AddressMatcher::withoutAddress($text, '');
        }

        $number = preg_replace('/\D/', '', $phone);

        if ($number === '') {
            return $text;
        }

        $pattern = self::pattern($number, '(?:(?:\+|00)?\d{1,3}'.self::GAP.')?');
        $hidden = preg_replace($pattern, '[phone]', AddressMatcher::decode($text), -1, $found);

        return $found ? $hidden : $text;
    }

    public function mentionedIn(?string $text): bool
    {
        if ($text === null || ! $this->numbers) {
            return false;
        }

        $text = AddressMatcher::decode($text);

        // One digit counts only behind a plus: a Unix time such as 1600700800 reads as 1 and a
        // Polish mobile number, and other people's log rows would be removed
        $countryCode = '(?:(?:\+\d{1,3}|(?:00)?\d{2,3})'.self::GAP.')?';

        foreach ($this->numbers as $number) {
            if (preg_match(self::pattern($number, $countryCode), $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The number as stored, or its last digits, bare or behind a country code */
    private static function pattern(string $number, string $countryCode): string
    {
        $spaced = fn (string $digits) => implode(self::GAP, str_split($digits));

        return '/(?<!\d)(?:(?:\+|00)?'.$spaced($number).'|'.$countryCode.$spaced(self::tail($number)).')(?!\d)/';
    }
}
