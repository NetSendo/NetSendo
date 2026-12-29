<?php

namespace App\Services\AI\ChatGptPlan;

use RuntimeException;

/**
 * The ChatGPT plan could not do what was asked. The message is a sentence for the user, in the
 * language of the application, and never holds a token.
 */
abstract class PlanException extends RuntimeException
{
}
