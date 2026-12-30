<?php

namespace App\Services\Stripe;

use App\Models\RevenueEvent;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Services\Sales\BuyerMatcher;
use App\Services\Sales\SalesLedger;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiConnectionException;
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

    private const NAME_LENGTH = 255;

    private const EMAIL_LENGTH = 255;

    private const DESCRIPTION_LENGTH = 191;

    private ?string $skipReason = null;

    public function __construct(
        private StripeConnections $connections,
        private BuyerMatcher $buyers,
        private SalesLedger $ledger
    ) {}

    /** Why the last recorded object gave no transaction: a StripeEvent::REASON_* value. */
    public function lastSkipReason(): ?string
    {
        return $this->skipReason;
    }

    /**
     * Store a charge, or bring its stored payment up to date.
     *
     * @return StripeTransaction|null null when the charge is not a sale of this connection.
     *                                wasRecentlyCreated says whether it is new, and
     *                                wasChanged('amount_refunded') whether more was returned
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when Stripe has to be asked and there is no key
     */
    public function recordCharge(StripeConnection $connection, StripeObject $charge, bool $fromHistory = false): ?StripeTransaction
    {
        $this->skipReason = null;

        if (($charge->status ?? null) !== 'succeeded' || ($charge->captured ?? null) !== true) {
            return $this->skip(StripeEvent::REASON_NOT_PAID);
        }
        if ((int) ($charge->amount_captured ?? 0) <= 0) {
            return $this->skip(StripeEvent::REASON_ZERO_AMOUNT);
        }

        // The same Stripe account may be connected twice without being recognised
        if ($this->isStoredElsewhere($connection, 'stripe_charge_id', $charge->id)) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $paymentIntentId = $this->id($charge->payment_intent ?? null);
        $invoice = null;
        $found = $this->find($connection, 'stripe_charge_id', $charge->id)
            ?? $this->find($connection, 'stripe_payment_intent_id', $paymentIntentId, without: 'stripe_charge_id')
            // Only older versions of Stripe's API name the invoice in the charge
            ?? $this->find($connection, 'stripe_invoice_id', $this->id($charge->invoice ?? null), without: 'stripe_charge_id');

        if (!$found && $this->isStoredElsewhere($connection, 'stripe_payment_intent_id', $paymentIntentId)) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        if (!$found && $paymentIntentId) {
            // The checkout session of a subscription names its invoice, not the payment
            $invoice = $this->invoiceOf($connection, $paymentIntentId);
            $found = $this->find($connection, 'stripe_invoice_id', $invoice?->invoiceId, without: 'stripe_charge_id');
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
            ? []
            : $identifiers + $this->describeCharge($connection, $charge, $invoice, $identifiers['paid_at'], $fromHistory);

        $transaction = DB::transaction(function () use ($connection, $charge, $found, $identifiers, $values) {
            // Nothing may be read before the insert: on MySQL the transaction would then not see
            // a row stored in the meantime. A known row is read under lock, for the same reason.
            $transaction = $found
                ? StripeTransaction::whereKey($found->id)->lockForUpdate()->firstOrFail()
                : StripeTransaction::createOrFirst(['stripe_charge_id' => $charge->id], $values);

            if ($transaction->stripe_connection_id !== $connection->id) {
                return null;
            }

            foreach ($identifiers as $column => $value) {
                $transaction->$column ??= $value;
            }
            $this->raiseRefund($transaction, $charge);
            $transaction->save();
            $this->ledger->syncTransaction($transaction);

            return $transaction;
        }, 3);

        if (!$transaction) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $this->logStored($transaction);

        return $transaction;
    }

    /**
     * Store a completed checkout of a NetSendo product. The payment may be known
     * already from its charge: the session then names the product and the buyer.
     *
     * @return StripeTransaction|null firstSeenSession is true on the first delivery only; null when
     *                                the session is not a paid order of a product of this connection
     */
    public function recordCheckoutSession(StripeConnection $connection, StripeObject $session): ?StripeTransaction
    {
        $this->skipReason = null;

        if (($session->payment_status ?? null) === 'unpaid') {
            Log::info('Stripe checkout session not paid', ['session_id' => $session->id]);

            return $this->skip(StripeEvent::REASON_NOT_PAID);
        }

        // A connection sells only its own products
        $productId = $session->metadata['netsendo_product_id'] ?? null;
        $product = $this->ownProduct($connection, $productId);
        if (!$product) {
            Log::warning('Stripe checkout session names no product of the connection', [
                'session_id' => $session->id,
                'product_id' => $productId,
                'connection_id' => $connection->id,
            ]);

            return $this->skip(StripeEvent::REASON_NOT_HANDLED);
        }

        if ($this->isStoredElsewhere($connection, 'stripe_session_id', $session->id)) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $identifiers = [
            'stripe_payment_intent_id' => $this->id($session->payment_intent ?? null),
            'stripe_invoice_id' => $this->id($session->invoice ?? null),
            'stripe_subscription_id' => $this->id($session->subscription ?? null),
            'stripe_customer_id' => $this->id($session->customer ?? null),
        ];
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

        $found = $this->find($connection, 'stripe_session_id', $session->id);
        $fromCharge = $found ? null
            : $this->find($connection, 'stripe_payment_intent_id', $identifiers['stripe_payment_intent_id'], without: 'stripe_session_id')
            ?? $this->find($connection, 'stripe_invoice_id', $identifiers['stripe_invoice_id'], without: 'stripe_session_id');

        $transaction = DB::transaction(function () use ($connection, $session, $identifiers, $values, $fromCharge) {
            if ($fromCharge) {
                $transaction = StripeTransaction::whereKey($fromCharge->id)->lockForUpdate()->firstOrFail();
                $firstSeen = $transaction->stripe_session_id === null;
                if ($firstSeen) {
                    $this->attachSession($transaction, $session->id, $identifiers, $values);
                }
            } else {
                // Nothing may be read before the insert: on MySQL the transaction would then
                // not see a row that another delivery stores in the meantime
                $transaction = StripeTransaction::createOrFirst(['stripe_session_id' => $session->id], $values);
                $firstSeen = $transaction->wasRecentlyCreated;
            }

            if ($transaction->stripe_connection_id !== $connection->id) {
                return null;
            }

            $this->ledger->syncTransaction($transaction);
            if ($fromCharge && $firstSeen) {
                $this->ledger->correctSale($transaction);
            }
            $transaction->firstSeenSession = $firstSeen;

            return $transaction;
        }, 3);

        if (!$transaction) {
            return $this->skip(StripeEvent::REASON_OTHER_CONNECTION);
        }

        $this->logStored($transaction);

        return $transaction;
    }

    /**
     * Ask Stripe for the invoice a payment belongs to; null when it has none or
     * Stripe refuses to tell.
     *
     * Any state of the payment counts: "paid" may not be set yet when its charge
     * is reported, and a failed payment belongs to its invoice too.
     *
     * @throws ApiErrorException when the same question may be answered later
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
            'from_history' => $fromHistory || $paidAt->lt(now()->subDays(self::HISTORY_AFTER_DAYS)),
            'metadata' => ['livemode' => $charge->livemode ?? null],
        ];
    }

    /**
     * Stripe gives the sum of all refunds of the charge so far. An older event
     * may come later, so the stored sum only grows.
     */
    private function raiseRefund(StripeTransaction $transaction, StripeObject $charge): void
    {
        $refunded = min((int) ($charge->amount_refunded ?? 0), $transaction->amount);
        if ($refunded <= $transaction->amount_refunded) {
            return;
        }

        $transaction->amount_refunded = $refunded;
        if (($charge->refunded ?? null) === true || $refunded === $transaction->amount) {
            $transaction->status = 'refunded';
        }
        $transaction->metadata = array_merge($transaction->metadata ?? [], [
            'refund_id' => $charge->refunds->data[0]->id ?? null,
            'refunded_at' => now()->toISOString(),
        ]);
    }

    /**
     * The address and the name of who paid. Stripe is asked for the customer
     * only when the charge has no address.
     *
     * @return array{?string, ?string}
     */
    private function buyerOf(StripeConnection $connection, StripeObject $charge): array
    {
        $email = $this->address($charge->billing_details->email ?? null)
            ?? $this->address($charge->receipt_email ?? null);
        $customer = $charge->customer ?? null;

        if (is_string($customer)) {
            $customer = $email === null
                ? $this->ask($connection, 'customer', $customer, fn (StripeClient $stripe) => $stripe->customers->retrieve($customer))
                : null;
        }

        return [
            $email ?? $this->address($customer->email ?? null),
            $this->text($charge->billing_details->name ?? null, self::NAME_LENGTH)
                ?? $this->text($customer->name ?? null, self::NAME_LENGTH),
        ];
    }

    /** A product NetSendo sells through the connection; one that is archived was still paid for. */
    private function ownProduct(StripeConnection $connection, mixed $id): ?StripeProduct
    {
        // Text from outside: MySQL would read "12abc" as 12
        return ctype_digit((string) $id)
            ? StripeProduct::withTrashed()->where('stripe_connection_id', $connection->id)->find($id)
            : null;
    }

    private function productNamedByStripe(StripeConnection $connection, ?string $stripeProductId): ?StripeProduct
    {
        return $stripeProductId === null ? null : StripeProduct::withTrashed()
            ->where('stripe_connection_id', $connection->id)
            ->where('stripe_product_id', $stripeProductId)
            ->orderByRaw('deleted_at IS NOT NULL')
            ->orderBy('id')
            ->first();
    }

    /**
     * A missing ID finds nothing. As a condition it would find any payment without one.
     *
     * @param string|null $without a column that has to be empty: one payment does not
     *                             take the row of another that shares its invoice
     */
    private function find(StripeConnection $connection, string $column, ?string $stripeId, ?string $without = null): ?StripeTransaction
    {
        return $stripeId
            ? StripeTransaction::where('stripe_connection_id', $connection->id)
                ->where($column, $stripeId)
                ->when($without, fn ($query) => $query->whereNull($without))
                ->orderBy('id')
                ->first()
            : null;
    }

    private function isStoredElsewhere(StripeConnection $connection, string $column, ?string $stripeId): bool
    {
        return $stripeId && StripeTransaction::where($column, $stripeId)
            ->where(fn ($query) => $query
                ->where('stripe_connection_id', '!=', $connection->id)
                ->orWhereNull('stripe_connection_id'))
            ->exists();
    }

    /**
     * Ask Stripe about something a payment can do without. A refusal would come
     * back every time, so it counts as "nothing known"; an error that may pass,
     * also a key that has to be replaced, is thrown.
     *
     * @template T
     *
     * @param Closure(StripeClient): T $question
     * @return T|null
     */
    private function ask(StripeConnection $connection, string $about, string $stripeId, Closure $question): mixed
    {
        $stripe = $this->connections->client($connection);

        try {
            return $question($stripe);
        } catch (ApiErrorException $e) {
            if ($e instanceof ApiConnectionException || $e instanceof RateLimitException
                || $e->getHttpStatus() === 401 || $e->getHttpStatus() >= 500) {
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
    private function address(?string $email): ?string
    {
        $email = trim((string) $email);

        return $email === '' || mb_strlen($email) > self::EMAIL_LENGTH ? null : $email;
    }
}
