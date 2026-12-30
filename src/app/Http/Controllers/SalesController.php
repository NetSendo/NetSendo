<?php

namespace App\Http\Controllers;

use App\Models\RevenueEvent;
use App\Models\User;
use App\Services\Sales\SalesRows;
use App\Support\UserPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The ledger as a page: the entries behind every sales figure of the dashboard, filtered the
 * way the figure was counted, and their export.
 */
class SalesController extends Controller
{
    private const PERIODS = ['7', '30', '90', '365', 'all'];

    private const DEFAULT_PERIOD = '30';

    private const KINDS = [RevenueEvent::KIND_SALE, RevenueEvent::KIND_REFUND, RevenueEvent::KIND_DECLARED];

    private const SOURCES = [
        RevenueEvent::SOURCE_STRIPE, RevenueEvent::SOURCE_POLAR, RevenueEvent::SOURCE_TPAY,
        RevenueEvent::SOURCE_WOOCOMMERCE, RevenueEvent::SOURCE_SHOPIFY,
        RevenueEvent::SOURCE_PURCHASE_WEBHOOK, RevenueEvent::SOURCE_FUNNEL_GOAL,
    ];

    private const PER_PAGE = 25;

    public function index(Request $request, SalesRows $rows): Response
    {
        $user = $request->user();
        $filters = $this->filters($request);
        $query = $this->query($user, $filters);

        $entries = (clone $query)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
        $entries->setCollection(collect($rows->present($entries->getCollection())));

        return Inertia::render('Sales/Index', [
            'entries' => $entries,
            'filters' => $filters,
            'totals' => $this->totals($query),
            'options' => [
                'sources' => $this->offered($user, 'source'),
                'currencies' => $this->offered($user, 'currency'),
            ],
            'timezone' => UserPeriod::endingToday($user, 1)->timezone,
        ]);
    }

    public function export(Request $request, SalesRows $rows): StreamedResponse
    {
        $user = $request->user();
        $timezone = UserPeriod::endingToday($user, 1)->timezone;
        $query = $this->query($user, $this->filters($request))->orderByDesc('occurred_at')->orderByDesc('id');

        return response()->streamDownload(function () use ($query, $rows, $timezone) {
            $out = fopen('php://output', 'w');
            // The mark that makes a spreadsheet read the file as UTF-8
            fwrite($out, "\xEF\xBB\xBF");
            $this->line($out, array_map(fn (string $column) => __("sales.export.{$column}"), [
                'date', 'kind', 'buyer', 'email', 'product', 'amount', 'currency', 'source', 'payment', 'attributed_to',
            ]));

            $query->chunk(500, function (Collection $entries) use ($out, $rows, $timezone) {
                foreach ($rows->present($entries) as $row) {
                    $this->line($out, [
                        Carbon::parse($row['occurred_at'])->setTimezone($timezone)->format('Y-m-d H:i'),
                        $row['kind'],
                        $this->text($row['buyer'] === $row['email'] ? null : $row['buyer']),
                        $this->text($row['email']),
                        $this->text($row['product']),
                        number_format($row['amount'], 2, '.', ''),
                        $row['currency'],
                        $row['source'],
                        (string) $row['payment_kind'],
                        $this->text($row['thanks_to']['label'] ?? null),
                    ]);
                }
            });

            fclose($out);
        }, 'sales-'.now($timezone)->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** What the page does not know falls back to the default: a stale link still opens. */
    private function filters(Request $request): array
    {
        $one = fn (string $key, array $allowed, string $default = '') => in_array((string) $request->query($key), $allowed, true)
            ? (string) $request->query($key)
            : $default;

        $currency = strtoupper(trim((string) $request->query('currency')));
        $search = $request->query('search');

        return [
            'period' => $one('period', self::PERIODS, self::DEFAULT_PERIOD),
            'kind' => $one('kind', self::KINDS),
            'source' => $one('source', self::SOURCES),
            'attribution' => $one('attribution', ['attributed', 'none']),
            'currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : '',
            'search' => is_string($search) ? mb_substr(trim($search), 0, 100) : '',
        ];
    }

    /** The owner sees the whole account, a team member their own entries. */
    private function query(User $user, array $filters): Builder
    {
        $query = RevenueEvent::query()->visibleTo($user);

        // Without a chosen kind the list is money that moved, as revenue counts it
        $filters['kind'] === '' ? $query->money() : $query->where('kind', $filters['kind']);

        if ($filters['period'] !== 'all') {
            [$from, $until] = UserPeriod::endingToday($user, (int) $filters['period'])->current();
            $query->where('occurred_at', '>=', $from)->where('occurred_at', '<', $until);
        }

        if ($filters['source'] !== '') {
            $query->where('source', $filters['source']);
        }

        if ($filters['currency'] !== '') {
            $query->where('currency', $filters['currency']);
        }

        if ($filters['attribution'] === 'attributed') {
            $query->where(fn (Builder $q) => $q->whereNotNull('attributed_message_id')->orWhereNotNull('attributed_funnel_id'));
        } elseif ($filters['attribution'] === 'none') {
            $query->whereNull('attributed_message_id')->whereNull('attributed_funnel_id');
        }

        if ($filters['search'] !== '') {
            // % and _ are searched for as they are
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filters['search']).'%';
            $query->where(fn (Builder $q) => $q
                ->where('customer_email', 'like', $like)
                ->orWhere('customer_name', 'like', $like)
                ->orWhere('product_name', 'like', $like));
        }

        return $query;
    }

    /** @return list<array{currency: string, amount: float, count: int}> the largest sum first */
    private function totals(Builder $query): array
    {
        return (clone $query)
            ->groupBy('currency')
            ->selectRaw('currency, SUM(amount) as amount, COUNT(*) as entries')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'currency' => $row->currency,
                'amount' => round(((int) $row->amount) / 100, 2),
                'count' => (int) $row->entries,
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    /** @return list<string> the values of a column the account has entries for */
    private function offered(User $user, string $column): array
    {
        return RevenueEvent::query()->visibleTo($user)->distinct()->orderBy($column)->pluck($column)->all();
    }

    /** @param resource $out */
    private function line($out, array $cells): void
    {
        fputcsv($out, $cells, ';', '"', '');
    }

    /**
     * A name or a product comes from a buyer or a shop: one that starts like a formula is
     * written as text, so a spreadsheet does not run it.
     */
    private function text(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }
}
