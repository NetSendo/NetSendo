<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\Sales\SaleAttribution;
use App\Services\Sales\SalesLedger;
use Illuminate\Console\Command;

/**
 * Safety net of the sales ledger: books what no webhook wrote and attaches
 * buyers who became contacts later. The first run reads every transaction.
 */
class SyncSalesLedgerCommand extends Command
{
    /** Set once all old transactions have been read. */
    private const CATCHUP_SETTING = 'sales_ledger_catchup_at';

    protected $signature = 'sales:sync-ledger
                            {--days=3 : How many days back to look for changed transactions}
                            {--all : Read all transactions again}';

    protected $description = 'Bring the sales ledger up to date with the payments';

    public function handle(SalesLedger $ledger, SaleAttribution $attribution): int
    {
        if ($this->option('all') || !Setting::where('key', self::CATCHUP_SETTING)->exists()) {
            // An exception leaves no marker, so the next run starts over
            $created = $ledger->syncRecent();
            Setting::updateOrCreate(['key' => self::CATCHUP_SETTING], ['value' => now()->toIso8601String()]);
        } else {
            $created = $ledger->syncRecent(now()->subDays(max(1, (int) $this->option('days'))));
        }

        $attached = $ledger->attachLateBuyers();
        $attributed = $attribution->attributePending();

        $this->info("Sales ledger: {$created} entries added, {$attached} given a buyer, {$attributed} sales credited to an e-mail.");

        return self::SUCCESS;
    }
}
