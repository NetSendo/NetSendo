<?php

namespace App\Services\Stripe;

use App\Models\StripeEvent;

/**
 * What the handling of a Stripe event did, as the journal keeps it.
 */
class EventOutcome
{
    private function __construct(
        public readonly string $state,
        public readonly ?string $reason,
        public readonly ?string $objectId
    ) {}

    public static function accepted(?string $objectId = null): self
    {
        return new self(StripeEvent::STATE_ACCEPTED, null, $objectId);
    }

    /** @param string $reason one of the StripeEvent::REASON_* values */
    public static function skipped(string $reason, ?string $objectId = null): self
    {
        return new self(StripeEvent::STATE_SKIPPED, $reason, $objectId);
    }
}
