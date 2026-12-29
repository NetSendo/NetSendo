<?php

namespace App\Models;

use App\Services\Sales\LedgerFacts;
use App\Services\Sales\LedgerTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripeTransaction extends Model implements LedgerTransaction
{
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
    ];

    // The column default is not read back after create().
    protected $attributes = [
        'amount_refunded' => 0,
    ];

    protected $casts = [
        'amount' => 'integer',
        'amount_refunded' => 'integer',
        'metadata' => 'array',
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
     * Inside a model, read it with getRelationValue('connection'): the property
     * `$connection` of Eloquent is the name of the database connection.
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(StripeConnection::class, 'stripe_connection_id');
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

    public function ledgerFacts(): LedgerFacts
    {
        $refunded = (int) $this->amount_refunded;
        $dashboard = 'https://dashboard.stripe.com/' . (($this->metadata['livemode'] ?? null) === false ? 'test/' : '');

        return new LedgerFacts(
            ownerUserId: $this->user_id,
            paid: in_array($this->status, ['completed', 'refunded'], true),
            amountMinor: (int) $this->amount,
            currency: (string) $this->currency,
            refundedMinor: $refunded,
            gatewayStatus: (string) $this->status,
            customerEmail: $this->customer_email,
            customerName: $this->customer_name,
            subscriberId: $this->subscriber_id,
            productName: $this->product?->name,
            paymentKind: ($this->metadata['mode'] ?? null) === 'subscription'
                ? RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST
                : RevenueEvent::PAYMENT_ONE_TIME,
            providerUrl: $this->stripe_payment_intent_id
                ? $dashboard . 'payments/' . $this->stripe_payment_intent_id
                : null,
            paidAt: $this->created_at,
            refundedAt: $refunded > 0
                ? LedgerFacts::time($this->metadata['refunded_at'] ?? null) ?? $this->updated_at
                : null,
        );
    }
}
