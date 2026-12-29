<?php

namespace App\Services\AI\ChatGptPlan;

use Carbon\CarbonInterface;

/** The usage limit of the plan is used up, until the given time when it is known. */
final class PlanLimitReached extends PlanException
{
    public function __construct(public readonly ?CarbonInterface $until = null)
    {
        parent::__construct($until === null
            ? __('ai.chatgpt_plan.errors.limit')
            : __('ai.chatgpt_plan.errors.limit_until', [
                'time' => $until->copy()
                    ->setTimezone(auth()->user()?->timezone ?? config('app.timezone'))
                    ->format('Y-m-d H:i T'),
            ]));
    }
}
