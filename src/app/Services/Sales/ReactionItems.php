<?php

namespace App\Services\Sales;

use App\Models\SalesReactionItem;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the items to react to: one per external key, open until it is resolved
 * or dismissed, and closed after that unless it is reopened by name.
 */
class ReactionItems
{
    private const NAME_LENGTH = 191;

    private const EMAIL_LENGTH = 255;

    private const URL_LENGTH = 500;

    /** A checkout session lives at most this long: a payment can answer what failed that much later. */
    private const HOURS_A_CHECKOUT_LIVES = 24;

    public function __construct(private BuyerMatcher $buyers) {}

    /**
     * Open the item of a key, or bring an open one up to date. An item of another
     * connection is returned as it is.
     *
     * A later report of the same thing may know more: the product, with its seller,
     * and the name of the buyer are filled in when the item has none.
     */
    public function open(ReactionFacts $facts): SalesReactionItem
    {
        $email = $this->whole($facts->customerEmail, self::EMAIL_LENGTH);
        $latest = [
            'amount' => $facts->amountMinor,
            'currency' => $facts->currency === null ? null : strtoupper($facts->currency),
            'due_at' => $this->local($facts->dueAt),
            'occurred_at' => $this->local($facts->occurredAt ?? now()),
        ];

        $item = SalesReactionItem::createOrFirst(['external_key' => $facts->externalKey], $latest + [
            'user_id' => $facts->ownerUserId,
            'stripe_connection_id' => $facts->connectionId,
            'source' => $facts->source,
            'kind' => $facts->kind,
            'subscriber_id' => $this->buyers->match($facts->ownerUserId, $email),
            'customer_email' => $email,
            'customer_name' => $this->cut($facts->customerName),
            'product_name' => $this->cut($facts->productName),
            'provider_url' => $this->whole($facts->providerUrl, self::URL_LENGTH),
        ]);

        if (
            !$item->wasRecentlyCreated
            && $item->state === SalesReactionItem::STATE_OPEN
            && $item->stripe_connection_id === $facts->connectionId
        ) {
            if ($item->product_name === null && ($product = $this->cut($facts->productName)) !== null) {
                $item->fill(['product_name' => $product, 'user_id' => $facts->ownerUserId]);
            }
            $item->customer_name ??= $this->cut($facts->customerName);
            // Events may arrive in any order, so an older one brings nothing newer
            if ($item->occurred_at->lte($latest['occurred_at'])) {
                $item->fill($latest);
            }
            $item->save();
        }

        return $item;
    }

    /**
     * Close the open item of a key.
     *
     * @param int|null $connectionId only an item of this connection
     * @return bool whether there was one
     */
    public function resolve(string $externalKey, string $resolution, ?int $connectionId = null): bool
    {
        return $this->close(
            SalesReactionItem::where('external_key', $externalKey)
                ->when($connectionId, fn (Builder $query) => $query->where('stripe_connection_id', $connectionId)),
            $resolution
        ) > 0;
    }

    /**
     * Open again the item of a key that was closed with this resolution. An item
     * closed in any other way stays closed.
     *
     * @return bool whether there was one
     */
    public function reopen(string $externalKey, string $resolution, int $connectionId): bool
    {
        return SalesReactionItem::where('external_key', $externalKey)
            ->where('stripe_connection_id', $connectionId)
            ->where('state', SalesReactionItem::STATE_RESOLVED)
            ->where('resolution', $resolution)
            ->update([
                'state' => SalesReactionItem::STATE_OPEN,
                'resolution' => null,
                'resolved_at' => null,
            ]) > 0;
    }

    /** Whether the connection has an item of this key, in any state. */
    public function has(string $externalKey, int $connectionId): bool
    {
        return SalesReactionItem::where('external_key', $externalKey)
            ->where('stripe_connection_id', $connectionId)
            ->exists();
    }

    /**
     * Close the open items of a connection that a payment of the same buyer, amount and
     * currency answers. What appeared more than a checkout's life after the payment was
     * made is about something else, however late the payment is seen.
     *
     * @return int how many
     */
    public function resolveMatching(
        int $connectionId,
        string $kind,
        string $email,
        int $amountMinor,
        string $resolution,
        string $currency,
        CarbonInterface $paidAt
    ): int {
        return $this->close(
            SalesReactionItem::where('stripe_connection_id', $connectionId)
                ->where('kind', $kind)
                ->whereRaw('LOWER(customer_email) = ?', [mb_strtolower(trim($email))])
                ->where('amount', $amountMinor)
                ->where('currency', strtoupper($currency))
                ->where('occurred_at', '<=', $this->local($paidAt->avoidMutation()->addHours(self::HOURS_A_CHECKOUT_LIVES))),
            $resolution
        );
    }

    /** One statement: a read before it could miss what was stored in the meantime. */
    private function close(Builder $items, string $resolution): int
    {
        return $items->where('state', SalesReactionItem::STATE_OPEN)->update([
            'state' => SalesReactionItem::STATE_RESOLVED,
            'resolution' => $resolution,
            'resolved_at' => now(),
        ]);
    }

    /** The column keeps no offset, so a time is stored as the application's own. */
    private function local(?CarbonInterface $time): ?CarbonInterface
    {
        return $time?->avoidMutation()->setTimezone(config('app.timezone'));
    }

    private function cut(?string $text): ?string
    {
        $text = mb_substr(trim((string) $text), 0, self::NAME_LENGTH);

        return $text === '' ? null : $text;
    }

    /** A cut address would be somebody else's, so what does not fit is left out. */
    private function whole(?string $text, int $length): ?string
    {
        $text = trim((string) $text);

        return $text === '' || mb_strlen($text) > $length ? null : $text;
    }
}
