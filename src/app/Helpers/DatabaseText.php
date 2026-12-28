<?php

namespace App\Helpers;

/**
 * Prepares text that came from outside (an HTTP answer, a request header) for
 * a utf8mb4 column.
 *
 * MySQL refuses the whole row when a text holds bytes that are not UTF-8
 * (error 1366). substr() makes such text out of a correct one: it counts bytes,
 * so it can cut a letter such as "ą" in half. SQLite accepts both, so the test
 * suite alone does not show the difference.
 */
class DatabaseText
{
    /**
     * At most $characters characters of the text, always valid UTF-8. Bytes
     * that are not UTF-8 become "?"; the rest stays readable.
     */
    public static function fit(?string $text, int $characters): ?string
    {
        return $text === null ? null : mb_substr(mb_scrub($text, 'UTF-8'), 0, $characters, 'UTF-8');
    }
}
