<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Jobs\ImportStripeHistory;
use App\Models\EmailClick;
use App\Models\Message;
use App\Models\RevenueEvent;
use App\Models\SalesReactionItem;
use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeSubscription;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use App\Services\AffiliateConversionService;
use App\Services\Sales\SalesLedger;
use App\Services\Stripe\StripeHistoryImport;
use App\Services\Stripe\StripeSideEffects;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use PDOException;
use RuntimeException;
use Stripe\Exception\PermissionException;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * What a Stripe account sold before it was connected is read page by page into
 * the same ledger the events write to, and nothing else happens because of it.
 */
class StripeHistoryImportTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private StripeConnection $connection;

    private MockInterface $sideEffects;

    private MockInterface $affiliates;

    /** @var list<array> what the account has at Stripe, the newest first */
    private array $charges = [];

    /** @var array<string, array> by payment intent */
    private array $invoices = [];

    /** @var array<string, list<array>> by charge */
    private array $disputes = [];

    /** @var list<array> */
    private array $subscriptions = [];

    /** @var array<string, array> by id */
    private array $sessions = [];

    /** How many items Stripe gives at once. */
    private int $pageSize = 2;

    /** @var Closure|null gets the path and the parameters, returns an answer or null for the usual one */
    private ?Closure $instead = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        Sleep::fake();
        config(['services.stripe' => []]);
        $this->owner = User::factory()->create();
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
        $this->sideEffects = $this->spy(StripeSideEffects::class);

        $this->stripeAnswers(function (string $method, string $url, array $params) {
            $path = parse_url($url, PHP_URL_PATH);

            return ($this->instead ? ($this->instead)($path, $params) : null) ?? match (true) {
                $method !== 'get' => $this->fail("Stripe was asked to change something: {$path}"),
                $path === '/v1/charges' => $this->page(array_values(array_filter(
                    $this->charges,
                    fn (array $charge) => $charge['created'] >= $params['created']['gte']
                )), $params),
                $path === '/v1/subscriptions' => $this->page($this->subscriptions, $params),
                $path === '/v1/disputes' => $this->stripeList($this->disputes[$params['charge']] ?? []),
                $path === '/v1/invoice_payments' => $this->stripeList(
                    isset($this->invoices[$params['payment']['payment_intent']])
                        ? [['id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => $this->invoices[$params['payment']['payment_intent']]]]
                        : []
                ),
                str_starts_with($path, '/v1/checkout/sessions/') => isset($this->sessions[basename($path)])
                    ? [json_encode($this->sessions[basename($path)]), 200, []]
                    : $this->stripeError(404),
                // A key that may not name its account
                $path === '/v1/account' => $this->stripeError(403),
                default => $this->fail("Stripe was asked for something: {$path}"),
            };
        });
    }

    // --- Payments ---

    public function test_history_is_read_page_by_page_and_dated_at_the_payment(): void
    {
        $ages = ['ch_1' => 30, 'ch_2' => 80, 'ch_3' => 150, 'ch_4' => 200];
        foreach ($ages as $id => $days) {
            $this->charges[] = $this->charge($id, $days);
        }

        $this->assertTrue($this->import());

        $this->assertSame(4, StripeTransaction::where('from_history', true)->count());
        $this->assertSame(4, RevenueEvent::count());
        foreach ($ages as $id => $days) {
            $sale = $this->entries($id)->sole();
            $this->assertEquals(now()->subDays($days), $sale->occurred_at);
            $this->assertTrue($sale->from_history);
            $this->assertSame(10000, $sale->amount);
        }

        $asked = $this->asked('/v1/charges');
        $this->assertCount(2, $asked);
        $this->assertSame(now()->subMonths(12)->getTimestamp(), $asked[0]['created']['gte']);
        $this->assertSame(100, $asked[0]['limit']);
        $this->assertSame(['data.customer', 'data.refunds'], $asked[0]['expand']);
        $this->assertArrayNotHasKey('starting_after', $asked[0]);
        $this->assertSame('ch_2', $asked[1]['starting_after']);
        $this->assertSame($asked[0]['created'], $asked[1]['created']);

        $this->connection->refresh();
        $this->assertSame('done', $this->connection->history_state);
        $this->assertEquals(now()->subMonths(12), $this->connection->history_from);
        $this->assertEquals(now(), $this->connection->history_done_at);
        $this->assertNull($this->connection->history_error);
    }

    public function test_history_runs_no_purchase_actions_and_creates_no_people(): void
    {
        Queue::fake([DispatchWebhookJob::class]);
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Shop',
            'url' => 'https://example.com/hook',
            'events' => ['stripe.purchase_completed', 'stripe.payment_refunded'],
            'is_active' => true,
        ]);
        $product = $this->product();
        $this->charges = [
            $this->charge('ch_1', 30, ['metadata' => ['netsendo_product_id' => (string) $product->id], 'amount_refunded' => 10000, 'refunded' => true]),
            $this->charge('ch_2', 1),
        ];

        $this->import();

        $this->assertSame(2, StripeTransaction::count());
        $this->assertSame($product->id, $this->stored('ch_1')->stripe_product_id);
        $this->assertNoActions();
        $this->assertSame(0, Subscriber::count());
        Queue::assertNothingPushed();
    }

    public function test_the_expanded_customer_is_not_asked_for_again(): void
    {
        $nobody = ['billing_details' => ['email' => null, 'name' => null]];
        $this->charges = [
            $this->charge('ch_1', 30, $nobody + ['customer' => ['id' => 'cus_1', 'object' => 'customer', 'email' => 'jan@example.com', 'name' => 'Jan']]),
            $this->charge('ch_2', 40, $nobody + ['customer' => ['id' => 'cus_2', 'object' => 'customer', 'deleted' => true]]),
        ];

        $this->assertTrue($this->import());

        $this->assertSame('jan@example.com', $this->stored('ch_1')->customer_email);
        $this->assertSame('cus_1', $this->stored('ch_1')->stripe_customer_id);
        $this->assertNull($this->stored('ch_2')->customer_email);
    }

    public function test_failed_and_uncaptured_charges_are_left_out(): void
    {
        $this->charges = [
            $this->charge('ch_1', 30, ['status' => 'failed', 'captured' => false, 'amount_captured' => 0]),
            $this->charge('ch_2', 40, ['captured' => false, 'amount_captured' => 0]),
            $this->charge('ch_3', 50),
        ];

        $this->assertTrue($this->import());

        $this->assertSame(['ch_3'], StripeTransaction::pluck('stripe_charge_id')->all());
        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(0, SalesReactionItem::count());
    }

    public function test_payment_already_known_from_an_event_is_not_doubled(): void
    {
        $charge = $this->charge('ch_1', 0);
        $this->deliver($this->event('evt_1', 'charge.succeeded', $charge), $this->connection)->assertOk();
        // Reported by its event while the import is on its way
        $during = $this->charge('ch_2', 0);
        $this->charges = [$during, $charge, $this->charge('ch_3', 40)];
        $this->instead = function (string $path) use ($during) {
            $this->instead = null;
            $this->deliver($this->event('evt_2', 'charge.succeeded', $during), $this->connection)->assertOk();
        };

        $this->assertTrue($this->import());

        $this->assertSame(3, StripeTransaction::count());
        $this->assertSame(30000, (int) RevenueEvent::sum('amount'));
        $this->assertSame(3, RevenueEvent::count());
        $this->assertFalse($this->stored('ch_1')->from_history);
    }

    public function test_payment_counted_as_a_shop_order_does_not_stop_the_import(): void
    {
        $order = app(SalesLedger::class)->recordOrder(
            $this->owner, RevenueEvent::SOURCE_WOOCOMMERCE, '77', 10000, 'PLN', 'anna@example.com',
            details: ['occurred_at' => now()->subDays(30)->addMinutes(2)]
        );
        $this->charges = [$this->charge('ch_1', 30), $this->charge('ch_2', 31)];

        $this->assertTrue($this->import());

        $this->assertSame($order->id, (int) $this->stored('ch_1')->counted_in_revenue_event_id);
        $this->assertCount(0, $this->entries('ch_1'));
        $this->assertCount(1, $this->entries('ch_2'));
        $this->assertSame('done', $this->connection->refresh()->history_state);
    }

    // --- Refunds and disputes ---

    public function test_refunded_payment_from_history_has_its_refund(): void
    {
        $this->charges = [$this->charge('ch_1', 200, [
            'amount_refunded' => 2500,
            'refunds' => $this->refunds([
                ['id' => 're_3', 'created' => now()->subDays(20)->getTimestamp(), 'amount' => 700, 'status' => 'failed'],
                ['id' => 're_1', 'created' => now()->subDays(180)->getTimestamp(), 'amount' => 1000, 'status' => 'succeeded'],
                ['id' => 're_2', 'created' => now()->subDays(150)->getTimestamp(), 'amount' => 1500, 'status' => 'succeeded'],
            ]),
        ])];

        $this->import();

        [$sale, $refund] = $this->entries('ch_1')->all();
        $this->assertSame([10000, -2500], [$sale->amount, $refund->amount]);
        $this->assertEquals(now()->subDays(200), $sale->occurred_at);
        $this->assertEquals(now()->subDays(150), $refund->occurred_at);
        $this->assertTrue($refund->from_history);
        $this->assertSame(2500, $this->stored('ch_1')->amount_refunded);
        $this->assertNoActions();
    }

    public function test_refund_without_its_list_is_dated_at_the_payment(): void
    {
        $this->charges = [
            $this->charge('ch_1', 200, ['amount_refunded' => 10000, 'refunded' => true]),
            $this->charge('ch_2', 210, ['amount_refunded' => 100, 'refunds' => $this->refunds([])]),
        ];

        $this->import();

        $this->assertSame('refunded', $this->stored('ch_1')->status);
        $this->assertEquals(now()->subDays(200), $this->entries('ch_1')->last()->occurred_at);
        $this->assertEquals(now()->subDays(210), $this->entries('ch_2')->last()->occurred_at);
    }

    public function test_later_refund_of_an_imported_payment_is_reported_as_it_happens(): void
    {
        $charge = $this->charge('ch_1', 200, [
            'amount_refunded' => 2500,
            'refunds' => $this->refunds([['id' => 're_1', 'created' => now()->subDays(150)->getTimestamp()]]),
        ]);
        $this->charges = [$charge];
        $this->import();

        $this->deliver(
            $this->event('evt_1', 'charge.refunded', ['amount_refunded' => 4000, 'refunds' => null] + $charge),
            $this->connection
        )->assertOk();

        $refund = $this->entries('ch_1')->last();
        $this->assertSame(-1500, $refund->amount);
        $this->assertEquals(now(), $refund->occurred_at);
        $this->assertFalse($refund->from_history);
        $this->assertTrue($this->entries('ch_1')[1]->from_history);
    }

    public function test_lost_dispute_from_history_reduces_revenue(): void
    {
        $this->charges = [$this->charge('ch_1', 100, ['disputed' => true]), $this->charge('ch_2', 110)];
        $this->disputes['ch_1'] = [$this->dispute('lost', 90)];

        $this->import();

        [$sale, $loss] = $this->entries('ch_1')->all();
        $this->assertSame([10000, -10000], [$sale->amount, $loss->amount]);
        $this->assertEquals(now()->subDays(90), $loss->occurred_at);
        $this->assertTrue($loss->from_history);
        $this->assertSame([['charge' => 'ch_1']], $this->asked('/v1/disputes'));
        $this->assertSame(0, SalesReactionItem::where('state', SalesReactionItem::STATE_OPEN)->count());
        $this->assertNoActions();
    }

    public function test_only_a_dispute_that_still_runs_waits_for_the_owner(): void
    {
        $this->charges = [$this->charge('ch_1', 10, ['disputed' => true]), $this->charge('ch_2', 60, ['disputed' => true])];
        $this->disputes = [
            'ch_1' => [$this->dispute('needs_response', 5)],
            'ch_2' => [$this->dispute('won', 50, ['id' => 'dp_2', 'charge' => 'ch_2'])],
        ];

        $this->import();

        $open = SalesReactionItem::where('state', SalesReactionItem::STATE_OPEN)->sole();
        $this->assertSame('stripe:dp_1', $open->external_key);
        $this->assertEquals(now()->subDays(5), $open->occurred_at);
        $this->assertSame(20000, (int) RevenueEvent::sum('amount'));
    }

    // --- Payments known from their checkout session only ---

    public function test_payment_known_from_its_session_only_is_completed_and_not_doubled(): void
    {
        $payment = $this->soldBySession('cs_1', 60);
        $entry = (array) DB::table('revenue_events')->sole();
        $this->sessions['cs_1'] = $this->checkoutSession('cs_1', 'in_1');
        $this->charges = [$this->charge('ch_1', 60)];
        $this->invoices = ['pi_ch_1' => $this->invoice('in_1', 'subscription_create')];

        $this->assertTrue($this->import());

        $after = StripeTransaction::sole();
        $this->assertSame($payment->id, $after->id);
        $this->assertSame(
            ['ch_1', 'pi_ch_1', 'in_1', 'sub_1', 'cus_1'],
            [$after->stripe_charge_id, $after->stripe_payment_intent_id, $after->stripe_invoice_id, $after->stripe_subscription_id, $after->stripe_customer_id]
        );
        $this->assertSame($entry, (array) DB::table('revenue_events')->sole());
        $this->assertNoActions();
    }

    public function test_completing_a_payment_changes_only_its_empty_identifiers(): void
    {
        $payment = $this->soldBySession('cs_1', 60, ['stripe_customer_id' => 'cus_known']);
        $this->sessions['cs_1'] = $this->checkoutSession('cs_1', 'in_1');
        $before = (array) DB::table('stripe_transactions')->sole();
        $this->travel(1)->hours();

        $this->assertTrue(app(StripeHistoryImport::class)->completeSessions($this->connection));

        $this->assertSame(
            ['stripe_invoice_id' => 'in_1', 'stripe_subscription_id' => 'sub_1'],
            array_diff_assoc((array) DB::table('stripe_transactions')->sole(), $before)
        );
        $this->stripeRequests = [];
        $this->assertTrue(app(StripeHistoryImport::class)->completeSessions($this->connection));
        $this->assertSame([], $this->stripeRequests);
        $this->assertSame($payment->id, StripeTransaction::sole()->id);
    }

    public function test_session_stripe_does_not_know_is_asked_for_once(): void
    {
        $this->soldBySession('cs_gone', 60);
        $this->soldBySession('cs_empty', 50);
        $this->sessions['cs_empty'] = ['id' => 'cs_empty', 'object' => 'checkout.session'];
        $this->charges = [$this->charge('ch_1', 30)];

        $this->assertTrue($this->import());

        foreach (['cs_gone', 'cs_empty'] as $id) {
            $row = StripeTransaction::where('stripe_session_id', $id)->sole();
            $this->assertTrue($row->metadata['session_checked']);
            $this->assertSame('subscription', $row->metadata['mode']);
        }
        $this->assertCount(1, $this->entries('ch_1'));
        $this->stripeRequests = [];
        $this->assertTrue(app(StripeHistoryImport::class)->completeSessions($this->connection));
        $this->assertSame([], $this->stripeRequests);
    }

    public function test_session_that_cannot_be_read_now_ends_the_run(): void
    {
        $this->soldBySession('cs_1', 60);
        $this->charges = [$this->charge('ch_1', 60)];
        $this->instead = fn (string $path) => str_contains($path, '/sessions/') ? $this->stripeError(500) : null;

        $this->assertImportThrows(\Stripe\Exception\ApiErrorException::class);

        $this->assertSame([], $this->asked('/v1/charges'));
        $this->assertArrayNotHasKey('session_checked', StripeTransaction::sole()->metadata);
        $this->assertSame('running', $this->connection->refresh()->history_state);
        $this->assertNull($this->connection->history_cursor);
    }

    public function test_two_payments_of_one_invoice_are_left_as_they_are(): void
    {
        $payment = $this->soldBySession('cs_1', 60);
        $other = StripeTransaction::create([
            'user_id' => $this->owner->id, 'stripe_connection_id' => $this->connection->id, 'stripe_charge_id' => 'ch_1',
            'stripe_invoice_id' => 'in_1', 'amount' => 10000, 'currency' => 'PLN', 'status' => 'completed',
        ]);
        $before = $other->fresh()->toArray();
        $this->sessions['cs_1'] = $this->checkoutSession('cs_1', 'in_1');
        Log::spy();

        $this->assertTrue(app(StripeHistoryImport::class)->completeSessions($this->connection));

        $this->assertNull($payment->refresh()->stripe_invoice_id);
        $this->assertTrue($payment->metadata['session_checked']);
        $this->assertSame($before, $other->fresh()->toArray());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === [
            'transaction_id' => $payment->id, 'other_transaction_id' => $other->id,
        ]);
    }

    // --- Refunds read before their event ---

    public function test_refund_the_import_read_first_is_announced_once_by_its_event(): void
    {
        $refunded = $this->readRefundedPayment();
        $this->assertNoActions();
        $this->announceForReal();

        $event = $this->event('evt_1', 'charge.refunded', $refunded);
        $this->deliver($event, $this->connection)->assertOk();
        $this->deliver($event, $this->connection)->assertOk();
        $this->deliver(['id' => 'evt_2'] + $event, $this->connection)->assertOk();

        Queue::assertPushed(DispatchWebhookJob::class, 1);
        $this->affiliates->shouldHaveReceived('recordRefund')->once()->with('cs_1', 10000);
        $this->assertSame(2, RevenueEvent::count());
        $this->assertTrue($this->entries('ch_1')->last()->from_history);
    }

    public function test_refund_stays_to_be_announced_until_its_event_is_kept(): void
    {
        $refunded = $this->readRefundedPayment();
        $this->announceForReal();
        $broken = true;
        StripeEvent::updating(function (StripeEvent $entry) use (&$broken) {
            if ($broken && $entry->state !== StripeEvent::STATE_ERROR && $entry->isDirty('state')) {
                throw new RuntimeException('The journal cannot be written');
            }
        });
        $event = $this->event('evt_1', 'charge.refunded', $refunded);

        $this->deliver($event, $this->connection)->assertStatus(500);
        Queue::assertNothingPushed();
        $broken = false;
        $this->deliver($event, $this->connection)->assertOk();

        Queue::assertPushed(DispatchWebhookJob::class, 1);
        $this->affiliates->shouldHaveReceived('recordRefund')->once();
    }

    public function test_other_events_and_lost_disputes_announce_no_refund(): void
    {
        $refunded = $this->readRefundedPayment();
        $this->charges = [$this->charge('ch_2', 20, ['disputed' => true, 'metadata' => $refunded['metadata']])];
        $this->disputes['ch_2'] = [$this->dispute('lost', 10, ['charge' => 'ch_2'])];
        $this->connection->update(['history_state' => null, 'history_cursor' => null]);
        $this->import();

        $this->deliver($this->event('evt_1', 'charge.captured', $refunded), $this->connection)->assertOk();
        $this->deliver($this->event('evt_2', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();

        $this->assertNoActions();
    }

    // --- Subscriptions ---

    public function test_renewal_with_a_product_of_its_own_gets_the_credit_of_the_first_payment(): void
    {
        [$seller, $message] = $this->clickBefore(now()->subDays(60));
        $this->product($seller);
        $this->charges = [$this->charge('ch_2', 30), $this->charge('ch_1', 60)];
        foreach (['ch_1' => 'subscription_create', 'ch_2' => 'subscription_cycle'] as $id => $reason) {
            $this->invoices["pi_{$id}"] = $this->invoice("in_{$id}", $reason);
            $this->invoices["pi_{$id}"]['lines']['data'][0]['pricing'] = ['price_details' => ['product' => 'prod_1']];
        }

        $this->import();

        $renewal = $this->entries('ch_2')->sole();
        $this->assertSame(RevenueEvent::ATTRIBUTION_LAST_CLICK, $renewal->attribution_type);
        $this->assertSame($message->id, $renewal->attributed_message_id);
        $before = $this->rows();
        $this->travel(1)->hours();
        $this->connection->update(['history_state' => 'failed', 'history_cursor' => null]);
        $this->assertTrue($this->import());
        $this->assertSame($before, $this->rows());
    }

    public function test_renewals_get_the_product_of_the_first_payment_after_the_import(): void
    {
        [$seller, $message] = $this->clickBefore(now()->subDays(60));
        $product = $this->product($seller);
        // The first payment is refunded in part; the renewal has its own refund, which follows its sale
        $this->charges = [
            $this->charge('ch_2', 30, ['amount_refunded' => 1000]),
            $this->charge('ch_1', 60, ['metadata' => ['netsendo_product_id' => (string) $product->id]]),
        ];
        $this->invoices = [
            'pi_ch_1' => $this->invoice('in_1', 'subscription_create'),
            'pi_ch_2' => $this->invoice('in_2', 'subscription_cycle'),
        ];

        $this->assertTrue($this->import());

        foreach (['ch_1', 'ch_2'] as $id) {
            $this->assertSame($product->id, $this->stored($id)->stripe_product_id, $id);
            $this->assertSame($seller->id, $this->stored($id)->user_id, $id);
        }
        $this->assertCount(3, RevenueEvent::all());
        foreach (RevenueEvent::all() as $entry) {
            $this->assertSame($message->id, $entry->attributed_message_id);
            $this->assertSame($seller->id, $entry->user_id);
            $this->assertSame('Membership', $entry->product_name);
            $this->assertNotNull($entry->subscriber_id);
        }
        $this->assertSame([10000, -1000], $this->entries('ch_2')->pluck('amount')->all());
    }

    public function test_renewals_of_another_connection_are_left_alone(): void
    {
        $other = $this->stripeConnection(['user_id' => $this->owner->id, 'secret_key' => 'sk_test_2']);
        $stray = StripeTransaction::create([
            'user_id' => $this->owner->id, 'stripe_connection_id' => $other->id, 'stripe_charge_id' => 'ch_9',
            'stripe_subscription_id' => 'sub_1', 'amount' => 100, 'currency' => 'PLN', 'status' => 'completed',
            'payment_kind' => RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL, 'paid_at' => now(),
        ]);
        $this->charges = [$this->charge('ch_1', 60, ['metadata' => ['netsendo_product_id' => (string) $this->product()->id]])];
        $this->invoices = ['pi_ch_1' => $this->invoice('in_1', 'subscription_create')];

        $this->import();

        $this->assertNull($stray->refresh()->stripe_product_id);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_subscriptions_are_known_after_the_import(): void
    {
        $this->subscriptions = [
            $this->subscription('sub_1'),
            $this->subscription('sub_2', ['cancel_at_period_end' => true]),
            $this->subscription('sub_3', ['status' => 'canceled', 'ended_at' => now()->subDays(20)->getTimestamp()]),
        ];

        $this->assertTrue($this->import());

        $this->assertSame(
            ['sub_1' => 'active', 'sub_2' => 'active', 'sub_3' => 'canceled'],
            StripeSubscription::orderBy('stripe_subscription_id')->pluck('status', 'stripe_subscription_id')->all()
        );
        $this->assertSame('anna@example.com', StripeSubscription::first()->customer_email);
        $this->assertSame(['stripe:sub_2:canceled'], SalesReactionItem::pluck('external_key')->all());
        $asked = $this->asked('/v1/subscriptions');
        $this->assertCount(2, $asked);
        $this->assertSame('all', $asked[0]['status']);
        $this->assertSame('sub_2', $asked[1]['starting_after']);
    }

    public function test_newer_state_of_a_subscription_from_an_event_stays(): void
    {
        $this->subscriptions = [$this->subscription('sub_1')];
        $this->instead = function (string $path) {
            if ($path !== '/v1/subscriptions') {
                return null;
            }
            $this->instead = null;
            // Changes right after Stripe made the list, and the event is quicker than the import
            $this->travel(5)->seconds();
            $this->deliver($this->event('evt_1', 'customer.subscription.updated', $this->subscription('sub_1', ['status' => 'past_due']), now()->getTimestamp()), $this->connection)->assertOk();
            $this->travel(5)->seconds();

            return null;
        };

        $this->import();

        $this->assertSame('past_due', StripeSubscription::sole()->status);
    }

    // --- Interrupted and repeated runs ---

    public function test_interrupted_import_continues_from_the_last_page(): void
    {
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20), $this->charge('ch_3', 30), $this->charge('ch_4', 40)];
        $this->instead = fn (string $path, array $params) => isset($params['starting_after']) ? $this->stripeError(500) : null;

        $this->assertImportThrows(\Stripe\Exception\ApiErrorException::class);
        $this->assertSame(2, StripeTransaction::count());
        $this->assertSame('ch_2', $this->connection->refresh()->history_cursor);
        $this->assertSame('running', $this->connection->history_state);
        $from = $this->connection->history_from;
        $rows = $this->rows();

        $this->instead = null;
        $this->stripeRequests = [];
        $this->travel(1)->hours();
        $this->assertTrue($this->import());

        $asked = $this->asked('/v1/charges');
        $this->assertCount(1, $asked);
        $this->assertSame('ch_2', $asked[0]['starting_after']);
        $this->assertSame($from->getTimestamp(), $asked[0]['created']['gte']);
        $this->assertSame(4, StripeTransaction::count());
        $this->assertSame(4, RevenueEvent::count());
        $this->assertSame($rows, array_intersect_key($this->rows(), $rows));
    }

    public function test_reading_the_same_history_again_changes_nothing(): void
    {
        $this->charges = [
            $this->charge('ch_3', 5, ['disputed' => true]),
            $this->charge('ch_2', 30, ['amount_refunded' => 1000, 'disputed' => true]),
            $this->charge('ch_1', 60, ['metadata' => ['netsendo_product_id' => (string) $this->product()->id]]),
        ];
        $this->disputes = [
            'ch_3' => [$this->dispute('needs_response', 4, ['id' => 'dp_3', 'charge' => 'ch_3'])],
            'ch_2' => [$this->dispute('lost', 20, ['charge' => 'ch_2'])],
        ];
        $this->invoices = [
            'pi_ch_1' => $this->invoice('in_1', 'subscription_create'),
            'pi_ch_2' => $this->invoice('in_2', 'subscription_cycle'),
        ];
        $this->subscriptions = [$this->subscription('sub_1', ['cancel_at_period_end' => true])];
        $this->import();
        $before = $this->rows();
        $items = SalesReactionItem::orderBy('id')->get()->toArray();
        $this->assertSame([10000, -1000, -9000], $this->entries('ch_2')->pluck('amount')->all());

        $this->travel(1)->days();
        $this->connection->update(['history_state' => 'failed', 'history_cursor' => null]);
        $this->assertTrue($this->import());

        $this->assertSame($before, $this->rows());
        $this->assertSame($items, SalesReactionItem::orderBy('id')->get()->toArray());
    }

    public function test_one_run_reads_a_limited_number_of_pages(): void
    {
        $this->pageSize = 1;
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20), $this->charge('ch_3', 30)];
        $this->subscriptions = [$this->subscription('sub_1'), $this->subscription('sub_2')];

        $this->assertFalse($this->import(2));
        $this->assertSame(2, StripeTransaction::count());

        $runs = 1;
        while (!$this->import(1)) {
            $this->assertLessThan(10, ++$runs);
        }

        $this->assertSame(3, StripeTransaction::count());
        $this->assertSame(2, StripeSubscription::count());
        $this->assertSame('done', $this->connection->refresh()->history_state);
    }

    public function test_run_out_of_time_stops_after_a_whole_payment(): void
    {
        $this->pageSize = 100;
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20), $this->charge('ch_3', 30)];
        $this->instead = function (string $path) {
            if ($path === '/v1/invoice_payments') {
                $this->travel(30)->seconds();
            }

            return null;
        };

        $this->assertFalse($this->import());
        $this->assertSame(['ch_1', 'ch_2'], StripeTransaction::orderBy('id')->pluck('stripe_charge_id')->all());
        $this->assertSame('ch_2', $this->connection->refresh()->history_cursor);

        $this->assertTrue($this->import());
        $this->assertSame(3, RevenueEvent::count());
    }

    public function test_failure_inside_a_payment_leaves_nothing_of_it(): void
    {
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20, ['disputed' => true])];
        $this->disputes['ch_2'] = [$this->dispute('lost', 15, ['charge' => 'ch_2'])];
        $this->instead = fn (string $path) => $path === '/v1/disputes' ? $this->stripeError(500) : null;

        $this->assertImportThrows(\Stripe\Exception\ApiErrorException::class);

        $this->assertSame(['ch_1'], StripeTransaction::pluck('stripe_charge_id')->all());
        $this->assertSame(1, RevenueEvent::count());

        $this->instead = null;
        $this->assertTrue($this->import());
        $this->assertSame(10000, (int) RevenueEvent::sum('amount'));
        $this->assertSame(3, RevenueEvent::count());
    }

    public function test_finished_import_does_not_start_again(): void
    {
        $this->connection->update(['history_state' => 'done', 'history_done_at' => now()->subDay()]);

        $this->assertTrue($this->import());
        (new ImportStripeHistory($this->connection->id))->handle(app(StripeHistoryImport::class));

        $this->assertSame([], $this->stripeRequests);
        $this->assertEquals(now()->subDay(), $this->connection->refresh()->history_done_at);
    }

    public function test_page_that_shows_the_connection_is_not_told_of_a_change(): void
    {
        $before = $this->connection->updated_at;
        $this->charges = [$this->charge('ch_1', 10)];
        $this->travel(1)->hours();

        $this->import();

        $this->assertEquals($before, $this->connection->refresh()->updated_at);
    }

    public function test_events_get_their_turn_during_a_page(): void
    {
        $this->pageSize = 100;
        for ($i = 1; $i <= 10; $i++) {
            $this->charges[] = $this->charge("ch_{$i}", $i);
        }
        $this->instead = function (string $path) {
            if ($path === '/v1/invoice_payments') {
                $this->travel(300)->milliseconds();
            }

            return null;
        };
        $free = [];
        Sleep::whenFakingSleep(function () use (&$free) {
            $lock = Cache::lock("stripe:connection:{$this->connection->id}", 5);
            $free[] = $lock->get();
            $lock->release();
        });

        $this->assertTrue($this->import());

        // 3 seconds of work
        $this->assertGreaterThanOrEqual(3, count($free));
        $this->assertNotContains(false, $free);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 300, count($free));
    }

    public function test_events_get_their_turn_while_sessions_are_completed(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->soldBySession("cs_{$i}", 60);
        }
        $this->instead = function () {
            $this->travel(300)->milliseconds();

            return null;
        };

        app(StripeHistoryImport::class)->completeSessions($this->connection);

        Sleep::assertSleptTimes(2);
    }

    public function test_cursor_stripe_no_longer_knows_starts_the_step_again(): void
    {
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20), $this->charge('ch_3', 30)];
        $this->connection->update(['history_state' => 'failed', 'history_from' => now()->subYear(), 'history_cursor' => 'ch_gone']);
        $this->instead = fn (string $path, array $params) => ($params['starting_after'] ?? null) === 'ch_gone' ? $this->stripeError(400) : null;

        $this->assertTrue($this->import());

        $this->assertSame(3, RevenueEvent::count());
    }

    public function test_refused_question_without_a_cursor_is_an_error(): void
    {
        $this->connection->update(['stripe_account_id' => 'acct_1']);
        $this->instead = fn () => $this->stripeError(400);

        $this->assertImportThrows(\Stripe\Exception\InvalidRequestException::class);

        $this->assertCount(1, $this->stripeRequests);
    }

    public function test_payment_made_after_the_import_began_is_no_history(): void
    {
        $this->instead = function (string $path) {
            if ($path === '/v1/charges') {
                $this->instead = null;
                $this->travel(5)->seconds();
                $this->charges = [$this->charge('ch_1', 0, ['amount_refunded' => 1000]), $this->charge('ch_2', 1)];
            }

            return null;
        };

        $this->import();

        $this->assertFalse($this->stored('ch_1')->from_history);
        $this->assertFalse($this->entries('ch_1')->first()->from_history);
        $this->assertTrue($this->stored('ch_2')->from_history);
        $this->assertNoActions();

        // Its refund still has to be announced
        $this->stored('ch_1')->update(['stripe_product_id' => $this->product()->id]);
        $this->deliver($this->event('evt_1', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();
        $this->sideEffects->shouldHaveReceived('afterRefund')->once();
    }

    public function test_finished_import_is_not_changed_by_a_run_left_over(): void
    {
        $this->pageSize = 1;
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20)];
        $this->instead = function (string $path) {
            if ($path === '/v1/invoice_payments') {
                DB::table('stripe_connections')->update(['history_state' => 'done', 'history_cursor' => null]);
            }

            return null;
        };

        $this->import(1);
        (new ImportStripeHistory($this->connection->id))->failed(new RuntimeException());

        $this->connection->refresh();
        $this->assertSame('done', $this->connection->history_state);
        $this->assertNull($this->connection->history_cursor);
        $this->assertNull($this->connection->history_error);
    }

    // --- Disconnected and connected again ---

    public function test_connecting_again_reads_what_happened_in_between(): void
    {
        $this->queueInDatabase();
        $this->connection->update(['stripe_account_id' => 'acct_1']);
        $old = $this->charge('ch_1', 30);
        $this->charges = [$old];
        $this->import();
        $before = $this->rows();
        $this->connection->refresh()->update(['disconnected_at' => now(), 'secret_key' => null]);

        $this->travel(10)->days();
        $this->charges = [$this->charge('ch_2', 4), ['amount_refunded' => 1000, 'refunds' => $this->refunds([
            ['id' => 're_1', 'created' => now()->subDays(5)->getTimestamp(), 'status' => 'succeeded'],
        ])] + $old];
        $this->connectWithKey();
        $this->assertNull($this->connection->refresh()->history_state);
        $this->work();

        $this->assertSame('done', $this->connection->refresh()->history_state);
        $this->assertTrue($this->connection->isActive());
        $this->assertSame([10000, -1000], $this->entries('ch_1')->pluck('amount')->all());
        $this->assertSame([10000], $this->entries('ch_2')->pluck('amount')->all());
        $this->assertSame(3, RevenueEvent::count());
        $sale = 'revenue_events:' . $this->entries('ch_1')->first()->id;
        $this->assertSame($before[$sale], $this->rows()[$sale]);
        $this->assertNoActions();
    }

    public function test_signing_in_starts_again_only_after_a_disconnect(): void
    {
        Bus::fake([ImportStripeHistory::class]);
        $done = ['history_state' => 'done', 'history_cursor' => 'ch_1', 'history_from' => now(), 'history_done_at' => now(), 'history_error' => 'X'];
        $this->connection->update(['stripe_account_id' => 'acct_2', 'mode' => 'oauth'] + $done);

        $this->signIn('acct_2');
        $this->assertSame('done', $this->connection->refresh()->history_state);

        $this->connection->update(['disconnected_at' => now()]);
        $this->signIn('acct_2');
        $this->connection->refresh();
        $this->assertTrue($this->connection->isActive());
        foreach (array_keys($done) as $column) {
            $this->assertNull($this->connection->$column, $column);
        }
    }

    public function test_connection_made_anew_during_a_run_is_read_from_the_start(): void
    {
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20)];
        $this->instead = function (string $path) {
            if ($path === '/v1/invoice_payments') {
                $this->instead = null;
                DB::table('stripe_connections')->update(['history_state' => null, 'history_from' => null, 'history_cursor' => null]);
            }

            return null;
        };

        $this->assertFalse($this->import());
        $this->assertNull($this->connection->refresh()->history_state);
        $this->assertNull($this->connection->history_cursor);
        $this->assertTrue($this->import());
        $this->assertSame(2, RevenueEvent::count());
    }

    // --- The job ---

    public function test_import_gives_up_after_three_errors_and_says_so(): void
    {
        $this->queueInDatabase();
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20), $this->charge('ch_3', 30)];
        // A key that may not read invoice payments
        $this->instead = fn (string $path, array $params) => $path === '/v1/invoice_payments'
            && $params['payment']['payment_intent'] === 'pi_ch_3' ? $this->stripeError(403) : null;

        ImportStripeHistory::dispatch($this->connection->id);
        $this->work();
        $this->work();
        $this->assertSame('running', $this->connection->refresh()->history_state);
        $this->work();

        $this->connection->refresh();
        $this->assertSame('failed', $this->connection->history_state);
        $this->assertSame(class_basename(PermissionException::class), $this->connection->history_error);
        $this->assertSame('ch_2', $this->connection->history_cursor);
        $this->assertSame(['ch_1', 'ch_2'], StripeTransaction::pluck('stripe_charge_id')->all());
        $this->assertSame(2, RevenueEvent::count());
        $this->assertSame(0, DB::table('jobs')->count());
        $exception = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('PermissionException (HTTP 403)', $exception);
        $this->assertStringNotContainsString('Refused', $exception);

        // Repaired and started by hand: goes on from there, with three new attempts
        $this->instead = fn () => $this->stripeError(500);
        $this->startByHand()->assertSessionHas('success', __('stripe.history_started'));
        $this->work();
        $this->connection->refresh();
        $this->assertSame('running', $this->connection->history_state);
        $this->assertNull($this->connection->history_error);
        $this->instead = null;
        $this->work();

        $this->assertSame('done', $this->connection->refresh()->history_state);
        $this->assertSame(3, RevenueEvent::count());
    }

    public function test_rate_limit_is_waited_out_and_is_no_error(): void
    {
        $this->queueInDatabase();
        $this->charges = [$this->charge('ch_1', 10)];
        $this->instead = fn () => $this->stripeError(429);

        ImportStripeHistory::dispatch($this->connection->id);
        for ($i = 0; $i < 4; $i++) {
            $this->artisan('queue:work', ['--once' => true, '--tries' => 3]);
            $this->assertSame(now()->addSeconds(60)->getTimestamp(), (int) DB::table('jobs')->sole()->available_at);
            $this->travel(60)->seconds();
        }
        $this->assertSame('running', $this->connection->refresh()->history_state);

        $this->instead = null;
        $this->work();
        $this->assertSame('done', $this->connection->refresh()->history_state);
    }

    public function test_long_import_queues_its_next_run_by_itself(): void
    {
        $this->queueInDatabase();
        $this->pageSize = 1;
        for ($i = 1; $i <= 11; $i++) {
            $this->charges[] = $this->charge("ch_{$i}", $i);
        }

        ImportStripeHistory::dispatch($this->connection->id);
        // One at a time for a connection
        ImportStripeHistory::dispatch($this->connection->id);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->work();
        $this->assertSame(10, StripeTransaction::count());
        $this->assertSame(1, DB::table('jobs')->count());
        ImportStripeHistory::dispatch($this->connection->id);
        $this->assertSame(1, DB::table('jobs')->count(), 'the next run holds the lock');

        $this->work();
        $this->assertSame(11, StripeTransaction::count());
        $this->assertSame('done', $this->connection->refresh()->history_state);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_disconnected_or_deleted_connection_ends_the_job_quietly(): void
    {
        $this->connection->update(['disconnected_at' => now()]);
        $job = new ImportStripeHistory($this->connection->id);
        $job->handle(app(StripeHistoryImport::class));
        $job->failed(new RuntimeException());
        $this->assertNull($this->connection->refresh()->history_state);

        $this->connection->delete();
        $job->handle(app(StripeHistoryImport::class));
        $job->failed(new RuntimeException());

        $this->assertSame([], $this->stripeRequests);
    }

    public function test_connection_disconnected_during_the_import_gets_nothing_more(): void
    {
        $this->pageSize = 100;
        $this->charges = [$this->charge('ch_1', 10), $this->charge('ch_2', 20)];
        $this->instead = function (string $path) {
            if ($path === '/v1/invoice_payments') {
                StripeConnection::whereKey($this->connection->id)->update(['disconnected_at' => now()]);
            }

            return null;
        };

        $this->assertFalse($this->import());

        $this->assertSame(['ch_1'], StripeTransaction::pluck('stripe_charge_id')->all());
    }

    public function test_database_error_is_reported_without_the_address_it_quotes(): void
    {
        $this->charges = [$this->charge('ch_1', 10)];
        $this->mock(SalesLedger::class, function (MockInterface $ledger) {
            $ledger->shouldReceive('lockAccount');
            $ledger->shouldReceive('syncTransaction')->andThrow(new QueryException(
                'mysql', 'insert', [], $this->databaseError("Duplicate entry 'anna@example.com'", '23000')
            ));
        });

        try {
            (new ImportStripeHistory($this->connection->id))->handle(app(StripeHistoryImport::class));
            $this->fail('The error was swallowed');
        } catch (PDOException $e) {
            $this->assertStringNotContainsString('anna@example.com', (string) $e);
            $this->assertStringContainsString('23000', $e->getMessage());
        }
        $this->assertSame(0, StripeTransaction::count());
    }

    // --- Where it starts ---

    public function test_import_of_an_account_connected_twice_ends_at_once(): void
    {
        $this->queueInDatabase();
        $this->stripeConnection(['user_id' => $this->owner->id, 'secret_key' => 'sk_test_2', 'stripe_account_id' => 'acct_1']);
        $this->charges = [$this->charge('ch_1', 10)];
        $this->instead = fn (string $path) => $path === '/v1/account'
            ? [json_encode(['id' => 'acct_1', 'object' => 'account']), 200, []]
            : null;

        ImportStripeHistory::dispatch($this->connection->id);
        $this->work();

        $this->connection->refresh();
        $this->assertSame(['failed', 'StripeAccountConnectedTwice'], [$this->connection->history_state, $this->connection->history_error]);
        $this->assertNull($this->connection->stripe_account_id);
        $this->assertSame(0, StripeTransaction::count());
        // Trying again would find the same
        $this->assertSame([0, 1], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
    }

    public function test_new_connection_starts_the_import(): void
    {
        Bus::fake([ImportStripeHistory::class]);
        $this->connection->update(['stripe_account_id' => 'acct_9']);
        $this->connectWithKey();

        $added = StripeConnection::latest('id')->first();
        $this->assertSame('acct_1', $added->stripe_account_id);
        Bus::assertDispatched(ImportStripeHistory::class, fn (ImportStripeHistory $job) => $job->connectionId === $added->id);
    }

    public function test_signing_in_with_stripe_starts_the_import(): void
    {
        Bus::fake([ImportStripeHistory::class]);
        $this->signIn('acct_2');

        $added = StripeConnection::where('stripe_account_id', 'acct_2')->sole();
        Bus::assertDispatched(ImportStripeHistory::class, fn (ImportStripeHistory $job) => $job->connectionId === $added->id);
    }

    public function test_only_the_owner_starts_it_by_hand_and_a_finished_one_stays(): void
    {
        Bus::fake([ImportStripeHistory::class]);
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->startByHand($member)->assertForbidden();
        $this->startByHand(User::factory()->create())->assertForbidden();
        $this->connection->update(['history_state' => 'done']);
        $this->startByHand()->assertRedirect(route('settings.stripe.index'))->assertSessionHas('success', __('stripe.history_done'));
        Bus::assertNotDispatched(ImportStripeHistory::class);

        $this->connection->update(['history_state' => 'failed']);
        $this->startByHand()->assertSessionHas('success', __('stripe.history_started'));
        Bus::assertDispatchedTimes(ImportStripeHistory::class, 1);

        $this->connection->update(['disconnected_at' => now()]);
        $this->startByHand()->assertNotFound();
    }

    // --- Helpers ---

    private function connectWithKey(): void
    {
        $this->instead = fn (string $path) => match ($path) {
            '/v1/account' => [json_encode(['id' => 'acct_1', 'object' => 'account']), 200, []],
            '/v1/webhook_endpoints' => $this->stripeError(403),
            default => null,
        };

        $this->actingAs($this->owner)
            ->post(route('settings.stripe.connections.store'), ['name' => 'Shop', 'secret_key' => 'sk_test_new'])
            ->assertSessionHasNoErrors();
        $this->instead = null;
    }

    private function signIn(string $accountId): void
    {
        Setting::firstOrCreate(['key' => 'stripe_client_id'], ['value' => 'ca_1']);
        Setting::firstOrCreate(['key' => 'stripe_platform_secret_key'], ['value' => Crypt::encryptString('sk_test_platform')]);
        $this->instead = fn () => [json_encode([
            'access_token' => 'sk_test_access', 'livemode' => false, 'stripe_user_id' => $accountId,
        ]), 200, []];

        $address = $this->actingAs($this->owner)
            ->get(route('settings.stripe.oauth.authorize', ['name' => 'Shop']))->headers->get('Location');
        parse_str(parse_url($address, PHP_URL_QUERY), $query);
        $this->get(route('settings.stripe.oauth.callback', ['code' => 'ac_1', 'state' => $query['state']]))
            ->assertSessionHas('success');
        $this->instead = null;
    }

    /** A payment of a NetSendo product, booked, of which only the checkout session is known. */
    private function soldBySession(string $sessionId, int $daysAgo, array $values = []): StripeTransaction
    {
        $payment = new StripeTransaction($values + [
            'user_id' => $this->owner->id, 'stripe_connection_id' => $this->connection->id,
            'stripe_product_id' => (StripeProduct::first() ?? $this->product())->id, 'stripe_session_id' => $sessionId,
            'customer_email' => 'anna@example.com', 'amount' => 10000, 'currency' => 'PLN', 'status' => 'completed',
            'payment_kind' => RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST, 'metadata' => ['mode' => 'subscription'],
        ]);
        $payment->created_at = now()->subDays($daysAgo);
        $payment->save();
        app(SalesLedger::class)->syncTransaction($payment);

        return $payment;
    }

    private function checkoutSession(string $id, string $invoiceId): array
    {
        return [
            'id' => $id, 'object' => 'checkout.session', 'mode' => 'subscription', 'payment_intent' => null,
            'invoice' => $invoiceId, 'subscription' => 'sub_1', 'customer' => 'cus_1',
        ];
    }

    /** The import reads a full refund of a payment made in a checkout. @return array the charge at Stripe */
    private function readRefundedPayment(): array
    {
        $charge = $this->charge('ch_1', 30, [
            'metadata' => ['netsendo_product_id' => (string) $this->product()->id],
            'amount_refunded' => 10000,
            'refunded' => true,
        ]);
        $this->charges = [$charge];
        $this->import();
        $this->stored('ch_1')->update(['stripe_session_id' => 'cs_1']);

        return $charge;
    }

    /** From here on the side actions are the real ones, with their ends replaced. */
    private function announceForReal(): void
    {
        Queue::fake([DispatchWebhookJob::class]);
        $this->affiliates = $this->spy(AffiliateConversionService::class);
        app()->forgetInstance(StripeSideEffects::class);
        app()->bind(StripeSideEffects::class, fn ($app) => $app->build(StripeSideEffects::class));
        Webhook::create([
            'user_id' => $this->owner->id, 'name' => 'Shop', 'url' => 'https://example.com/hook',
            'events' => ['stripe.payment_refunded'], 'is_active' => true,
        ]);
    }

    private function databaseError(string $message, string $code): PDOException
    {
        return new class($message, $code) extends PDOException {
            public function __construct(string $message, string $code)
            {
                parent::__construct($message);
                $this->code = $code;
            }
        };
    }

    private function import(int $maxPages = 10): bool
    {
        return app(StripeHistoryImport::class)->run($this->connection->fresh(), $maxPages);
    }

    private function assertImportThrows(string $exception): void
    {
        try {
            $this->import();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }
        $this->fail('The import did not stop');
    }

    private function startByHand(?User $user = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user ?? $this->owner)
            ->post(route('settings.stripe.connections.history', $this->connection));
    }

    private function queueInDatabase(): void
    {
        config(['queue.default' => 'database']);
    }

    /** What a worker does next, however long it has to wait for it. */
    private function work(): void
    {
        $this->travel(5)->minutes();
        $this->artisan('queue:work', ['--once' => true, '--tries' => 3]);
    }

    private function assertNoActions(): void
    {
        $this->sideEffects->shouldNotHaveReceived('afterPurchase');
        $this->sideEffects->shouldNotHaveReceived('afterRefund');
    }

    /** @return list<array> the parameters of each request to an address */
    private function asked(string $path): array
    {
        return array_values(array_map(
            fn (array $request) => $request['params'],
            array_filter($this->stripeRequests, fn (array $request) => parse_url($request['url'], PHP_URL_PATH) === $path)
        ));
    }

    private function stored(string $chargeId): StripeTransaction
    {
        return StripeTransaction::where('stripe_charge_id', $chargeId)->sole();
    }

    /** The sale of a charge and its refunds. */
    private function entries(string $chargeId): \Illuminate\Support\Collection
    {
        $id = $this->stored($chargeId)->id;

        return RevenueEvent::where('source_id', (string) $id)->orWhere('source_id', 'like', "{$id}:refund:%")->orderBy('id')->get();
    }

    /** Everything stored about payments, as the database has it. */
    private function rows(): array
    {
        $rows = [];
        foreach (['stripe_transactions', 'revenue_events'] as $table) {
            foreach (DB::table($table)->orderBy('id')->get() as $row) {
                $rows["{$table}:{$row->id}"] = (array) $row;
            }
        }

        return $rows;
    }

    /** A part of a list as Stripe gives it. */
    private function page(array $items, array $params): array
    {
        $after = $params['starting_after'] ?? null;
        $start = $after === null ? 0 : array_search($after, array_column($items, 'id'), true) + 1;

        return $this->stripeList(array_slice($items, $start, $this->pageSize), count($items) > $start + $this->pageSize);
    }

    /** @return array{User, Message} a member of the team who sells, and the e-mail the buyer clicked in */
    private function clickBefore(\Carbon\CarbonInterface $payment): array
    {
        $seller = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $message = Message::factory()->create(['user_id' => $this->owner->id]);
        EmailClick::create([
            'message_id' => $message->id,
            'subscriber_id' => $person->id,
            'url' => 'https://example.com',
            'clicked_at' => $payment->copy()->subDay(),
        ]);

        return [$seller, $message];
    }

    private function product(?User $seller = null): StripeProduct
    {
        return StripeProduct::create([
            'user_id' => ($seller ?? $this->owner)->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Membership',
            'price' => 10000,
            'currency' => 'PLN',
            'type' => 'subscription',
            'stripe_product_id' => 'prod_1',
            'stripe_price_id' => 'price_1',
        ]);
    }

    private function charge(string $id, int $daysAgo, array $values = []): array
    {
        return array_replace([
            'id' => $id,
            'object' => 'charge',
            'amount' => 10000,
            'amount_captured' => 10000,
            'amount_refunded' => 0,
            'billing_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'captured' => true,
            'created' => now()->subDays($daysAgo)->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'description' => null,
            'disputed' => false,
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => "pi_{$id}",
            'receipt_email' => null,
            'refunded' => false,
            'status' => 'succeeded',
        ], $values);
    }

    private function refunds(array $refunds): array
    {
        return ['object' => 'list', 'has_more' => false, 'data' => array_map(
            fn (array $refund) => $refund + ['object' => 'refund'],
            $refunds
        )];
    }

    private function dispute(string $status, int $daysAgo, array $values = []): array
    {
        return array_replace([
            'id' => 'dp_1',
            'object' => 'dispute',
            'amount' => 10000,
            'currency' => 'pln',
            'charge' => 'ch_1',
            'created' => now()->subDays($daysAgo)->getTimestamp(),
            'status' => $status,
            'evidence_details' => ['due_by' => now()->addDays(3)->getTimestamp()],
        ], $values);
    }

    private function invoice(string $id, string $reason): array
    {
        return [
            'id' => $id,
            'object' => 'invoice',
            'billing_reason' => $reason,
            'lines' => ['object' => 'list', 'data' => [['id' => 'il_1', 'description' => '1 × Membership']]],
            'parent' => ['subscription_details' => ['subscription' => 'sub_1', 'metadata' => []]],
        ];
    }

    private function subscription(string $id, array $values = []): array
    {
        return array_replace([
            'id' => $id,
            'object' => 'subscription',
            'customer' => ['id' => 'cus_1', 'object' => 'customer', 'email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'status' => 'active',
            'currency' => 'pln',
            'livemode' => false,
            'cancel_at_period_end' => false,
            'metadata' => [],
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_1',
                'object' => 'subscription_item',
                'quantity' => 1,
                'current_period_end' => now()->addDays(10)->getTimestamp(),
                'price' => ['id' => 'price_1', 'object' => 'price', 'unit_amount' => 10000, 'currency' => 'pln', 'recurring' => ['interval' => 'month', 'interval_count' => 1]],
            ]]],
        ], $values);
    }
}
