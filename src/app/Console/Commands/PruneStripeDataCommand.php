<?php

namespace App\Console\Commands;

use App\Models\StripeEvent;
use Illuminate\Console\Command;

/**
 * Removes what was read from Stripe and is no longer kept: events of the journal
 * after 90 days. Payments and the sales ledger stay.
 */
class PruneStripeDataCommand extends Command
{
    private const EVENT_DAYS = 90;

    protected $signature = 'stripe:prune';

    protected $description = 'Delete Stripe events older than 90 days';

    public function handle(): int
    {
        $events = StripeEvent::where('occurred_at', '<', now()->subDays(self::EVENT_DAYS))->delete();

        $this->info("Stripe events deleted: {$events}.");

        return self::SUCCESS;
    }
}
