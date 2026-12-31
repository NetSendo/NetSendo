<?php

namespace App\Services\Stripe;

use App\Models\RevenueEvent;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Models\SalesReactionItem;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\ReactionItems;
use App\Services\Sales\SalesLedger;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\RateLimitException;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * Stores the payments of a Stripe connection: one succeeded and captured charge
 * is one transaction and at most one sale in the ledger, whichever event or list
 * it came from and in whatever order.
 *
 * The caller holds the lock of the connection (StripeEventJournal). A method
 * that throws has stored nothing, so the same object can be taken again.
 */
class StripePayments
{
    /** A payment that reaches NetSendo later than this was not reported as it happened. */
    private const HISTORY_AFTER_DAYS = 3;

    /** Older versions of Stripe's API count the part of a charge that was not captured as refunded. */
    private const RELEASE_IS_NO_REFUND_SINCE = '2025-03-31';

    /** Refusals nobody can repair: the question itself is wrong for this payment. */
    private const LASTING_REFUSALS = [400, 404];

    /** One of these is needed to find the payment of a charge. */
    private const NAMED_BY_CHARGE = ['stripe_payment_intent_id', 'stripe_invoice_id', 'stripe_charge_id'];

    /** Set in the metadata of a payment whose checkout session names none of them. */
    private const SESSION_CHECKED = 'session_checked';

    /** The most lines Stripe gives of a session in one answer; the product is looked for among them. */
    private const LINES_ASKED = 100;

    private const NAME_LENGTH = 255;

    private const EMAIL_LENGTH = 255;

    private const DESCRIPTION_LENGTH = 191;

    private ?string $skipReason = null;

    public function __construct(
        private StripeConnections $connections,
        private BuyerMatcher $buyers,
        private SalesLedger $ledger,
        private ReactionItems $reactions
    ) {}

    /**
     * Why the last recorded object is no sale of its own: a StripeEvent::REASON_* value.
     * There is a transaction all the same when the money is counted as a shop order.
     */
    public function lastSkipReason(): ?string
    {
        return $this->skipReason;
    }

    /**
     * Store a charge, or bring its stored payment up to date.
     *
     * @param bool $fromHistory read from the past of the account
     * @param string|null $apiVersion the version of Stripe's API the charge is written in, null for the current one
     * @param bool $announced whether the caller announces a refund first seen here, and with it what was
     *                        still owed; when not, the payment is marked as having one to announce
     * @return StripeTransaction|null null when the charge is not a sale of this connection. A payment
     *                                that another connection of the account has is returned only
     *                                when more of it was returned now, and the caller announces that.
     *                                wasRecentlyCreated says whether it is new, and
     *                                wasChanged('amount_refunded') whether more was returned
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when Stripe has to be asked and there is no key
     */
    public function recordCharge(
        StripeConnection $connection,
        StripeObject $charge,
        bool $fromHistory = false,
        ?string $apiVersion = null,
        bool $announced = true
    ): ?StripeTransaction {
        $this->skipReason = null;

        if (($charge->status ?? null) !== 'succeeded' || ($charge->captured ?? null) !== true) {
            return $this->skip(StripeEvent::REASON_NOT_PAID);
        }
        if ((int) ($charge->amount_captured ?? 0) <= 0) {
            return $this->skip(StripeEvent::REASON_ZERO_AMOUNT);
        }

        // The same Stripe account may be connected twice without being recognised
        if ($this->findElsewhere($connection, 'stripe_charge_id', $charge->id)) {
            $refunded = $announced ? $this->raiseRefundElsewhere($connection, $charge, $apiVersion) : null;

            return $refunded ?? $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $paymentIntentId = $this->id($charge->payment_intent ?? null);
        $invoice = null;
        $found = $this->findOfCharge($connection, $charge);

        if (!$found && $this->findElsewhere($connection, 'stripe_payment_intent_id', $paymentIntentId)) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        if (!$found && $paymentIntentId) {
            // The checkout session of a subscription names its invoice, not the payment
            $invoice = $this->invoiceOf($connection, $paymentIntentId);
            $found = $this->findOfCharge($connection, $charge, $invoice);
        }

        if (!$found && $this->findOfChargeElsewhere($connection, $charge, $invoice)) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $identifiers = [
            'stripe_charge_id' => $charge->id,
            'stripe_payment_intent_id' => $paymentIntentId,
            'stripe_customer_id' => $this->id($charge->customer ?? null),
            'stripe_invoice_id' => $invoice?->invoiceId ?? $this->id($charge->invoice ?? null),
            'stripe_subscription_id' => $invoice?->subscriptionId,
            'paid_at' => Carbon::createFromTimestamp($charge->created ?? time())->setTimezone(config('app.timezone')),
        ];
        $values = $found
            ? null
            : $identifiers + $this->describeCharge($connection, $charge, $invoice, $identifiers['paid_at'], $fromHistory);

        $accountOwnerId = User::accountUserIdsOf($connection->user_id)[0];
        $transaction = DB::transaction(function () use ($connection, $charge, $fromHistory, $apiVersion, $announced, $invoice, $identifiers, $values, $accountOwnerId) {
            $this->ledger->lockAccount($accountOwnerId);

            // Searched again: Stripe may have answered so slowly that the checkout session of
            // the payment was stored in the meantime
            $transaction = $this->findOfCharge($connection, $charge, $invoice, lock: true);
            if (!$transaction && $values === null) {
                throw new RuntimeException('The Stripe transaction of a charge changed while it was read.');
            }
            // Another connection of the account may have stored it, too: it has a lock of its own
            if (!$transaction && $this->findOfChargeElsewhere($connection, $charge, $invoice, lock: true)) {
                return null;
            }
            $transaction ??= StripeTransaction::createOrFirst(['stripe_charge_id' => $charge->id], $values);

            if ($transaction->stripe_connection_id !== $connection->id) {
                return null;
            }

            // Until now the sale was dated by the row
            $learnsWhenPaid = $transaction->paid_at === null;
            foreach ($identifiers as $column => $value) {
                $transaction->$column ??= $value;
            }
            $this->raiseRefund($transaction, $charge, $apiVersion, $fromHistory, $announced);
            $transaction->save();
            $this->ledger->syncTransaction($transaction);
            if ($learnsWhenPaid) {
                $this->ledger->dateSale($transaction);
            }
            if ($transaction->wasRecentlyCreated) {
                $this->resolveFailure($connection, $transaction->stripe_payment_intent_id);
                $this->resolveFailure($connection, $transaction->stripe_invoice_id);
                $this->resolveLeftBehind($connection, $transaction, $transaction->amount, $transaction->currency, $identifiers['paid_at']);
            }

            return $transaction;
        }, 3);

        if (!$transaction) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }
        if ($transaction->counted_in_revenue_event_id !== null) {
            $this->skip(StripeEvent::REASON_SHOP_ORDER);
        }

        $this->logStored($transaction);

        return $transaction;
    }

