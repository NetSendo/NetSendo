<?php

namespace App\Services\AI\ChatGptPlan;

use Carbon\CarbonInterface;

/** The usage limit of the plan is used up, until the given time when it is known. */
final class PlanLimitReached extends PlanException
{
    public function __construct(public readonly ?CarbonInterface $until = null, int $status = 0)
    {
        parent::__construct($status);
    }

    public function reason(): string
    {
        return 'limit';
    }

    public function rests(): bool
    {
        return true;
    }

    protected function sentence(?string $language, ?string $timezone): string
    {
        return $this->until === null
            ? __('ai.chatgpt_plan.errors.limit', [], $language)
            : __('ai.chatgpt_plan.errors.limit_until', [
                'time' => $this->until->copy()->setTimezone($timezone ?? config('app.timezone'))->format('Y-m-d H:i T'),
            ], $language);
    }
}
