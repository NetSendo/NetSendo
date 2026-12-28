<?php

namespace App\Services\AI\Tools;

/**
 * What the wire formats share. The provider's own form of a turn is kept as JSON text inside
 * `raw` and goes back as that text: decoding it to PHP and encoding it again turns `{}` into `[]`,
 * 1.0 into 1 and rounds long numbers, while providers check that their signed turns come back
 * unchanged.
 */
abstract class ToolFormat
{
    protected const CUT_OFF = 'The call was cut off at the token limit, so its arguments are incomplete.';

    private static ?string $mark = null;

    /**
     * The body of a successful request, or an exception that says what went wrong.
     *
     * @param  array{success: bool, body?: string, error?: mixed, status?: int, timed_out?: bool}  $response  from BaseProvider::makeToolRequest()
     */
    public static function body(array $response, string $label): \stdClass
    {
        if (! $response['success']) {
            $error = $response['error'] ?? null;
            $error = is_string($error) && $error !== '' ? $error : 'Unknown error';

            if (in_array($response['status'] ?? null, [400, 404, 422], true) && ToolCallingUnsupported::matches($error)) {
                throw new ToolCallingUnsupported("{$label} Error: {$error}");
            }

            if ($response['timed_out'] ?? false) {
                throw new ToolRequestTimedOut("{$label} Error: {$error}");
            }

            throw new \RuntimeException("{$label} Error: {$error}");
        }

        $body = self::decode($response['body'] ?? '');
        if (! $body instanceof \stdClass) {
            throw self::unreadable($label);
        }

        return $body;
    }

    /**
     * JSON to objects. A number PHP cannot hold (an integer above 64 bits, a longer decimal than a
     * float has) becomes a string with the same digits instead of being rounded. Null when the
     * text is not valid JSON, which has to be checked first: quoting would repair 007 or 2026-12-28.
     */
    protected static function decode(string $json): mixed
    {
        if (! json_validate($json)) {
            return null;
        }

        return json_decode(self::numbers($json, fn (string $number) => self::fits($number) ? $number : "\"{$number}\""));
    }

    /**
     * The part of the response that has to be sent back in the next request, as JSON text with the
     * numbers as the provider wrote them.
     *
     * @param  \Closure(\stdClass): mixed  $part  picks it from the decoded body
     */
    protected static function keep(array $response, \Closure $part): array
    {
        $mark = self::mark();
        $body = json_decode(self::numbers($response['body'], fn (string $number) => "\"{$mark}{$number}\""));
        $json = json_encode($part($body), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return ['json' => self::replace("/\"{$mark}([^\"]++)\"/", fn (array $match) => $match[1], $json)];
    }

    /** The provider's own form of a stored turn as JSON text, or null when it has to be built from the common fields. */
    protected static function kept(array $message, string $provider): ?string
    {
        $json = $message['raw']['json'] ?? null;

        return ($message['provider'] ?? null) === $provider && is_string($json) && json_validate($json) ? $json : null;
    }

    /** Stands for JSON text in a request array until encode() puts the text there. */
    protected static function verbatim(string $json): string
    {
        return self::mark().bin2hex($json);
    }

    protected static function encode(array $request): string
    {
        $json = json_encode($request, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return self::replace('/"'.self::mark().'([0-9a-f]++)"/', fn (array $match) => hex2bin($match[1]), $json);
    }

    /** A turn without text and calls says nothing, and providers reject empty messages. */
    protected static function isEmpty(array $message): bool
    {
        return trim($message['text'] ?? '') === '' && ($message['calls'] ?? []) === [];
    }

    /** Random, so that no text of a model or a tool can be taken for a mark. */
    private static function mark(): string
    {
        return self::$mark ??= 'mark'.bin2hex(random_bytes(16)).':';
    }

    /** Passes every number outside strings to $replace. A scan, because a regex hits its limits on long texts. */
    private static function numbers(string $json, \Closure $replace): string
    {
        $result = '';
        $length = strlen($json);

        for ($at = 0; $at < $length; $at += $size) {
            if ($json[$at] === '"') {
                $end = $at + 1;
                while (($end += strcspn($json, '"\\', $end)) < $length && $json[$end] === '\\') {
                    $end += 2;
                }
                $size = $end + 1 - $at;
                $result .= substr($json, $at, $size);
            } elseif ($json[$at] === '-' || ctype_digit($json[$at])) {
                $size = strspn($json, '-+.0123456789eE', $at);
                $result .= $replace(substr($json, $at, $size));
            } else {
                $size = strcspn($json, '"-0123456789', $at);
                $result .= substr($json, $at, $size);
            }
        }

        return $result;
    }

    private static function replace(string $pattern, \Closure $replace, string $text): string
    {
        return preg_replace_callback($pattern, $replace, $text)
            ?? throw new \RuntimeException('Could not process the tool messages: '.preg_last_error_msg());
    }

    private static function fits(string $number): bool
    {
        $value = json_decode($number);

        // A whole number that became a float is above 64 bits, even when its digits look the same
        if (strpbrk($number, '.eE') === false) {
            return is_int($value);
        }

        return is_finite($value) && self::digits($number) === self::digits(json_encode($value));
    }

    /** The significant digits and their exponent, equal for equal numbers: 1.50 and 15e-1 give 15 and -1. */
    private static function digits(string $number): array
    {
        [$mantissa, $exponent] = explode('e', strtolower($number)) + [1 => '0'];
        [$whole, $fraction] = explode('.', ltrim($mantissa, '-')) + [1 => ''];

        $digits = ltrim($whole.$fraction, '0');
        $significant = rtrim($digits, '0');

        return $significant === ''
            ? ['', 0]
            : [$significant, (int) $exponent - strlen($fraction) + strlen($digits) - strlen($significant)];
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
    protected static function turn(string $text, array $calls, mixed $tokensInput, mixed $tokensOutput, string $model, string $provider, array $raw, bool $cutOff): ToolTurn
    {
        return new ToolTurn(trim($text) === '' ? null : $text, $calls, (int) $tokensInput, (int) $tokensOutput, $model, $provider, $raw, $cutOff);
    }

    /**
     * Saying nothing is a valid way to end a turn, unless the provider gives a reason of another
     * kind for it, such as a safety filter.
     *
     * @param  string[]  $normal  reasons with which an answer may be empty
     */
    protected static function refuseBlocked(string $text, array $calls, ?string $stopReason, array $normal, string $label): void
    {
        if (trim($text) === '' && $calls === [] && $stopReason !== null && ! in_array($stopReason, $normal, true)) {
            throw new \RuntimeException("{$label} Error: the model returned no answer ({$stopReason})");
        }
    }

    protected static function unreadable(string $label): \RuntimeException
    {
        return new \RuntimeException("{$label} Error: unreadable response");
    }

    /** Formats without an error flag on a result carry it in the text. */
    protected static function resultText(array $message): string
    {
        return ($message['is_error'] ?? false) ? 'Error: '.$message['text'] : $message['text'];
    }
}
