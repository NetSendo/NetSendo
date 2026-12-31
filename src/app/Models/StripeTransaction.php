<?php

namespace App\Models;

use App\Services\Sales\LedgerFacts;
use App\Services\Sales\LedgerTransaction;
use App\Services\Sales\TwinsWithOrders;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripeTransaction extends Model implements LedgerTransaction, TwinsWithOrders
{
    /**
     * What is left of a payment after refunds and lost disputes, never below
     * zero: the figure of ledgerFacts(), for sums in the database.
     */
    public const SQL_AMOUNT_KEPT = 'CASE WHEN amount_refunded + dispute_lost_amount < amount'
        . ' THEN amount - amount_refunded - dispute_lost_amount ELSE 0 END';

    /** True on the instance whose row got its checkout session in this very call; not a column. */
    public bool $firstSeenSession = false;

    protected $fillable = [
        'user_id',
        'stripe_product_id',
        'subscriber_id',
        'stripe_session_id',
        'stripe_payment_intent_id',
        'stripe_charge_id',
        'customer_email',
        'customer_name',
        'amount',
        'currency',
        'status',
        'metadata',
        'amount_refunded',
        'stripe_invoice_id',
        'stripe_subscription_id',
        'stripe_customer_id',
        'stripe_connection_id',
        'paid_at',
        'payment_kind',
        'description',
        'from_history',
        'dispute_lost_amount',
        'counted_in_revenue_event_id',
    ];

    // The column defaults are not read back after create().
    protected $attributes = [
        'amount_refunded' => 0,
        'from_history' => false,
        'dispute_lost_amount' => 0,
    ];

    protected $casts = [
        'stripe_connection_id' => 'integer',
        'amount' => 'integer',
        'amount_refunded' => 'integer',
        'metadata' => 'array',
        'paid_at' => 'datetime',
        'from_history' => 'boolean',
        'dispute_lost_amount' => 'integer',
    ];

    /**
     * Get the user that owns the transaction.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the product for this transaction.
     */
    public function product(): BelongsTo
    {
        // An archived product was still the one paid for
        return $this->belongsTo(StripeProduct::class, 'stripe_product_id')->withTrashed();
    }

    /**
     * Get the subscriber linked to this transaction.
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }

    /**
     * The Stripe account the payment came from.
     */
    public function stripeConnection(): BelongsTo
    {
        return $this->belongsTo(StripeConnection::class);
    }

    /**
     * Get formatted amount with currency.
     */
    public function getFormattedAmountAttribute(): string
    {
        $amount = $this->amount / 100;
        return number_format($amount, 2, ',', ' ') . ' ' . strtoupper($this->currency);
    }

    /**
     * Scope to get completed transactions.
     */
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope to get transactions for a specific user.
     */
    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope to get transactions by status.
     */
    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    /**
     * By the day of the payment, which for one read from history is long before
     * the row. A payment known only from its checkout was stored when it was made.
     */
    public function scopePaidSince($query, CarbonInterface $since)
    {
        return $query->whereRaw('COALESCE(paid_at, created_at) >= ?', [$since->format('Y-m-d H:i:s')]);
    }

    /**
     * Check if transaction is completed.
     */
    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    /**
     * Check if transaction is refunded.
     */
    public function isRefunded(): bool
    {
        return $this->status === 'refunded';
    }

    public function ledgerSource(): string
    {
        return RevenueEvent::SOURCE_STRIPE;
    }

    public function ledgerProduct(): ?Model
    {
        return $this->product;
    }

    public function ledgerFacts(): LedgerFacts
    {
        // A lost dispute takes the money back like a refund does
        $returned = min((int) $this->amount, (int) $this->amount_refunded + (int) $this->dispute_lost_amount);
        $paymentKind = $this->payment_kind ?? (($this->metadata['mode'] ?? null) === 'subscription'
            ? RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST
            : RevenueEvent::PAYMENT_ONE_TIME);

        return new LedgerFacts(
            ownerUserId: $this->user_id,
            paid: in_array($this->status, ['completed', 'refunded'], true),
            amountMinor: (int) $this->amount,
            currency: (string) $this->currency,
            refundedMinor: $returned,
            gatewayStatus: (string) $this->status,
            customerEmail: $this->customer_email,
            customerName: $this->customer_name,
            subscriberId: $this->subscriber_id,
            productName: $this->product?->name ?? $this->description,
            paymentKind: $paymentKind,
            providerUrl: $this->dashboardUrl(),
            paidAt: $this->paid_at ?? $this->created_at,
            refundedAt: $returned > 0
                ? LedgerFacts::time($this->metadata['refunded_at'] ?? null) ?? $this->updated_at
                : null,
            fromHistory: (bool) $this->from_history,
            attributionFromSourceId: $paymentKind === RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL
                ? $this->earlierPaymentId()
                : null,
            countedElsewhere: $this->counted_in_revenue_event_id !== null,
            mayTwinWithOrder: $this->stripe_product_id === null,
            refundFromHistory: $returned > 0 && ($this->metadata['refund_from_history'] ?? false) === true,
        );
    }

    /** Keep when the last money was returned, by a refund or a lost dispute. The caller saves. */
    public function noteReturn(CarbonInterface $at, bool $fromHistory): void
    {
        $metadata = $this->metadata ?? [];
        unset($metadata['refund_from_history']);

        $this->metadata = array_merge(
            $metadata,
            ['refunded_at' => $at->toISOString()],
            $fromHistory ? ['refund_from_history' => true] : []
        );
    }

    /** Whether a refund is in the ledger and what follows it is still owed. */
    public function hasRefundToAnnounce(): bool
    {
        return ($this->metadata['refund_to_announce'] ?? false) === true;
    }

    /**
     * The time is kept apart from the one of the last return, which a lost dispute changes too.
     * The caller saves.
     *
     * @param CarbonInterface|null $madeAt when the refund was made; null when nothing is owed any more
     */
    public function keepRefundToAnnounce(?CarbonInterface $madeAt): void
    {
        $metadata = $this->metadata ?? [];
        unset($metadata['refund_to_announce'], $metadata['refund_to_announce_made_at']);
        $this->metadata = $metadata + ($madeAt ? [
            'refund_to_announce' => true,
            // Always in UTC and of one length, so that a query can compare it as text
            'refund_to_announce_made_at' => $madeAt->toISOString(),
        ] : []);
    }

    public function markCountedIn(?RevenueEvent $order): void
    {
        // Past save(): wasChanged() has to go on telling what the caller changed
        $this->newQuery()->whereKey($this->getKey())->update(['counted_in_revenue_event_id' => $order?->id]);
        $this->setAttribute('counted_in_revenue_event_id', $order?->id)
            ->syncOriginalAttribute('counted_in_revenue_event_id');
    }

    /**
     * The oldest payment of the subscription in the connection; null when that
     * is this one. By the time of payment: history is stored newest first.
     */
    public function earlierPaymentOfSubscription(): ?self
    {
        if ($this->stripe_subscription_id === null) {
            return null;
        }

        $oldest = self::where('stripe_connection_id', $this->stripe_connection_id)
            ->where('stripe_subscription_id', $this->stripe_subscription_id)
            ->orderByRaw('COALESCE(paid_at, created_at)')
            ->orderBy('id')
            ->first();

        return $oldest?->is($this) ? null : $oldest;
    }

    private function earlierPaymentId(): ?string
    {
        $earlier = $this->earlierPaymentOfSubscription();

        return $earlier ? (string) $earlier->getKey() : null;
    }

    /** The payment in the Stripe dashboard. */
    private function dashboardUrl(): ?string
    {
        $id = $this->stripe_payment_intent_id ?? $this->stripe_charge_id;
        if ($id === null) {
            return null;
        }

        // A payment without a connection still says in which mode it was made
        $connection = $this->stripeConnection
            ?? new StripeConnection(['livemode' => ($this->metadata['livemode'] ?? null) !== false]);

        return $connection->dashboardUrl("payments/{$id}");
    }
}
