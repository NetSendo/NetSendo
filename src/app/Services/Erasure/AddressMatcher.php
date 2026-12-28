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

        // Neither side may run on into a longer address: joanna@, x+anna@, o'anna@, .com.pl, .community
        $pattern = '/(?<![\p{L}\p{N}._+\-])(?<![\p{L}\p{N}]\')'.preg_quote($this->email, '/').'(?![\p{L}\p{N}\-]|\.[\p{L}\p{N}])/u';

        return preg_match($pattern, mb_strtolower(self::decode($text))) === 1;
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
