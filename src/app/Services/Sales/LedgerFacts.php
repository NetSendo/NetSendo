<?php

namespace App\Services\Sales;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * What the ledger needs to know about a payment, whichever gateway took it.
 * Amounts are in minor units (grosze/cents).
 */
final readonly class LedgerFacts
{
    public function __construct(
        public int $ownerUserId,
        public bool $paid, // the money came in, even if it was returned later
        public int $amountMinor,
        public string $currency,
        public int $refundedMinor, // everything returned so far
        public string $gatewayStatus,
        public ?string $customerEmail,
        public ?string $customerName,
        public ?int $subscriberId,
        public ?string $productName,
        public ?string $paymentKind, // RevenueEvent::PAYMENT_*
        public ?string $providerUrl,
        public CarbonInterface $paidAt,
        public ?CarbonInterface $refundedAt,
        public bool $fromHistory = false, // read from the past of an account, not reported as it happened
        public ?string $attributionFromSourceId = null, // the sale, of the same source, whose credit this one takes over
        public bool $countedElsewhere = false, // another entry stands for this money
        public bool $mayTwinWithOrder = false, // a shop may have reported the same money as an order
        public bool $refundFromHistory = false, // the last refund was read from the past, not reported as it happened
    ) {
    }

    /**
     * A time kept as text in transaction metadata; null when there is none or it cannot be read.
     */
    public static function time(mixed $value): ?CarbonInterface
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
