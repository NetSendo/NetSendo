<?php

namespace App\Services\Stripe;

use App\Models\RevenueEvent;
use Stripe\StripeObject;

/**
 * What a Stripe invoice says about the payment that settled it.
 */
final readonly class InvoiceFacts
{
    public function __construct(
        public string $invoiceId,
        public ?string $subscriptionId = null,
        public ?string $billingReason = null,
        public ?string $productRef = null, // the product at Stripe on the first line
        public ?string $description = null, // of the first line
        public array $metadata = [], // of the subscription
    ) {}

    /**
     * An invoice Stripe did not expand is known by its ID only. Where Stripe
     * moved a field, both places are read.
     */
    public static function from(StripeObject|string $invoice): self
    {
        if (is_string($invoice)) {
            return new self($invoice);
        }

        $subscription = $invoice->parent->subscription_details ?? $invoice->subscription_details ?? null;
        $line = $invoice->lines->data[0] ?? null;
        $metadata = $subscription->metadata ?? null;

        return new self(
            invoiceId: $invoice->id,
            subscriptionId: self::id($subscription->subscription ?? $invoice->subscription ?? null),
            billingReason: $invoice->billing_reason ?? null,
            productRef: self::id($line->pricing->price_details->product ?? $line->price->product ?? null),
            description: $line->description ?? null,
            metadata: $metadata instanceof StripeObject ? $metadata->toArray() : (array) $metadata,
        );
    }

    /** @return string one of the RevenueEvent::PAYMENT_* values */
    public function paymentKind(): string
    {
        return match ($this->billingReason) {
            'subscription_create' => RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST,
            'subscription_cycle',
            'subscription_update',
            'subscription_threshold' => RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL,
            default => RevenueEvent::PAYMENT_ONE_TIME,
        };
    }

    /** The ID of a Stripe object given as text or, when expanded, as the object itself. */
    private static function id(mixed $reference): ?string
    {
        return is_string($reference) ? $reference : ($reference->id ?? null);
    }
}
