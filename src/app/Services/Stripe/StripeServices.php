<?php

namespace App\Services\Stripe;

use App\Models\StripeConnection;
use App\Services\StripeService;

/**
 * Builds the Stripe service of one connection.
 */
class StripeServices
{
    public function __construct(private StripeConnections $connections)
    {
    }

    /**
     * @throws StripeConnectionUnusable
     */
    public function for(StripeConnection $connection): StripeService
    {
        return new StripeService($connection, $this->connections->client($connection));
    }
}
