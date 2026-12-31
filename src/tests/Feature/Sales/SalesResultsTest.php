<?php

namespace Tests\Feature\Sales;

use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\StripeConnection;
use App\Models\User;
use App\Models\WooCommerceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The dashboard opens with money: what the account earned in the period, compared with the
 * period before, split by what brought the sale, and the latest payments.
 */
class SalesResultsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-11 12:00:00');
        $this->owner = User::factory()->create(['timezone' => 'UTC']);
    }

    public function test_revenue_is_the_sales_of_the_period_less_its_refunds(): void
    {
        $sale = $this->entry(['amount' => 10000, 'occurred_at' => '2026-11-10 10:00:00']);
        $this->entry(['amount' => 5000, 'occurred_at' => '2026-11-05 10:00:00']);
        $this->refund($sale, 3000, '2026-11-09 10:00:00');
        // The 30 days before: 13 September to 12 October
        $this->entry(['amount' => 99900, 'occurred_at' => '2026-10-01 10:00:00']);
        // Older than both periods
        $this->entry(['amount' => 777700, 'occurred_at' => '2026-08-01 10:00:00']);

        $sales = $this->sales();

        $this->assertTrue($sales['has_any']);
        $this->assertCount(1, $sales['currencies']);
        $this->assertSame([
            'currency' => 'PLN',
            'revenue' => 120,
            'previous' => 999,
            'trend' => -88,
            'sales' => 2,
            'sales_previous' => 1,
            'average' => 75,
            'refunds' => 30,
            'refunds_count' => 1,
            'attributed' => 0,
            'unattributed' => 120,
        ], $sales['currencies'][0]);
    }

    public function test_a_change_is_stated_only_against_a_period_with_revenue(): void
    {
        $this->entry(['amount' => 10000]);

        $this->assertNull($this->sales()['currencies'][0]['trend']);
    }

    public function test_currencies_are_never_added_up_and_the_largest_comes_first(): void
    {
        $this->entry(['amount' => 10000, 'currency' => 'PLN']);
        $this->entry(['amount' => 50000, 'currency' => 'EUR']);
        $this->entry(['amount' => 2500, 'currency' => 'EUR']);

        $currencies = $this->sales()['currencies'];

        $this->assertSame(['EUR', 'PLN'], array_column($currencies, 'currency'));
        $this->assertSame([525, 100], array_column($currencies, 'revenue'));
        $this->assertSame([2, 1], array_column($currencies, 'sales'));
    }

    public function test_a_declared_value_and_a_won_deal_stay_outside_revenue(): void
    {
        $this->entry(['amount' => 10000]);
        $this->entry([
            'kind' => RevenueEvent::KIND_DECLARED, 'source' => RevenueEvent::SOURCE_FUNNEL_GOAL, 'amount' => 500000,
        ]);
        $this->deal(2000, 'EUR', 'won', '2026-11-08');
        $this->deal(700, 'EUR', 'won', '2026-11-11');
        // Not in the period, and not won
        $this->deal(9000, 'EUR', 'won', '2026-09-01');
        $this->deal(4000, 'EUR', 'open', null);

        $sales = $this->sales();

        $this->assertSame(100, $sales['currencies'][0]['revenue']);
        $this->assertSame([
            'goals' => [['currency' => 'PLN', 'amount' => 5000, 'count' => 1]],
            'deals' => [['currency' => 'EUR', 'amount' => 2700, 'count' => 2]],
        ], $sales['declared']);
    }

    public function test_revenue_is_split_by_what_brought_the_sale_and_a_refund_follows_its_sale(): void
    {
        $message = $this->message('Black Friday');
        $fromCampaign = $this->entry([
            'amount' => 10000,
            'attributed_message_id' => $message->id,
            'attribution_type' => RevenueEvent::ATTRIBUTION_LAST_CLICK,
        ]);
        $this->entry([
            'amount' => 2000, 'attributed_funnel_id' => 7, 'attribution_type' => RevenueEvent::ATTRIBUTION_FUNNEL,
        ]);
        $this->entry(['amount' => 6000, 'attribution_type' => RevenueEvent::ATTRIBUTION_NONE]);
        $this->refund($fromCampaign, 4000, '2026-11-10 11:00:00');

        $row = $this->sales()['currencies'][0];

        $this->assertSame(140, $row['revenue']);
        $this->assertSame(80, $row['attributed']);
        $this->assertSame(60, $row['unattributed']);
    }

    public function test_the_main_currency_has_one_value_for_each_day(): void
    {
        $this->entry(['amount' => 10000, 'occurred_at' => '2026-11-05 08:00:00']);
        $this->entry(['amount' => 2000, 'occurred_at' => '2026-11-05 20:00:00']);
        $sale = $this->entry(['amount' => 5000, 'occurred_at' => '2026-11-11 09:00:00']);
        $this->refund($sale, 1000, '2026-11-11 10:00:00');
        // Another currency is not drawn on the line of the main one
        $this->entry(['amount' => 100, 'currency' => 'EUR', 'occurred_at' => '2026-11-06 08:00:00']);

        $sales = $this->sales(period: 7);

        $this->assertSame([120, 0, 0, 0, 0, 0, 40], $sales['daily']);
    }

    public function test_days_are_the_calendar_days_of_the_user(): void
    {
        $this->owner->update(['timezone' => 'Europe/Warsaw']);
        // Half past midnight in Warsaw on 5 November, the first day of the week shown
        $this->entry(['amount' => 10000, 'occurred_at' => '2026-11-04 23:30:00']);
        // Half past ten in the evening of the day before
        $this->entry(['amount' => 99900, 'occurred_at' => '2026-11-04 21:30:00']);

        $sales = $this->sales(period: 7);

        $this->assertSame(100, $sales['currencies'][0]['revenue']);
        $this->assertSame(100, $sales['daily'][0]);
    }

    public function test_the_latest_payments_name_the_buyer_the_product_and_what_brought_them(): void
    {
        $message = $this->message('Black Friday');
        $subscriber = Subscriber::create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);

        $this->entry(['amount' => 1000, 'occurred_at' => '2026-11-03 10:00:00', 'customer_email' => 'old@example.com']);
        $sale = $this->entry([
            'amount' => 19900,
            'occurred_at' => '2026-11-10 10:00:00',
            'customer_name' => 'Anna Nowak',
            'customer_email' => 'anna@example.com',
            'subscriber_id' => $subscriber->id,
            'product_name' => 'Course',
            'payment_kind' => RevenueEvent::PAYMENT_ONE_TIME,
            'attributed_message_id' => $message->id,
            'attribution_type' => RevenueEvent::ATTRIBUTION_LAST_CLICK,
            'provider_url' => 'https://dashboard.stripe.com/payments/pi_1',
        ]);
        $this->entry(['amount' => 500, 'occurred_at' => '2026-09-01 10:00:00', 'customer_email' => 'outside@example.com']);

        $recent = $this->sales()['recent'];

        $this->assertSame(['anna@example.com', 'old@example.com'], array_column($recent, 'email'));
        $this->assertSame([
            'id' => $sale->id,
            'kind' => 'sale',
            'occurred_at' => '2026-11-10T10:00:00+00:00',
            'buyer' => 'Anna Nowak',
            'email' => 'anna@example.com',
            'subscriber_id' => $subscriber->id,
            'product' => 'Course',
            'amount' => 199,
            'currency' => 'PLN',
            'source' => 'stripe',
            'payment_kind' => 'one_time',
            'thanks_to' => ['type' => 'message', 'id' => $message->id, 'label' => 'Black Friday'],
            'provider_url' => 'https://dashboard.stripe.com/payments/pi_1',
        ], $recent[0]);
        $this->assertNull($recent[1]['thanks_to']);
        $this->assertSame('old@example.com', $recent[1]['buyer']);
    }

    public function test_only_the_latest_payments_are_listed(): void
    {
        foreach (range(1, 9) as $hour) {
            $this->entry(['amount' => $hour * 100, 'occurred_at' => "2026-11-10 0{$hour}:00:00"]);
        }

        $recent = $this->sales()['recent'];

        $this->assertCount(6, $recent);
        $this->assertSame([9, 8, 7, 6, 5, 4], array_column($recent, 'amount'));
    }

    public function test_the_owner_sees_the_whole_account_and_a_member_only_their_own(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id, 'timezone' => 'UTC']);
        $stranger = User::factory()->create(['timezone' => 'UTC']);

        $this->entry(['amount' => 10000]);
        $this->entry(['amount' => 4000, 'user_id' => $member->id]);
        $this->entry(['amount' => 99900, 'user_id' => $stranger->id]);

        $this->assertSame(140, $this->sales()['currencies'][0]['revenue']);
        $this->assertSame(40, $this->sales($member)['currencies'][0]['revenue']);
        $this->assertCount(1, $this->sales($member)['recent']);
    }

    public function test_an_account_that_never_sold_is_told_whether_payments_are_connected(): void
    {
        $sales = $this->sales();

        $this->assertFalse($sales['has_any']);
        $this->assertFalse($sales['connected']);
        $this->assertSame([], $sales['currencies']);
        $this->assertSame([], $sales['daily']);
        $this->assertSame([], $sales['recent']);

        WooCommerceSettings::create([
            'user_id' => $this->owner->id, 'name' => 'Shop', 'store_url' => 'https://shop.example.com',
            'consumer_key' => 'ck_test', 'consumer_secret' => 'cs_test', 'is_active' => true, 'is_default' => true,
        ]);

        $this->assertTrue($this->sales()['connected']);
    }

    public function test_a_connected_stripe_account_counts_as_connected_payments(): void
    {
        $other = User::factory()->create();
        StripeConnection::create(['user_id' => $other->id, 'name' => 'Somebody else']);
        StripeConnection::create(['user_id' => $this->owner->id, 'name' => 'Old', 'disconnected_at' => now()]);

        $this->assertFalse($this->sales()['connected']);

        StripeConnection::create(['user_id' => $this->owner->id, 'name' => 'Shop']);

        $this->assertTrue($this->sales()['connected']);
    }

    public function test_a_quiet_period_still_shows_the_currency_the_account_sells_in(): void
    {
        $this->entry(['amount' => 10000, 'currency' => 'EUR', 'occurred_at' => '2026-03-01 10:00:00']);

        $sales = $this->sales(period: 7);

        $this->assertTrue($sales['has_any']);
        $this->assertSame('EUR', $sales['currencies'][0]['currency']);
        $this->assertSame(0, $sales['currencies'][0]['revenue']);
        $this->assertSame(0, $sales['currencies'][0]['sales']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $sales['daily']);
    }

    public function test_the_figures_keep_their_cents(): void
    {
        $this->entry(['amount' => 1999]);
        $this->entry(['amount' => 1000]);

        $row = $this->sales()['currencies'][0];

        $this->assertSame(29.99, $row['revenue']);
        $this->assertSame(15, $row['average']);
    }

    private function sales(?User $as = null, int $period = 30): array
    {
        return $this->actingAs($as ?? $this->owner)
            ->getJson(route('api.dashboard.stats', ['period' => $period]))
            ->assertOk()
            ->json('sales');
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

    /** As the ledger books it: a negative amount that carries what its sale was attributed to. */
    private function refund(RevenueEvent $sale, int $amount, string $at): RevenueEvent
    {
        return $this->entry([
            'user_id' => $sale->user_id,
            'kind' => RevenueEvent::KIND_REFUND,
            'refund_of_id' => $sale->id,
            'amount' => -$amount,
            'currency' => $sale->currency,
            'occurred_at' => $at,
            'attributed_message_id' => $sale->attributed_message_id,
            'attributed_funnel_id' => $sale->attributed_funnel_id,
            'attribution_type' => $sale->attribution_type,
        ]);
    }

    private function message(string $subject): Message
    {
        return Message::create([
            'user_id' => $this->owner->id, 'subject' => $subject, 'content' => '<p>Hi</p>',
            'channel' => 'email', 'type' => 'broadcast', 'status' => 'sent',
        ]);
    }

    private function deal(float $value, string $currency, string $status, ?string $closedAt): CrmDeal
    {
        $pipeline = CrmPipeline::firstOrCreate(['user_id' => $this->owner->id, 'name' => 'Sales']);
        $stage = CrmStage::firstOrCreate(['crm_pipeline_id' => $pipeline->id, 'name' => 'Stage', 'order' => 1]);

        return CrmDeal::create([
            'user_id' => $this->owner->id,
            'crm_pipeline_id' => $pipeline->id,
            'crm_stage_id' => $stage->id,
            'name' => 'Deal',
            'value' => $value,
            'currency' => $currency,
            'status' => $status,
            'closed_at' => $closedAt,
        ]);
    }
}
