<?php

namespace App\Services\Sales;

use App\Models\CrmDeal;
use App\Models\RevenueEvent;
use App\Models\User;
use App\Models\WooCommerceSettings;
use App\Services\PolarService;
use App\Services\Stripe\StripeConnections;
use App\Services\TpayService;
use App\Support\UserPeriod;
use Illuminate\Support\Collection;

/**
 * What the account earned in a period, as the dashboard shows it.
 *
 * Revenue is money that moved: the sales of the period less its refunds. Every currency is
 * counted on its own and none is converted; the one with the most revenue leads. Values that
 * were only declared (goals of funnels, won deals) are listed beside revenue, never in it.
 * The owner sees the whole account, a team member their own entries.
 */
class SalesResults
{
    /** How many of the latest payments the dashboard lists */
    public const RECENT = 6;

    public function __construct(private readonly SalesRows $rows) {}

    public function forUser(User $user, UserPeriod $period): array
    {
        $declared = $this->declared($user, $period);

        if (! $this->money($user)->exists()) {
            return [
                'has_any' => false,
                'connected' => $this->paymentsConnected($user),
                'currencies' => [],
                'daily' => [],
                'declared' => $declared,
                'recent' => [],
            ];
        }

        $currencies = $this->currencies($user, $period);

        return [
            'has_any' => true,
            'connected' => true,
            'currencies' => $currencies,
            'daily' => $this->daily($user, $period, $currencies[0]['currency']),
            'declared' => $declared,
            'recent' => $this->rows->present(
                $this->within($this->money($user), $period->current())
                    ->orderByDesc('occurred_at')
                    ->orderByDesc('id')
                    ->limit(self::RECENT)
                    ->get()
            ),
        ];
    }

    /** @return list<array<string, mixed>> one row for each currency, the largest revenue first */
    private function currencies(User $user, UserPeriod $period): array
    {
        $now = $this->sums($user, $period->current());
        $before = $this->sums($user, $period->previous());

        $rows = $now->keys()->merge($before->keys())->unique()->map(function (string $currency) use ($now, $before) {
            $revenue = (int) ($now->get($currency)->revenue ?? 0);
            $previous = (int) ($before->get($currency)->revenue ?? 0);
            $sales = (int) ($now->get($currency)->sales ?? 0);
            $attributed = (int) ($now->get($currency)->attributed ?? 0);

            return [
                'currency' => $currency,
                'revenue' => $this->major($revenue),
                'previous' => $this->major($previous),
                // Against nothing, or against a loss, a percentage says nothing
                'trend' => $previous > 0 ? round(($revenue - $previous) / $previous * 100, 1) : null,
                'sales' => $sales,
                'sales_previous' => (int) ($before->get($currency)->sales ?? 0),
                'average' => $sales > 0 ? $this->major((int) round(($now->get($currency)->gross ?? 0) / $sales)) : 0,
                'refunds' => $this->major((int) ($now->get($currency)->refunds ?? 0)),
                'refunds_count' => (int) ($now->get($currency)->refunds_count ?? 0),
                'attributed' => $this->major($attributed),
                'unattributed' => $this->major($revenue - $attributed),
            ];
        });

        if ($rows->isEmpty()) {
            // Nothing in either period: the tiles still speak the currency the account sells in
            $last = $this->money($user)->orderByDesc('occurred_at')->orderByDesc('id')->value('currency');

            return [[
                'currency' => $last, 'revenue' => 0, 'previous' => 0, 'trend' => null,
                'sales' => 0, 'sales_previous' => 0, 'average' => 0, 'refunds' => 0, 'refunds_count' => 0,
                'attributed' => 0, 'unattributed' => 0,
            ]];
        }

        return $rows
            ->sort(fn (array $a, array $b) => [$b['revenue'], $b['previous'], $a['currency']] <=> [$a['revenue'], $a['previous'], $b['currency']])
            ->values()
            ->all();
    }

