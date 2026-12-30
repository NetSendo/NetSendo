<?php

namespace App\Models;

use App\Services\Sales\LedgerFacts;
use App\Services\Sales\LedgerTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TpayTransaction extends Model implements LedgerTransaction
{
    protected $fillable = [
        'user_id',
        'tpay_product_id',
        'subscriber_id',
        'tpay_transaction_id',
        'tpay_title',
        'customer_email',
        'customer_name',
        'amount',
        'currency',
        'status',
        'payment_method',
        'tr_crc',
        'metadata',
    ];

    protected $casts = [
        'amount' => 'integer',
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
        return $this->belongsTo(TpayProduct::class, 'tpay_product_id')->withTrashed();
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

    public function ledgerSource(): string
    {
        return RevenueEvent::SOURCE_TPAY;
    }

    public function ledgerProduct(): ?Model
    {
        return $this->product;
    }

    public function ledgerFacts(): LedgerFacts
    {
        // Tpay reports no partial refunds: the whole payment is returned or none of it
        $returned = in_array($this->status, ['refunded', 'chargeback'], true);

        return new LedgerFacts(
            ownerUserId: $this->user_id,
            paid: $returned || $this->isCompleted(),
            amountMinor: (int) $this->amount,
            currency: (string) $this->currency,
            refundedMinor: $returned ? (int) $this->amount : 0,
            gatewayStatus: (string) $this->status,
            customerEmail: $this->customer_email,
            customerName: $this->customer_name,
            subscriberId: $this->subscriber_id,
            productName: $this->product?->name,
            paymentKind: RevenueEvent::PAYMENT_ONE_TIME,
            providerUrl: null,
            paidAt: LedgerFacts::time($this->metadata['notified_at'] ?? null) ?? $this->created_at,
            refundedAt: $returned ? $this->updated_at : null,
        );
    }
}
