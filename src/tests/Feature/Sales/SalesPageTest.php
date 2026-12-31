<?php

namespace Tests\Feature\Sales;

use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The page behind every figure of the dashboard: the ledger entries themselves, filtered the
 * way the figure was counted, and their export.
 */
class SalesPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Carbon::setTestNow('2026-11-11 12:00:00');
        $this->owner = User::factory()->create(['timezone' => 'UTC']);
    }

    public function test_the_page_lists_the_money_of_the_period_newest_first(): void
    {
        $older = $this->entry(['amount' => 5000, 'occurred_at' => '2026-11-05 10:00:00', 'product_name' => 'Ebook']);
        $newer = $this->entry(['amount' => 10000, 'occurred_at' => '2026-11-10 10:00:00', 'product_name' => 'Course']);
        $refund = $this->entry([
            'kind' => RevenueEvent::KIND_REFUND, 'refund_of_id' => $newer->id, 'amount' => -3000,
            'occurred_at' => '2026-11-10 12:00:00',
        ]);
        // Neither a declared value nor an entry before the period belongs to the list
        $this->entry(['kind' => RevenueEvent::KIND_DECLARED, 'source' => RevenueEvent::SOURCE_FUNNEL_GOAL, 'amount' => 900000]);
        $this->entry(['amount' => 70000, 'occurred_at' => '2026-09-01 10:00:00']);

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->component('Sales/Index')
            ->where('entries.data.0.id', $refund->id)
            ->where('entries.data.0.kind', 'refund')
            ->where('entries.data.0.amount', -30)
            ->where('entries.data.1.id', $newer->id)
            ->where('entries.data.1.product', 'Course')
            ->where('entries.data.2.id', $older->id)
            ->has('entries.data', 3)
            ->where('totals', [['currency' => 'PLN', 'amount' => 120, 'count' => 3]])
            ->where('filters', [
                'period' => '30', 'kind' => '', 'source' => '', 'attribution' => '', 'currency' => '', 'search' => '',
            ])
            ->where('timezone', 'UTC'));
    }

    public function test_the_list_of_a_period_holds_exactly_what_the_dashboard_counted(): void
    {
        $this->owner->update(['timezone' => 'Europe/Warsaw']);
        // Half past midnight in Warsaw on 5 November: the first day of the last seven
        $inside = $this->entry(['amount' => 10000, 'occurred_at' => '2026-11-04 23:30:00']);
        $this->entry(['amount' => 99900, 'occurred_at' => '2026-11-04 21:30:00']);

        $dashboard = $this->actingAs($this->owner)
            ->getJson(route('api.dashboard.stats', ['period' => 7]))
            ->json('sales.currencies.0.revenue');

        $this->page(['period' => 7])->assertInertia(fn (Assert $page) => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.id', $inside->id)
            ->where('totals.0.amount', $dashboard));
    }

    public function test_every_entry_of_the_account_can_be_listed(): void
    {
        $this->entry(['occurred_at' => '2024-01-01 10:00:00']);
        $this->entry(['occurred_at' => '2026-11-10 10:00:00']);

        $this->page(['period' => 'all'])->assertInertia(fn (Assert $page) => $page->has('entries.data', 2));
        $this->page(['period' => '365'])->assertInertia(fn (Assert $page) => $page->has('entries.data', 1));
    }

    public function test_the_list_narrows_by_kind_source_attribution_currency_and_words(): void
    {
        $message = Message::create([
            'user_id' => $this->owner->id, 'subject' => 'Black Friday', 'content' => '<p>Hi</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'sent',
        ]);
        $campaign = $this->entry([
            'amount' => 10000, 'attributed_message_id' => $message->id,
            'attribution_type' => RevenueEvent::ATTRIBUTION_LAST_CLICK,
            'customer_email' => 'anna@example.com', 'product_name' => 'Course',
        ]);
        $shop = $this->entry([
            'source' => RevenueEvent::SOURCE_WOOCOMMERCE, 'amount' => 2000, 'currency' => 'EUR',
            'customer_name' => 'Jan Kowalski', 'product_name' => 'Mug',
        ]);
        $refund = $this->entry(['kind' => RevenueEvent::KIND_REFUND, 'refund_of_id' => $shop->id, 'amount' => -500, 'currency' => 'EUR']);
        $declared = $this->entry(['kind' => RevenueEvent::KIND_DECLARED, 'source' => RevenueEvent::SOURCE_FUNNEL_GOAL, 'amount' => 900000]);

        // As the browser gets them: the page object as JSON
        $ids = fn (array $query) => collect(json_decode(json_encode($this->page($query)->viewData('page')), true)['props']['entries']['data'])
            ->pluck('id')->sort()->values()->all();

        $this->assertSame([$campaign->id, $shop->id], $ids(['kind' => 'sale']));
        $this->assertSame([$refund->id], $ids(['kind' => 'refund']));
        $this->assertSame([$declared->id], $ids(['kind' => 'declared']));
        $this->assertSame([$shop->id], $ids(['source' => 'woocommerce']));
        $this->assertSame([$campaign->id], $ids(['attribution' => 'attributed']));
        $this->assertSame([$shop->id, $refund->id], $ids(['attribution' => 'none']));
        $this->assertSame([$shop->id, $refund->id], $ids(['currency' => 'EUR']));
        $this->assertSame([$campaign->id], $ids(['search' => 'anna@']));
        $this->assertSame([$shop->id], $ids(['search' => 'kowal']));
        $this->assertSame([$shop->id], $ids(['search' => 'mug']));
        // What the page does not know is ignored, not refused
        $this->assertSame([$campaign->id, $shop->id, $refund->id], $ids(['kind' => 'nonsense', 'period' => 'x', 'source' => 'y']));
    }

    public function test_the_sums_follow_the_filters_and_keep_currencies_apart(): void
    {
        $this->entry(['amount' => 10000]);
        $shop = $this->entry(['source' => RevenueEvent::SOURCE_WOOCOMMERCE, 'amount' => 2000, 'currency' => 'EUR']);
        $this->entry(['kind' => RevenueEvent::KIND_REFUND, 'refund_of_id' => $shop->id, 'amount' => -500, 'currency' => 'EUR']);

        $this->page()->assertInertia(fn (Assert $page) => $page->where('totals', [
            ['currency' => 'PLN', 'amount' => 100, 'count' => 1],
            ['currency' => 'EUR', 'amount' => 15, 'count' => 2],
        ]));
        $this->page(['kind' => 'refund'])->assertInertia(fn (Assert $page) => $page->where('totals', [
            ['currency' => 'EUR', 'amount' => -5, 'count' => 1],
        ]));
    }

    public function test_the_filters_offer_only_what_the_account_has(): void
    {
        $this->entry(['source' => RevenueEvent::SOURCE_TPAY, 'currency' => 'PLN']);
        $this->entry(['source' => RevenueEvent::SOURCE_STRIPE, 'currency' => 'EUR', 'occurred_at' => '2024-01-01 10:00:00']);
        $this->entry(['source' => RevenueEvent::SOURCE_POLAR, 'currency' => 'USD', 'user_id' => User::factory()->create()->id]);

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->where('options.sources', ['stripe', 'tpay'])
            ->where('options.currencies', ['EUR', 'PLN']));
    }

    public function test_a_long_list_comes_in_pages(): void
    {
        foreach (range(1, 30) as $n) {
            $this->entry(['occurred_at' => Carbon::parse('2026-11-01 00:00:00')->addMinutes($n)]);
        }

        $this->page()->assertInertia(fn (Assert $page) => $page
            ->has('entries.data', 25)
            ->where('entries.total', 30)
            ->where('totals.0.count', 30));
        $this->page(['page' => 2])->assertInertia(fn (Assert $page) => $page->has('entries.data', 5));
    }

    public function test_the_owner_sees_the_whole_account_and_a_member_only_their_own(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id, 'timezone' => 'UTC']);
        $stranger = User::factory()->create();

        $own = $this->entry();
        $members = $this->entry(['user_id' => $member->id]);
        $this->entry(['user_id' => $stranger->id]);

        $this->page()->assertInertia(fn (Assert $page) => $page->has('entries.data', 2));
        $this->actingAs($member)->get(route('sales.index'))->assertInertia(fn (Assert $page) => $page
            ->has('entries.data', 1)
            ->where('entries.data.0.id', $members->id));
        $this->assertNotSame($own->id, $members->id);
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get(route('sales.index'))->assertRedirect(route('login'));
        $this->get(route('sales.export'))->assertRedirect(route('login'));
    }

    public function test_the_export_holds_the_filtered_entries(): void
    {
        $message = Message::create([
            'user_id' => $this->owner->id, 'subject' => 'Black Friday', 'content' => '<p>Hi</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'sent',
        ]);
        $sale = $this->entry([
            'amount' => 19900, 'occurred_at' => '2026-11-10 10:00:00',
            'customer_name' => 'Anna Nowak', 'customer_email' => 'anna@example.com', 'product_name' => 'Course',
            'payment_kind' => RevenueEvent::PAYMENT_ONE_TIME,
            'attributed_message_id' => $message->id, 'attribution_type' => RevenueEvent::ATTRIBUTION_LAST_CLICK,
        ]);
        $this->entry(['kind' => RevenueEvent::KIND_REFUND, 'refund_of_id' => $sale->id, 'amount' => -1950, 'occurred_at' => '2026-11-10 11:00:00']);
        $this->entry(['source' => RevenueEvent::SOURCE_TPAY, 'occurred_at' => '2026-11-09 10:00:00']);
        $this->entry(['user_id' => User::factory()->create()->id, 'customer_email' => 'stranger@example.com']);

        $response = $this->actingAs($this->owner)->get(route('sales.export', ['source' => 'stripe']))->assertOk();

        $this->assertStringStartsWith('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('sales-2026-11-11.csv', $response->headers->get('content-disposition'));

        $rows = $this->csv($response->streamedContent());

        $this->assertSame(
            ['Date', 'Kind', 'Buyer', 'E-mail', 'Product', 'Amount', 'Currency', 'Source', 'Payment', 'Attributed to'],
            $rows[0]
        );
        $this->assertSame(
            ['2026-11-10 11:00', 'refund', '', '', '', '-19.50', 'PLN', 'stripe', '', ''],
            $rows[1]
        );
        $this->assertSame(
            ['2026-11-10 10:00', 'sale', 'Anna Nowak', 'anna@example.com', 'Course', '199.00', 'PLN', 'stripe', 'one_time', 'Black Friday'],
            $rows[2]
        );
        $this->assertCount(3, $rows);
    }

    public function test_the_export_states_times_in_the_time_zone_of_the_user(): void
    {
        $this->owner->update(['timezone' => 'Europe/Warsaw']);
        $this->entry(['occurred_at' => '2026-11-10 23:30:00']);

        $rows = $this->csv($this->actingAs($this->owner)->get(route('sales.export'))->streamedContent());

        $this->assertSame('2026-11-11 00:30', $rows[1][0]);
    }

    public function test_a_spreadsheet_never_runs_what_a_buyer_typed(): void
    {
        $this->entry(['customer_name' => '=HYPERLINK("https://evil.example","x")', 'product_name' => '@SUM(1)', 'customer_email' => '+48@example.com']);

        $rows = $this->csv($this->actingAs($this->owner)->get(route('sales.export'))->streamedContent());

        $this->assertSame("'=HYPERLINK(\"https://evil.example\",\"x\")", $rows[1][2]);
        $this->assertSame("'+48@example.com", $rows[1][3]);
        $this->assertSame("'@SUM(1)", $rows[1][4]);
        // An amount is a number, also when it is negative
        $this->assertSame('100.00', $rows[1][5]);
    }

    private function page(array $query = []): TestResponse
    {
        return $this->actingAs($this->owner)->get(route('sales.index', $query))->assertOk();
    }

    /** @return list<list<string>> */
    private function csv(string $content): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        $lines = preg_split('/\r?\n/', trim(substr($content, 3)));

        return array_map(fn (string $line) => str_getcsv($line, ';', '"', ''), $lines);
    }

    private function entry(array $attributes = []): RevenueEvent
    {
        return RevenueEvent::create($attributes + [
            'user_id' => $this->owner->id,
            'source' => RevenueEvent::SOURCE_STRIPE,
            'source_id' => 'entry-'.++$this->sequence,
            'kind' => RevenueEvent::KIND_SALE,
            'amount' => 10000,
            'currency' => 'PLN',
            'occurred_at' => '2026-11-10 10:00:00',
        ]);
    }
}
