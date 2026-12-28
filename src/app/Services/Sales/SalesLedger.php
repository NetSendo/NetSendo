<?php

namespace App\Services\Sales;

use App\Models\FunnelGoalConversion;
use App\Models\RevenueEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes the sales ledger (revenue_events).
 *
 * A payment is one sale entry; every refund is an entry of its own with a
 * negative amount. Entries are found by (source, source_id), so each method
 * can be called again with the same data and adds only what is missing.
 */
class SalesLedger
{
    /** Width of source_id, product_name and customer_name. */
    private const TEXT_LENGTH = 191;

    private const URL_LENGTH = 500;

    /** What a refund takes over from its sale, so that both count for the same person and campaign. */
    private const COPIED_TO_REFUND = [
        'user_id',
        'source',
        'subscriber_id',
        'customer_email',
        'customer_name',
        'currency',
        'product_name',
        'attribution_type',
        'attributed_message_id',
        'attributed_funnel_id',
        'attributed_at',
    ];

    public function __construct(
        private BuyerMatcher $buyers,
        private SaleAttribution $attribution,
    ) {
    }

    /**
     * Bring the ledger up to date with a gateway transaction.
     *
     * @return list<RevenueEvent> entries created in this call
     */
    public function syncTransaction(LedgerTransaction $transaction): array
    {
        $facts = $transaction->ledgerFacts();
        if (!$facts->paid || $facts->amountMinor <= 0) {
            return [];
        }

        $sale = $this->bookSale(
            $transaction->ledgerSource(),
            (string) $transaction->getKey(),
            $facts,
            ['gateway_status' => $facts->gatewayStatus]
        );
        $created = $sale->wasRecentlyCreated ? [$sale] : [];

        if ($facts->refundedMinor > 0) {
            // The gateway gives the sum of all refunds, the ledger books the increase
            $refund = $this->bookRefund(
                $sale,
                (string) $facts->refundedMinor,
                $facts->refundedAt ?? now(),
                fn (int $booked) => $facts->refundedMinor - $booked
            );
            if ($refund) {
                $created[] = $refund;
            }
        }

        return $created;
    }

    /**
     * Record a paid order of an outside shop or system. An order already in
     * the ledger is returned as it is.
     *
     * @param array{product_name?: ?string, customer_name?: ?string, provider_url?: ?string, metadata?: ?array, occurred_at?: ?CarbonInterface} $details
     */
    public function recordOrder(
        User $owner,
        string $source,
        string $externalOrderId,
        int $amountMinor,
        string $currency,
        ?string $customerEmail = null,
        ?int $subscriberId = null,
        array $details = [],
    ): ?RevenueEvent {
        if ($amountMinor <= 0) {
            return null;
        }

        $facts = new LedgerFacts(
            ownerUserId: $owner->id,
            paid: true,
            amountMinor: $amountMinor,
            currency: $currency,
            refundedMinor: 0,
            gatewayStatus: 'completed',
            customerEmail: $customerEmail,
            customerName: $details['customer_name'] ?? null,
            subscriberId: $subscriberId,
            productName: $details['product_name'] ?? null,
            paymentKind: null,
            providerUrl: $details['provider_url'] ?? null,
            paidAt: $details['occurred_at'] ?? now(),
            refundedAt: null,
        );

        return $this->bookSale($source, $this->orderKey($owner, $externalOrderId), $facts, $details['metadata'] ?? null);
    }

    /**
     * Record one refund of an order. Without a refund key the amount stands
     * in for it, so two equal refunds of one order count as one.
     *
     * @return RevenueEvent|null null when the order is unknown or there is nothing new to book
     */
    public function recordOrderRefund(
        User $owner,
        string $source,
        string $externalOrderId,
        int $refundMinor,
        ?string $refundKey = null,
        ?CarbonInterface $at = null,
    ): ?RevenueEvent {
        if ($refundMinor <= 0) {
            return null;
        }

        $sale = RevenueEvent::sales()
            ->where('source', $source)
            ->where('source_id', $this->orderKey($owner, $externalOrderId))
            ->first();
        if (!$sale) {
            return null;
        }

        $this->attribution->attribute($sale);

        return $this->bookRefund($sale, $refundKey ?? (string) $refundMinor, $at ?? now(), fn () => $refundMinor);
    }

    /**
     * Copy the values of purchase goals reached in funnels. Nobody paid them
     * here, so they are declared amounts, not money.
     *
     * @return int number of entries created
     */
    public function syncDeclaredGoals(?CarbonInterface $since = null, ?int $userId = null): int
    {
        $created = 0;

        FunnelGoalConversion::with(['funnel', 'subscriber'])
            ->where('goal_type', 'purchase')
            ->where('value', '>', 0)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->when($userId !== null, fn ($q) => $q->whereHas('funnel', fn ($f) => $f->where('user_id', $userId)))
            ->chunkById(500, function (Collection $conversions) use (&$created) {
                foreach ($conversions as $conversion) {
                    try {
                        if ($this->declareGoal($conversion)->wasRecentlyCreated) {
                            $created++;
                        }
                    } catch (Throwable $e) {
                        // Not the message: a database error quotes the values, the address among them
                        Log::warning('SalesLedger: funnel goal not recorded', [
                            'conversion_id' => $conversion->id,
                            'funnel_id' => $conversion->funnel_id,
                            'exception' => $e::class,
                            'code' => $e->getCode(),
                        ]);
                    }
                }
            });

        return $created;
    }

