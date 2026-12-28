<?php

namespace App\Services\Brain;

use App\Models\PolarTransaction;
use App\Models\RevenueEvent;
use App\Models\StripeTransaction;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\Sales\SaleAttribution;
use App\Services\Sales\SalesLedger;
use Illuminate\Support\Facades\Log;

/**
 * Brain 2.0 Phase 2 — revenue unification + attribution.
 *
 * syncForUser() incrementally imports completed payments from the platform's
 * revenue silos into revenue_events, then attributes each event to the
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
     * Import new revenue from all sources for a user, then attribute it.
     *
     * @return array{imported: int, attributed: int}
     */
    public function syncForUser(User $user): array
    {
        $imported = 0;
        $imported += $this->syncGateway($user, StripeTransaction::class, RevenueEvent::SOURCE_STRIPE);
        $imported += $this->syncGateway($user, PolarTransaction::class, RevenueEvent::SOURCE_POLAR);
        $imported += $this->syncGateway($user, TpayTransaction::class, RevenueEvent::SOURCE_TPAY);
        $imported += $this->syncFunnelGoals($user);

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
     * Incrementally import completed transactions from a gateway table.
     * Gateways store MINOR units already; source_id = numeric row id.
     */
    protected function syncGateway(User $user, string $modelClass, string $source): int
    {
        try {
            $lastImportedId = (int) RevenueEvent::forUser($user->id)
                ->where('source', $source)
                ->max('source_id');

            $rows = $modelClass::where('user_id', $user->id)
                ->where('status', 'completed')
                ->where('id', '>', $lastImportedId)
                ->orderBy('id')
                ->limit(500)
                ->get();

            $count = 0;
            foreach ($rows as $row) {
                RevenueEvent::firstOrCreate(
                    ['source' => $source, 'source_id' => (string) $row->id],
                    [
                        'user_id' => $user->id,
                        'subscriber_id' => $row->subscriber_id,
                        'customer_email' => $row->customer_email ? strtolower($row->customer_email) : null,
                        'amount' => (int) $row->amount,
                        'currency' => strtoupper($row->currency ?? 'PLN'),
                        'occurred_at' => $row->created_at,
                        'metadata' => ['gateway_status' => $row->status],
                    ]
                );
                $count++;
            }

            return $count;
        } catch (\Exception $e) {
            Log::warning("RevenueEventService: {$source} sync failed", [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * Import purchase-type funnel goal conversions as declared values.
     */
    protected function syncFunnelGoals(User $user): int
    {
        try {
            return app(SalesLedger::class)->syncDeclaredGoals(null, $user->id);
        } catch (\Exception $e) {
            Log::warning('RevenueEventService: funnel goal sync failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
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
                'error' => $e->getMessage(),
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
