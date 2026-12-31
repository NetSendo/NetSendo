<?php

namespace App\Services\Sales;

use Carbon\CarbonInterface;

/**
 * What a payment provider says about something to react to.
 */
final readonly class ReactionFacts
{
    public function __construct(
        public int $ownerUserId,
        public string $source,
        public string $kind, // SalesReactionItem::KIND_*
        public string $externalKey, // one item per key
        public ?int $connectionId = null,
        public ?string $customerEmail = null,
        public ?string $customerName = null,
        public ?string $productName = null,
        public ?int $amountMinor = null,
        public ?string $currency = null,
        public ?CarbonInterface $dueAt = null,
        public ?string $providerUrl = null,
        public ?CarbonInterface $occurredAt = null,
    ) {}
}
