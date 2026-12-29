<?php

namespace App\Services\Brain\Operator;

use App\Services\AI\ChatGptPlan\PlanException;
use RuntimeException;

/**
 * A task that may not start, or a decision that cannot be taken. The reason is a code: one of
 * OperatorAvailability, daily_limit, no_model, not_owner or
 * already_decided. The refusal of a ChatGPT plan that is the cause of no_model comes with it.
 */
class OperatorRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, ?PlanException $plan = null)
    {
        parent::__construct("Brain operator refused: {$reason}", previous: $plan);
    }
}
