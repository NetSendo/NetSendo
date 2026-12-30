<?php

namespace App\Services\Sales;

use App\Models\FunnelGoalConversion;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeTransaction;
use App\Models\TpayTransaction;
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

    /** What a sale is credited to. */
    private const CREDIT = [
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
        if (!$facts->paid || $facts->amountMinor <= 0 || $facts->countedElsewhere) {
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
     * Sync the gateway transactions changed since the given time (all of them
     * without one) and the declared goals reached since then. A row that fails
     * is logged and skipped.
     *
     * @return array{created: int, failed: int} entries created, rows that failed
     */
    public function syncRecent(?CarbonInterface $since = null, ?int $userId = null): array
    {
        $created = $failed = 0;

        foreach ([StripeTransaction::class, PolarTransaction::class, TpayTransaction::class] as $model) {
            $model::query()
                ->with($model === StripeTransaction::class ? ['product', 'stripeConnection'] : 'product')
                ->when($since !== null, fn ($q) => $q->where('updated_at', '>=', $since))
                ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
                ->chunkById(500, function (Collection $transactions) use (&$created, &$failed) {
                    foreach ($transactions as $transaction) {
                        try {
                            $created += count($this->syncTransaction($transaction));
                        } catch (Throwable $e) {
                            $failed++;
                            // Not the message: a database error quotes the values, the address among them
                            Log::warning('SalesLedger: transaction not recorded', [
                                'source' => $transaction->ledgerSource(),
                                'transaction_id' => $transaction->id,
                                'exception' => $e::class,
                                'code' => $e->getCode(),
                            ]);
                        }
                    }
                });
        }

        $goals = $this->syncDeclaredGoals($since, $userId);

        return ['created' => $created + $goals['created'], 'failed' => $failed + $goals['failed']];
    }

    /**
     * Look again for the contact behind entries that have none, the ones
     * checked longest ago first. Their attribution stays as it is.
     *
     * @return int number of entries given a contact
     */
    public function attachLateBuyers(int $limit = 200): int
    {
        $entries = RevenueEvent::money()
            ->whereNull('subscriber_id')
            ->whereRaw("TRIM(customer_email) <> ''") // drops NULL as well
            ->orderByRaw('buyer_checked_at IS NOT NULL')
            ->orderBy('buyer_checked_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $attached = 0;
        foreach ($entries as $entry) {
            try {
                $subscriberId = $this->buyers->match($entry->user_id, $entry->customer_email);
                if ($subscriberId) {
                    $attached += $this->attachBuyer($entry->refund_of_id ?? $entry->id, $subscriberId);
                }
            } catch (Throwable $e) {
                Log::warning('SalesLedger: buyer not attached', [
                    'entry_id' => $entry->id,
                    'exception' => $e::class,
                    'code' => $e->getCode(),
                ]);
            }

            // Also after a failure, so that one entry cannot hold up the queue
            RevenueEvent::whereKey($entry->id)->update(['buyer_checked_at' => now()]);
        }

        return $attached;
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
     * in for it, so two equal refunds of one order count as one. A refund
     * stated in another currency than the order is not booked.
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
        ?string $currency = null,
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

        if ($currency !== null && strcasecmp($currency, $sale->currency) !== 0) {
            Log::warning('SalesLedger: refund in another currency not booked', [
                'user_id' => $owner->id,
                'entry_id' => $sale->id,
                'sale_currency' => $sale->currency,
                'refund_currency' => strtoupper($currency),
            ]);

            return null;
        }

        $this->attribution->attribute($sale);

        return $this->bookRefund($sale, $refundKey ?? (string) $refundMinor, $at ?? now(), fn () => $refundMinor);
    }

    /**
     * Copy the values of purchase goals reached in funnels. Nobody paid them
     * here, so they are declared amounts, not money.
     *
     * @return array{created: int, failed: int} entries created, goals that failed
     */
    public function syncDeclaredGoals(?CarbonInterface $since = null, ?int $userId = null): array
    {
        $created = $failed = 0;

        FunnelGoalConversion::with(['funnel', 'subscriber'])
            ->where('goal_type', 'purchase')
            ->where('value', '>', 0)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->when($userId !== null, fn ($q) => $q->whereHas('funnel', fn ($f) => $f->where('user_id', $userId)))
            ->chunkById(500, function (Collection $conversions) use (&$created, &$failed) {
                foreach ($conversions as $conversion) {
                    try {
                        if ($this->declareGoal($conversion)->wasRecentlyCreated) {
                            $created++;
                        }
                    } catch (Throwable $e) {
                        $failed++;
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

        return ['created' => $created, 'failed' => $failed];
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

    /**
     * Whether a value from outside fits the currency column: three ASCII letters.
     */
    public static function isCurrencyCode(mixed $code): bool
    {
        return is_string($code) && preg_match('/^[A-Za-z]{3}\z/', $code) === 1;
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
                'occurred_at' => $this->local($facts->paidAt),
                'metadata' => $metadata,
                'from_history' => $facts->fromHistory,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Booked by another process after a surrounding transaction took its
            // snapshot: on MySQL only a locking read sees that entry
            $sale = RevenueEvent::where($key)->lockForUpdate()->firstOrFail();
        }

        // Also an older entry nobody attributed yet: its refunds copy the result
        $this->credit($sale, $facts);

        return $sale;
    }

    /**
     * @param Closure(int): int $due amount to refund, given what is booked as refunded already
     */
    private function bookRefund(RevenueEvent $sale, string $refundKey, CarbonInterface $at, Closure $due): ?RevenueEvent
    {
        // Retried: on MySQL the locking read of a sale without refunds locks the gap up to the
        // next refunded sale, so any two first refunds at the same moment can deadlock. Inside
        // an outer transaction only that one can retry, so it needs attempts too.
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
                    'occurred_at' => $this->local($at),
                ]);
            } catch (UniqueConstraintViolationException) {
                return null; // this refund is in the ledger already
            }
        }, 3);
    }

    /**
     * The sale first: a refund booked meanwhile waits for its lock and copies the contact.
     */
    private function attachBuyer(int $saleId, int $subscriberId): int
    {
        return DB::transaction(function () use ($saleId, $subscriberId) {
            $buyer = ['subscriber_id' => $subscriberId];

            return RevenueEvent::whereKey($saleId)->whereNull('subscriber_id')->update($buyer)
                + RevenueEvent::where('refund_of_id', $saleId)->whereNull('subscriber_id')->update($buyer);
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
        $key = "{$owner->id}:{$externalOrderId}";

        // An order number has no length limit of its own, the column has
        return mb_strlen($key) > self::TEXT_LENGTH ? "{$owner->id}:" . sha1($externalOrderId) : $key;
    }

    /**
     * The column keeps no offset, so a time is stored as the application's own.
     */
    private function local(CarbonInterface $time): CarbonInterface
    {
        return $time->avoidMutation()->setTimezone(config('app.timezone'));
    }

    private function fit(?string $text): ?string
    {
        return $text === null ? null : mb_substr($text, 0, self::TEXT_LENGTH);
    }

    /**
     * Bring the entry of a transaction, and its refunds, in line with what is
     * known about the payment now: its owner, buyer, product and kind. Without
     * an entry nothing happens.
     *
     * The credit is worked out again when the owner or the contact changes, and
     * when it comes from another sale.
     */
    public function correctSale(LedgerTransaction $transaction): void
    {
        $facts = $transaction->ledgerFacts();

        DB::transaction(function () use ($transaction, $facts) {
            $sale = RevenueEvent::sales()
                ->where('source', $transaction->ledgerSource())
                ->where('source_id', (string) $transaction->getKey())
                ->lockForUpdate()
                ->first();
            if (!$sale) {
                return;
            }

            $sale->fill([
                'user_id' => $facts->ownerUserId,
                'customer_email' => $facts->customerEmail ? strtolower($facts->customerEmail) : $sale->customer_email,
                'customer_name' => $this->fit($facts->customerName) ?? $sale->customer_name,
                'product_name' => $this->fit($facts->productName),
                'payment_kind' => $facts->paymentKind,
            ]);
            // A contact found later than the payment stays, unless the owner or the buyer is another one
            $sale->subscriber_id = $this->buyer($facts)
                ?? ($sale->isDirty(['user_id', 'customer_email']) ? null : $sale->subscriber_id);

            if ($sale->isDirty(['user_id', 'subscriber_id']) || $facts->attributionFromSourceId !== null) {
                $sale->fill(array_fill_keys(self::CREDIT, null));
                $this->credit($sale, $facts);
            }
            $sale->save();

            $sale->refunds()->update($sale->only(self::COPIED_TO_REFUND));
        }, 3);
    }

    /**
     * Find out what led to a sale: the renewal of a subscription is credited
     * like the sale named in the facts, any other like the last click before it.
     */
    private function credit(RevenueEvent $sale, LedgerFacts $facts): void
    {
        if ($sale->attribution_type === null && $facts->attributionFromSourceId !== null) {
            $named = RevenueEvent::sales()
                ->where('source', $sale->source)
                ->where('source_id', $facts->attributionFromSourceId)
                ->first();

            if ($named && !$named->is($sale)) {
                $this->attribution->attribute($named);
                $sale->fill($named->only(self::CREDIT))->save();

                return;
            }
        }

        $this->attribution->attribute($sale);
    }
}
