<?php

namespace App\Services\Sales;

use App\Models\RevenueEvent;

/**
 * A gateway transaction that may be the payment of an order a shop reports
 * itself. Both are one sale, and the entry of the order stands for it.
 */
interface TwinsWithOrders
{
    /** Remember the ledger entry of the order that this money is counted in; null when it is a sale of its own. */
    public function markCountedIn(?RevenueEvent $order): void;
}
