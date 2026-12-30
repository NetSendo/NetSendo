<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The state of one subscription of a Stripe connection, as last reported.
 */
class StripeSubscription extends Model
{
    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_INCOMPLETE_EXPIRED = 'incomplete_expired';
    public const STATUS_CANCELED = 'canceled';

    // The column defaults are not read back after create().
    protected $attributes = [
        'interval_count' => 1,
        'cancel_at_period_end' => false,
    ];

    protected $fillable = [
        'user_id',
        'stripe_connection_id',
        'stripe_subscription_id',
        'stripe_customer_id',
        'subscriber_id',
        'customer_email',
        'customer_name',
        'stripe_product_id',
        'product_name',
        'status',
        'amount',
        'currency',
        'interval',
        'interval_count',
        'current_period_end',
        'canceled_at',
        'ended_at',
        'started_at',
        'cancel_at_period_end',
        'cancellation_reason',
        'livemode',
        'state_as_of',
    ];

    protected $casts = [
        'stripe_connection_id' => 'integer',
        'amount' => 'integer',
        'interval_count' => 'integer',
        'current_period_end' => 'datetime',
        'canceled_at' => 'datetime',
        'ended_at' => 'datetime',
        'started_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
        'livemode' => 'boolean',
        'state_as_of' => 'datetime',
    ];

    public function stripeConnection(): BelongsTo
    {
        return $this->belongsTo(StripeConnection::class);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    public function product(): BelongsTo
    {
        // An archived product is still the one subscribed to
        return $this->belongsTo(StripeProduct::class, 'stripe_product_id')->withTrashed();
    }

    /** A status the subscription can no longer come to from the one it has. */
    public function cannotBecome(string $status): bool
    {
        if ($status === $this->status) {
            return false;
        }

        // Stripe ends these for good, and starts every subscription as incomplete at most once
        return in_array($this->status, [self::STATUS_CANCELED, self::STATUS_INCOMPLETE_EXPIRED], true)
            || $status === self::STATUS_INCOMPLETE;
    }
}
