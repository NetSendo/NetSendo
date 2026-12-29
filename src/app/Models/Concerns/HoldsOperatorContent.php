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
            if (! $record->isDirty(static::CONTENT)) {
                return;
            }

            $content = array_filter($record->only(static::CONTENT), fn (mixed $value) => $value !== null);
            $record->person_hashes = PersonHashes::in($content) ?: null;

            // Written again after it was emptied, so it has to go again
            if ($content) {
                $record->content_pruned_at = null;
            }

            // The row may have been emptied by a query since this model was loaded. Without their
            // original values both columns are always written, even when they look unchanged
            unset($record->original['person_hashes'], $record->original['content_pruned_at']);
        });
    }

    /** @return array<string, mixed> the columns to write when the content goes */
    public static function withoutContent(): array
    {
        return array_fill_keys([...static::CONTENT, 'person_hashes'], null) + ['content_pruned_at' => now()];
    }
}
