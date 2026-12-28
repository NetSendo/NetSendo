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
        $catchUp = $this->option('all') || !Setting::where('key', self::CATCHUP_SETTING)->exists();
        $since = $catchUp ? null : now()->subDays(max(1, (int) $this->option('days')));

        ['created' => $created, 'failed' => $failed] = $ledger->syncRecent($since);
        $attached = $ledger->attachLateBuyers();
        // Only sales left without credit earlier: a new one is credited as it is booked
        $credited = $attribution->attributePending();

        // Last: an exception above leaves no marker, so the next run starts over
        if ($catchUp) {
            Setting::updateOrCreate(['key' => self::CATCHUP_SETTING], ['value' => now()->toIso8601String()]);
        }

        $this->info(
            "Sales ledger: {$created} entries added, {$attached} given a buyer, "
            . "{$credited} sales left over from earlier credited to an e-mail."
            . ($failed > 0 ? " {$failed} could not be recorded, see the application log." : '')
        );

        return self::SUCCESS;
    }
}