    /** Whether a payment of that time, first seen now, was not reported as it happened. */
    public function isPast(CarbonInterface $paidAt): bool
    {
        return $paidAt->lt(now()->subDays(self::HISTORY_AFTER_DAYS));
    }

    /**
     * Store a completed checkout of a NetSendo product. The payment may be known
     * already from its charge: the session then names the product and the buyer,
     * also when another connection of the account has the payment.
     *
     * @param bool $fromList read from a list and not reported by an event: a payment first seen
     *                       here is dated at the checkout, and may be one from history
     * @return StripeTransaction|null firstSeenSession is true on the first delivery only; null when
     *                                the session is not a paid order of a product of this connection
     *
     * @throws ApiErrorException when the lines of the session have to be asked for and Stripe cannot be asked now
     * @throws StripeConnectionUnusable when they have to be asked for and there is no key
     */
    public function recordCheckoutSession(
        StripeConnection $connection,
        StripeObject $session,
        bool $fromList = false
    ): ?StripeTransaction {
        $this->skipReason = null;

        if (($session->payment_status ?? null) === 'unpaid') {
            Log::info('Stripe checkout session not paid', ['session_id' => $session->id]);

            return $this->skip(StripeEvent::REASON_NOT_PAID);
        }

        // A connection sells only its own products: the one NetSendo's own checkout names,
        // or the one a sale through Stripe's own link is of
        $productId = $session->metadata['netsendo_product_id'] ?? null;
        $product = $this->ownProduct($connection, $productId) ?? $this->productOfLines($connection, $session);
        if (!$product) {
            // Reported once by its event, but read from a list again and again
            Log::log($fromList ? 'debug' : 'warning', 'Stripe checkout session names no product of the connection', [
                'session_id' => $session->id,
                'product_id' => $productId,
                'connection_id' => $connection->id,
            ]);

            return $this->skip(StripeEvent::REASON_NOT_HANDLED);
        }

        if ($this->findElsewhere($connection, 'stripe_session_id', $session->id)) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $identifiers = $this->identifiersOf($session);
        $email = $this->address($session->customer_details->email ?? null)
            ?? $this->address($session->customer_email ?? null);
        $values = $identifiers + [
            'user_id' => $product->user_id,
            'stripe_connection_id' => $connection->id,
            'stripe_product_id' => $product->id,
            'subscriber_id' => $this->buyers->match($product->user_id, $email),
            'customer_email' => $email,
            'customer_name' => $this->text($session->customer_details->name ?? null, self::NAME_LENGTH),
            'amount' => $session->amount_total ?? 0,
            'currency' => strtoupper($session->currency ?? 'PLN'),
            'status' => 'completed',
            'payment_kind' => ($session->mode ?? null) === 'subscription'
                ? RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST
                : RevenueEvent::PAYMENT_ONE_TIME,
            'metadata' => [
                'payment_status' => $session->payment_status ?? null,
                'mode' => $session->mode ?? null,
                'livemode' => $session->livemode ?? null,
            ],
        ];

        $begunAt = Carbon::createFromTimestamp($session->created ?? time())->setTimezone(config('app.timezone'));
        if ($fromList) {
            $values['from_history'] = $this->isPast($begunAt);
        }

        $accountOwnerId = User::accountUserIdsOf($connection->user_id)[0];
        $transaction = DB::transaction(function () use ($connection, $session, $fromList, $begunAt, $identifiers, $values, $accountOwnerId) {
            $this->ledger->lockAccount($accountOwnerId);
            $transaction = $this->findOfSession($connection, $session->id, $identifiers);
            if (!$transaction && ($elsewhere = $this->findOfSessionElsewhere($connection, $session->id, $identifiers))) {
                if ($elsewhere->stripe_session_id !== null || !$this->isOfSameAccount($connection, $elsewhere)) {
                    return null;
                }
                $transaction = $elsewhere;
            }
            $fromCharge = $transaction && $transaction->stripe_session_id === null;

            if ($fromCharge) {
                $this->attachSession($transaction, $session->id, $identifiers, $values);
                // A payment for a NetSendo product is never the one of a shop order
                if ($transaction->counted_in_revenue_event_id !== null) {
                    $this->ledger->separateFromOrder($transaction);
                }
            }
            $transaction ??= StripeTransaction::createOrFirst(['stripe_session_id' => $session->id], $values);

            if (!$fromCharge && $transaction->stripe_connection_id !== $connection->id) {
                return null;
            }
            if ($fromList && $transaction->wasRecentlyCreated) {
                // Until its charge is known, a payment is dated by its row
                $transaction->forceFill(['created_at' => $begunAt])->save();
            }

            $this->ledger->syncTransaction($transaction);
            if ($fromCharge) {
                $this->ledger->correctSale($transaction);
            }
            $transaction->firstSeenSession = $fromCharge || $transaction->wasRecentlyCreated;
            if ($transaction->firstSeenSession) {
                // The row of the session may come before the one of its charge
                $this->resolveFailure($connection, $transaction->stripe_payment_intent_id);
                $this->resolveFailure($connection, $transaction->stripe_invoice_id);
                $this->resolveLeftBehind(
                    $connection,
                    $transaction,
                    (int) ($session->amount_total ?? 0),
                    $session->currency ?? 'PLN',
                    $begunAt
                );
            }

            return $transaction;
        }, 3);

        if (!$transaction) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $this->logStored($transaction);

        return $transaction;
    }

