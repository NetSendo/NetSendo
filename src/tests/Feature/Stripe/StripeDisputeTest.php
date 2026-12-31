<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Models\RevenueEvent;
use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use App\Services\CampaignAuditorService;
use App\Services\Sales\SalesLedger;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * A dispute waits as an item to react to, and a lost one takes its money out
 * of the revenue.
 */
class StripeDisputeTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private StripeConnection $connection;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        $this->owner = User::factory()->create();
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
        Queue::fake([DispatchWebhookJob::class]);
    }

    public function test_new_dispute_opens_an_item_with_the_deadline(): void
    {
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $this->sale();

        $this->send('charge.dispute.created', $this->dispute())->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::KIND_DISPUTE, $item->kind);
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertSame('stripe:dp_1', $item->external_key);
        $this->assertSame('stripe', $item->source);
        $this->assertSame($this->owner->id, $item->user_id);
        $this->assertSame($this->connection->id, $item->stripe_connection_id);
        $this->assertSame($person->id, $item->subscriber_id);
        $this->assertSame('anna@example.com', $item->customer_email);
        $this->assertSame('Anna Nowak', $item->customer_name);
        $this->assertSame(10000, $item->amount);
        $this->assertSame('PLN', $item->currency);
        $this->assertEquals(now()->addDays(7), $item->due_at);
        $this->assertEquals(now(), $item->occurred_at);
        $this->assertSame('https://dashboard.stripe.com/test/disputes/dp_1', $item->provider_url);
        $this->assertSame(10000, (int) RevenueEvent::money()->sum('amount'));
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    public function test_item_of_a_disputed_product_names_it_and_belongs_to_its_seller(): void
    {
        $seller = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $product = $this->product($seller);
        $this->sale(['metadata' => ['netsendo_product_id' => (string) $product->id]]);

        $this->send('charge.dispute.created', $this->dispute())->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame($seller->id, $item->user_id);
        $this->assertSame('Course', $item->product_name);
    }

    public function test_lost_dispute_takes_the_amount_out_of_revenue(): void
    {
        $this->sale();
        $this->send('charge.dispute.created', $this->dispute())->assertOk();

        $this->send('charge.dispute.closed', $this->dispute(['status' => 'lost']))->assertOk();

        $this->assertSame([-10000], $this->refunds());
        $this->assertSame(0, (int) RevenueEvent::money()->sum('amount'));
        $this->assertSame(10000, StripeTransaction::sole()->dispute_lost_amount);
        $this->assertResolved('lost');
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    #[DataProvider('statesThatKeepTheMoney')]
    public function test_won_dispute_books_nothing(string $status): void
    {
        $this->sale();
        $this->send('charge.dispute.created', $this->dispute())->assertOk();

        $this->send('charge.dispute.closed', $this->dispute(['status' => $status]))->assertOk();

        $this->assertSame([], $this->refunds());
        $this->assertSame(0, StripeTransaction::sole()->dispute_lost_amount);
        $this->assertResolved('won');
    }

    public static function statesThatKeepTheMoney(): array
    {
        return ['won' => ['won'], 'warning closed' => ['warning_closed'], 'prevented' => ['prevented']];
    }

    public function test_lost_dispute_after_a_partial_refund_never_exceeds_the_sale(): void
    {
        $this->sale();
        $this->send('charge.refunded', $this->charge(['amount_refunded' => 4000]))->assertOk();

        $this->send('charge.dispute.closed', $this->dispute(['status' => 'lost']))->assertOk();

        $this->assertSame([-4000, -6000], $this->refunds());
        $this->assertSame(6000, StripeTransaction::sole()->dispute_lost_amount);
    }

    public function test_refund_reported_after_a_lost_dispute_never_exceeds_the_sale(): void
    {
        $this->sale();
        $this->send('charge.dispute.closed', $this->dispute(['status' => 'lost']))->assertOk();

        $this->send('charge.refunded', $this->charge(['amount_refunded' => 4000]))->assertOk();
        // Reported again: what was lost stays
        $this->send('charge.dispute.updated', $this->dispute(['status' => 'lost']))->assertOk();

        $this->assertSame([-10000], $this->refunds());
        $this->assertSame(10000, StripeTransaction::sole()->dispute_lost_amount);
    }

    public function test_lost_disputes_of_one_charge_add_up(): void
    {
        $this->sale();

        $this->send('charge.dispute.closed', $this->dispute(['amount' => 4000, 'status' => 'lost']))->assertOk();
        $this->send('charge.dispute.closed', $this->dispute(['id' => 'dp_2', 'amount' => 3000, 'status' => 'lost']))->assertOk();

        $this->assertSame([-4000, -3000], $this->refunds());
        $transaction = StripeTransaction::sole();
        $this->assertSame(7000, $transaction->dispute_lost_amount);
        $this->assertSame(['dp_1' => 4000, 'dp_2' => 3000], $transaction->metadata['disputes_lost']);
    }

    public function test_one_of_two_lost_disputes_reported_twice_counts_once(): void
    {
        $this->sale();
        $lost = $this->dispute(['amount' => 4000, 'status' => 'lost']);

        $this->send('charge.dispute.closed', $lost)->assertOk();
        $this->send('charge.dispute.updated', $lost)->assertOk();

        $this->assertSame([-4000], $this->refunds());
        $this->assertSame(4000, StripeTransaction::sole()->dispute_lost_amount);
    }

    public function test_lost_disputes_together_never_exceed_the_sale(): void
    {
        $this->sale();

        $this->send('charge.dispute.closed', $this->dispute(['amount' => 6000, 'status' => 'lost']))->assertOk();
        $this->send('charge.dispute.closed', $this->dispute(['id' => 'dp_2', 'amount' => 6000, 'status' => 'lost']))->assertOk();

        $this->assertSame([-6000, -4000], $this->refunds());
        $this->assertSame(10000, StripeTransaction::sole()->dispute_lost_amount);
    }

    public function test_lost_dispute_reported_late_is_dated_by_its_event(): void
    {
        $this->sale(['created' => now()->subDays(10)->getTimestamp()]);
        $lostAt = now()->subDays(3);

        $this->deliver(
            $this->event('evt_old', 'charge.dispute.closed', $this->dispute(['status' => 'lost']), $lostAt->getTimestamp()),
            $this->connection
        )->assertOk();

        $this->assertEquals($lostAt, RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->sole()->occurred_at);
        $this->assertEquals($lostAt, SalesReactionItem::sole()->occurred_at);
    }

    public function test_dispute_sent_to_another_connection_changes_nothing(): void
    {
        $this->sale();
        $this->send('charge.dispute.created', $this->dispute())->assertOk();
        $other = $this->stripeConnection(['user_id' => $this->owner->id]);
        $this->stripeAnswers(fn () => $this->stripeError(404));

        $this->deliver($this->event('evt_other', 'charge.dispute.closed', $this->dispute(['status' => 'lost'])), $other)
            ->assertOk();

        $this->assertSame(0, StripeTransaction::sole()->dispute_lost_amount);
        $this->assertSame([], $this->refunds());
        $this->assertSame(SalesReactionItem::STATE_OPEN, SalesReactionItem::sole()->state);
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_HANDLED);
    }

    public function test_refund_first_seen_on_the_fetched_charge_is_announced_once(): void
    {
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Shop',
            'url' => 'https://example.com/hook',
            'events' => ['stripe.payment_refunded'],
            'is_active' => true,
        ]);
        $product = $this->product($this->owner);
        $charge = $this->charge([
            'amount_refunded' => 4000,
            'metadata' => ['netsendo_product_id' => (string) $product->id],
        ]);
        $this->stripeAnswers(fn (string $method, string $url) => str_contains($url, '/charges/')
            ? [json_encode($charge), 200, []]
            : $this->stripeList([]));

        $this->send('charge.dispute.created', $this->dispute())->assertOk();
        $this->send('charge.refunded', $charge)->assertOk();

        Queue::assertPushedTimes(DispatchWebhookJob::class, 1);
        $this->assertSame([-4000], $this->refunds());
    }

    public function test_revenue_of_a_product_leaves_out_what_was_lost_in_disputes(): void
    {
        $product = $this->product($this->owner);
        $this->paymentsWithLosses(['stripe_product_id' => $product->id]);

        $this->assertSame(8000, (int) $product->total_revenue);
    }

    public function test_campaign_audit_leaves_out_what_was_lost_in_disputes(): void
    {
        $this->paymentsWithLosses();

        $metrics = Closure::bind(
            fn (User $user) => $this->calculateRevenueMetrics($user),
            app(CampaignAuditorService::class),
            CampaignAuditorService::class
        )($this->owner);

        $this->assertEquals(80, $metrics['total_revenue']);
    }

    public function test_closing_that_arrives_before_the_opening_is_handled(): void
    {
        $this->sale();

        $this->send('charge.dispute.closed', $this->dispute(['status' => 'lost']))->assertOk();
        $this->assertSame([-10000], $this->refunds());
        $this->assertResolved('lost');

        $this->send('charge.dispute.created', $this->dispute())->assertOk();
        $this->send('charge.dispute.updated', $this->dispute(['status' => 'under_review']))->assertOk();

        $this->assertResolved('lost');
        $this->assertSame([-10000], $this->refunds());
    }

    public function test_later_report_of_an_open_dispute_brings_the_item_up_to_date(): void
    {
        $this->sale();
        $this->send('charge.dispute.created', $this->dispute())->assertOk();
        $due = now()->addDays(10);

        $this->travel(1)->hours();
        $this->send('charge.dispute.updated', $this->dispute([
            'status' => 'under_review', 'evidence_details' => ['due_by' => $due->getTimestamp()],
        ]))->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertEquals($due, $item->due_at);
    }

    public function test_dispute_of_a_payment_netsendo_never_saw_books_the_sale_first(): void
    {
        $this->stripeAnswers(fn (string $method, string $url) => str_contains($url, '/charges/')
            ? [json_encode($this->charge()), 200, []]
            : $this->stripeList([]));

        $this->send('charge.dispute.closed', $this->dispute(['status' => 'lost']))->assertOk();

        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame(10000, RevenueEvent::where('kind', RevenueEvent::KIND_SALE)->sole()->amount);
        $this->assertSame([-10000], $this->refunds());
        $this->assertResolved('lost');
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    public function test_dispute_delivered_twice_counts_once(): void
    {
        $this->sale();
        $event = $this->event('evt_lost', 'charge.dispute.closed', $this->dispute(['status' => 'lost']));

        $this->deliver($event, $this->connection)->assertOk();
        $this->deliver($event, $this->connection)->assertOk();
        // The same news under another identifier
        $this->send('charge.dispute.updated', $this->dispute(['status' => 'lost']))->assertOk();

        $this->assertSame([-10000], $this->refunds());
        $this->assertSame(1, SalesReactionItem::count());
    }

    public function test_lost_dispute_of_a_payment_counted_as_a_shop_order_writes_no_entry(): void
    {
        app(SalesLedger::class)->recordOrder(
            owner: $this->owner,
            source: RevenueEvent::SOURCE_WOOCOMMERCE,
            externalOrderId: '1',
            amountMinor: 10000,
            currency: 'PLN',
            customerEmail: 'anna@example.com',
        );
        $this->sale();
        $this->assertNotNull(StripeTransaction::sole()->counted_in_revenue_event_id);

        $this->send('charge.dispute.closed', $this->dispute(['status' => 'lost']))->assertOk();

        $this->assertSame(10000, StripeTransaction::sole()->dispute_lost_amount);
        $this->assertSame(1, RevenueEvent::count());
        $this->assertResolved('lost');
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    public function test_dispute_whose_charge_stripe_cannot_give_now_is_kept_for_later(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(500));

        $this->send('charge.dispute.created', $this->dispute())->assertStatus(500);

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertSame(StripeEvent::STATE_ERROR, StripeEvent::sole()->state);
    }

    public function test_dispute_whose_charge_stripe_does_not_know_is_skipped(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(404));

        $this->send('charge.dispute.created', $this->dispute())->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_HANDLED);
    }

    public function test_dispute_of_a_charge_that_is_no_sale_is_skipped(): void
    {
        $this->stripeAnswers(fn () => [json_encode($this->charge(['captured' => false])), 200, []]);

        $this->send('charge.dispute.created', $this->dispute())->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertSame(0, RevenueEvent::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_PAID);
    }

    public function test_moved_funds_of_a_dispute_are_not_handled(): void
    {
        $this->sale();

        $this->send('charge.dispute.funds_withdrawn', $this->dispute(['status' => 'lost']))->assertOk();
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_HANDLED);
        $this->send('charge.dispute.funds_reinstated', $this->dispute(['status' => 'won']))->assertOk();
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_HANDLED);

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertSame([], $this->refunds());
    }

    private function product(User $seller): StripeProduct
    {
        return StripeProduct::create([
            'user_id' => $seller->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Course',
            'price' => 10000,
            'currency' => 'PLN',
        ]);
    }

    /**
     * Payments that keep 70 zł, 10 zł and nothing: the last two were refunded and
     * lost for as much as was paid, or for more.
     */
    private function paymentsWithLosses(array $values = []): void
    {
        foreach ([[0, 3000], [4000, 5000], [4000, 6000], [8000, 5000]] as [$refunded, $lost]) {
            StripeTransaction::create($values + [
                'user_id' => $this->owner->id,
                'stripe_connection_id' => $this->connection->id,
                'amount' => 10000,
                'currency' => 'PLN',
                'status' => 'completed',
                'amount_refunded' => $refunded,
                'dispute_lost_amount' => $lost,
            ]);
        }
    }

    /** A payment of 100 zł, reported by its charge. */
    private function sale(array $charge = []): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $this->send('charge.succeeded', $this->charge($charge))->assertOk();
        $this->noStripeCalls();
    }

    private function send(string $type, array $object): TestResponse
    {
        // The time of the frozen clock: on its own the event takes the real one
        $event = $this->event('evt_' . ++$this->events, $type, $object, now()->getTimestamp());

        return $this->deliver($event, $this->connection);
    }

    private function dispute(array $values = []): array
    {
        return array_replace([
            'id' => 'dp_1',
            'object' => 'dispute',
            'amount' => 10000,
            'currency' => 'pln',
            'charge' => 'ch_1',
            'payment_intent' => 'pi_1',
            'status' => 'needs_response',
            'evidence_details' => ['due_by' => now()->addDays(7)->getTimestamp()],
        ], $values);
    }

    private function charge(array $values = []): array
    {
        return array_replace([
            'id' => 'ch_1',
            'object' => 'charge',
            'amount' => 10000,
            'amount_captured' => 10000,
            'amount_refunded' => 0,
            'billing_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'captured' => true,
            'created' => now()->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => 'pi_1',
            'status' => 'succeeded',
        ], $values);
    }

    /** @return list<int> the amounts of the refunds in the ledger, oldest first */
    private function refunds(): array
    {
        return RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->orderBy('id')->pluck('amount')->all();
    }

    private function assertResolved(string $resolution): void
    {
        $item = SalesReactionItem::sole();

        $this->assertSame([SalesReactionItem::STATE_RESOLVED, $resolution], [$item->state, $item->resolution]);
    }

    private function assertJournal(string $state, ?string $reason = null): void
    {
        $entry = StripeEvent::orderByDesc('id')->first();

        $this->assertSame([$state, $reason], [$entry->state, $entry->reason]);
    }
}
