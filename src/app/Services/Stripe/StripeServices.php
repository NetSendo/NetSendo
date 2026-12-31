<?php

namespace App\Services\Stripe;

use App\Models\StripeConnection;
use App\Services\StripeService;

/**
 * Builds the Stripe service of one connection.
 */
class StripeServices
{
    /**
     * The service asks for the key when it first needs Stripe, so this works for
     * any connection.
     */
    public function for(StripeConnection $connection): StripeService
    {
        return new StripeService($connection);
    }
}
