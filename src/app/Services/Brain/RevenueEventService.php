<?php

namespace App\Services\Brain;

use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\Sales\SaleAttribution;
use App\Services\Sales\SalesLedger;
use Illuminate\Support\Facades\Log;

/**
 * Brain 2.0 Phase 2 — revenue unification + attribution.
 *
 * syncForUser() brings the sales ledger (revenue_events) up to date with the
 * platform's revenue silos, then attributes each event to the
 * campaign (last e-mail click within the attribution window) or funnel
 * that produced it.
 *
 * Sources intentionally NOT imported (to avoid double counting):
 * - pixel purchase events (analytics-grade, mirror gateway payments)
 * - affiliate conversions (mirror gateway payments via entity_type)
 */
class RevenueEventService
{
    /** Default last-click attribution window in days. */
    public const DEFAULT_ATTRIBUTION_WINDOW_DAYS = SaleAttribution::DEFAULT_WINDOW_DAYS;

    /**
     * Import the last days' revenue of a user, then attribute it.
     *
     * @return array{imported: int, attributed: int}
     */
    public function syncForUser(User $user): array
    {
        $imported = app(SalesLedger::class)->syncRecent(now()->subDays(3), $user->id)['created'];
        $attributed = $this->attributePending($user);

        if ($imported > 0 || $attributed > 0) {
            Log::info('RevenueEventService: sync complete', [
                'user_id' => $user->id,
                'imported' => $imported,
                'attributed' => $attributed,
            ]);
        }

        return ['imported' => $imported, 'attributed' => $attributed];
    }

    /**
     * Record a revenue event directly at webhook intake (WooCommerce /
     * generic purchase webhook). Idempotent per (source, source_id).
     */
    public function recordWebhookRevenue(
        User $user,
        string $source,
        string $externalOrderId,
        float $amountMajor,
        string $currency,
        ?string $customerEmail = null,
        ?int $subscriberId = null,
        array $metadata = [],
    ): ?RevenueEvent {
        try {
            return app(SalesLedger::class)->recordOrder(
                $user,
                $source,
                $externalOrderId,
                SalesLedger::toMinor($amountMajor),
                $currency,
                $customerEmail,
                $subscriberId,
                ['product_name' => $metadata['product_name'] ?? null, 'metadata' => $metadata]
            );
        } catch (\Exception $e) {
            Log::warning('RevenueEventService: webhook revenue record failed', [
                'user_id' => $user->id,
                'source' => $source,
                // Not the message: a database error quotes the values, the address among them
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
            return null;
        }
    }

    /**
     * Attribute all not-yet-attributed sales of a user.
     */
    public function attributePending(User $user): int
    {
        return app(SaleAttribution::class)->attributePending($user->id);
    }

    /**
     * @return bool true when attributed to a message
     */
    public function attribute(RevenueEvent $event): bool
    {
        return app(SaleAttribution::class)->attribute($event);
    }

    /**
     * Attribution window in days (user-overridable in Brain preferences).
     */
    public function attributionWindowDays(int $userId): int
    {
        return app(SaleAttribution::class)->windowDays($userId);
    }
}