    /**
     * Take the mark of a refund that is still to be announced, so that only one caller does it.
     *
     * @return bool whether there was one
     */
    public function takeRefundToAnnounce(StripeTransaction $transaction): bool
    {
        $transaction->refresh();
        if (!$transaction->hasRefundToAnnounce()) {
            return false;
        }

        $transaction->keepRefundToAnnounce(null);
        $transaction->save();

        return true;
    }

    /**
     * The payments of a connection with a recent refund still to be announced, however old the
     * payment is. One without a product is left out: its checkout may name it later, and nothing
     * would be announced now.
     */
    public function refundsToAnnounce(StripeConnection $connection): Builder
    {
        return StripeTransaction::where('stripe_connection_id', $connection->id)
            ->where('from_history', false)
            ->whereNotNull('stripe_product_id')
            ->where('metadata->refund_to_announce', true)
            ->where('metadata->refund_to_announce_made_at', '>=', now()->subDays(self::HISTORY_AFTER_DAYS)->toISOString())
            ->orderBy('id');
    }

    /** The payments of a connection of which only the checkout session is known, unless Stripe had no more to say. */
    public function knownBySessionOnly(StripeConnection $connection): Builder
    {
        return StripeTransaction::where('stripe_connection_id', $connection->id)
            ->whereNotNull('stripe_session_id')
            ->whereNull(self::NAMED_BY_CHARGE)
            ->whereNull('metadata->' . self::SESSION_CHECKED);
    }

