<?php

namespace Tests\Feature\Sales;

use App\Models\EmailClick;
use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Sales\SalesLedger;
use App\Services\Stripe\StripePayments;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Charge;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * A shop that takes its money through a connected Stripe account reports the
 * order, and Stripe reports the payment: together they are one sale.
 */
class OrderPaymentTwinTest extends TestCase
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
    }

    public function test_shop_order_then_stripe_payment_is_one_sale(): void
    {
        $order = $this->order('1', ['customerEmail' => 'Anna@Example.com']);
        $this->travel(2)->minutes();
        $this->pay('ch_1', ['billing_details' => ['email' => 'ANNA@example.com', 'name' => 'Anna Nowak']]);

        $this->assertJoined($order, 'ch_1');
        $this->assertSame(19900, (int) RevenueEvent::money()->sum('amount'));
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_SHOP_ORDER);
    }

    public function test_stripe_payment_then_shop_order_is_one_sale_and_the_order_stays(): void
    {
        $this->pay('ch_1');
        $this->assertSame(RevenueEvent::SOURCE_STRIPE, RevenueEvent::sole()->source);
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);

        $this->travel(2)->minutes();
        $order = $this->order('1', ['details' => ['metadata' => ['product_id' => 7]]]);

        $this->assertTrue($order->wasRecentlyCreated);
        $this->assertJoined($order, 'ch_1');
        $this->assertSame(7, $order->refresh()->metadata['product_id']);
    }

    #[DataProvider('orderSources')]
    public function test_every_shop_is_joined_in_both_orders(string $source): void
    {
        $this->order('1', ['source' => $source]);
        $this->pay('ch_1');
        $this->travel(1)->hours();
        $this->pay('ch_2');
        $this->order('2', ['source' => $source]);

        $this->assertSame([$source, $source], RevenueEvent::pluck('source')->all());
    }

    public static function orderSources(): array
    {
        return array_map(fn (string $source) => [$source], array_combine(
            ['woocommerce', 'shopify', 'purchase_webhook'],
            ['woocommerce', 'shopify', 'purchase_webhook']
        ));
    }

    #[DataProvider('differences')]
    public function test_other_amount_currency_address_or_time_stay_two_sales(array $charge, int $minutes = 0): void
    {
        $paidAt = now()->addMinutes($minutes)->getTimestamp();

        $this->order('1');
        $this->pay('ch_1', $charge + ['created' => $paidAt]);
        $this->assertSame(2, RevenueEvent::sales()->count());

        // And the other way round, for a buyer of another account
        $this->useAnotherAccount();
        $this->pay('ch_2', $charge + ['created' => $paidAt]);
        $this->order('1');
        $this->assertSame(4, RevenueEvent::sales()->count());
        $this->assertSame(0, StripeTransaction::whereNotNull('counted_in_revenue_event_id')->count());
    }

    public static function differences(): array
    {
        return [
            'amount' => [['amount' => 19800, 'amount_captured' => 19800]],
            'currency' => [['currency' => 'eur']],
            'address' => [['billing_details' => ['email' => 'jan@example.com', 'name' => null]]],
            // The databases compare text by their own rules
            'address with an accent' => [['billing_details' => ['email' => 'ánna@example.com', 'name' => null]]],
            '16 minutes later' => [[], 16],
            '16 minutes earlier' => [[], -16],
        ];
    }

    public function test_fifteen_minutes_apart_is_still_one_sale(): void
    {
        $this->order('1');
        $this->pay('ch_1', ['created' => now()->addMinutes(15)->getTimestamp()]);
        $this->pay('ch_2', ['created' => now()->subMinutes(60)->getTimestamp()]);
        $this->order('2', ['details' => ['occurred_at' => now()->subMinutes(75)]]);

        $this->assertSame(['woocommerce', 'woocommerce'], RevenueEvent::pluck('source')->all());
    }

    public function test_payment_without_an_address_is_never_joined(): void
    {
        $nobody = ['billing_details' => ['email' => null, 'name' => null]];

        $this->order('1', ['customerEmail' => null]);
        $this->pay('ch_1', $nobody);
        $this->order('2', ['customerEmail' => null]);
        $this->order('3', ['customerEmail' => '']);

        $this->assertSame(4, RevenueEvent::sales()->count());
        $this->assertNull(StripeTransaction::sole()->counted_in_revenue_event_id);
    }

    #[DataProvider('arrivals')]
    public function test_two_equal_orders_and_two_payments_pair_one_to_one(array $arrivals): void
    {
        foreach ($arrivals as $arrival) {
            str_starts_with($arrival, 'ch_') ? $this->pay($arrival) : $this->order($arrival);
            $this->travel(1)->minutes();
        }

        $this->assertSame(['woocommerce', 'woocommerce'], RevenueEvent::pluck('source')->all());
        $this->assertEqualsCanonicalizing(
            RevenueEvent::pluck('id')->all(),
            StripeTransaction::pluck('counted_in_revenue_event_id')->all()
        );
        foreach (StripeTransaction::all() as $payment) {
            $order = RevenueEvent::find($payment->counted_in_revenue_event_id);
            $this->assertSame($payment->id, $order->metadata['stripe_transaction_id']);
        }

        // A third payment has no order left
        $this->pay('ch_3');
        $this->assertSame(3, RevenueEvent::sales()->count());
    }

    public static function arrivals(): array
    {
        return [
            'orders first' => [['1', '2', 'ch_1', 'ch_2']],
            'payments first' => [['ch_1', 'ch_2', '1', '2']],
            'one after the other' => [['1', 'ch_1', 'ch_2', '2']],
        ];
    }

    public function test_payment_for_a_netsendo_product_is_never_joined(): void
    {
        $product = $this->product($this->owner);
        $ofProduct = ['metadata' => ['netsendo_product_id' => (string) $product->id]];

        $this->order('1');
        $this->pay('ch_1', $ofProduct);
        $this->assertSame(2, RevenueEvent::sales()->count());

        $this->travel(1)->hours();
        $this->pay('ch_2', $ofProduct);
        $this->order('2');
        $this->assertSame(4, RevenueEvent::sales()->count());
    }

    #[DataProvider('joinedEitherWay')]
    public function test_joined_payment_that_turns_out_to_be_for_a_netsendo_product_is_separated(bool $orderFirst): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $product = $this->product($this->owner);
        $steps = [
            fn () => $this->order('1', ['details' => ['metadata' => ['product_id' => 7]]]),
            fn () => $this->pay('ch_1', ['payment_intent' => 'pi_1', 'amount_refunded' => 500]),
        ];
        if (!$orderFirst) {
            $steps = [fn () => $this->pay('ch_1', ['payment_intent' => 'pi_1']), $steps[0]];
        }
        foreach ($steps as $step) {
            $step();
        }
        $order = RevenueEvent::sole();
        $this->assertJoined($order, 'ch_1');

        $this->deliver($this->event('evt_s', 'checkout.session.completed', $this->checkout($product)), $this->connection)->assertOk();

        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
        $payment = StripeTransaction::sole();
        $this->assertNull($payment->counted_in_revenue_event_id);
        $this->assertSame($product->id, $payment->stripe_product_id);
        $this->assertSame(['product_id' => 7], $order->refresh()->metadata);
        $sale = RevenueEvent::sales()->where('source', 'stripe')->sole();
        $this->assertSame([(string) $payment->id, 'Course', 19900], [$sale->source_id, $sale->product_name, $sale->amount]);
        $this->assertSame($orderFirst ? -500 : 0, (int) $sale->refunds()->sum('amount'));

        // The order is free for the payment that is really its own
        $this->pay('ch_2');
        $this->assertSame(2, RevenueEvent::sales()->count());
        $this->assertSame($order->id, StripeTransaction::where('stripe_charge_id', 'ch_2')->sole()->counted_in_revenue_event_id);
    }

    public static function joinedEitherWay(): array
    {
        return ['order first' => [true], 'payment first' => [false]];
    }

    public function test_order_freed_from_a_product_payment_pairs_with_a_payment_already_booked(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $product = $this->product($this->owner);
        $order = $this->order('1');
        $this->pay('ch_1', ['payment_intent' => 'pi_1']);
        $this->pay('ch_2');
        $this->assertSame(['woocommerce', 'stripe'], RevenueEvent::orderBy('id')->pluck('source')->all());

        $this->deliver($this->event('evt_s', 'checkout.session.completed', $this->checkout($product)), $this->connection)->assertOk();

        $ofProduct = StripeTransaction::where('stripe_charge_id', 'ch_1')->sole();
        $ofOrder = StripeTransaction::where('stripe_charge_id', 'ch_2')->sole();
        $this->assertNull($ofProduct->counted_in_revenue_event_id);
        $this->assertSame($order->id, $ofOrder->counted_in_revenue_event_id);
        $this->assertSame($ofOrder->id, $order->refresh()->metadata['stripe_transaction_id']);
        $this->assertSame(2, RevenueEvent::sales()->count());
        $this->assertSame((string) $ofProduct->id, RevenueEvent::where('source', 'stripe')->sole()->source_id);

        $before = $this->ledgerNow();
        $this->artisan('sales:sync-ledger', ['--all' => true])->assertSuccessful();
        $this->assertSame($before, $this->ledgerNow());
    }

    #[DataProvider('ownPayments')]
    public function test_separated_order_gives_back_the_credit_of_the_payment(bool $ownPaymentIsBooked): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $product = $this->product($this->owner);
        $orderedAt = now();
        $contact = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $message = Message::factory()->create(['user_id' => $this->owner->id]);
        // The click came after the order and before the payments
        EmailClick::create([
            'message_id' => $message->id,
            'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer',
            'clicked_at' => $orderedAt->copy()->addMinute(),
        ]);
        $this->travel(2)->minutes();
        $this->pay('ch_1', ['payment_intent' => 'pi_1']);
        $order = $this->order('1', ['details' => ['occurred_at' => $orderedAt]]);
        $refund = app(SalesLedger::class)->recordOrderRefund($this->owner, 'woocommerce', '1', 500);
        $this->assertSame($message->id, $order->attributed_message_id);
        $this->assertSame($message->id, $refund->attributed_message_id);
        if ($ownPaymentIsBooked) {
            $this->pay('ch_2');
        }

        $this->deliver($this->event('evt_s', 'checkout.session.completed', $this->checkout($product)), $this->connection)->assertOk();

        $this->assertSame($message->id, RevenueEvent::where('source', 'stripe')->sole()->attributed_message_id);
        // Credited only through a payment that is its own
        foreach ([$order, $refund] as $entry) {
            $this->assertSame($ownPaymentIsBooked ? $message->id : null, $entry->refresh()->attributed_message_id);
            $this->assertSame($ownPaymentIsBooked ? 'last_click' : 'none', $entry->attribution_type);
        }
    }

    public static function ownPayments(): array
    {
        return ['not reported yet' => [false], 'booked before' => [true]];
    }

    public function test_same_address_in_another_account_is_not_joined(): void
    {
        $this->order('1');
        $this->pay('ch_1', to: $this->stripeConnection());

        $this->useAnotherAccount();
        $this->order('1');

        $this->assertSame(3, RevenueEvent::sales()->count());
        $this->assertNull(StripeTransaction::sole()->counted_in_revenue_event_id);
    }

    public function test_order_reported_with_the_key_of_a_team_member_is_joined(): void
    {
        $member = User::factory()->create();
        $member->forceFill(['admin_user_id' => $this->owner->id])->save();

        $this->order('1', ['owner' => $member]);
        $this->pay('ch_1');
        $this->travel(1)->hours();
        $this->pay('ch_2');
        $this->order('2', ['owner' => $member]);

        $this->assertSame([$member->id, $member->id], RevenueEvent::pluck('user_id')->all());
    }

    public function test_refund_from_stripe_of_a_joined_payment_is_left_to_the_shop(): void
    {
        $order = $this->order('1');
        $this->pay('ch_1');

        $this->pay('ch_1', ['amount_refunded' => 19900, 'refunded' => true], 'charge.refunded');

        $this->assertSame(0, RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->count());
        $this->assertSame(19900, StripeTransaction::sole()->amount_refunded);
        $this->assertSame('refunded', StripeTransaction::sole()->status);
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_SHOP_ORDER);

        app(SalesLedger::class)->recordOrderRefund($this->owner, 'woocommerce', '1', 19900, 'r1');

        $this->assertSame($order->id, RevenueEvent::where('kind', RevenueEvent::KIND_REFUND)->sole()->refund_of_id);
        $this->assertSame(0, (int) RevenueEvent::money()->sum('amount'));
    }

    public function test_refund_that_is_the_first_news_of_a_payment_is_left_to_the_shop_too(): void
    {
        $order = $this->order('1');

        $payment = app(StripePayments::class)->recordCharge($this->connection, Charge::constructFrom(
            $this->charge('ch_1', ['amount_refunded' => 500])
        ));

        $this->assertJoined($order, 'ch_1');
        $this->assertSame(500, StripeTransaction::sole()->amount_refunded);
        $this->assertTrue($payment->wasChanged('amount_refunded'));
    }

    public function test_payment_refunded_before_the_order_came_keeps_its_entries(): void
    {
        $this->pay('ch_1');
        $this->pay('ch_1', ['amount_refunded' => 500], 'charge.refunded');

        $this->order('1');

        $this->assertSame([19900, -500, 19900], RevenueEvent::orderBy('id')->pluck('amount')->all());
        $this->assertNull(StripeTransaction::sole()->counted_in_revenue_event_id);
    }

    public function test_later_run_does_not_book_the_joined_payment_again(): void
    {
        $this->order('1');
        $this->pay('ch_1');
        $this->travel(1)->hours();
        $this->pay('ch_2');
        $this->order('2');
        $this->travel(1)->hours();
        // Not joined, because it was refunded before the order came. A later run leaves that alone
        $this->pay('ch_3', ['amount_refunded' => 500]);
        $this->order('3');
        $before = $this->ledgerNow();
        $this->assertCount(5, $before);

        $this->artisan('sales:sync-ledger', ['--all' => true])->assertSuccessful();
        $this->order('1');
        $this->order('2');

        $this->assertSame($before, $this->ledgerNow());
    }

    // --- Both sides at once ---

    public function test_order_stored_while_the_payment_is_being_stored_is_the_same_sale(): void
    {
        $order = null;
        $this->afterTheInsertInto('stripe_transactions', function () use (&$order) {
            $order = $this->order('1');
        });

        $this->pay('ch_1');

        $this->assertNotNull($order);
        $this->assertJoined($order, 'ch_1');
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_SHOP_ORDER);
    }

    public function test_payment_stored_while_the_order_is_being_stored_is_the_same_sale(): void
    {
        // Written past the ledger: the other request cannot see an order that is not committed
        $this->afterTheInsertInto('revenue_events', function () {
            $row = ['user_id' => $this->owner->id, 'amount' => 19900, 'currency' => 'PLN', 'customer_email' => 'anna@example.com'];
            $payment = DB::table('stripe_transactions')->insertGetId($row + [
                'stripe_connection_id' => $this->connection->id,
                'stripe_charge_id' => 'ch_1',
                'status' => 'completed',
                'paid_at' => now(),
            ]);
            DB::table('revenue_events')->insert($row + [
                'source' => 'stripe',
                'source_id' => (string) $payment,
                'occurred_at' => now(),
            ]);
        });

        $order = $this->order('1');

        $this->assertJoined($order, 'ch_1');
    }

    #[DataProvider('writers')]
    public function test_every_writer_locks_the_account_before_anything_else(string $writer): void
    {
        $member = User::factory()->create();
        $member->forceFill(['admin_user_id' => $this->owner->id])->save();
        $product = $this->product($member);
        $unbooked = StripeTransaction::create([
            'user_id' => $member->id,
            'stripe_connection_id' => $this->connection->id,
            'amount' => 19900,
            'currency' => 'PLN',
            'status' => 'completed',
        ]);
        $ofMember = $this->stripeConnection(['user_id' => $member->id]);

        $transactions = $this->transactionsOf(fn () => match ($writer) {
            'order' => $this->order('1', ['owner' => $member]),
            'charge' => $this->pay('ch_1', to: $ofMember),
            'checkout session' => $this->deliver($this->event('evt_s', 'checkout.session.completed', $this->checkout($product)), $this->connection),
            'later run' => app(SalesLedger::class)->syncTransaction($unbooked),
        });

        $writing = array_filter($transactions, fn (array $queries) => preg_grep('/^insert into .(revenue_events|stripe_transactions)/', array_column($queries, 0)));
        $this->assertCount(1, $writing);
        [$sql, $bindings] = reset($writing)[0];
        $this->assertMatchesRegularExpression('/^select .id. from .users. where /', $sql);
        $this->assertSame($this->owner->id, $bindings[0]);
        // SQLite has no row locks, so the clause is left out there
        if (DB::getDriverName() === 'mysql') {
            $this->assertStringEndsWith('for update', $sql);
            foreach (preg_grep('/^select .* from .users. .*for update$/', array_column(reset($writing), 0)) as $lock) {
                $this->assertSame($sql, $lock);
            }
        }
    }

    public static function writers(): array
    {
        return ['order' => ['order'], 'charge' => ['charge'], 'checkout session' => ['checkout session'], 'later run' => ['later run']];
    }

    public function test_payment_joined_after_it_was_read_is_not_booked_again(): void
    {
        $this->pay('ch_1');
        $readBefore = StripeTransaction::sole();
        $order = $this->order('1');

        $this->assertSame([], app(SalesLedger::class)->syncTransaction($readBefore));

        $this->assertJoined($order, 'ch_1');
        $this->assertSame($order->id, $readBefore->counted_in_revenue_event_id);
    }

    public function test_log_names_no_buyer(): void
    {
        $lines = [];
        Event::listen(function (MessageLogged $line) use (&$lines) {
            $lines[] = $line->message . json_encode($line->context);
        });

        $this->order('1');
        $this->pay('ch_1');
        $this->pay('ch_2');
        $this->order('2');

        $log = implode("\n", $lines);
        $this->assertSame(2, substr_count($log, 'counted as a shop order'));
        $this->assertStringNotContainsStringIgnoringCase('anna', $log);
    }

    /** What the other request writes when this one has written its own row and not looked for the other yet. */
    private function afterTheInsertInto(string $table, callable $write): void
    {
        $state = 'waiting';
        DB::listen(function (QueryExecuted $query) use (&$state, $table, $write) {
            if ($state === 'waiting' && preg_match("/^insert into .{$table}/", $query->sql)) {
                // Not yet: the ID of the inserted row is still to be read, and another insert would change it
                $state = 'inserted';
            } elseif ($state === 'inserted') {
                $state = 'written';
                $write();
            }
        });
    }

    /**
     * The queries of each transaction the work opens, with their bindings. The
     * test itself runs in one, so those are the ones at the second level.
     *
     * @return list<list<array{string, array}>>
     */
    private function transactionsOf(callable $work): array
    {
        $transactions = [];
        Event::listen(function (TransactionBeginning $event) use (&$transactions) {
            if ($event->connection->transactionLevel() === 2) {
                $transactions[] = [];
            }
        });
        DB::listen(function (QueryExecuted $query) use (&$transactions) {
            if ($transactions && $query->connection->transactionLevel() >= 2) {
                $transactions[array_key_last($transactions)][] = [$query->sql, $query->bindings];
            }
        });
        $work();

        return $transactions;
    }

    private function product(User $seller): StripeProduct
    {
        return StripeProduct::create([
            'user_id' => $seller->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Course',
            'price' => 19900,
            'currency' => 'PLN',
        ]);
    }

    private function checkout(StripeProduct $product): array
    {
        return [
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 19900,
            'currency' => 'pln',
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'metadata' => ['netsendo_product_id' => (string) $product->id],
            'mode' => 'payment',
            'payment_intent' => 'pi_1',
            'payment_status' => 'paid',
        ];
    }

    private function useAnotherAccount(): void
    {
        $this->owner = User::factory()->create();
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
    }

    /**
     * @param array{owner?: User, source?: string, customerEmail?: ?string, details?: array{occurred_at?: CarbonInterface, metadata?: array}} $values
     */
    private function order(string $number, array $values = []): RevenueEvent
    {
        return app(SalesLedger::class)->recordOrder(...$values + [
            'owner' => $this->owner,
            'source' => RevenueEvent::SOURCE_WOOCOMMERCE,
            'externalOrderId' => $number,
            'amountMinor' => 19900,
            'currency' => 'PLN',
            'customerEmail' => 'anna@example.com',
        ]);
    }

    private function pay(string $chargeId, array $values = [], string $type = 'charge.succeeded', ?StripeConnection $to = null): void
    {
        $this->deliver(
            $this->event('evt_' . ++$this->events, $type, $this->charge($chargeId, $values)),
            $to ?? $this->connection
        )->assertOk();
    }

    /** Without a payment intent, so that Stripe is not asked for an invoice. */
    private function charge(string $id, array $values = []): array
    {
        return array_replace([
            'id' => $id,
            'object' => 'charge',
            'amount' => 19900,
            'amount_captured' => 19900,
            'amount_refunded' => 0,
            'billing_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'captured' => true,
            'created' => now()->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'description' => null,
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => null,
            'receipt_email' => null,
            'refunded' => false,
            'status' => 'succeeded',
        ], $values);
    }

    private function assertJoined(RevenueEvent $order, string $chargeId): void
    {
        $payment = StripeTransaction::where('stripe_charge_id', $chargeId)->sole();
        $entry = RevenueEvent::sole();

        $this->assertTrue($entry->is($order));
        $this->assertSame(RevenueEvent::SOURCE_WOOCOMMERCE, $entry->source);
        $this->assertSame($entry->id, $payment->counted_in_revenue_event_id);
        $this->assertSame($payment->id, $entry->metadata['stripe_transaction_id']);
    }

    private function assertJournal(string $state, ?string $reason = null): void
    {
        $entry = StripeEvent::orderByDesc('id')->first();

        $this->assertSame([$state, $reason], [$entry->state, $entry->reason]);
    }

    private function ledgerNow(): array
    {
        return RevenueEvent::orderBy('id')->get(['id', 'source', 'amount', 'metadata'])->toArray();
    }
}
