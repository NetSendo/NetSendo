<?php

namespace Tests\Feature\Stripe;

use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeSubscription;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Sales\ReactionItems;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * The state of a Stripe subscription is kept next to the person, and one that
 * is cancelled waits as an item to react to.
 */
class StripeSubscriptionStateTest extends TestCase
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
        $this->customerIs(['id' => 'cus_1', 'email' => 'anna@example.com', 'name' => 'Anna Nowak']);
    }

    public function test_new_subscription_is_stored_with_its_amount_and_next_payment(): void
    {
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $end = now()->addMonth();

        $this->send('customer.subscription.created', $this->subscription([
            'start_date' => now()->subDay()->getTimestamp(),
            'items' => $this->items([['quantity' => 2, 'current_period_end' => $end->getTimestamp()]]),
        ]))->assertOk();

        $row = StripeSubscription::sole();
        $this->assertSame($this->owner->id, $row->user_id);
        $this->assertSame($this->connection->id, $row->stripe_connection_id);
        $this->assertSame('sub_1', $row->stripe_subscription_id);
        $this->assertSame('cus_1', $row->stripe_customer_id);
        $this->assertSame($person->id, $row->subscriber_id);
        $this->assertSame('anna@example.com', $row->customer_email);
        $this->assertSame('Anna Nowak', $row->customer_name);
        $this->assertNull($row->stripe_product_id);
        $this->assertSame('active', $row->status);
        $this->assertSame(19800, $row->amount);
        $this->assertSame('PLN', $row->currency);
        $this->assertSame('month', $row->interval);
        $this->assertSame(1, $row->interval_count);
        $this->assertEquals($end, $row->current_period_end);
        $this->assertEquals(now()->subDay(), $row->started_at);
        $this->assertNull($row->canceled_at);
        $this->assertNull($row->ended_at);
        $this->assertFalse($row->cancel_at_period_end);
        $this->assertNull($row->cancellation_reason);
        $this->assertFalse($row->livemode);
        $this->assertEquals(now(), $row->state_as_of);
        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    public function test_amount_adds_up_all_items_and_the_period_ends_with_the_latest(): void
    {
        $later = now()->addYear();

        $this->send('customer.subscription.created', $this->subscription(['items' => $this->items([
            ['quantity' => 1, 'current_period_end' => now()->addMonth()->getTimestamp()],
            ['quantity' => 3, 'current_period_end' => $later->getTimestamp(), 'price' => ['unit_amount' => 100]],
        ])]))->assertOk();

        $row = StripeSubscription::sole();
        $this->assertSame(10200, $row->amount);
        $this->assertEquals($later, $row->current_period_end);
    }

    public function test_older_payload_with_the_period_on_the_subscription_is_read(): void
    {
        $end = now()->addWeek();

        $this->send('customer.subscription.created', $this->subscription([
            'current_period_end' => $end->getTimestamp(),
            'items' => $this->items([['quantity' => 1]]),
        ]))->assertOk();

        $this->assertEquals($end, StripeSubscription::sole()->current_period_end);
    }

    public function test_update_older_than_the_known_state_is_ignored(): void
    {
        $this->send('customer.subscription.created', $this->subscription())->assertOk();
        $known = StripeSubscription::sole()->getAttributes();

        $this->send(
            'customer.subscription.updated',
            $this->subscription(['status' => 'past_due', 'cancel_at_period_end' => true]),
            now()->subMinute()->getTimestamp()
        )->assertOk();

        $this->assertSame($known, StripeSubscription::sole()->getAttributes());
        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OUT_OF_DATE);
    }

    public function test_update_of_the_same_second_is_applied(): void
    {
        $this->send('customer.subscription.created', $this->subscription(['status' => 'incomplete']))->assertOk();

        $this->send('customer.subscription.updated', $this->subscription())->assertOk();

        $this->assertSame('active', StripeSubscription::sole()->status);
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    #[DataProvider('statesThatCannotBeReturnedTo')]
    public function test_state_a_subscription_cannot_return_to_is_not_applied(string $known, string $late): void
    {
        $this->send('customer.subscription.updated', $this->subscription(['status' => $known]))->assertOk();

        // The same second, delivered the other way round
        $this->send('customer.subscription.created', $this->subscription(['status' => $late]))->assertOk();

        $this->assertSame($known, StripeSubscription::sole()->status);
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OUT_OF_DATE);
    }

    public static function statesThatCannotBeReturnedTo(): array
    {
        return [
            'incomplete after active' => ['active', 'incomplete'],
            'active after canceled' => ['canceled', 'active'],
        ];
    }

    public function test_cancelled_subscription_changes_state_and_opens_one_item(): void
    {
        $product = $this->product($this->owner);
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $values = ['metadata' => ['netsendo_product_id' => (string) $product->id]];
        $this->send('customer.subscription.created', $this->subscription($values))->assertOk();

        $this->travel(1)->minutes();
        $asked = now();
        $this->send('customer.subscription.updated', $this->subscription($values + [
            'cancel_at_period_end' => true,
            'canceled_at' => $asked->getTimestamp(),
            'cancellation_details' => ['reason' => 'cancellation_requested'],
        ]))->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::KIND_SUBSCRIPTION_CANCELED, $item->kind);
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertSame('stripe:sub_1:canceled', $item->external_key);
        $this->assertSame('stripe', $item->source);
        $this->assertSame($this->owner->id, $item->user_id);
        $this->assertSame($this->connection->id, $item->stripe_connection_id);
        $this->assertSame($person->id, $item->subscriber_id);
        $this->assertSame('anna@example.com', $item->customer_email);
        $this->assertSame('Course', $item->product_name);
        $this->assertSame(9900, $item->amount);
        $this->assertSame('PLN', $item->currency);
        $this->assertSame('https://dashboard.stripe.com/test/subscriptions/sub_1', $item->provider_url);
        $this->assertEquals($asked, $item->occurred_at);
        $this->assertSame('active', StripeSubscription::sole()->status);
        $this->assertTrue(StripeSubscription::sole()->cancel_at_period_end);

        $this->travel(1)->months();
        $this->send('customer.subscription.deleted', $this->subscription($values + [
            'status' => 'canceled',
            'cancel_at_period_end' => true,
            'canceled_at' => $asked->getTimestamp(),
            'ended_at' => now()->getTimestamp(),
            'cancellation_details' => ['reason' => 'cancellation_requested'],
        ]))->assertOk();

        $row = StripeSubscription::sole();
        $this->assertSame('canceled', $row->status);
        $this->assertEquals($asked, $row->canceled_at);
        $this->assertEquals(now(), $row->ended_at);
        $this->assertSame('cancellation_requested', $row->cancellation_reason);
        $this->assertSame(SalesReactionItem::STATE_OPEN, SalesReactionItem::sole()->state);
    }

    public function test_subscription_first_seen_as_ended_opens_an_item(): void
    {
        $this->send('customer.subscription.deleted', $this->subscription(['status' => 'canceled']))->assertOk();

        $this->assertSame('canceled', StripeSubscription::sole()->status);
        $this->assertSame(SalesReactionItem::KIND_SUBSCRIPTION_CANCELED, SalesReactionItem::sole()->kind);
    }

    public function test_item_that_was_dismissed_stays_dismissed_when_the_subscription_ends(): void
    {
        $this->send('customer.subscription.updated', $this->subscription(['cancel_at_period_end' => true]))->assertOk();
        SalesReactionItem::sole()->update(['state' => SalesReactionItem::STATE_DISMISSED]);

        $this->send('customer.subscription.deleted', $this->subscription(['status' => 'canceled']))->assertOk();

        $this->assertSame(SalesReactionItem::STATE_DISMISSED, SalesReactionItem::sole()->state);
    }

    public function test_cancellation_taken_back_closes_the_item(): void
    {
        $this->send('customer.subscription.updated', $this->subscription(['cancel_at_period_end' => true]))->assertOk();

        $this->travel(1)->hours();
        $this->send('customer.subscription.updated', $this->subscription())->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, $item->state);
        $this->assertSame('kept', $item->resolution);
        $this->assertFalse(StripeSubscription::sole()->cancel_at_period_end);
    }

    public function test_paused_and_resumed_subscription_keeps_its_state(): void
    {
        $this->send('customer.subscription.created', $this->subscription())->assertOk();

        $this->send('customer.subscription.paused', $this->subscription(['status' => 'paused']))->assertOk();
        $this->assertSame('paused', StripeSubscription::sole()->status);

        $this->send('customer.subscription.resumed', $this->subscription())->assertOk();
        $this->assertSame('active', StripeSubscription::sole()->status);
        $this->assertSame(0, SalesReactionItem::count());
    }

    public function test_product_comes_from_the_metadata_and_only_from_this_connection(): void
    {
        $seller = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $product = $this->product($seller);
        $other = $this->stripeConnection(['user_id' => User::factory()->create()->id]);
        $foreign = $this->product($other->owner, ['stripe_connection_id' => $other->id, 'name' => 'Foreign']);

        $this->send('customer.subscription.created', $this->subscription([
            'metadata' => ['netsendo_product_id' => (string) $product->id],
        ]))->assertOk();
        $this->send('customer.subscription.created', $this->subscription([
            'id' => 'sub_2',
            'metadata' => ['netsendo_product_id' => (string) $foreign->id],
        ]))->assertOk();

        $own = StripeSubscription::where('stripe_subscription_id', 'sub_1')->sole();
        $this->assertSame($product->id, $own->stripe_product_id);
        $this->assertSame('Course', $own->product_name);
        $this->assertSame($seller->id, $own->user_id);
        $unknown = StripeSubscription::where('stripe_subscription_id', 'sub_2')->sole();
        $this->assertNull($unknown->stripe_product_id);
        $this->assertNull($unknown->product_name);
        $this->assertSame($this->owner->id, $unknown->user_id);
    }

    public function test_product_without_metadata_comes_from_the_first_payment_then_from_the_price(): void
    {
        $paidFor = $this->product($this->owner);
        $priced = $this->product($this->owner, ['name' => 'Priced', 'stripe_product_id' => 'prod_1']);

        $this->send('customer.subscription.created', $this->subscription(['id' => 'sub_2']))->assertOk();
        $this->payment(['stripe_product_id' => $paidFor->id]);
        $this->send('customer.subscription.created', $this->subscription())->assertOk();

        $this->assertSame(
            $priced->id,
            StripeSubscription::where('stripe_subscription_id', 'sub_2')->sole()->stripe_product_id
        );
        $this->assertSame(
            $paidFor->id,
            StripeSubscription::where('stripe_subscription_id', 'sub_1')->sole()->stripe_product_id
        );
    }

    public function test_person_is_taken_from_the_first_payment(): void
    {
        $this->noStripeCalls();
        $first = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'first@example.com']);
        $this->payment(['customer_email' => 'later@example.com', 'paid_at' => now()]);
        $this->payment(['customer_email' => 'first@example.com', 'customer_name' => 'First', 'paid_at' => now()->subMonth()]);

        $this->send('customer.subscription.created', $this->subscription())->assertOk();

        $row = StripeSubscription::sole();
        $this->assertSame('first@example.com', $row->customer_email);
        $this->assertSame('First', $row->customer_name);
        $this->assertSame($first->id, $row->subscriber_id);
    }

    public function test_person_is_matched_only_in_the_account_and_none_is_created(): void
    {
        Subscriber::factory()->create(['user_id' => User::factory()->create()->id, 'email' => 'anna@example.com']);

        $this->send('customer.subscription.created', $this->subscription())->assertOk();

        $this->assertNull(StripeSubscription::sole()->subscriber_id);
        $this->assertSame(1, Subscriber::count());
    }

    public function test_customer_is_asked_for_only_for_a_new_row(): void
    {
        $this->send('customer.subscription.created', $this->subscription())->assertOk();
        $this->send('customer.subscription.updated', $this->subscription())->assertOk();

        $this->assertCount(1, $this->stripeRequests);
        $this->assertStringEndsWith('/v1/customers/cus_1', $this->stripeRequests[0]['url']);
        $this->assertSame('anna@example.com', StripeSubscription::sole()->customer_email);
    }

    public function test_address_learned_from_a_later_payment_is_filled_in(): void
    {
        $this->customerIs(['id' => 'cus_1', 'email' => null]);
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $this->send('customer.subscription.created', $this->subscription())->assertOk();
        $this->assertNull(StripeSubscription::sole()->customer_email);

        $this->payment(['customer_email' => 'anna@example.com']);
        $this->send('customer.subscription.updated', $this->subscription(['cancel_at_period_end' => true]))->assertOk();

        $row = StripeSubscription::sole();
        $this->assertSame('anna@example.com', $row->customer_email);
        $this->assertSame($person->id, $row->subscriber_id);
        $this->assertSame($person->id, SalesReactionItem::sole()->subscriber_id);
    }

    public function test_subscription_without_an_address_is_stored_and_opens_no_item(): void
    {
        $this->customerIs(['id' => 'cus_1', 'email' => null]);

        $this->send('customer.subscription.deleted', $this->subscription(['status' => 'canceled']))->assertOk();

        $this->assertSame('canceled', StripeSubscription::sole()->status);
        $this->assertSame(0, SalesReactionItem::count());
    }

    public function test_subscription_whose_customer_stripe_cannot_give_now_is_kept_for_later(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(500));

        $this->send('customer.subscription.created', $this->subscription())->assertStatus(500);

        $this->assertSame(0, StripeSubscription::count());
        $this->assertSame(StripeEvent::STATE_ERROR, StripeEvent::sole()->state);
    }

    public function test_state_is_not_kept_when_its_item_cannot_be_opened(): void
    {
        $this->mock(ReactionItems::class)->shouldReceive('open')->andThrow(new RuntimeException('no'));

        $this->send('customer.subscription.deleted', $this->subscription(['status' => 'canceled']))->assertStatus(500);

        // Stored without its item, the next delivery would see nothing change
        $this->assertSame(0, StripeSubscription::count());
    }

    public function test_subscription_of_one_connection_never_changes_a_row_of_another(): void
    {
        $this->send('customer.subscription.created', $this->subscription())->assertOk();
        $known = StripeSubscription::sole()->getAttributes();
        $other = $this->stripeConnection(['user_id' => User::factory()->create()->id]);
        $this->noStripeCalls();

        $this->travel(1)->hours();
        $this->deliver(
            $this->event('evt_other', 'customer.subscription.deleted', $this->subscription(['status' => 'canceled'])),
            $other
        )->assertOk();

        $this->assertSame($known, StripeSubscription::sole()->getAttributes());
        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OTHER_CONNECTION);
    }

    public function test_values_longer_than_their_columns_are_stored(): void
    {
        $this->customerIs(['id' => 'cus_1', 'email' => str_repeat('a', 250) . '@example.com', 'name' => str_repeat('n', 300)]);
        $product = $this->product($this->owner, ['name' => str_repeat('p', 255)]);
        $id = 'sub_' . str_repeat('x', 251);

        $this->send('customer.subscription.created', $this->subscription([
            'id' => $id,
            'status' => str_repeat('s', 40),
            'metadata' => ['netsendo_product_id' => (string) $product->id],
            'cancellation_details' => ['reason' => str_repeat('r', 60)],
            'items' => $this->items([['price' => ['recurring' => ['interval' => str_repeat('i', 20)]]]]),
        ]))->assertOk();

        $row = StripeSubscription::sole();
        $this->assertSame($id, $row->stripe_subscription_id);
        $this->assertNull($row->customer_email);
        $this->assertSame(str_repeat('n', 191), $row->customer_name);
        $this->assertSame(str_repeat('p', 191), $row->product_name);
        $this->assertSame(str_repeat('s', 24), $row->status);
        $this->assertSame(str_repeat('r', 40), $row->cancellation_reason);
        $this->assertSame(str_repeat('i', 8), $row->interval);
    }

    public function test_interrupted_migration_can_run_again(): void
    {
        $migration = require database_path('migrations/2026_12_31_100040_create_stripe_subscriptions_table.php');
        $complete = count(Schema::getIndexes('stripe_subscriptions'));
        // MySQL keeps an index a key needs, and no key needs this one
        Schema::table('stripe_subscriptions', fn (Blueprint $table) => $table->dropUnique(['stripe_subscription_id']));

        $migration->up();
        $migration->up();

        $this->assertCount($complete, Schema::getIndexes('stripe_subscriptions'));
        $this->assertTrue(Schema::hasIndex('stripe_subscriptions', ['stripe_subscription_id'], 'unique'));
    }

    private function customerIs(array $customer): void
    {
        $this->stripeAnswers(fn () => [json_encode($customer + ['object' => 'customer']), 200, []]);
    }

    private function subscription(array $values = []): array
    {
        return $values + [
            'id' => 'sub_1',
            'object' => 'subscription',
            'customer' => 'cus_1',
            'status' => 'active',
            'currency' => 'pln',
            'livemode' => false,
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => $this->items([['quantity' => 1]]),
        ];
    }

    /** @param list<array> $items what differs from a monthly price of 99 zł */
    private function items(array $items): array
    {
        return ['object' => 'list', 'data' => array_map(fn (array $item) => array_replace_recursive([
            'object' => 'subscription_item',
            'quantity' => 1,
            'price' => [
                'unit_amount' => 9900,
                'currency' => 'pln',
                'product' => 'prod_1',
                'recurring' => ['interval' => 'month', 'interval_count' => 1],
            ],
        ], $item), $items)];
    }

    private function product(User $seller, array $values = []): StripeProduct
    {
        return StripeProduct::create($values + [
            'user_id' => $seller->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
        ]);
    }

    /** A payment of the subscription "sub_1", as its charge left it. */
    private function payment(array $values = []): StripeTransaction
    {
        return StripeTransaction::create($values + [
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $this->connection->id,
            'stripe_subscription_id' => 'sub_1',
            'customer_email' => 'anna@example.com',
            'amount' => 9900,
            'currency' => 'PLN',
            'status' => 'completed',
        ]);
    }

    private function send(string $type, array $object, ?int $created = null): TestResponse
    {
        return $this->deliver(
            $this->event('evt_' . ++$this->events, $type, $object, $created ?? now()->getTimestamp()),
            $this->connection
        );
    }

    private function assertJournal(string $state, ?string $reason = null): void
    {
        $entry = StripeEvent::orderByDesc('id')->first();

        $this->assertSame($state, $entry->state);
        $this->assertSame($reason, $entry->reason);
    }
}