    /**
     * Fill in what the checkout session says about a payment that is known by it
     * only, so that the charge of the payment finds it. Nothing else of the row
     * changes, and the ledger is not touched.
     *
     * @param StripeObject|null $session null when Stripe does not know it
     */
    public function completeFromSession(StripeConnection $connection, StripeTransaction $payment, ?StripeObject $session): void
    {
        $other = DB::transaction(function () use ($connection, $payment, $session) {
            $payment = $this->knownBySessionOnly($connection)->whereKey($payment->id)->lockForUpdate()->first();
            if (!$payment) {
                return null;
            }

            $identifiers = $session ? $this->identifiersOf($session) : [];
            $other = $this->otherWith($connection, $payment, $identifiers);
            foreach ($other ? [] : $identifiers as $column => $value) {
                $payment->$column ??= $value;
            }
            if ($payment->stripe_payment_intent_id === null && $payment->stripe_invoice_id === null) {
                $payment->metadata = array_merge($payment->metadata ?? [], [self::SESSION_CHECKED => true]);
            }

            // The payment itself did not change
            $payment->timestamps = false;
            $payment->save();

            return $other;
        }, 3);

        if ($other) {
            Log::warning('Stripe payment: the invoice of a checkout belongs to another payment', [
                'transaction_id' => $payment->id,
                'other_transaction_id' => $other->id,
            ]);
        }
    }

    /**
     * Another payment of the connection that has the invoice or the payment intent already.
     *
     * @param array<string, ?string> $identifiers
     */
    private function otherWith(StripeConnection $connection, StripeTransaction $payment, array $identifiers): ?StripeTransaction
    {
        foreach (['stripe_invoice_id', 'stripe_payment_intent_id'] as $column) {
            $other = empty($identifiers[$column]) ? null : StripeTransaction::where('stripe_connection_id', $connection->id)
                ->where($column, $identifiers[$column])
                ->whereKeyNot($payment->id)
                ->orderBy('id')
                ->first();
            if ($other) {
                return $other;
            }
        }

        return null;
    }

    /** @return array<string, ?string> what a checkout session is connected with, by column */
    private function identifiersOf(StripeObject $session): array
    {
        return [
            'stripe_payment_intent_id' => $this->id($session->payment_intent ?? null),
            'stripe_invoice_id' => $this->id($session->invoice ?? null),
            'stripe_subscription_id' => $this->id($session->subscription ?? null),
            'stripe_customer_id' => $this->id($session->customer ?? null),
        ];
    }

    /**
     * Ask Stripe for the invoice a payment belongs to; null when it has none or
     * Stripe refuses to tell.
     *
     * Any state of the payment counts: "paid" may not be set yet when its charge
     * is reported, and a failed payment belongs to its invoice too.
     *
     * @throws ApiErrorException when the same question may be answered later, also by a key
     *                           that gets the permission: without the invoice, the first
     *                           payment of a subscription does not find its checkout session
     * @throws StripeConnectionUnusable
     */
    public function invoiceOf(StripeConnection $connection, string $paymentIntentId): ?InvoiceFacts
    {
        $payments = $this->ask($connection, 'invoice', $paymentIntentId, fn (StripeClient $stripe) => $stripe->invoicePayments->all([
            'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentIntentId],
            'limit' => 1,
            'expand' => ['data.invoice'],
        ]));
        $invoice = $payments?->data[0]->invoice ?? null;

        return $invoice ? InvoiceFacts::from($invoice) : null;
    }

    /**
     * A payment that went through after all needs no reaction.
     *
     * @param string|null $stripeId the payment intent or the invoice that had failed
     */
    private function resolveFailure(StripeConnection $connection, ?string $stripeId): void
    {
        if ($stripeId) {
            $this->reactions->resolve("stripe:{$stripeId}:failed", 'paid', $connection->id);
        }
    }

    /**
     * The buyer may have paid by another attempt than the one that failed or was given up.
     * A failed renewal is closed by its invoice only, and a renewal is not such an attempt:
     * it closes nothing by address and amount.
     */
    private function resolveLeftBehind(
        StripeConnection $connection,
        StripeTransaction $transaction,
        int $amount,
        string $currency,
        Carbon $paidAt
    ): void {
        if (
            $transaction->customer_email === null
            || $transaction->payment_kind === RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL
        ) {
            return;
        }

        foreach ([SalesReactionItem::KIND_CHECKOUT_EXPIRED, SalesReactionItem::KIND_PAYMENT_FAILED] as $kind) {
            $this->reactions->resolveMatching(
                $connection->id,
                $kind,
                $transaction->customer_email,
                $amount,
                'paid',
                $currency,
                $paidAt
            );
        }
    }

