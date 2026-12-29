<?php

namespace App\Services\Stripe;

/**
 * No request can be made for a Stripe connection: it is disconnected or has no key.
 */
class StripeConnectionUnusable extends \RuntimeException
{
}
