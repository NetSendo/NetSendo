<?php

namespace App\Services\AI\ChatGptPlan;

/** The sign-in is gone: somebody has to sign in to ChatGPT with a code again. */
final class PlanSignInRequired extends PlanException
{
    public function reason(): string
    {
        return 'sign_in';
    }

    public function rests(): bool
    {
        return true;
    }

    protected function sentence(?string $language, ?string $timezone): string
    {
        return __('ai.chatgpt_plan.errors.sign_in_again', [], $language);
    }
}
