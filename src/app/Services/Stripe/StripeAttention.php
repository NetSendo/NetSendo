<?php

namespace App\Services\Stripe;

use App\Models\RevenueEvent;
use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Services\Sales\ReactionFacts;
use App\Services\Sales\ReactionItems;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeObject;

/**
 * Turns the events about money that did not arrive into items to react to.
 *
 * Events come in any order, so a failure reported after the money did arrive
 * opens nothing.
 */
class StripeAttention
{
    private const SOURCE = 'stripe';

    public function __construct(
        private StripePayments $payments,
        private ReactionItems $items
    ) {}

    /**
     * The caller holds the lock of the connection.
     *
     * @throws ApiErrorException when Stripe cannot be asked now
     * @throws StripeConnectionUnusable when Stripe has to be asked and there is no key
     */
    public function record(StripeConnection $connection, Event $event): EventOutcome
    {
        $object = $event->data->object;
        $at = $this->time($event->created ?? time());

        return match ($event->type) {
            'payment_intent.payment_failed' => $this->failedPayment($connection, $object, $at),
            'invoice.payment_failed' => $this->failedInvoice($connection, $object, $at),
            'invoice.paid' => $this->paidInvoice($connection, $object),
            'checkout.session.expired' => $this->expiredCheckout($connection, $object, $at),
            'checkout.session.async_payment_failed' => $this->failedCheckout($connection, $object, $at),
            default => EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $object->id ?? null),
        };
    }

    private function failedPayment(StripeConnection $connection, StripeObject $intent, Carbon $at): EventOutcome
    {
        if ($this->paidSince($connection, $at)->where('stripe_payment_intent_id', $intent->id)->exists()) {
            return EventOutcome::skipped(StripeEvent::REASON_OUT_OF_DATE, $intent->id);
        }
        // The invoice reports the failure itself
        if ($this->payments->invoiceOf($connection, $intent->id)) {
            return EventOutcome::skipped(StripeEvent::REASON_HANDLED_BY_INVOICE, $intent->id);
        }

        $billing = $intent->last_payment_error->payment_method->billing_details ?? null;
        $email = $this->payments->address($billing->email ?? null)
            ?? $this->payments->address($intent->receipt_email ?? null);
        $customer = $intent->customer ?? null;
        if (is_string($customer)) {
            $customer = $email === null ? $this->payments->customerOf($connection, $customer) : null;
        }

        return $this->open(
            $connection,
            $intent->id,
            SalesReactionItem::KIND_PAYMENT_FAILED,
            "stripe:{$intent->id}:failed",
            $this->payments->ownProduct($connection, $intent->metadata['netsendo_product_id'] ?? null),
            email: $email ?? $this->payments->address($customer->email ?? null),
            name: $billing->name ?? $customer->name ?? null,
            amount: $intent->amount ?? null,
            currency: $intent->currency ?? null,
            url: $connection->dashboardUrl("payments/{$intent->id}"),
            at: $at
        );
    }

    private function failedInvoice(StripeConnection $connection, StripeObject $invoice, Carbon $at): EventOutcome
    {
        if ($this->paidSince($connection, $at)->where('stripe_invoice_id', $invoice->id)->exists()) {
            return EventOutcome::skipped(StripeEvent::REASON_OUT_OF_DATE, $invoice->id);
        }

        $facts = InvoiceFacts::from($invoice);
        $product = $this->payments->ownProduct($connection, $invoice->metadata['netsendo_product_id'] ?? null)
            ?? $this->payments->ownProduct($connection, $facts->metadata['netsendo_product_id'] ?? null)
            ?? $this->payments->productNamedByStripe($connection, $facts->productRef);
        $due = $invoice->next_payment_attempt ?? $invoice->due_date ?? null;

        return $this->open(
            $connection,
            $invoice->id,
            $facts->subscriptionId ? SalesReactionItem::KIND_RENEWAL_FAILED : SalesReactionItem::KIND_PAYMENT_FAILED,
            "stripe:{$invoice->id}:failed",
            $product,
            email: $this->payments->address($invoice->customer_email ?? null),
            name: $invoice->customer_name ?? null,
            productName: $facts->description,
            amount: $invoice->amount_remaining ?? null,
            currency: $invoice->currency ?? null,
            due: $due === null ? null : $this->time($due),
            url: $connection->dashboardUrl("invoices/{$invoice->id}"),
            at: $at
        );
    }

    private function paidInvoice(StripeConnection $connection, StripeObject $invoice): EventOutcome
    {
        return $this->items->resolve("stripe:{$invoice->id}:failed", 'paid', $connection->id)
            ? EventOutcome::accepted($invoice->id)
            : EventOutcome::skipped(StripeEvent::REASON_NOT_HANDLED, $invoice->id);
    }

    private function expiredCheckout(StripeConnection $connection, StripeObject $session, Carbon $at): EventOutcome
    {
        // The payment that was declined in this session waits already
        $intentId = $this->intentId($session);
        if ($intentId && $this->items->has("stripe:{$intentId}:failed", $connection->id)) {
            return EventOutcome::skipped(StripeEvent::REASON_ALREADY_AN_ITEM, $session->id);
        }
        if ($this->paidInstead($connection, $session, $at)) {
            return EventOutcome::skipped(StripeEvent::REASON_OUT_OF_DATE, $session->id);
        }

        return $this->openForSession(
            $connection,
            $session,
            SalesReactionItem::KIND_CHECKOUT_EXPIRED,
            "stripe:{$session->id}:expired",
            $at
        );
    }

    private function failedCheckout(StripeConnection $connection, StripeObject $session, Carbon $at): EventOutcome
    {
        // A session with an invoice has its failure reported by the invoice
        if ($session->invoice ?? null) {
            return EventOutcome::skipped(StripeEvent::REASON_HANDLED_BY_INVOICE, $session->id);
        }
        if ($this->paidInstead($connection, $session, $at)) {
            return EventOutcome::skipped(StripeEvent::REASON_OUT_OF_DATE, $session->id);
        }

        // The payment intent reports the same failure: both events meet in one item
        $failed = $this->intentId($session) ?? $session->id;

        return $this->openForSession(
            $connection,
            $session,
            SalesReactionItem::KIND_PAYMENT_FAILED,
            "stripe:{$failed}:failed",
            $at
        );
    }

    /** The buyer may have paid in another session since this one started. */
    private function paidInstead(StripeConnection $connection, StripeObject $session, Carbon $at): bool
    {
        $email = $this->sessionAddress($session);

        return $email !== null && $this->paidSince($connection, $this->time($session->created ?? $at->getTimestamp()))
            ->whereRaw('LOWER(customer_email) = ?', [mb_strtolower($email)])
            ->where('amount', (int) ($session->amount_total ?? 0))
            ->where('currency', strtoupper($session->currency ?? ''))
            ->where('payment_kind', '!=', RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL)
            ->exists();
    }

    private function openForSession(
        StripeConnection $connection,
        StripeObject $session,
        string $kind,
        string $key,
        Carbon $at
    ): EventOutcome {
        $intentId = $this->intentId($session);

        return $this->open(
            $connection,
            $session->id,
            $kind,
            $key,
            $this->payments->ownProduct($connection, $session->metadata['netsendo_product_id'] ?? null),
            email: $this->sessionAddress($session),
            name: $session->customer_details->name ?? null,
            amount: $session->amount_total ?? null,
            currency: $session->currency ?? null,
            url: $intentId ? $connection->dashboardUrl("payments/{$intentId}") : null,
            at: $at
        );
    }

    private function intentId(StripeObject $session): ?string
    {
        $intent = $session->payment_intent ?? null;

        return is_string($intent) ? $intent : ($intent->id ?? null);
    }

    /** An item without an address is one nobody can react to. */
    private function open(
        StripeConnection $connection,
        string $objectId,
        string $kind,
        string $key,
        ?StripeProduct $product,
        ?string $email,
        ?string $name,
        ?int $amount,
        ?string $currency,
        ?string $url,
        Carbon $at,
        ?string $productName = null,
        ?Carbon $due = null
    ): EventOutcome {
        if ($email === null) {
            return EventOutcome::skipped(StripeEvent::REASON_NO_BUYER_ADDRESS, $objectId);
        }

        $item = $this->items->open(new ReactionFacts(
            ownerUserId: $product?->user_id ?? $connection->user_id,
            source: self::SOURCE,
            kind: $kind,
            externalKey: $key,
            connectionId: $connection->id,
            customerEmail: $email,
            customerName: $name,
            productName: $product?->name ?? $productName,
            amountMinor: $amount,
            currency: $currency,
            dueAt: $due,
            providerUrl: $url,
            occurredAt: $at,
        ));

        return $item->stripe_connection_id === $connection->id
            ? EventOutcome::accepted($objectId)
            : EventOutcome::skipped(StripeEvent::REASON_OTHER_CONNECTION, $objectId);
    }

    /** Payments of the connection made at that time or later. */
    private function paidSince(StripeConnection $connection, Carbon $since): Builder
    {
        // A payment known from its checkout session only has no time of its own yet
        return StripeTransaction::where('stripe_connection_id', $connection->id)
            ->whereRaw('COALESCE(paid_at, created_at) >= ?', [$since]);
    }

    private function sessionAddress(StripeObject $session): ?string
    {
        return $this->payments->address($session->customer_details->email ?? null)
            ?? $this->payments->address($session->customer_email ?? null);
    }

    private function time(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp)->setTimezone(config('app.timezone'));
    }
}
