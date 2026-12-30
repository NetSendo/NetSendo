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
use Illuminate\Support\Sleep;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeObject;

/**
 * Reads what a Stripe account sold in the 12 months before it was connected:
 * its payments with their refunds and disputes, then its subscriptions. Nothing
 * but the records comes of it: no purchase actions and no new contacts. A refund
 * whose event is still on its way is announced when that comes.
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

    /** Work goes on for less than a second before the events of the connection get their turn. */
    private const MILLISECONDS_OF_WORK = 700;

    /** Longer than what a waiting event leaves between two tries for the lock. */
    private const MILLISECONDS_OF_GAP = 300;

    private const CHARGES = 'charges';

    private const SUBSCRIPTIONS = 'subscriptions';

    private const RENEWALS = 'renewals';

    private int $pagesLeft;

    private CarbonInterface $stopAt;

    private CarbonInterface $gapAt;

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
        $this->startWork();

        $finished = match ($this->stepOf($connection->history_cursor)) {
            self::CHARGES => $this->completeSessions($connection, $this->stopAt)
                && $this->readCharges($connection)
                && $this->readSubscriptions($connection)
                && $this->completeRenewals($connection),
            self::SUBSCRIPTIONS => $this->readSubscriptions($connection) && $this->completeRenewals($connection),
            self::RENEWALS => $this->completeRenewals($connection),
        };

        if (!$finished) {
            return false;
        }

        $this->keep($connection, [
            'history_state' => StripeConnection::HISTORY_DONE,
            'history_done_at' => now(),
            'history_cursor' => null,
        ]);

        // Not so when the connection was made anew at the very end
        return StripeConnection::whereKey($connection->id)->value('history_state') === StripeConnection::HISTORY_DONE;
    }

    /**
     * Ask Stripe about the payments of which only the checkout session is known.
     * To be done before old charges are recorded: they find their payment by what
     * the session names.
     *
     * Every payment is asked about once, so the step can be repeated at no cost
     * and goes on where it stopped. Takes the lock of the connection by itself.
     *
     * @param CarbonInterface|null $stopAt when to leave the rest for the next time
     * @return bool whether none is left; false also when the connection was disconnected in the meantime
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when there is no key to ask with
     * @throws LockTimeoutException when the connection stays busy
     */
    public function completeSessions(StripeConnection $connection, ?CarbonInterface $stopAt = null): bool
    {
        $this->startWork();
        $payments = $this->payments->knownBySessionOnly($connection)->lazyById(self::PAGE_SIZE);

        foreach ($payments as $payment) {
            if ($stopAt && now()->gte($stopAt)) {
                return false;
            }

            $session = $this->payments->sessionOf($connection, $payment->stripe_session_id);
            $done = $this->locked(
                $connection,
                fn (StripeConnection $connection) => $this->payments->completeFromSession($connection, $payment, $session)
            );
            if (!$done) {
                return false;
            }
        }

        return true;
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
                    // One made while the import runs is reported by its event as well
                    $isPast = $charge->created < $this->startOf($connection)->getTimestamp();
                    if (!$this->payments->recordCharge($connection, $charge, fromHistory: $isPast, announced: false)) {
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
     * payment of its subscription, which says what led to it, and what was bought when
     * the renewal does not say so itself.
     */
    private function completeRenewals(StripeConnection $connection): bool
    {
        return $this->walk(
            $connection,
            self::RENEWALS,
            function (?string $after) use ($connection) {
                $renewals = StripeTransaction::where('stripe_connection_id', $connection->id)
                    ->where('payment_kind', RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL)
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

    /** The payment and its entry change together or not at all. */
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
        $isFirst = true;

        return $this->walk($connection, $step, function (?string $after) use ($ask, &$isFirst) {
            try {
                $list = $ask(['limit' => self::PAGE_SIZE] + ($after === null ? [] : ['starting_after' => $after]));
            } catch (InvalidRequestException $e) {
                // What an earlier run ended with may be gone at Stripe: from the start then
                if (!$isFirst || $after === null || $e->getHttpStatus() !== 400) {
                    throw $e;
                }
                $list = $ask(['limit' => self::PAGE_SIZE]);
            }
            $isFirst = false;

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
                if (!$this->locked($connection, $work, ofImport: true)) {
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

    /**
     * @param bool $ofImport whether the work belongs to the import the connection was read with
     * @return bool false when nothing was done: the connection is gone or disconnected, or its import
     *              was finished or begun anew by someone else
     */
    private function locked(StripeConnection $connection, Closure $work, bool $ofImport = false): bool
    {
        $this->leaveGap();

        return $this->journal->locked($connection, function () use ($connection, $work, $ofImport) {
            // As it is now: it may have been handed over or disconnected since the page was read
            $current = StripeConnection::active()->find($connection->id);
            if (!$current || ($ofImport && !$this->isSameImport($connection, $current))) {
                return false;
            }
            $work($current);

            return true;
        });
    }

    private function isSameImport(StripeConnection $connection, StripeConnection $current): bool
    {
        return $current->history_state !== StripeConnection::HISTORY_DONE
            && $current->getRawOriginal('history_from') === $connection->getRawOriginal('history_from');
    }

    /** Stay away from the lock for a moment, so that an event waiting for it gets it. */
    private function leaveGap(): void
    {
        if (now()->gte($this->gapAt)) {
            Sleep::for(self::MILLISECONDS_OF_GAP)->milliseconds();
            $this->startWork();
        }
    }

    private function startWork(): void
    {
        $this->gapAt = now()->addMilliseconds(self::MILLISECONDS_OF_WORK);
    }

    /** When the import of the connection was started. */
    private function startOf(StripeConnection $connection): CarbonInterface
    {
        return $connection->history_from->addMonths(self::MONTHS);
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
        // Only while it is the same import: it may have been finished by another run or begun anew
        StripeConnection::whereKey($connection->id)
            ->historyUnfinished()
            ->where('history_from', $connection->getRawOriginal('history_from'))
            ->toBase()
            ->update($values);
        $connection->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }
}
