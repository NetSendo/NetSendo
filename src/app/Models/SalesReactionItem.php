<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something that did not get paid, or was taken back, and waits for a reaction.
 */
class SalesReactionItem extends Model
{
    public const KIND_PAYMENT_FAILED = 'payment_failed';
    public const KIND_CHECKOUT_EXPIRED = 'checkout_expired';
    public const KIND_RENEWAL_FAILED = 'renewal_failed';
    public const KIND_DISPUTE = 'dispute';
    public const KIND_SUBSCRIPTION_CANCELED = 'subscription_canceled';

    public const STATE_OPEN = 'open';
    public const STATE_RESOLVED = 'resolved';
    public const STATE_DISMISSED = 'dismissed';

    // The column default is not read back after create().
    protected $attributes = [
        'state' => self::STATE_OPEN,
    ];

    protected $fillable = [
        'user_id',
        'stripe_connection_id',
        'source',
        'kind',
        'external_key',
        'subscriber_id',
        'customer_email',
        'customer_name',
        'product_name',
        'amount',
        'currency',
        'due_at',
        'state',
        'resolution',
        'provider_url',
        'occurred_at',
        'resolved_at',
    ];

    protected $casts = [
        'stripe_connection_id' => 'integer',
        'amount' => 'integer',
        'due_at' => 'datetime',
        'occurred_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function stripeConnection(): BelongsTo
    {
        return $this->belongsTo(StripeConnection::class);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }
}
