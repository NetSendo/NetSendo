<?php

namespace App\Services\Sales;

use App\Models\FunnelGoalConversion;
use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeTransaction;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\Brain\Projects\SaleProject;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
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
    /** How far apart a shop order and its payment at the gateway may be. */
    public const TWIN_WINDOW_MINUTES = 15;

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
        'brain_project_id',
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

        return $facts->mayTwinWithOrder && $transaction instanceof TwinsWithOrders
            ? $this->syncUnlessOrdered($transaction)
            : $this->bookTransaction($transaction, $facts);
    }

    /**
     * @return list<RevenueEvent> entries created in this call
     */
    private function bookTransaction(LedgerTransaction $transaction, LedgerFacts $facts): array
    {
        $sale = $this->bookSale(
            $transaction->ledgerSource(),
            (string) $transaction->getKey(),
            $facts,
            ['gateway_status' => $facts->gatewayStatus],
            $transaction->ledgerProduct()
        );
        $created = $sale->wasRecentlyCreated ? [$sale] : [];

        if ($facts->refundedMinor > 0) {
            // The gateway gives the sum of all refunds, the ledger books the increase
            $refund = $this->bookRefund(
                $sale,
                (string) $facts->refundedMinor,
                $facts->refundedAt ?? now(),
                fn (int $booked) => $facts->refundedMinor - $booked,
                $facts->refundFromHistory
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
     * the ledger is returned as it is. A new one takes the place of the entry
     * of its payment at the gateway, if there is one.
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

        return DB::transaction(function () use ($owner, $source, $externalOrderId, $facts, $details) {
            $this->lockAccount($owner->getAdminUserId());
            $order = $this->bookSale($source, $this->orderKey($owner, $externalOrderId), $facts, $details['metadata'] ?? null);

            if ($order->wasRecentlyCreated && in_array($source, RevenueEvent::ORDER_SOURCES, true)) {
                $this->replacePayment($order);
            }

            return $order;
        }, 3);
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

    private function bookSale(string $source, string $sourceId, LedgerFacts $facts, ?array $metadata, ?Model $product = null): RevenueEvent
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
        // After the attribution: without a product the campaign decides
        SaleProject::settleQuietly($sale, $product);

        return $sale;
    }

    /**
     * @param Closure(int): int $due amount to refund, given what is booked as refunded already
     */
    private function bookRefund(
        RevenueEvent $sale,
        string $refundKey,
        CarbonInterface $at,
        Closure $due,
        bool $fromHistory = false
    ): ?RevenueEvent {
        // Retried: on MySQL the locking read of a sale without refunds locks the gap up to the
        // next refunded sale, so any two first refunds at the same moment can deadlock. Inside
        // an outer transaction only that one can retry, so it needs attempts too.
        return DB::transaction(function () use ($sale, $refundKey, $at, $due, $fromHistory) {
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
                    'from_history' => $fromHistory,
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

            // One by one: a refund that is right already is not written again
            foreach ($sale->refunds()->lockForUpdate()->get() as $refund) {
                $refund->fill($sale->only(self::COPIED_TO_REFUND))->save();
            }
        }, 3);
    }

    /**
     * Date the entry of a transaction at the time of the payment, once that is known. Its
     * refunds stay at their own time. Without an entry nothing happens.
     */
    public function dateSale(LedgerTransaction $transaction): void
    {
        RevenueEvent::sales()
            ->where('source', $transaction->ledgerSource())
            ->where('source_id', (string) $transaction->getKey())
            ->first()
            ?->update(['occurred_at' => $this->local($transaction->ledgerFacts()->paidAt)]);
    }

    /**
     * Find out what led to a sale: the renewal of a subscription is credited
     * like the sale named in the facts, any other like the last click before it.
     */
    private function credit(RevenueEvent $sale, LedgerFacts $facts): void
    {
        if ($sale->attribution_type === null && $facts->attributionFromSourceId !== null) {
            $named = $this->saleNamedIn($facts, $sale->source);

            if ($named && !$named->is($sale)) {
                $this->attribution->attribute($named);
                $sale->fill($named->only(self::CREDIT))->save();

                return;
            }
        }

        $this->attribution->attribute($sale);
    }

    /**
     * Let one writer at a time decide in an account whether an order and a
     * payment are one sale. Held until the surrounding transaction ends.
     *
     * A transaction that also writes gateway rows calls this first: an insert
     * takes a shared lock on its user, and two of those cannot both be raised.
     *
     * @param int $ownerId the owner of the account, looked up before the transaction. Never
     *                     a team member: everybody has to lock the same row, and only that one
     */
    public function lockAccount(int $ownerId): void
    {
        User::whereKey($ownerId)->lockForUpdate()->value('id');
    }

    /**
     * Take a payment out of the order it is counted in, because it turned out to
     * be for something else. It can be booked then. The order keeps only the credit
     * it earns by itself, and takes the place of another payment it fits.
     *
     * The caller holds the lock of the account and has saved what the payment is
     * for, so that the order does not take the same one again.
     */
    public function separateFromOrder(StripeTransaction $payment): void
    {
        $order = RevenueEvent::whereKey($payment->counted_in_revenue_event_id)->lockForUpdate()->first();
        $payment->markCountedIn(null);
        if ($order) {
            $metadata = $order->metadata ?? [];
            unset($metadata['stripe_transaction_id']);
            $order->fill(['metadata' => $metadata ?: null, ...array_fill_keys(self::CREDIT, null)]);
            $this->attribution->attribute($order);
            $order->save();
            $order->refunds()->update($order->only(self::CREDIT));

            $this->replacePayment($order);
        }

        DB::afterCommit(fn () => Log::info('SalesLedger: payment no longer counted as a shop order', [
            'transaction_id' => $payment->id,
            'entry_id' => $order?->id,
        ]));
    }

    /**
     * Book a payment, unless a shop reported it as an order. A payment that has
     * an entry already keeps it.
     *
     * @return list<RevenueEvent> entries created in this call
     */
    private function syncUnlessOrdered(LedgerTransaction&TwinsWithOrders $transaction): array
    {
        $ownerId = User::accountUserIdsOf($transaction->ledgerFacts()->ownerUserId)[0];

        return DB::transaction(function () use ($transaction, $ownerId) {
            $this->lockAccount($ownerId);

            // The row as it is now: an order may have taken the payment over since it was read
            $transaction->setRawAttributes(
                $transaction->newQuery()->whereKey($transaction->getKey())->lockForUpdate()->firstOrFail()->getAttributes(),
                true
            );
            $facts = $transaction->ledgerFacts();
            if ($facts->countedElsewhere) {
                return [];
            }

            // Asked without a lock first, which most repeated runs end with. A locking read of
            // a missing entry would lock the gap where other new payments are to be inserted.
            if ($facts->mayTwinWithOrder && !$this->hasEntry($transaction)) {
                $order = $this->orderPaidWith($facts);
                if ($order && !$this->hasEntry($transaction, lock: true)) {
                    $this->join($order, $transaction, $this->saleNamedIn($facts, $transaction->ledgerSource()));

                    return [];
                }
            }

            return $this->bookTransaction($transaction, $facts);
        }, 3);
    }

    /** The order without a payment that this one fits. */
    private function orderPaidWith(LedgerFacts $facts): ?RevenueEvent
    {
        return $this->twins(
            RevenueEvent::ORDER_SOURCES,
            $facts->ownerUserId,
            $facts->customerEmail,
            $facts->amountMinor,
            $facts->currency ?: 'PLN',
            $facts->paidAt
        )->first(fn (RevenueEvent $order) => !isset($order->metadata['stripe_transaction_id']));
    }

    /**
     * Remove the entry of the payment a new order fits: the order stands for the
     * money. An entry with refunds stays, they would go with it.
     */
    private function replacePayment(RevenueEvent $order): void
    {
        $entries = $this->twins(
            [RevenueEvent::SOURCE_STRIPE],
            $order->user_id,
            $order->customer_email,
            $order->amount,
            $order->currency,
            $order->occurred_at
        );

        foreach ($entries as $entry) {
            $payment = StripeTransaction::whereKey($entry->source_id)->lockForUpdate()->first();
            $facts = $payment?->ledgerFacts();
            if (!$facts?->mayTwinWithOrder
                || $facts->countedElsewhere
                || $entry->refunds()->lockForUpdate()->first()) {
                continue;
            }

            $entry->delete();
            $this->join($order, $payment, $entry);

            return;
        }
    }

    /**
     * Sales of the account to the same buyer, of the same amount and at about
     * the same time, the oldest first. Without an address there are none.
     *
     * Read with a lock: inside an outer transaction a plain read on MySQL may
     * miss the ones just committed.
     *
     * @param list<string> $sources
     * @return Collection<int, RevenueEvent>
     */
    private function twins(
        array $sources,
        int $userId,
        ?string $email,
        int $amountMinor,
        string $currency,
        CarbonInterface $at
    ): Collection {
        $email = strtolower((string) $email);
        if ($email === '') {
            return new Collection();
        }

        return RevenueEvent::sales()
            ->whereIn('source', $sources)
            ->whereIn('user_id', User::accountUserIdsOf($userId))
            ->where('customer_email', $email)
            ->where('amount', $amountMinor)
            ->where('currency', strtoupper($currency))
            ->between(
                $this->local($at)->subMinutes(self::TWIN_WINDOW_MINUTES),
                $this->local($at)->addMinutes(self::TWIN_WINDOW_MINUTES)
            )
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            // MySQL takes letters with and without an accent for the same
            ->filter(fn (RevenueEvent $sale) => $sale->customer_email === $email);
    }

    private function hasEntry(LedgerTransaction $transaction, bool $lock = false): bool
    {
        return RevenueEvent::where('source', $transaction->ledgerSource())
            ->where('source_id', (string) $transaction->getKey())
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first() !== null;
    }

    /**
     * The sale whose credit a payment takes over. When its payment is counted in
     * a shop order, that is the order.
     */
    private function saleNamedIn(LedgerFacts $facts, string $source): ?RevenueEvent
    {
        if ($facts->attributionFromSourceId === null) {
            return null;
        }

        $named = RevenueEvent::sales()
            ->where('source', $source)
            ->where('source_id', $facts->attributionFromSourceId)
            ->first();

        return $named ?? ($source !== RevenueEvent::SOURCE_STRIPE ? null : RevenueEvent::sales()
            ->whereIn('id', StripeTransaction::whereKey($facts->attributionFromSourceId)->select('counted_in_revenue_event_id'))
            ->first());
    }

    /**
     * @param RevenueEvent|null $credited the sale that says what led to the payment. An order
     *                                    with no click of its own takes its credit over
     */
    private function join(RevenueEvent $order, LedgerTransaction&TwinsWithOrders $transaction, ?RevenueEvent $credited): void
    {
        if ($credited && in_array($order->attribution_type, [null, RevenueEvent::ATTRIBUTION_NONE], true)) {
            if ($credited->exists) {
                $this->attribution->attribute($credited);
            }
            $order->fill($credited->only(self::CREDIT))->save();
            $order->refunds()->update($order->only(self::CREDIT));
        }

        $order->update(['metadata' => [...$order->metadata ?? [], 'stripe_transaction_id' => $transaction->getKey()]]);
        $transaction->markCountedIn($order);

        DB::afterCommit(fn () => Log::info('SalesLedger: payment counted as a shop order', [
            'source' => $transaction->ledgerSource(),
            'transaction_id' => $transaction->getKey(),
            'entry_id' => $order->id,
        ]));
    }
}
