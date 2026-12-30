<?php

namespace App\Services\Stripe;

use App\Models\StripeConnection;
use App\Models\StripeTransaction;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeObject;
use Throwable;

/**
 * Reads the payments of a period from Stripe again: stores what no event brought,
 * as its event would have, and compares what both sides hold per currency.
 *
 * What follows a purchase or a refund is done for recent payments only, so that
 * reading an old period sends nothing to anybody.
 */
class StripeReconciliation
{
    private const PAGE_SIZE = 100;

    /** @var list<array{int, bool}> payments with a refund to announce, and whether it returned what was left */
    private array $refundsToAnnounce = [];

    public function __construct(
        private StripeConnections $connections,
        private StripeEventJournal $journal,
        private StripePayments $payments,
        private StripeHistoryImport $history,
        private StripeSideEffects $sideEffects,
        private RoomForEvents $room
    ) {}

    /**
     * An error ends the run: what was stored stays, the result says that nothing was
     * compared, and the next run takes the rest.
     *
     * @param CarbonInterface $from the first moment of the period
     * @param CarbonInterface|null $to the first moment after it; never later than now
     * @param CarbonInterface|null $completeUntil when to leave payments known by their checkout
     *                                            session only for the next run
     * @return array{from: string, to: string, added: int, differences: bool, currencies: array<string, array<string, int>>}
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when there is no key to ask with, or the connection was disconnected
     * @throws SessionsNotCompleted when the time for them was up
     * @throws LockTimeoutException when the connection stays busy
     */
    public function run(
        StripeConnection $connection,
        CarbonInterface $from,
        ?CarbonInterface $to = null,
        ?CarbonInterface $completeUntil = null
    ): array {
        // Events go on coming: what is paid after this moment is not in the lists
        $to = $to?->lt(now()) ? $to : now();
        $period = ['from' => $from->toISOString(), 'to' => $to->toISOString()];

        try {
            $result = $period + $this->reconcile($connection, $from, $to, $completeUntil);
        } catch (Throwable $e) {
            $this->keep($connection, ['reconcile_result' => $period + [
                // The class only: a message can quote the buyer's address
                'error' => class_basename($e),
                'failed_at' => now()->toISOString(),
            ]]);

            throw $e;
        }
        $this->keep($connection, ['reconcile_result' => $result, 'reconciled_at' => now()]);

        return $result;
    }

    private function reconcile(
        StripeConnection $connection,
        CarbonInterface $from,
        CarbonInterface $to,
        ?CarbonInterface $completeUntil
    ): array {
        // Otherwise the charge of such a payment would be stored as a second one
        if (!$this->history->completeSessions($connection, $completeUntil)) {
            throw StripeConnection::active()->whereKey($connection->id)->exists()
                ? new SessionsNotCompleted("Stripe connection {$connection->id} has payments known by their session only.")
                : $this->disconnected($connection);
        }

        $period = ['created' => ['gte' => $from->getTimestamp(), 'lt' => $to->getTimestamp()]];
        $this->refundsToAnnounce = [];
        $this->room->startWork();

        try {
            [$added, $atStripe] = $this->readCharges($connection, $period);
            $added += $this->readSessions($connection, $period);
        } finally {
            // Stored already, so no later run would see that they are new
            $this->announceRefunds();
        }

        return ['added' => $added] + $this->compare($atStripe, $this->sumsHere($connection, $from, $to));
    }

    /** @return array{int, array<string, array{paid: int, refunded: int}>} new payments, and the sums per currency */
    private function readCharges(StripeConnection $connection, array $period): array
    {
        $added = 0;
        $sums = [];
        $charges = $this->connections->client($connection)->charges
            ->all($period + ['limit' => self::PAGE_SIZE])
            ->autoPagingIterator();

        foreach ($charges as $charge) {
            $payment = $this->locked(
                $connection,
                fn (StripeConnection $connection) => $this->recordCharge($connection, $charge)
            );
            // Not a payment, or one that another connection has already
            if (!$payment) {
                continue;
            }

            $added += (int) $payment->wasRecentlyCreated;
            $currency = strtoupper($charge->currency);
            $sums[$currency] ??= ['paid' => 0, 'refunded' => 0];
            $sums[$currency]['paid'] += (int) $charge->amount_captured;
            $sums[$currency]['refunded'] += (int) $charge->amount_refunded;
        }

        return [$added, $sums];
    }

