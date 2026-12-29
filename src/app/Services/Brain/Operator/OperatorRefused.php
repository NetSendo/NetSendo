<?php

namespace App\Services\Brain\Operator;

use RuntimeException;

/**
 * A task that may not start, or a decision that cannot be taken. The reason is a code: one of
 * OperatorAvailability, daily_limit, no_model, not_owner or
 * already_decided.
 */
class OperatorRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Brain operator refused: {$reason}");
    }
}
