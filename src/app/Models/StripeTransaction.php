<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripeTransaction extends Model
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
        return $this->belongsTo(StripeProduct::class, 'stripe_product_id');
    }

    /**
     * Get the subscriber linked to this transaction.
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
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
}
