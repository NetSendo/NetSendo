<?php

namespace App\Console\Commands;

use App\Models\SalesReactionItem;
use App\Models\StripeEvent;
use Illuminate\Console\Command;

/**
 * Removes what was read from Stripe and is no longer kept: events of the journal
 * after 90 days, items to react to after 12 months. Payments and the sales ledger stay.
 */
class PruneStripeDataCommand extends Command
{
    private const EVENT_DAYS = 90;

    private const REACTION_MONTHS = 12;

    protected $signature = 'stripe:prune';

    protected $description = 'Delete Stripe events older than 90 days and reaction items older than 12 months';

    public function handle(): int
    {
        $events = StripeEvent::where('occurred_at', '<', now()->subDays(self::EVENT_DAYS))->delete();

        $this->info("Stripe events deleted: {$events}.");

        $items = SalesReactionItem::where('occurred_at', '<', now()->subMonths(self::REACTION_MONTHS))->delete();

        $this->info("Reaction items deleted: {$items}.");

        return self::SUCCESS;
    }
}
