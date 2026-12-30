<?php

namespace App\Services\Stripe;

use App\Models\RevenueEvent;
use App\Models\StripeConnection;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Services\Sales\SalesLedger;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeObject;

/**
 * Reads what a Stripe account sold in the 12 months before it was connected:
 * its payments with their refunds and disputes, then its subscriptions. Nothing
 * but the records comes of it: no purchase actions and no new contacts.
 *
 * A large account takes many runs. The cursor of the connection says where the
 * next one goes on: the last charge, then the last subscription, then the last
 * renewal (by its own ID here) that was done.
 */
class StripeHistoryImport
{
    private const MONTHS = 12;

    private const PAGE_SIZE = 100;

    /** Together with the last payment begun, a run has to end before the queue gives its job to another worker. */
    private const SECONDS_PER_RUN = 45;

    private const CHARGES = 'charges';

    private const SUBSCRIPTIONS = 'subscriptions';

    private const RENEWALS = 'renewals';

    private int $pagesLeft;

    private CarbonInterface $stopAt;

    public function __construct(
        private StripeConnections $connections,
        private StripeEventJournal $journal,
        private StripePayments $payments,
        private StripeDisputes $disputes,
        private StripeSubscriptions $subscriptions,
        private SalesLedger $ledger
    ) {}

    /**
     * Read on from where the last run ended. An error ends the run: what was
     * recorded stays, and the next run starts at the page that was not finished.
     *
     * @return bool whether the import is finished; it is not either when the
     *              connection was disconnected in the meantime
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when there is no key to ask with
     * @throws LockTimeoutException when the connection stays busy
     */
    public function run(StripeConnection $connection, int $maxPages = 10): bool
    {
        if ($connection->history_state === StripeConnection::HISTORY_DONE) {
            return true;
        }

        $this->keep($connection, [
            'history_state' => StripeConnection::HISTORY_RUNNING,
            'history_from' => $connection->history_from ?? now()->subMonths(self::MONTHS),
            'history_error' => null,
        ]);
        $this->pagesLeft = $maxPages;
        $this->stopAt = now()->addSeconds(self::SECONDS_PER_RUN);

        $finished = match ($this->stepOf($connection->history_cursor)) {
            self::CHARGES => $this->readCharges($connection)
                && $this->readSubscriptions($connection)
                && $this->completeRenewals($connection),
            self::SUBSCRIPTIONS => $this->readSubscriptions($connection) && $this->completeRenewals($connection),
            self::RENEWALS => $this->completeRenewals($connection),
        };

        if ($finished) {
            $this->keep($connection, [
                'history_state' => StripeConnection::HISTORY_DONE,
                'history_done_at' => now(),
                'history_cursor' => null,
            ]);
        }

        return $finished;
    }

    private function readCharges(StripeConnection $connection): bool
    {
        return $this->readList(
            $connection,
            self::CHARGES,
            fn (array $page) => $this->connections->client($connection)->charges->all([
                'created' => ['gte' => $connection->history_from->getTimestamp()],
                'expand' => ['data.customer', 'data.refunds'],
            ] + $page),
            function (StripeObject $charge) use ($connection) {
                // Asked before anything is written, so that a payment is stored with its disputes or not at all
                $disputes = ($charge->disputed ?? false) === true
                    ? $this->connections->client($connection)->disputes->all(['charge' => $charge->id])->data
                    : [];

                return function (StripeConnection $connection) use ($charge, $disputes) {
                    if (!$this->payments->recordCharge($connection, $charge, fromHistory: true)) {
                        return;
                    }
                    foreach ($disputes as $dispute) {
                        $this->disputes->record($connection, $dispute, $dispute->created ?? $charge->created, fromHistory: true);
                    }
                };
            }
        );
    }

    private function readSubscriptions(StripeConnection $connection): bool
    {
        $askedAt = null;

        return $this->readList(
            $connection,
            self::SUBSCRIPTIONS,
            function (array $page) use ($connection, &$askedAt) {
                // What Stripe reports after this moment is newer than the list
                $askedAt = now();

                return $this->connections->client($connection)->subscriptions->all([
                    'status' => 'all',
                    'expand' => ['data.customer'],
                ] + $page);
            },
            function (StripeObject $subscription) use (&$askedAt) {
                return fn (StripeConnection $connection) => $this->subscriptions
                    ->record($connection, $subscription, $askedAt, fromHistory: true);
            }
        );
    }

