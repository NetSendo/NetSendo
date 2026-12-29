<?php

namespace App\Services\Brain\Operator;

use App\Services\Erasure\AddressMatcher;
use App\Services\SubscriberErasureService;
use RuntimeException;

/**
 * Keyed hashes of the e-mail addresses in the content of the operator. The content is
 * encrypted, so an erasure finds what names a person by these.
 *
 * The text comes from outside and can be long and odd on purpose. So it is searched from one
 * @ to the next, each time in a short piece around it, and a failed search is an error:
 * content must not be stored without its hashes.
 */
final class PersonHashes
{
    /** With more addresses than this the text counts as naming everyone */
    public const LIMIT = 2000;

    /** Stands alone in place of the hashes: anybody's erasure in the account empties the record */
    public const EVERYONE = '*';

    /** Characters of the longest address a contact can have: the length of the e-mail column */
    private const LONGEST = 255;

    /** Bytes of that many characters */
    private const PIECE = self::LONGEST * 4;

    private const NOT_IN_A_NAME = '/[^\p{L}\p{M}\p{N}!#$%&\'*+\-\/=?^_`{|}~.]++/u';

    /** Where an address can begin inside a name, as AddressMatcher sees it: anna@ in to=anna@ */
    private const BEGINNINGS = '/(?<![\p{L}\p{N}._+\-])(?<![\p{L}\p{N}]\')(?=.)/su';

    /** A loose accent (\p{M}) can belong to the host or only stand behind it: both are taken */
    private const HOSTS = [
        '/^[\p{L}\p{N}\-]++(?:\.[\p{L}\p{N}][\p{L}\p{N}\-]*+)*+/u',
        '/^[\p{L}\p{M}\p{N}\-]++(?:\.[\p{L}\p{N}][\p{L}\p{M}\p{N}\-]*+)*+/u',
        '/^\[[^\[\]\s]++\]/u',
    ];

    /** A name in quotation marks, which can hold spaces */
    private const QUOTED = '/"[^"]++"$/Du';

    public static function of(string $email): string
    {
        return hash_hmac('sha256', SubscriberErasureService::normaliseAddress($email), config('app.key'));
    }

    /**
     * @param  string|array<mixed>  $content  an array is searched at any depth, its keys too
     * @return array<int, string> without repeats, or only EVERYONE
     */
    public static function in(string|array $content): array
    {
        $text = mb_strtolower(AddressMatcher::decode(is_array($content) ? self::flatten($content) : $content));
        $addresses = [];
        $nameFrom = 0;

        for ($at = strpos($text, '@'); $at !== false; $at = strpos($text, '@', $nameFrom)) {
            $from = max($nameFrom, $at - self::PIECE);
            $nameFrom = $at + 1;

            $hosts = self::hosts(self::piece($text, $nameFrom, self::PIECE));

            foreach ($hosts ? self::names(self::piece($text, $from, $at - $from)) : [] as $name) {
                foreach ($hosts as $host) {
                    $addresses["{$name}@{$host}"] = true;
                }
            }

            if (count($addresses) > self::LIMIT) {
                return [self::EVERYONE];
            }
        }

        return array_map(fn (int|string $address) => self::of((string) $address), array_keys($addresses));
    }

    /** @param  array<mixed>  $content */
    private static function flatten(array $content): string
    {
        $texts = [];

        foreach ($content as $key => $value) {
            $texts[] = $key;
            $texts[] = is_array($value) ? self::flatten($value) : (is_scalar($value) ? (string) $value : '');
        }

        return implode("\n", $texts);
    }

    /** Bytes of the text, without the halves of characters at its ends */
    private static function piece(string $text, int $from, int $length): string
    {
        $piece = substr($text, $from, $length);
        $start = 0;

        while ($start < 3 && (ord($piece[$start] ?? 'a') & 0xC0) === 0x80) {
            $start++;
        }

        return mb_strcut($piece, $start, null, 'UTF-8');
    }

    /** @return array<int, string> what the host after an @ can be */
    private static function hosts(string $after): array
    {
        $hosts = [];

        foreach (self::HOSTS as $pattern) {
            if (self::checked(preg_match($pattern, $after, $found))) {
                $hosts[] = $found[0];
            }
        }

        return array_unique($hosts);
    }

    /** @return array<int, string> every name that can be meant by what stands before an @ */
    private static function names(string $before): array
    {
        $parts = self::checked(preg_split(self::NOT_IN_A_NAME, $before));
        $run = mb_substr(end($parts), -self::LONGEST);

        self::checked(preg_match_all(self::BEGINNINGS, $run, $found, PREG_OFFSET_CAPTURE));

        $names = array_map(fn (array $beginning) => substr($run, $beginning[1]), $found[0]);

        if (str_ends_with($before, '"') && self::checked(preg_match(self::QUOTED, $before, $quoted))) {
            $names[] = $quoted[0];
        }

        return $names;
    }

    /**
     * @template T
     *
     * @param  T|false  $result  of a preg function
     * @return T
     */
    private static function checked(mixed $result): mixed
    {
        if ($result === false) {
            throw new RuntimeException('The addresses in the content could not be searched: '.preg_last_error_msg());
        }

        return $result;
    }
}
