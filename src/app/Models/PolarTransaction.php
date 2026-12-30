<?php

namespace App\Models;

use App\Services\Sales\LedgerFacts;
use App\Services\Sales\LedgerTransaction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PolarTransaction extends Model implements LedgerTransaction
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'polar_product_id',
        'polar_checkout_id',
        'polar_order_id',
        'polar_subscription_id',
        'polar_customer_id',
        'customer_email',
        'customer_name',
        'amount',
        'currency',
        'status',
        'type',
        'subscriber_id',
        'metadata',
        'refunded_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'metadata' => 'array',
        'refunded_at' => 'datetime',
    ];

    /**
     * Get formatted amount with currency.
     */
    public function getFormattedAmountAttribute(): string
    {
        $amount = $this->amount / 100;
        return number_format($amount, 2) . ' ' . strtoupper($this->currency);
    }

    /**
     * Get the user that owns the transaction.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the product associated with this transaction.
     */
    public function product(): BelongsTo
    {
        // An archived product was still the one paid for
        return $this->belongsTo(PolarProduct::class, 'polar_product_id')->withTrashed();
    }

    /**
     * Get the subscriber associated with this transaction.
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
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

    /**
     * Scope for completed transactions.
     */
    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    /**
     * Scope for transactions by user.
     */
    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope for transactions by email.
     */
    public function scopeByEmail($query, $email)
    {
        return $query->where('customer_email', $email);
    }

    public function ledgerSource(): string
    {
        return RevenueEvent::SOURCE_POLAR;
    }

    public function ledgerProduct(): ?Model
    {
        return $this->product;
    }

    public function ledgerFacts(): LedgerFacts
    {
        // The amount paid includes tax, Polar's refunded amount does not: it states the
        // refunded tax next to it. The metadata may still be the order as it was when
        // paid, with a refunded amount of 0; the status then says that everything was returned
        $refunded = (int) ($this->metadata['refunded_amount'] ?? 0)
            + (int) ($this->metadata['refunded_tax_amount'] ?? 0);
        if ($refunded <= 0) {
            $refunded = $this->isRefunded() ? (int) $this->amount : 0;
        }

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
            paymentKind: match ($this->type) {
                'subscription' => RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST,
                'renewal' => RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL,
                default => RevenueEvent::PAYMENT_ONE_TIME,
            },
            providerUrl: null,
            paidAt: $this->created_at,
            refundedAt: $refunded > 0 ? $this->refunded_at ?? $this->updated_at : null,
        );
    }
}