    /**
     * Major units, also as text with a decimal comma or point, to minor units.
     * Anything that is not an amount gives 0.
     */
    public static function toMinor(string|int|float $major): int
    {
        if (is_string($major)) {
            $major = str_replace(',', '.', $major);
        }
        if (!is_numeric($major)) {
            return 0;
        }

        $minor = round((float) $major * 100);

        // (float) PHP_INT_MAX is rounded up, to the first value that does not fit
        return is_finite($minor) && abs($minor) < (float) PHP_INT_MAX ? (int) $minor : 0;
    }

    private function bookSale(string $source, string $sourceId, LedgerFacts $facts, ?array $metadata): RevenueEvent
    {
        $key = ['source' => $source, 'source_id' => $sourceId];

        try {
            $sale = RevenueEvent::firstOrCreate($key, fn () => [
                'user_id' => $facts->ownerUserId,
                'kind' => RevenueEvent::KIND_SALE,
                'subscriber_id' => $this->buyer($facts),
                'customer_email' => $facts->customerEmail ? strtolower($facts->customerEmail) : null,
                'customer_name' => $this->fit($facts->customerName),
                'amount' => $facts->amountMinor,
                'currency' => strtoupper($facts->currency ?: 'PLN'),
                'product_name' => $this->fit($facts->productName),
                'payment_kind' => $facts->paymentKind,
                'provider_url' => mb_strlen((string) $facts->providerUrl) <= self::URL_LENGTH ? $facts->providerUrl : null,
                'occurred_at' => $facts->paidAt,
                'metadata' => $metadata,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Booked by another process after a surrounding transaction took its
            // snapshot: on MySQL only a locking read sees that entry
            $sale = RevenueEvent::where($key)->lockForUpdate()->firstOrFail();
        }

        // Also an older entry nobody attributed yet: its refunds copy the result
        $this->attribution->attribute($sale);

        return $sale;
    }

    /**
     * @param Closure(int): int $due amount to refund, given what is booked as refunded already
     */
    private function bookRefund(RevenueEvent $sale, string $refundKey, CarbonInterface $at, Closure $due): ?RevenueEvent
    {
        // Retried: on MySQL, refunds of two neighbouring sales lock the same index gap and can
        // deadlock. Inside an outer transaction only that one can retry, so it needs attempts too.
        return DB::transaction(function () use ($sale, $refundKey, $at, $due) {
            // One refund of a sale at a time. The refunds are read with a lock too: inside
            // an outer transaction a plain read on MySQL may miss the ones just committed.
            $sale = RevenueEvent::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $booked = -(int) $sale->refunds()->lockForUpdate()->sum('amount');

            $amount = min($due($booked), $sale->amount - $booked);
            if ($amount <= 0) {
                return null;
            }

            $sourceId = "{$sale->source_id}:refund:{$refundKey}";

            try {
                return RevenueEvent::create([
                    ...$sale->only(self::COPIED_TO_REFUND),
                    'source_id' => mb_strlen($sourceId) > self::TEXT_LENGTH ? 'refund:' . sha1($sourceId) : $sourceId,
                    'kind' => RevenueEvent::KIND_REFUND,
                    'refund_of_id' => $sale->id,
                    'amount' => -$amount,
                    'occurred_at' => $at,
                ]);
            } catch (UniqueConstraintViolationException) {
                return null; // this refund is in the ledger already
            }
        }, 3);
    }

    private function declareGoal(FunnelGoalConversion $conversion): RevenueEvent
    {
        return RevenueEvent::firstOrCreate(
            ['source' => RevenueEvent::SOURCE_FUNNEL_GOAL, 'source_id' => (string) $conversion->id],
            fn () => [
                'user_id' => $conversion->funnel->user_id,
                'kind' => RevenueEvent::KIND_DECLARED,
                'subscriber_id' => $conversion->subscriber_id,
                'customer_email' => $conversion->subscriber?->email
                    ? strtolower($conversion->subscriber->email)
                    : null,
                'amount' => self::toMinor($conversion->value),
                'currency' => 'PLN',
                'occurred_at' => $conversion->converted_at ?? $conversion->created_at,
                'attributed_funnel_id' => $conversion->funnel_id,
                'attribution_type' => RevenueEvent::ATTRIBUTION_FUNNEL,
                'attributed_at' => now(),
                'metadata' => ['goal_type' => $conversion->goal_type, 'funnel_step_id' => $conversion->funnel_step_id],
            ]
        );
    }

    /**
     * The contact the payment came with, if it belongs to the account; otherwise the one with the buyer's address.
     */
    private function buyer(LedgerFacts $facts): ?int
    {
        return $this->buyers->belongsToAccount($facts->ownerUserId, $facts->subscriberId)
            ? $facts->subscriberId
            : $this->buyers->match($facts->ownerUserId, $facts->customerEmail);
    }

    private function orderKey(User $owner, string $externalOrderId): string
    {
        return "{$owner->id}:{$externalOrderId}";
    }

    private function fit(?string $text): ?string
    {
        return $text === null ? null : mb_substr($text, 0, self::TEXT_LENGTH);
    }
}
