<?php

namespace App\Services\Stripe;

/**
 * The events of Stripe that NetSendo handles, in the groups they are handled in.
 * The event delivery of a connection is registered with all of them.
 */
class StripeEventTypes
{
    public const PAID_SESSIONS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
    ];

    public const CHARGES = [
        'charge.succeeded',
        'charge.captured',
        'charge.refunded',
    ];

    /** Payments and sessions the owner may have to react to. */
    public const ATTENTION = [
        'payment_intent.payment_failed',
        'invoice.payment_failed',
        'invoice.paid',
        'checkout.session.expired',
        'checkout.session.async_payment_failed',
    ];

    public const DISPUTES = [
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.closed',
    ];

    public const SUBSCRIPTIONS = [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'customer.subscription.paused',
        'customer.subscription.resumed',
    ];

    public const HANDLED = [
        ...self::PAID_SESSIONS,
        ...self::CHARGES,
        ...self::ATTENTION,
        ...self::DISPUTES,
        ...self::SUBSCRIPTIONS,
    ];
}
