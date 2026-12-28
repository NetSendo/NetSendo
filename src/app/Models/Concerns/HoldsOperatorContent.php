<?php

namespace App\Models\Concerns;

use App\Services\Brain\Operator\PersonHashes;

/**
 * A record of the operator with content that can name people. The model lists it in CONTENT:
 * brain:operator-prune and an erasure empty these columns, and person_hashes always follows
 * them. An update by query, without the model, has to set person_hashes itself.
 */
trait HoldsOperatorContent
{
    protected static function bootHoldsOperatorContent(): void
    {
        static::saving(function (self $record) {
            if ($record->isDirty(static::CONTENT)) {
                $record->person_hashes = PersonHashes::in(json_encode(
                    $record->only(static::CONTENT),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
                )) ?: null;
            }
        });
    }

    /** @return array<string, mixed> the columns to write when the content goes */
    public static function withoutContent(): array
    {
        return array_fill_keys([...static::CONTENT, 'person_hashes'], null) + ['content_pruned_at' => now()];
    }
}
