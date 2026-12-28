<?php

namespace App\Services\Erasure;

use Illuminate\Database\QueryException;
use App\Services\SubscriberErasureService;

/**
 * Finds one e-mail address inside stored text. The database narrows the rows down with
 * likePatterns(), mentionedIn() decides.
 */
final class AddressMatcher
{
    // Neither side may run on into a longer address: joanna@, x+anna@, o'anna@, .com.pl, .community
    private const NOTHING_BEFORE = '(?<![\p{L}\p{N}._+\-])(?<![\p{L}\p{N}]\')';

    private const NOTHING_AFTER = '(?![\p{L}\p{N}\-]|\.[\p{L}\p{N}])';

    public readonly string $email;

    public function __construct(string $email)
    {
        $this->email = SubscriberErasureService::normaliseAddress($email);
    }

    /**
     * For `LOWER(column) LIKE ?`. They only find candidates.
     *
     * @return array<int, string>
     */
    public function likePatterns(): array
    {
        // A letter outside ASCII (é, \u00e9, \u00c9, %C3%89) and `/` (`\/` in JSON) have many spellings: a run of them is `%`
        $literal = preg_split('#(?:[^\x00-\x7F]|/)+#', $this->email);

        $spellings = [
            $literal,
            str_replace('@', '%40', $literal),
            array_map(fn (string $part) => mb_strtolower(rawurlencode($part)), $literal),
        ];

        return array_values(array_unique(array_map(fn (array $parts) => '%'.implode('%', $parts).'%', $spellings)));
    }

    public function mentionedIn(?string $text): bool
    {
        if ($text === null) {
            return false;
        }

        $pattern = '/'.self::NOTHING_BEFORE.preg_quote($this->email, '/').self::NOTHING_AFTER.'/u';

        return preg_match($pattern, mb_strtolower(self::decode($text))) === 1;
    }

    /** The text with `[…]` where mentionedIn() finds the person, and otherwise as it was. */
    public function replaceIn(string $text): string
    {
        // Over the text as stored, so each character in every way it can be written there
        $pattern = implode('', array_map(function (string $char) {
            $ways = [preg_quote($char, '/')];

            foreach (array_unique([$char, mb_strtoupper($char)]) as $cased) {
                $ways[] = '%(?:25){0,2}'.implode('%(?:25){0,2}', str_split(bin2hex($cased), 2));
                $ways[] = '\\\\+u'.sprintf('%04x', mb_ord($cased));
            }

            return ($char === '/' ? '\\\\*' : '').'(?:'.implode('|', $ways).')';
        }, mb_str_split($this->email)));

        $text = mb_scrub($text, 'UTF-8');

        return preg_replace_callback('/'.$pattern.'/iu', function (array $found) use ($text) {
            [$match, $at] = $found[0];
            // What stands around it counts as read, not as written: %20 is a space
            $around = self::decode(substr($text, max(0, $at - 40), min($at, 40)))
                ."\0".self::decode(substr($text, $at + strlen($match), 40));

            return preg_match('/'.self::NOTHING_BEFORE.'\x00'.self::NOTHING_AFTER.'/u', $around) ? '[…]' : $match;
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    /** Whether the text holds any other address than the person's. */
    public function namesSomeoneElse(?string $text): bool
    {
        preg_match_all(
            '/[\p{L}\p{N}._%+\-\']+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u',
            mb_strtolower(self::decode($text ?? '')),
            $found,
        );

        // A leading apostrophe is a quotation mark
        return array_filter($found[0], fn (string $address) => ltrim($address, "'") !== $this->email) !== [];
    }

    /** Removes the person from a list of guests, at any depth. */
    public function cutFrom(array $json): array
    {
        $isList = array_is_list($json);
        $kept = [];

        foreach ($json as $key => $value) {
            if (is_array($value)) {
                if ($this->isThePerson($value['email'] ?? null)) {
                    continue;
                }

                $value = $this->cutFrom($value);
            } elseif ($isList && $this->isThePerson($value)) {
                continue;
            }

            $kept[$key] = $value;
        }

        return $isList ? array_values($kept) : $kept;
    }

    private function isThePerson(mixed $value): bool
    {
        return is_string($value) && SubscriberErasureService::normaliseAddress($value) === $this->email;
    }

    /**
     * The error text for a log line, without the address. A database error repeats the values
     * of the query, the address among them: the driver's own message is taken instead.
     */
    public static function withoutAddress(\Throwable $e, string $email): string
    {
        $message = $e instanceof QueryException ? $e->getPrevious()->getMessage() : $e->getMessage();

        return self::hideAddress($message, $email);
    }

    /**
     * Also as written into a page address. A stored address can have spaces around it that a
     * text does not repeat. Phone numbers: PhoneMatcher::hide().
     */
    public static function hideAddress(string $text, string $email): string
    {
        $spellings = [trim($email), SubscriberErasureService::normaliseAddress($email)];

        return str_ireplace([...$spellings, ...array_map('rawurlencode', $spellings)], '[address]', $text);
    }

    /** Undoes JSON and URL escaping, also of text encoded more than once. */
    public static function decode(string $text): string
    {
        for ($pass = 0; $pass < 3; $pass++) {
            $unescaped = preg_replace_callback(
                '/\\\\(?:u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|u[0-9a-fA-F]{4}|["\\\\\/bfnrt])/',
                fn (array $escape) => json_decode('"'.$escape[0].'"') ?? $escape[0],
                $text,
            );

            // rawurldecode, because `+` is part of an address
            $decoded = rawurldecode($unescaped);

            if ($decoded === $text) {
                break;
            }

            $text = $decoded;
        }

        // Bytes that are not UTF-8 would fail the match
        return mb_scrub($text, 'UTF-8');
    }
}