    private function skip(string $reason): null
    {
        $this->skipReason = $reason;

        return null;
    }

    /**
     * A payment stored from its charge learns what was bought and by whom. What
     * was paid stays as the charge says.
     *
     * @param array<string, ?string> $identifiers the ones of the session
     * @param array<string, mixed> $values what a transaction of the session would hold
     */
    private function attachSession(StripeTransaction $transaction, string $sessionId, array $identifiers, array $values): void
    {
        foreach ($identifiers as $column => $value) {
            $transaction->$column ??= $value;
        }

        $transaction->fill([
            'stripe_session_id' => $sessionId,
            'user_id' => $values['user_id'],
            'stripe_product_id' => $values['stripe_product_id'],
            'customer_email' => $values['customer_email'] ?? $transaction->customer_email,
            'customer_name' => $values['customer_name'] ?? $transaction->customer_name,
            'metadata' => array_merge($transaction->metadata ?? [], $values['metadata']),
        ]);
        $transaction->subscriber_id = $this->buyers->match($transaction->user_id, $transaction->customer_email);
        if ($values['payment_kind'] === RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST) {
            $transaction->payment_kind = $values['payment_kind'];
        }
        $transaction->save();
    }

    /** What a new transaction says about its charge, apart from the identifiers. */
    private function describeCharge(
        StripeConnection $connection,
        StripeObject $charge,
        ?InvoiceFacts $invoice,
        Carbon $paidAt,
        bool $fromHistory
    ): array {
        $kind = $invoice?->paymentKind() ?? RevenueEvent::PAYMENT_ONE_TIME;
        $product = $this->ownProduct($connection, $charge->metadata['netsendo_product_id'] ?? null)
            ?? $this->ownProduct($connection, $invoice?->metadata['netsendo_product_id'] ?? null)
            ?? $this->productNamedByStripe($connection, $invoice?->productRef);
        $productId = $product?->id;
        $ownerId = $product?->user_id ?? $connection->user_id;

        if (!$product && $kind === RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL) {
            $first = (new StripeTransaction([
                'stripe_connection_id' => $connection->id,
                'stripe_subscription_id' => $invoice->subscriptionId,
            ]))->earlierPaymentOfSubscription();
            $productId = $first?->stripe_product_id;
            $ownerId = $first?->user_id ?? $ownerId;
        }

        [$email, $name] = $this->buyerOf($connection, $charge);

        return [
            'user_id' => $ownerId,
            'stripe_connection_id' => $connection->id,
            'stripe_product_id' => $productId,
            'subscriber_id' => $this->buyers->match($ownerId, $email),
            'customer_email' => $email,
            'customer_name' => $name,
            'amount' => (int) $charge->amount_captured,
            'currency' => strtoupper($charge->currency ?? 'PLN'),
            'status' => 'completed',
            'payment_kind' => $kind,
            'description' => $this->text(
                $invoice ? $invoice->description : ($charge->description ?? null),
                self::DESCRIPTION_LENGTH
            ),
            'from_history' => $fromHistory || $this->isPast($paidAt),
            'metadata' => ['livemode' => $charge->livemode ?? null],
        ];
    }

    /**
     * Stripe gives the sum of all refunds of the charge so far. An older event
     * may come later, so the stored sum only grows.
     */
    private function raiseRefund(
        StripeTransaction $transaction,
        StripeObject $charge,
        ?string $apiVersion,
        bool $fromHistory,
        bool $announced
    ): void {
        $refunded = (int) ($charge->amount_refunded ?? 0);
        if ($apiVersion !== null && substr($apiVersion, 0, 10) < self::RELEASE_IS_NO_REFUND_SINCE) {
            // What was authorised and not captured was never paid, so it was not given back either
            $refunded = max(0, $refunded - ((int) $charge->amount - (int) $charge->amount_captured));
        }

        $refunded = min($refunded, $transaction->amount);
        if ($refunded <= $transaction->amount_refunded) {
            return;
        }

        $transaction->amount_refunded = $refunded;
        if (($charge->refunded ?? null) === true || $refunded === $transaction->amount) {
            $transaction->status = 'refunded';
        }
        $transaction->metadata = array_merge($transaction->metadata ?? [], [
            // Not every charge comes with the list of its refunds
            'refund_id' => $charge->refunds->data[0]->id ?? $transaction->metadata['refund_id'] ?? null,
        ]);
        $madeAt = $this->lastRefundAt($charge) ?? ($fromHistory ? $transaction->paid_at : now());
        $transaction->noteReturn($madeAt, $fromHistory || $this->isPast($madeAt));
        $transaction->keepRefundToAnnounce($announced ? null : $madeAt);
    }

