<?php

namespace App\Services\Brain\Operator;

/** Names under which tools are offered to the model, in the form every provider accepts. */
final class ToolNamer
{
    private const MAX = 64;

    /**
     * `<prefix>_<tool name>` in a-z, 0-9 and `_`. A name that is too long or already taken ends in a
     * piece of the hash of the full one. The prefix starts with a letter and is safe as it is.
     *
     * @param  string[]  $taken
     */
    public static function name(string $prefix, string $toolName, array $taken): string
    {
        $name = $prefix.'_'.preg_replace('/[^a-z0-9_]/u', '_', mb_strtolower($toolName));

        if (strlen($name) <= self::MAX && ! in_array($name, $taken, true)) {
            return $name;
        }

        // A server may offer a tool that is itself named like the ending, so go on until it is free
        for ($try = 0; ; $try++) {
            $ending = '_'.substr(sha1($toolName.($try ?: '')), 0, 6);
            $candidate = substr($name, 0, self::MAX - strlen($ending)).$ending;

            if (! in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }
    }
}
