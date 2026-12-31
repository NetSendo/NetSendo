<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBrainProject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Brain 2.0 — unified revenue event (one completed payment/conversion).
 *
 * Amounts are stored in MINOR units (grosze/cents); use amount_major for
 * display. Written by SalesLedger: when a gateway or shop reports a payment
 * or refund, and by the sales:sync-ledger safety net.
 */
class RevenueEvent extends Model
{
    use BelongsToBrainProject;

    // A sale's project follows what was sold, not the task that happens to record it
    protected bool $projectFromTask = false;

    public const SOURCE_STRIPE = 'stripe';
    public const SOURCE_POLAR = 'polar';
    public const SOURCE_TPAY = 'tpay';
    public const SOURCE_WOOCOMMERCE = 'woocommerce';
    public const SOURCE_PURCHASE_WEBHOOK = 'purchase_webhook';
    public const SOURCE_FUNNEL_GOAL = 'funnel_goal';
    public const SOURCE_SHOPIFY = 'shopify';

    /** Shops and systems that report an order, whoever took the money for it. */
    public const ORDER_SOURCES = [self::SOURCE_WOOCOMMERCE, self::SOURCE_SHOPIFY, self::SOURCE_PURCHASE_WEBHOOK];

    public const KIND_SALE = 'sale';
    public const KIND_REFUND = 'refund';   // negative amount
    public const KIND_DECLARED = 'declared'; // a stated value, no payment behind it

    public const PAYMENT_ONE_TIME = 'one_time';
    public const PAYMENT_SUBSCRIPTION_FIRST = 'subscription_first';
    public const PAYMENT_SUBSCRIPTION_RENEWAL = 'subscription_renewal';

    public const ATTRIBUTION_LAST_CLICK = 'last_click';
    public const ATTRIBUTION_FUNNEL = 'funnel';
    public const ATTRIBUTION_NONE = 'none';

    // The column default is only applied by the database; a new model needs it too
    protected $attributes = [
        'kind' => self::KIND_SALE,
        'from_history' => false,
    ];

    protected $fillable = [
        'user_id',
        'source',
        'source_id',
        'subscriber_id',
        'customer_email',
        'amount',
        'currency',
        'occurred_at',
        'attributed_message_id',
        'attributed_funnel_id',
        'attribution_type',
        'attributed_at',
        'metadata',
        'kind',
        'refund_of_id',
        'product_name',
        'customer_name',
        'payment_kind',
        'provider_url',
        'buyer_checked_at',
        'from_history',
        'brain_project_id',
    ];

    protected $casts = [
        'amount' => 'integer',
        'occurred_at' => 'datetime',
        'attributed_at' => 'datetime',
        'buyer_checked_at' => 'datetime',
        'metadata' => 'array',
        'from_history' => 'boolean',
        'brain_project_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    public function attributedMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'attributed_message_id');
    }

    public function refundOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'refund_of_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(self::class, 'refund_of_id');
    }

    /**
     * Amount in major units (e.g. 49.99).
     */
    public function getAmountMajorAttribute(): float
    {
        return round($this->amount / 100, 2);
    }

    // --- Scopes ---

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Money that moved: sales and their refunds, never declared values.
     */
    public function scopeMoney($query)
    {
        return $query->whereIn('kind', [self::KIND_SALE, self::KIND_REFUND]);
    }

    public function scopeSales($query)
    {
        return $query->where('kind', self::KIND_SALE);
    }

    public function scopeRefunds($query)
    {
        return $query->where('kind', self::KIND_REFUND);
    }

    public function scopeDeclared($query)
    {
        return $query->where('kind', self::KIND_DECLARED);
    }

    public function scopeForAccount($query, User $user)
    {
        return $query->whereIn('user_id', $user->accountUserIds());
    }

    /**
     * The account owner sees the whole account, a team member only their own entries.
     */
    public function scopeVisibleTo($query, User $user)
    {
        return $user->isAdmin()
            ? $this->scopeForAccount($query, $user)
            : $this->scopeForUser($query, $user->id);
    }

    public function scopeBetween($query, $from, $to)
    {
        return $query->whereBetween('occurred_at', [$from, $to]);
    }

    public function scopeRecent($query, int $days = 30)
    {
        return $query->where('occurred_at', '>=', now()->subDays($days));
    }

    public function scopeAttributed($query)
    {
        return $query->whereNotNull('attributed_message_id');
    }

    public function scopeUnattributed($query)
    {
        return $query->whereNull('attribution_type');
    }
}