    /**
     * Take a refund into the payment that another connection of the account stored for the
     * charge. The row is locked, not the other connection: its caller may hold that lock.
     *
     * @return StripeTransaction|null null when nothing more was returned, or the payment is another account's
     */
    private function raiseRefundElsewhere(
        StripeConnection $connection,
        StripeObject $charge,
        ?string $apiVersion
    ): ?StripeTransaction {
        $accountOwnerId = User::accountUserIdsOf($connection->user_id)[0];

        $transaction = DB::transaction(function () use ($connection, $charge, $apiVersion, $accountOwnerId) {
            $this->ledger->lockAccount($accountOwnerId);
            $transaction = $this->findElsewhere($connection, 'stripe_charge_id', $charge->id, lock: true);
            if (!$transaction || !$this->isOfSameAccount($connection, $transaction)) {
                return null;
            }

            $this->raiseRefund($transaction, $charge, $apiVersion, fromHistory: false, announced: true);
            if (!$transaction->isDirty('amount_refunded')) {
                return null;
            }
            $transaction->save();
            $this->ledger->syncTransaction($transaction);

            return $transaction;
        }, 3);

        if ($transaction) {
            $this->logStored($transaction);
        }

        return $transaction;
    }

    /** When the newest refund of the charge was made; null when the charge comes without the list of them. */
    private function lastRefundAt(StripeObject $charge): ?CarbonInterface
    {
        $times = [];
        foreach ($charge->refunds->data ?? [] as $refund) {
            // The sum of the charge does not hold the ones that came to nothing
            if (!in_array($refund->status ?? null, ['failed', 'canceled'], true)) {
                $times[] = $refund->created ?? 0;
            }
        }
        $newest = max([0, ...$times]);

        return $newest > 0 ? Carbon::createFromTimestamp($newest) : null;
    }

    /**
     * A renewal without a product is for what the oldest known payment of its
     * subscription was for, and belongs to who sold that.
     */
    public function inheritFromFirstPayment(StripeTransaction $renewal): void
    {
        if (
            $renewal->stripe_product_id !== null
            || $renewal->payment_kind !== RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL
            || !($first = $renewal->earlierPaymentOfSubscription())
        ) {
            return;
        }

        $renewal->stripe_product_id = $first->stripe_product_id;
        if ($renewal->user_id !== $first->user_id) {
            $renewal->user_id = $first->user_id;
            $renewal->subscriber_id = $this->buyers->match($renewal->user_id, $renewal->customer_email);
        }
        $renewal->unsetRelation('product')->save();
    }

    /**
     * The address and the name of who paid. Stripe is asked for the customer
     * only when the charge has no address.
     *
     * @return array{?string, ?string}
     *
     * @throws ApiErrorException when the same question may be answered later, also by a key
     *                           that gets the permission: without the address, a payment
     *                           is not recognised as the money of a shop order
     * @throws StripeConnectionUnusable
     */
    private function buyerOf(StripeConnection $connection, StripeObject $charge): array
    {
        $email = $this->address($charge->billing_details->email ?? null)
            ?? $this->address($charge->receipt_email ?? null);
        $customer = $charge->customer ?? null;

        if (is_string($customer)) {
            $customer = $email === null ? $this->customerOf($connection, $customer) : null;
        }

        return [
            $email ?? $this->address($customer->email ?? null),
            $this->text($charge->billing_details->name ?? null, self::NAME_LENGTH)
                ?? $this->text($customer->name ?? null, self::NAME_LENGTH),
        ];
    }

    /**
     * The customer at Stripe; null when Stripe refuses to tell.
     *
     * @throws ApiErrorException when the same question may be answered later
     * @throws StripeConnectionUnusable
     */
    public function customerOf(StripeConnection $connection, string $customerId): ?StripeObject
    {
        return $this->ask($connection, 'customer', $customerId, fn (StripeClient $stripe) => $stripe->customers->retrieve($customerId));
    }

    /**
     * The charge at Stripe; null when Stripe refuses to tell.
     *
     * @throws ApiErrorException when the same question may be answered later
     * @throws StripeConnectionUnusable
     */
    public function chargeOf(StripeConnection $connection, string $chargeId): ?StripeObject
    {
        return $this->ask($connection, 'charge', $chargeId, fn (StripeClient $stripe) => $stripe->charges->retrieve($chargeId));
    }

