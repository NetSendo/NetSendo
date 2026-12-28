<?php

namespace App\Services\Brain\Tools;

/** Which fields of a sending tool hold the recipients and the content of the message. */
final class SendProfile
{
    private const RECIPIENT_FIELDS = ['to', 'cc', 'bcc'];

    /** Profile key => the field name it is suggested from. */
    private const CONTENT_FIELDS = ['subject' => 'subject', 'text' => 'text', 'html' => 'html', 'reply_to' => 'reply_to_id'];

    /** What some mail programs read as an @ */
    private const LOOKS_LIKE_AT = '/[\x{FF20}\x{FE6B}]/u';

    /** Strict on purpose: another spelling of a blocked address must not pass as an unknown one. */
    private const ADDRESS = '/^[\p{L}\p{N}.!#$%&\'*+\/=?^_`{|}~\-]+@(?:[\p{L}\p{N}\-]+\.)+[\p{L}\p{N}\-]+$/Du';

    /**
     * @param  array<string, mixed>  $inputSchema
     * @return array{recipients: list<string>, subject: ?string, text: ?string, html: ?string, reply_to: ?string, no_email_recipient: bool}|null
     */
    public static function suggest(array $inputSchema): ?array
    {
        $properties = self::properties($inputSchema);
        $recipients = array_values(array_filter(
            self::RECIPIENT_FIELDS,
            fn (string $field) => array_key_exists($field, $properties),
        ));

        if ($recipients === []) {
            return null;
        }

        return [
            'recipients' => $recipients,
            ...array_map(fn (string $field) => array_key_exists($field, $properties) ? $field : null, self::CONTENT_FIELDS),
            'no_email_recipient' => false,
        ];
    }

    /**
     * Brings a profile received from outside to the stored shape; anything that is not a field name is dropped.
     *
     * @return array{recipients: list<string>, subject: ?string, text: ?string, html: ?string, reply_to: ?string, no_email_recipient: bool}|null
     */
    public static function normalise(mixed $profile): ?array
    {
        if (! is_array($profile)) {
            return null;
        }

        $field = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $recipients = is_array($profile['recipients'] ?? null) ? $profile['recipients'] : [];

        return [
            'recipients' => array_values(array_unique(array_filter(array_map($field, $recipients), is_string(...)))),
            ...array_map(fn (string $key) => $field($profile[$key] ?? null), array_combine(
                array_keys(self::CONTENT_FIELDS),
                array_keys(self::CONTENT_FIELDS),
            )),
            'no_email_recipient' => ($profile['no_email_recipient'] ?? null) === true,
        ];
    }

    /**
     * Whether every field the profile names exists in the schema.
     *
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $inputSchema
     */
    public static function fits(array $profile, array $inputSchema): bool
    {
        $properties = self::properties($inputSchema);
        $named = (array) ($profile['recipients'] ?? []);

        foreach (array_keys(self::CONTENT_FIELDS) as $key) {
            if (($profile[$key] ?? null) !== null) {
                $named[] = $profile[$key];
            }
        }

        foreach ($named as $field) {
            if (! is_string($field) || ! array_key_exists($field, $properties)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The arguments of a call that hold recipients: those the profile names, and to, cc and bcc in
     * any letter case also when it does not. A server can add a field after the owner confirmed
     * the profile, and the owner can leave one out.
     *
     * @param  ?array{recipients: list<string>, no_email_recipient: bool, ...}  $profile  as normalise() gives it
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    public static function recipientFields(?array $profile, array $arguments): array
    {
        if ($profile['no_email_recipient'] ?? false) {
            return [];
        }

        $common = array_filter(
            array_map(strval(...), array_keys($arguments)),
            fn (string $name) => in_array(strtolower($name), self::RECIPIENT_FIELDS, true),
        );

        return array_values(array_unique([...$profile['recipients'] ?? [], ...$common]));
    }

    /**
     * Both ways to write one address: with the domain in ASCII (xn--…) and in Unicode.
     *
     * @param  string  $address  as addressesIn() gives it
     * @return array{string, string}
     */
    public static function spellings(string $address): array
    {
        [$name, $domain] = explode('@', $address);
        $unicode = idn_to_utf8($domain, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return [$address, $name.'@'.($unicode ?: $domain)];
    }

    /**
     * The e-mail addresses in a recipient argument, in lower case, with the domain in ASCII and
     * without repeats: one address, several in one text, or a list of texts or of objects that
     * hold an address. "Anna <anna@…>" is read as well. Null when any part of it is something
     * else: whoever checks the recipients must not miss one.
     *
     * @return list<string>|null
     */
    public static function addressesIn(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_string($value)) {
            return self::addressesInText($value);
        }

        if (! is_array($value)) {
            return null;
        }

        $addresses = [];

        foreach (array_is_list($value) ? $value : [$value] as $item) {
            $found = is_array($item) ? self::addressesInObject($item) : self::addressesIn($item);

            if ($found === null) {
                return null;
            }

            array_push($addresses, ...$found);
        }

        return array_values(array_unique($addresses));
    }

    /** @return list<string>|null */
    private static function addressesInText(string $text): ?array
    {
        // \" inside a quoted name would move the place where the name ends
        if (str_contains($text, '\\') || preg_match(self::LOOKS_LIKE_AT, $text) !== 0) {
            return null;
        }

        // A comma inside quotation marks belongs to a name
        if (preg_match_all('/(?:"[^"]*"|[^",;\r\n])++|"/', $text, $parts) === false) {
            return null;
        }

        $addresses = [];

        foreach ($parts[0] as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            // A name with an @ may be another recipient, so it is not taken for a name
            $address = preg_match('/^[^<>@]*<([^<>]+)>$/D', $part, $inBrackets) ? trim($inBrackets[1]) : $part;

            if (! preg_match(self::ADDRESS, $address)) {
                return null;
            }

            [$name, $domain] = explode('@', $address);
            // Not IDNA_DEFAULT: with it an older ICU turns ß into ss, which is another domain
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            if (! $ascii) {
                return null;
            }

            $addresses[] = mb_strtolower($name).'@'.$ascii;
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Whatever its fields are called: every value with an @ has to be readable, and there has to be one.
     *
     * @return list<string>|null
     */
    private static function addressesInObject(array $object): ?array
    {
        $addresses = [];

        foreach ($object as $key => $value) {
            if (self::holdsAt((string) $key)) {
                return null;
            }

            if (is_array($value)) {
                $found = $value === [] ? [] : self::addressesInObject($value);
            } else {
                $found = is_string($value) && self::holdsAt($value) ? self::addressesInText($value) : [];
            }

            if ($found === null) {
                return null;
            }

            array_push($addresses, ...$found);
        }

        return $addresses === [] ? null : array_values(array_unique($addresses));
    }

    private static function holdsAt(string $text): bool
    {
        // !== 0, so that text that cannot be searched counts too
        return str_contains($text, '@') || preg_match(self::LOOKS_LIKE_AT, $text) !== 0;
    }

    private static function properties(array $inputSchema): array
    {
        $properties = $inputSchema['properties'] ?? null;

        return is_array($properties) ? $properties : [];
    }
}
