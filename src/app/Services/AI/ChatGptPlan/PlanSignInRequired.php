<?php

namespace App\Services\AI\ChatGptPlan;

/** The sign-in is gone: somebody has to sign in to ChatGPT with a code again. */
final class PlanSignInRequired extends PlanException
{
    public function __construct()
    {
        parent::__construct(__('ai.chatgpt_plan.errors.sign_in_again'));
    }
}
