<?php

namespace App\Services\Stripe;

use App\Models\StripeEvent;
use Closure;

/**
 * What the handling of a Stripe event did, as the journal keeps it.
 */
class EventOutcome
{
    private function __construct(
        public readonly string $state,
        public readonly ?string $reason,
        public readonly ?string $objectId,
        public readonly ?Closure $storedWith = null
    ) {}

    /**
     * @param Closure(): void $work what the journal does in the transaction that stores the outcome
     */
    public function storedWith(Closure $work): self
    {
        return new self($this->state, $this->reason, $this->objectId, $work);
    }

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
