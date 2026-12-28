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

    public function mentionedIn(?string $text): bool
    {
        if ($text === null || ! $this->numbers) {
            return false;
        }

        $text = AddressMatcher::decode($text);
        $spaced = fn (string $digits) => implode(self::GAP, str_split($digits));

        foreach ($this->numbers as $number) {
            // The number as stored, or its last digits, bare or behind a plus and a country code
            $pattern = '/(?<!\d)(?:(?:\+|00)?'.$spaced($number)
                .'|(?:\+\d{1,3}'.self::GAP.')?'.$spaced(self::tail($number)).')(?!\d)/';

            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