    /**
     * The checkout session at Stripe; null when Stripe refuses to tell.
     *
     * @throws ApiErrorException when the same question may be answered later
     * @throws StripeConnectionUnusable
     */
    public function sessionOf(StripeConnection $connection, string $sessionId): ?StripeObject
    {
        return $this->ask($connection, 'session', $sessionId, fn (StripeClient $stripe) => $stripe->checkout->sessions->retrieve($sessionId));
    }

    /** A product NetSendo sells through the connection; one that is archived was still paid for. */
    public function ownProduct(StripeConnection $connection, mixed $id): ?StripeProduct
    {
        // Text from outside: MySQL would read "12abc" as 12
        return ctype_digit((string) $id)
            ? StripeProduct::withTrashed()->where('stripe_connection_id', $connection->id)->find($id)
            : null;
    }

    /**
     * The product of a sale made through Stripe's own link (a Payment Link, a pricing table,
     * a buy button): the first line of the session that names a product the connection has.
     * Such a session carries nothing of NetSendo, and its lines come only when asked for.
     */
    private function productOfLines(StripeConnection $connection, StripeObject $session): ?StripeProduct
    {
        $hasProducts = StripeProduct::withTrashed()
            ->where('stripe_connection_id', $connection->id)
            ->whereNotNull('stripe_product_id')
            ->exists();
        if (!$hasProducts) {
            return null;
        }

        $lines = $session->line_items ?? $this->ask(
            $connection,
            'lines of a session',
            $session->id,
            fn (StripeClient $stripe) => $stripe->checkout->sessions->allLineItems($session->id, ['limit' => self::LINES_ASKED])
        );

        foreach ($lines->data ?? [] as $line) {
            if ($product = $this->productNamedByStripe($connection, $this->id($line->price->product ?? null))) {
                return $product;
            }
        }

        return null;
    }

    public function productNamedByStripe(StripeConnection $connection, ?string $stripeProductId): ?StripeProduct
    {
        return $stripeProductId === null ? null : StripeProduct::withTrashed()
            ->where('stripe_connection_id', $connection->id)
            ->where('stripe_product_id', $stripeProductId)
            ->orderByRaw('deleted_at IS NOT NULL')
            ->orderBy('id')
            ->first();
    }

    /**
     * The stored payment of a charge: its own row, or one of the same payment that has no charge yet.
     */
    private function findOfCharge(
        StripeConnection $connection,
        StripeObject $charge,
        ?InvoiceFacts $invoice = null,
        bool $lock = false
    ): ?StripeTransaction {
        $search = fn (string $column, ?string $stripeId) => $this->find($connection, $column, $stripeId, 'stripe_charge_id', $lock);

        return $this->find($connection, 'stripe_charge_id', $charge->id, lock: $lock)
            ?? $search('stripe_payment_intent_id', $this->id($charge->payment_intent ?? null))
            // Only older versions of Stripe's API name the invoice in the charge
            ?? $search('stripe_invoice_id', $this->id($charge->invoice ?? null))
            ?? $search('stripe_invoice_id', $invoice?->invoiceId);
    }

    /**
     * The stored payment of a checkout session, under lock: its own row, or one of the same payment
     * that has no session yet.
     *
     * @param array<string, ?string> $identifiers the ones of the session
     */
    private function findOfSession(StripeConnection $connection, string $sessionId, array $identifiers): ?StripeTransaction
    {
        $search = fn (string $column) => $this->find($connection, $column, $identifiers[$column], 'stripe_session_id', true);

        return $this->find($connection, 'stripe_session_id', $sessionId, lock: true)
            ?? $search('stripe_payment_intent_id')
            ?? $search('stripe_invoice_id');
    }

    /**
     * A missing ID finds nothing. As a condition it would find any payment without one.
     *
     * @param string|null $without a column that has to be empty: one payment does not
     *                             take the row of another that shares its invoice
     * @param bool $lock for a search before an insert. A plain read would fix what the
     *                   transaction sees on MySQL, and hide a row stored in the meantime
     */
    private function find(
        StripeConnection $connection,
        string $column,
        ?string $stripeId,
        ?string $without = null,
        bool $lock = false
    ): ?StripeTransaction {
        return $stripeId
            ? StripeTransaction::where('stripe_connection_id', $connection->id)
                ->where($column, $stripeId)
                ->when($without, fn ($query) => $query->whereNull($without))
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->orderBy('id')
                ->first()
            : null;
    }

