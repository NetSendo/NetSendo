<?php

namespace App\Services\AI\ChatGptPlan;

use App\Models\AiIntegration;

/** OpenAI did not do what was asked, for a reason other than the sign-in or the usage limit. */
final class PlanRefused extends PlanException
{
    /** Reasons that say the plan cannot answer anything for now (see PlanState) */
    private const RESTING = [AiIntegration::PLAN_NOT_INCLUDED, AiIntegration::PLAN_BLOCKED];

    /**
     * @param  'throttled'|'temporary'|'not_included'|'blocked'|'incomplete'|'refused'|'switched_off'  $reason
     * @param  int  $status  the HTTP status, 0 when there was no answer
     * @param  ?string  $detail  OpenAI's own sentence, already cleaned of anything secret
     */
    public function __construct(
        public readonly string $reason,
        int $status = 0,
        private readonly ?string $detail = null,
    ) {
        parent::__construct($status);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function rests(): bool
    {
        return in_array($this->reason, self::RESTING, true);
    }

    protected function sentence(?string $language, ?string $timezone): string
    {
        // 200: the answer itself said that it failed, so the code would only confuse
        $sentence = $this->reason === 'refused' && ! in_array($this->status, [0, 200], true)
            ? __('ai.chatgpt_plan.errors.refused_code', ['code' => $this->status], $language)
            : __("ai.chatgpt_plan.errors.{$this->reason}", [], $language);

        return filled($this->detail) ? "{$sentence} {$this->detail}" : $sentence;
    }
}
