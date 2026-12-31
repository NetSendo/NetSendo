<?php

namespace App\Console\Commands;

use App\Models\StripeConnection;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripeConnectionUnusable;
use App\Services\Stripe\StripeReconciliation;
use App\Services\Stripe\StripeRequestFailed;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Safety net of the Stripe events: adds the payments and refunds no event brought,
 * and compares the sums per currency with Stripe.
 */
class ReconcileStripeCommand extends Command
{
    protected $signature = 'stripe:reconcile
                            {--connection= : Only the connection with this ID}
                            {--days=3 : How many days back to compare}
                            {--month= : Compare one calendar month (YYYY-MM, UTC) instead}
                            {--without-events : Only connections whose event delivery NetSendo did not set up}';

    protected $description = 'Compare the payments of the last days with Stripe and add the missing ones';

    public function handle(StripeConnections $connections): int
    {
        $period = $this->period();
        if (!$period) {
            return self::INVALID;
        }

        $id = $this->option('connection');
        if ($id !== null && !ctype_digit((string) $id)) {
            $this->error('--connection takes the ID of a connection.');

            return self::FAILURE;
        }
        $chosen = $this->chosen($id);
        if ($id !== null && $chosen->isEmpty()) {
            $this->error("There is no active Stripe connection {$id}.");

            return self::FAILURE;
        }

        $failed = false;
        foreach ($chosen as $connection) {
            if ($id === null && !$this->isUsable($connections, $connection)) {
                continue;
            }

            try {
                $this->report($connection, app(StripeReconciliation::class)->run($connection, ...$period));
            } catch (Throwable $e) {
                $failed = true;
                // Without the message: it can quote what Stripe or the database was given
                $this->error("Stripe connection {$connection->id}: " . StripeRequestFailed::describe($e));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{CarbonImmutable, ?CarbonImmutable}|null null when an option is wrong */
    private function period(): ?array
    {
        $month = $this->option('month');
        if ($month !== null) {
            $from = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)
                ? CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')
                : null;
            if (!$from || $from->isFuture()) {
                $this->error('--month takes a month that has begun, as YYYY-MM.');

                return null;
            }

            return [$from, $from->addMonth()];
        }

        $days = (string) $this->option('days');
        if (!ctype_digit($days) || (int) $days < 1) {
            $this->error('--days takes a whole number from 1.');

            return null;
        }

        return [CarbonImmutable::now()->subDays((int) $days), null];
    }

    /** @return Collection<int, StripeConnection> */
    private function chosen(?string $id): Collection
    {
        return StripeConnection::active()
            ->when($id !== null, fn ($query) => $query->whereKey((int) $id))
            ->when($this->option('without-events'), fn ($query) => $query->whereNull('webhook_endpoint_id'))
            ->orderBy('id')
            ->get();
    }

    private function isUsable(StripeConnections $connections, StripeConnection $connection): bool
    {
        try {
            $connections->client($connection);
        } catch (StripeConnectionUnusable) {
            return false;
        }

        return true;
    }

    private function report(StripeConnection $connection, array $result): void
    {
        $this->info(
            "Stripe connection {$connection->id}: {$result['added']} payments added, "
            . ($result['differences'] ? 'the sums differ.' : 'no differences.')
        );

        if ($this->option('month') !== null) {
            $this->line('In the smallest unit of each currency:');
            $this->table(
                ['Currency', 'Paid (Stripe)', 'Paid (NetSendo)', 'Refunded (Stripe)', 'Refunded (NetSendo)'],
                array_map(
                    fn (string $currency, array $sums) => [$currency, ...array_values($sums)],
                    array_keys($result['currencies']),
                    $result['currencies']
                )
            );
        }
    }
}