    /** Sums of a range for each currency, in minor units. A refund is a negative amount. */
    private function sums(User $user, array $range): Collection
    {
        return $this->within($this->money($user), $range)
            ->groupBy('currency')
            ->select('currency')
            ->selectRaw('SUM(amount) as revenue')
            ->selectRaw('SUM(CASE WHEN kind = ? THEN amount ELSE 0 END) as gross', [RevenueEvent::KIND_SALE])
            ->selectRaw('SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END) as sales', [RevenueEvent::KIND_SALE])
            ->selectRaw('SUM(CASE WHEN kind = ? THEN -amount ELSE 0 END) as refunds', [RevenueEvent::KIND_REFUND])
            ->selectRaw('SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END) as refunds_count', [RevenueEvent::KIND_REFUND])
            // A refund carries what its sale was attributed to, so it lowers the same side
            ->selectRaw('SUM(CASE WHEN attributed_message_id IS NOT NULL OR attributed_funnel_id IS NOT NULL THEN amount ELSE 0 END) as attributed')
            ->toBase()
            ->get()
            ->keyBy('currency');
    }

    /** @return list<float|int> revenue of one currency for each day of the period, oldest first */
    private function daily(User $user, UserPeriod $period, string $currency): array
    {
        $perDay = $this->within($this->money($user), $period->current())
            ->where('currency', $currency)
            ->selectRaw($period->dayOf('occurred_at').' as day, SUM(amount) as total')
            ->groupBy('day')
            ->toBase()
            ->pluck('total', 'day');

        return collect(range(0, $period->days - 1))
            ->map(fn (int $day) => $this->major((int) ($perDay[$period->from->addDays($day)->toDateString()] ?? 0)))
            ->all();
    }

    /**
     * Values nobody paid here: purchase goals reached in funnels and deals marked as won.
     *
     * @return array{goals: list<array>, deals: list<array>}
     */
    private function declared(User $user, UserPeriod $period): array
    {
        $goals = $this->within(RevenueEvent::query()->visibleTo($user)->declared(), $period->current())
            ->groupBy('currency')
            ->selectRaw('currency, SUM(amount) as amount, COUNT(*) as entries')
            ->orderByDesc('amount')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'currency' => $row->currency,
                'amount' => $this->major((int) $row->amount),
                'count' => (int) $row->entries,
            ]);

        // A deal is closed on a day, not at a moment
        $deals = CrmDeal::query()
            ->whereIn('user_id', $user->isAdmin() ? $user->accountUserIds() : [$user->id])
            ->where('status', 'won')
            ->whereDate('closed_at', '>=', $period->from->toDateString())
            ->whereDate('closed_at', '<=', $period->today->toDateString())
            ->groupBy('currency')
            ->selectRaw('currency, SUM(value) as amount, COUNT(*) as entries')
            ->orderByDesc('amount')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'currency' => strtoupper($row->currency ?: 'PLN'),
                'amount' => round((float) $row->amount, 2),
                'count' => (int) $row->entries,
            ]);

        return ['goals' => $goals->all(), 'deals' => $deals->all()];
    }

    /** Whether a payment could reach the ledger at all: a gateway or a shop is set up. */
    private function paymentsConnected(User $user): bool
    {
        return app(StripeConnections::class)->forAccount($user)->isNotEmpty()
            || app(PolarService::class)->isConfigured()
            || app(TpayService::class)->isConfigured()
            || WooCommerceSettings::query()
                ->whereIn('user_id', $user->accountUserIds())
                ->where('is_active', true)
                ->exists();
    }

    private function money(User $user)
    {
        return RevenueEvent::query()->visibleTo($user)->money();
    }

    private function within($query, array $range)
    {
        return $query->where('occurred_at', '>=', $range[0])->where('occurred_at', '<', $range[1]);
    }

    private function major(int $minor): float
    {
        return round($minor / 100, 2);
    }
}
