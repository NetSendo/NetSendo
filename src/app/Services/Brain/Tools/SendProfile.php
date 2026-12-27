<?php

namespace App\Services\Brain\Tools;

/** Which fields of a sending tool hold the recipients and the content of the message. */
final class SendProfile
{
    private const RECIPIENT_FIELDS = ['to', 'cc', 'bcc'];

    /** Profile key => the field name it is suggested from. */
    private const CONTENT_FIELDS = ['subject' => 'subject', 'text' => 'text', 'html' => 'html', 'reply_to' => 'reply_to_id'];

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

    private static function properties(array $inputSchema): array
    {
        $properties = $inputSchema['properties'] ?? null;

        return is_array($properties) ? $properties : [];
    }
}
