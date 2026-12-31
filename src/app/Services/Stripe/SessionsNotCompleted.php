<?php

namespace App\Services\Stripe;

/**
 * Some payments are still known by their checkout session only, so a charge might
 * not find its payment. The next run goes on with them.
 */
class SessionsNotCompleted extends \RuntimeException
{
}
