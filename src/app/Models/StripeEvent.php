<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event a Stripe connection received and what became of it.
 */
class StripeEvent extends Model
{
    public const STATE_RECEIVED = 'received';
    public const STATE_ACCEPTED = 'accepted';
    public const STATE_SKIPPED = 'skipped';
    public const STATE_ERROR = 'error';

    public const REASON_NOT_HANDLED = 'not_handled';
    public const REASON_NOT_PAID = 'not_paid';
    public const REASON_ZERO_AMOUNT = 'zero_amount';
    public const REASON_NO_BUYER_ADDRESS = 'no_buyer_address';
    public const REASON_SHOP_ORDER = 'counted_as_shop_order';
    public const REASON_HANDLED_BY_INVOICE = 'handled_by_invoice';
    public const REASON_OUT_OF_DATE = 'older_than_known_state';
    public const REASON_ALREADY_AN_ITEM = 'already_an_item';
    public const REASON_OTHER_CONNECTION = 'payment_of_another_connection';

    // The column default is not read back after create().
    protected $attributes = [
        'attempts' => 0,
    ];

    protected $fillable = [
        'stripe_connection_id',
        'event_id',
        'type',
        'object_id',
        'occurred_at',
        'state',
        'reason',
        'attempts',
        'processed_at',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'attempts' => 'integer',
        'processed_at' => 'datetime',
    ];

    public function stripeConnection(): BelongsTo
    {
        return $this->belongsTo(StripeConnection::class);
    }

    /** Accepted and skipped events are done with: another delivery changes nothing. */
    public function isSettled(): bool
    {
        return in_array($this->state, [self::STATE_ACCEPTED, self::STATE_SKIPPED], true);
    }
}
