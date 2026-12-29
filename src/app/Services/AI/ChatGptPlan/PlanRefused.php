<?php

namespace App\Services\AI\ChatGptPlan;

/** OpenAI did not do what was asked, for a reason other than the sign-in or the usage limit. */
final class PlanRefused extends PlanException
{
    /**
     * @param  'throttled'|'temporary'|'not_included'|'blocked'|'incomplete'|'refused'  $reason
     * @param  int  $status  the HTTP status, 0 when there was no answer
     * @param  ?string  $detail  OpenAI's own sentence, already cleaned of anything secret
     */
    public function __construct(
        public readonly string $reason,
        public readonly int $status = 0,
        ?string $detail = null,
    ) {
        $message = match ($reason) {
            'throttled' => __('ai.chatgpt_plan.errors.throttled'),
            'temporary' => __('ai.chatgpt_plan.errors.temporary'),
            'not_included' => __('ai.chatgpt_plan.errors.not_included'),
            'blocked' => __('ai.chatgpt_plan.errors.blocked'),
            'incomplete' => __('ai.chatgpt_plan.errors.incomplete'),
            default => __('ai.chatgpt_plan.errors.refused'),
        };

        parent::__construct(filled($detail) ? "{$message} {$detail}" : $message);
    }
}