    private function recordCharge(StripeConnection $connection, StripeObject $charge): ?StripeTransaction
    {
        $payment = $this->payments->recordCharge($connection, $charge);

        if ($payment?->wasChanged('amount_refunded') && $this->isRecent($payment, $charge)) {
            $inFull = $payment->wasChanged('status') && $payment->isRefunded();
            if ($payment->stripe_session_id === null) {
                // Its checkout may be read after the charges, and a purchase is announced before its refund
                $this->refundsToAnnounce[] = [$payment->id, $inFull];
            } else {
                $this->sideEffects->afterRefund($payment, $inFull);
            }
        }

        return $payment;
    }

    /** @return int new payments */
    private function readSessions(StripeConnection $connection, array $period): int
    {
        $added = 0;
        $sessions = $this->connections->client($connection)->checkout->sessions
            ->all($period + ['status' => 'complete', 'limit' => self::PAGE_SIZE])
            ->autoPagingIterator();

        foreach ($sessions as $session) {
            $payment = $this->locked($connection, function (StripeConnection $connection) use ($session) {
                $payment = $this->payments->recordCheckoutSession($connection, $session, fromList: true);
                if ($payment?->firstSeenSession && $this->isRecent($payment, $session)) {
                    $this->sideEffects->afterPurchase($payment, $session);
                }

                return $payment;
            });
            $added += (int) $payment?->wasRecentlyCreated;
        }

        return $added;
    }

    private function announceRefunds(): void
    {
        foreach ($this->refundsToAnnounce as [$id, $inFull]) {
            if ($payment = StripeTransaction::find($id)) {
                $this->sideEffects->afterRefund($payment, $inFull);
            }
        }
        $this->refundsToAnnounce = [];
    }

    /**
     * An old payment can be stored as one that was reported in time, and only its
     * checkout or refund was missed: that is too late to announce as well.
     */
    private function isRecent(StripeTransaction $payment, StripeObject $source): bool
    {
        return !$payment->from_history && !$this->payments->isPast(Carbon::createFromTimestamp($source->created));
    }

    /** @return array<string, array{paid: int, refunded: int}> by currency */
    private function sumsHere(StripeConnection $connection, CarbonInterface $from, CarbonInterface $to): array
    {
        // Stored in the time zone of the application, and a query does not convert
        $local = fn (CarbonInterface $time) => Carbon::createFromTimestamp($time->getTimestamp())
            ->setTimezone(config('app.timezone'));

        return StripeTransaction::where('stripe_connection_id', $connection->id)
            ->where('paid_at', '>=', $local($from))
            ->where('paid_at', '<', $local($to))
            ->groupByRaw('UPPER(currency)')
            ->selectRaw('UPPER(currency) AS code, SUM(amount) AS paid, SUM(amount_refunded) AS refunded')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [
                $row->code => ['paid' => (int) $row->paid, 'refunded' => (int) $row->refunded],
            ])
            ->all();
    }

    /**
     * @param array<string, array{paid: int, refunded: int}> $atStripe
     * @param array<string, array{paid: int, refunded: int}> $here
     */
    private function compare(array $atStripe, array $here): array
    {
        $none = ['paid' => 0, 'refunded' => 0];
        $differences = false;
        $currencies = [];

        foreach (array_keys($atStripe + $here) as $currency) {
            $stripe = $atStripe[$currency] ?? $none;
            $netsendo = $here[$currency] ?? $none;
            $differences = $differences || $stripe !== $netsendo;
            $currencies[$currency] = [
                'stripe_paid' => $stripe['paid'],
                'netsendo_paid' => $netsendo['paid'],
                'stripe_refunded' => $stripe['refunded'],
                'netsendo_refunded' => $netsendo['refunded'],
            ];
        }
        ksort($currencies);

        return ['differences' => $differences, 'currencies' => $currencies];
    }

    /**
     * @template T
     *
     * @param Closure(StripeConnection): T $work gets the connection as it is now
     * @return T
     */
    private function locked(StripeConnection $connection, Closure $work): mixed
    {
        $this->room->leaveGap();

        return $this->journal->locked($connection, fn () => $work(
            StripeConnection::active()->find($connection->id) ?? throw $this->disconnected($connection)
        ));
    }

    private function disconnected(StripeConnection $connection): StripeConnectionUnusable
    {
        return new StripeConnectionUnusable("Stripe connection {$connection->id} was disconnected during the run.");
    }

    /** Past the model: to the settings page a newer "updated_at" means that the keys changed. */
    private function keep(StripeConnection $connection, array $values): void
    {
        $connection->forceFill($values);
        StripeConnection::whereKey($connection->id)
            ->toBase()
            ->update(array_intersect_key($connection->getAttributes(), $values));
        $connection->syncOriginalAttributes(array_keys($values));
    }
}