    /**
     * The payment of a charge as another connection stored it: its own row, or one of the same
     * payment. Two payments of one invoice stay two, so its invoice names only a row without a charge.
     */
    private function findOfChargeElsewhere(
        StripeConnection $connection,
        StripeObject $charge,
        ?InvoiceFacts $invoice,
        bool $lock = false
    ): ?StripeTransaction {
        $invoiceId = $invoice?->invoiceId ?? $this->id($charge->invoice ?? null);

        return $this->findElsewhere($connection, 'stripe_charge_id', $charge->id, lock: $lock)
            ?? $this->findElsewhere($connection, 'stripe_payment_intent_id', $this->id($charge->payment_intent ?? null), lock: $lock)
            ?? $this->findElsewhere($connection, 'stripe_invoice_id', $invoiceId, 'stripe_charge_id', $lock);
    }

    /**
     * The payment of a checkout session as another connection stored it, under lock.
     *
     * @param array<string, ?string> $identifiers the ones of the session
     */
    private function findOfSessionElsewhere(StripeConnection $connection, string $sessionId, array $identifiers): ?StripeTransaction
    {
        return $this->findElsewhere($connection, 'stripe_session_id', $sessionId, lock: true)
            ?? $this->findElsewhere($connection, 'stripe_payment_intent_id', $identifiers['stripe_payment_intent_id'], lock: true)
            ?? $this->findElsewhere($connection, 'stripe_invoice_id', $identifiers['stripe_invoice_id'], lock: true);
    }

    /** Like find(), among the payments that are not of the connection. */
    private function findElsewhere(
        StripeConnection $connection,
        string $column,
        ?string $stripeId,
        ?string $without = null,
        bool $lock = false
    ): ?StripeTransaction {
        return $stripeId
            ? StripeTransaction::where($column, $stripeId)
                ->where(fn ($query) => $query
                    ->where('stripe_connection_id', '!=', $connection->id)
                    ->orWhereNull('stripe_connection_id'))
                ->when($without, fn ($query) => $query->whereNull($without))
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->orderBy('id')
                ->first()
            : null;
    }

    /** Whether a payment of another connection belongs to the same NetSendo account. */
    private function isOfSameAccount(StripeConnection $connection, StripeTransaction $transaction): bool
    {
        return $transaction->stripeConnection?->user_id === $connection->user_id;
    }

    /**
     * Ask Stripe about something that may stay unknown. A lasting refusal would come
     * back every time, so it counts as "nothing known"; any other error is thrown: it may
     * pass, or the owner can repair the key.
     *
     * @template T
     *
     * @param Closure(StripeClient): T $question
     * @return T|null
     */
    private function ask(
        StripeConnection $connection,
        string $about,
        string $stripeId,
        Closure $question
    ): mixed {
        $stripe = $this->connections->client($connection);

        try {
            return $question($stripe);
        } catch (ApiErrorException $e) {
            if ($e instanceof RateLimitException || !in_array($e->getHttpStatus(), self::LASTING_REFUSALS, true)) {
                throw $e;
            }

            Log::warning('Stripe payment: a question was refused', [
                'connection_id' => $connection->id,
                'about' => $about,
                'id' => $stripeId,
                'exception' => $e::class,
                'http_status' => $e->getHttpStatus(),
            ]);

            return null;
        }
    }

    private function logStored(StripeTransaction $transaction): void
    {
        if ($transaction->wasRecentlyCreated) {
            Log::info('Stripe transaction created', [
                'transaction_id' => $transaction->id,
                'product_id' => $transaction->stripe_product_id,
                'amount' => $transaction->amount,
            ]);
        }
        if ($transaction->wasChanged('amount_refunded')) {
            Log::info('Stripe transaction refunded', [
                'transaction_id' => $transaction->id,
                'amount_refunded' => $transaction->amount_refunded,
            ]);
        }
    }

    /** The ID of a Stripe object given as text or, when expanded, as the object itself. */
    private function id(mixed $reference): ?string
    {
        return is_string($reference) ? $reference : ($reference->id ?? null);
    }

    /** Cut to the column: MySQL would refuse a longer text with every delivery. */
    private function text(?string $text, int $length): ?string
    {
        $text = mb_substr(trim((string) $text), 0, $length);

        return $text === '' ? null : $text;
    }

    /** A cut address would be somebody else's, so one that does not fit is left out. */
    public function address(?string $email): ?string
    {
        $email = trim((string) $email);

        return $email === '' || mb_strlen($email) > self::EMAIL_LENGTH ? null : $email;
    }
}
