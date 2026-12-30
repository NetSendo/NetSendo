<?php

namespace App\Services\Sales;

use App\Models\SalesReactionItem;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the items to react to: one per external key, open until it is resolved
 * or dismissed, and closed for good after that.
 */
class ReactionItems
{
    private const NAME_LENGTH = 191;

    private const EMAIL_LENGTH = 255;

    private const URL_LENGTH = 500;

    public function __construct(private BuyerMatcher $buyers) {}

    /**
     * Open the item of a key, or bring an open one up to date. An item of another
     * connection is returned as it is.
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

        // Events may arrive in any order, so an older one changes nothing
        if (
            !$item->wasRecentlyCreated
            && $item->state === SalesReactionItem::STATE_OPEN
            && $item->stripe_connection_id === $facts->connectionId
            && $item->occurred_at->lte($latest['occurred_at'])
        ) {
            $item->update($latest);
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
     * Close the open items of a connection that the same buyer and amount left behind.
     *
     * @return int how many
     */
    public function resolveMatching(
        int $connectionId,
        string $kind,
        string $email,
        int $amountMinor,
        string $resolution
    ): int {
        return $this->close(
            SalesReactionItem::where('stripe_connection_id', $connectionId)
                ->where('kind', $kind)
                ->whereRaw('LOWER(customer_email) = ?', [mb_strtolower(trim($email))])
                ->where('amount', $amountMinor),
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
