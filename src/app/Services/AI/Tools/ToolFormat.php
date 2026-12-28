<?php

namespace App\Services\AI\Tools;

/**
 * What the wire formats share. The provider's own form of a turn is kept as JSON text inside
 * `raw`: once decoded to PHP arrays `{}` and `[]` are the same, and providers check that their
 * signed turns come back unchanged.
 */
abstract class ToolFormat
{
    protected const CUT_OFF = 'The call was cut off at the token limit, so its arguments are incomplete.';

    /**
     * The body of a successful request, or an exception that says what went wrong.
     *
     * @param  array{success: bool, body?: string, error?: mixed, status?: int}  $response  from BaseProvider::makeRequest()
     */
    public static function body(array $response, string $label): \stdClass
    {
        if (! $response['success']) {
            $error = $response['error'] ?? null;
            $error = is_string($error) && $error !== '' ? $error : 'Unknown error';

            if (in_array($response['status'] ?? null, [400, 404, 422], true) && ToolCallingUnsupported::matches($error)) {
                throw new ToolCallingUnsupported("{$label} Error: {$error}");
            }

            throw new \RuntimeException("{$label} Error: {$error}");
        }

        $body = json_decode($response['body'] ?? '');
        if (! $body instanceof \stdClass) {
            throw new \RuntimeException("{$label} Error: unreadable response");
        }

        return $body;
    }

    protected static function keep(mixed $native): array
    {
        return ['json' => json_encode($native, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE)];
    }

    /** The provider's own form of a stored turn, or null when it has to be built from the common fields. */
    protected static function kept(array $message, string $provider): mixed
    {
        if (($message['provider'] ?? null) !== $provider || ! is_string($message['raw']['json'] ?? null)) {
            return null;
        }

        return json_decode($message['raw']['json']);
    }

    /**
     * @param  mixed  $arguments  decoded arguments; anything but a JSON object makes the call invalid
     */
    protected static function call(string $id, string $name, mixed $arguments, bool $cutOff = false): ToolCall
    {
        if ($cutOff) {
            return new ToolCall($id, $name, [], self::CUT_OFF);
        }

        if (! $arguments instanceof \stdClass) {
            return new ToolCall($id, $name, [], 'The arguments are not a valid JSON object.');
        }

        return new ToolCall($id, $name, json_decode(json_encode($arguments, JSON_PRESERVE_ZERO_FRACTION), true));
    }

    /**
     * @param  ToolCall[]  $calls
     */
    protected static function turn(string $text, array $calls, mixed $tokensInput, mixed $tokensOutput, string $model, string $provider, array $raw, string $label, ?string $stopReason): ToolTurn
    {
        if (trim($text) === '' && $calls === []) {
            throw new \RuntimeException("{$label} Error: the model returned no answer (".($stopReason ?? 'no reason given').')');
        }

        return new ToolTurn($text === '' ? null : $text, $calls, (int) $tokensInput, (int) $tokensOutput, $model, $provider, $raw);
    }

    /** Formats without an error flag on a result carry it in the text. */
    protected static function resultText(array $message): string
    {
        return ($message['is_error'] ?? false) ? 'Error: '.$message['text'] : $message['text'];
    }
}
