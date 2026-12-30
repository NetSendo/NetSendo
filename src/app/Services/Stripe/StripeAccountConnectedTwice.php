<?php

namespace App\Services\Stripe;

use RuntimeException;

/**
 * The key of a connection opens a Stripe account that another active connection
 * of this installation has already.
 */
class StripeAccountConnectedTwice extends RuntimeException
{
}