    /**
     * Stripe lists the newest payments first, so a renewal is stored before the first
     * payment of its subscription, which says what was bought and what led to it.
     */
    private function completeRenewals(StripeConnection $connection): bool
    {
        return $this->walk(
            $connection,
            self::RENEWALS,
            function (?string $after) use ($connection) {
                $renewals = StripeTransaction::where('stripe_connection_id', $connection->id)
                    ->where('payment_kind', RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL)
                    ->whereNull('stripe_product_id')
                    ->whereNotNull('stripe_subscription_id')
                    ->when($after !== null, fn ($query) => $query->where('id', '>', (int) $after))
                    ->orderBy('id')
                    ->limit(self::PAGE_SIZE)
                    ->get();

                return [$renewals, $renewals->count() === self::PAGE_SIZE];
            },
            fn (StripeTransaction $renewal) => fn (StripeConnection $connection) => $this->completeRenewal($connection, $renewal)
        );
    }

    /** The payment and its entry change together: a renewal with a product is not looked at again. */
    private function completeRenewal(StripeConnection $connection, StripeTransaction $renewal): void
    {
        $accountOwnerId = User::accountUserIdsOf($connection->user_id)[0];

        DB::transaction(function () use ($renewal, $accountOwnerId) {
            $this->ledger->lockAccount($accountOwnerId);
            $renewal = StripeTransaction::whereKey($renewal->id)->lockForUpdate()->first();
            if (!$renewal) {
                return;
            }

            $this->payments->inheritFromFirstPayment($renewal);
            $this->ledger->correctSale($renewal);
        }, 3);
    }

    /**
     * @param Closure(array): \Stripe\Collection $ask gets where the page starts and how long it is
     * @param Closure(StripeObject): Closure $prepare
     */
    private function readList(StripeConnection $connection, string $step, Closure $ask, Closure $prepare): bool
    {
        return $this->walk($connection, $step, function (?string $after) use ($ask) {
            $list = $ask(['limit' => self::PAGE_SIZE] + ($after === null ? [] : ['starting_after' => $after]));

            return [$list->data, $list->has_more];
        }, $prepare);
    }

    /**
     * Take the items of one step page by page, each under its own lock of the
     * connection. A run that begins has its time and reads at least one page, so
     * every run gets further.
     *
     * @param Closure(?string): array{iterable, bool} $page the items after an ID, and whether there are more
     * @param Closure(mixed): Closure $prepare asks what else is needed about an item, and returns the
     *                                         work to do with it under the lock
     * @return bool whether the step is finished
     */
    private function walk(StripeConnection $connection, string $step, Closure $page, Closure $prepare): bool
    {
        $after = $this->stepOf($connection->history_cursor) === $step ? $connection->history_cursor : null;

        do {
            if ($this->isTimeUp()) {
                return false;
            }
            [$items, $more] = $page($after);

            foreach ($items as $item) {
                if ($this->isTimeUp()) {
                    $this->keepCursor($connection, $after);

                    return false;
                }

                $work = $prepare($item);
                if (!$this->locked($connection, $work)) {
                    return false;
                }
                $after = (string) $item->id;
            }

            $this->keepCursor($connection, $after);
            if (!$more) {
                return true;
            }
        } while (--$this->pagesLeft > 0);

        return false;
    }

    /** @return bool false when the connection is gone or disconnected, and nothing was done */
    private function locked(StripeConnection $connection, Closure $work): bool
    {
        return $this->journal->locked($connection, function () use ($connection, $work) {
            // As it is now: it may have been handed over or disconnected since the page was read
            $current = StripeConnection::active()->find($connection->id);
            if ($current) {
                $work($current);
            }

            return $current !== null;
        });
    }

    private function isTimeUp(): bool
    {
        return now()->gte($this->stopAt);
    }

    private function stepOf(?string $cursor): string
    {
        return match (true) {
            str_starts_with((string) $cursor, 'sub_') => self::SUBSCRIPTIONS,
            ctype_digit((string) $cursor) => self::RENEWALS,
            default => self::CHARGES,
        };
    }

    private function keepCursor(StripeConnection $connection, ?string $cursor): void
    {
        if ($cursor !== null && $cursor !== $connection->history_cursor) {
            $this->keep($connection, ['history_cursor' => $cursor]);
        }
    }

    /** Past the model: to the settings page a newer "updated_at" means that the keys changed. */
    private function keep(StripeConnection $connection, array $values): void
    {
        StripeConnection::whereKey($connection->id)->toBase()->update($values);
        $connection->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }
}
