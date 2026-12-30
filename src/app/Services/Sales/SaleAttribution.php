<?php

namespace App\Services\Sales;

use App\Models\AiBrainSettings;
use App\Models\EmailClick;
use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\Brain\Projects\SaleProject;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Credits a sale in the ledger to the e-mail that led to it.
 */
class SaleAttribution
{
    /** Default last-click attribution window in days. */
    public const DEFAULT_WINDOW_DAYS = 7;

    public function __construct(private BuyerMatcher $buyers)
    {
    }

    /**
     * Attribute one event: last e-mail click by the same subscriber within
     * the attribution window before the purchase wins the credit.
     *
     * @return bool true when attributed to a message
     */
    public function attribute(RevenueEvent $event): bool
    {
        if ($event->attribution_type !== null) {
            return $event->attributed_message_id !== null;
        }

        // Backfill subscriber by e-mail if missing
        if (!$event->subscriber_id) {
            $subscriberId = $this->buyers->match($event->user_id, $event->customer_email);
            if ($subscriberId) {
                $event->subscriber_id = $subscriberId;
            }
        }

        if (!$event->subscriber_id) {
            $event->fill(['attribution_type' => RevenueEvent::ATTRIBUTION_NONE, 'attributed_at' => now()])->save();
            return false;
        }

        $windowDays = $this->windowDays($event->user_id);
        // Anyone on the team may have sent the e-mail that sold
        $accountUserIds = User::accountUserIdsOf($event->user_id);

        $lastClick = EmailClick::where('subscriber_id', $event->subscriber_id)
            ->whereHas('message', fn ($q) => $q->whereIn('user_id', $accountUserIds))
            ->where('clicked_at', '<=', $event->occurred_at)
            ->where('clicked_at', '>=', $event->occurred_at->copy()->subDays($windowDays))
            ->orderByDesc('clicked_at')
            ->first();

        if ($lastClick) {
            $event->fill([
                'attributed_message_id' => $lastClick->message_id,
                'attribution_type' => RevenueEvent::ATTRIBUTION_LAST_CLICK,
                'attributed_at' => now(),
            ])->save();
            // The campaign may decide the sale's project, and only now is it known
            app(SaleProject::class)->settle($event);
            return true;
        }

        $event->fill(['attribution_type' => RevenueEvent::ATTRIBUTION_NONE, 'attributed_at' => now()])->save();
        return false;
    }

    /**
     * Attribute not-yet-attributed sales, of one user or of everyone.
     * Refunds and declared values are left alone.
     */
    public function attributePending(?int $userId = null, int $limit = 500): int
    {
        $events = RevenueEvent::sales()
            ->unattributed()
            ->when($userId !== null, fn ($q) => $q->forUser($userId))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $attributed = 0;
        foreach ($events as $event) {
            try {
                if ($this->attribute($event)) {
                    $attributed++;
                }
            } catch (Throwable $e) {
                // It stays unattributed; the others must not wait for it
                Log::warning('SaleAttribution: entry not attributed', [
                    'entry_id' => $event->id,
                    'exception' => $e::class,
                    'code' => $e->getCode(),
                ]);
            }
        }

        return $attributed;
    }

    /**
     * Attribution window in days (user-overridable in Brain preferences).
     */
    public function windowDays(int $userId): int
    {
        try {
            $settings = AiBrainSettings::getForUser($userId);
            $days = (int) (($settings->preferences ?? [])['attribution_window_days'] ?? 0);
            return $days > 0 ? min(90, $days) : self::DEFAULT_WINDOW_DAYS;
        } catch (\Exception $e) {
            return self::DEFAULT_WINDOW_DAYS;
        }
    }
}
