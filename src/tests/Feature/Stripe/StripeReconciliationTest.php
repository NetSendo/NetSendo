<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Jobs\ReconcileStripeConnection;
use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliateConversion;
use App\Models\AffiliateOffer;
use App\Models\AffiliateProgram;
use App\Models\RevenueEvent;
use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use App\Services\AffiliateConversionService;
use App\Services\Sales\SalesLedger;
use App\Services\Stripe\StripeConnectionUnusable;
use App\Services\Stripe\StripePayments;
use App\Services\Stripe\StripeReconciliation;
use App\Services\Stripe\StripeSideEffects;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Mockery\MockInterface;
use PDOException;
use RuntimeException;
use Stripe\Charge;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\PermissionException;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * The last days are read from Stripe again: what no event brought is added as its
 * event would have added it, and both sides are compared per currency.
 */
class StripeReconciliationTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private StripeConnection $connection;

    private MockInterface $sideEffects;

    /** @var list<array> what the account has at Stripe, the newest first */
    private array $charges = [];

    /** @var list<array> completed checkouts, the newest first */
    private array $sessions = [];

    /** @var array<string, array> by payment intent */
    private array $invoices = [];

    private int $pageSize = 2;

    /** @var Closure|null gets the path, the parameters and the headers, returns an answer or null for the usual one */
    private ?Closure $instead = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
        Sleep::fake();
        config(['services.stripe' => []]);
        $this->owner = User::factory()->create();
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
        $this->sideEffects = $this->spy(StripeSideEffects::class);

        $this->stripeAnswers(function (string $method, string $url, array $params, array $headers) {
            $path = parse_url($url, PHP_URL_PATH);

            return ($this->instead ? ($this->instead)($path, $params, $headers) : null) ?? match (true) {
                $method !== 'get' => $this->fail("Stripe was asked to change something: {$path}"),
                $path === '/v1/charges' => $this->page($path, $this->charges, $params),
                $path === '/v1/refunds' => $this->page($path, $this->refundsMade(), $params),
                $path === '/v1/checkout/sessions' => $this->page($path, $this->sessions, $params),
                $path === '/v1/invoice_payments' => $this->stripeList(
                    isset($this->invoices[$params['payment']['payment_intent']])
                        ? [['id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => $this->invoices[$params['payment']['payment_intent']]]]
                        : []
                ),
                str_starts_with($path, '/v1/checkout/sessions/') => [
                    json_encode(collect($this->sessions)->firstOrFail('id', basename($path))), 200, [],
                ],
                // A key that may not name its account
                $path === '/v1/account' => $this->stripeError(403),
                default => $this->fail("Stripe was asked for something: {$path}"),
            };
        });
    }

    // --- What no event brought ---

    public function test_payment_no_event_brought_is_added(): void
    {
        $this->charges = [$this->charge('ch_1', 1), $this->charge('ch_2', 2), $this->charge('ch_3', 2, ['status' => 'failed'])];

        $result = $this->reconcile();

        $this->assertSame(2, $result['added']);
        $this->assertSame(2, StripeTransaction::count());
        $sale = RevenueEvent::where('source_id', (string) $this->stored('ch_1')->id)->sole();
        $this->assertSame(10000, $sale->amount);
        $this->assertEquals(now()->subDay(), $sale->occurred_at);
        $this->assertFalse($sale->from_history);
        $this->assertSame(0, Subscriber::count());
        $this->assertNoActions();
    }

    public function test_all_pages_are_read(): void
    {
        foreach (range(1, 5) as $i) {
            $this->charges[] = $this->charge("ch_{$i}", 1);
            $this->sessions[] = $this->checkout("cs_{$i}", "ch_{$i}", 1);
        }

        $result = $this->reconcile();

        $this->assertSame(5, $result['added']);
        $this->assertSame(5, StripeTransaction::whereNotNull('stripe_session_id')->whereNotNull('stripe_charge_id')->count());
        $window = ['gte' => now()->subDays(3)->getTimestamp(), 'lt' => now()->getTimestamp()];
        foreach ($this->asked('/v1/charges') as $asked) {
            $this->assertSame([$window, 100, ['data.refunds']], [$asked['created'], $asked['limit'], $asked['expand']]);
        }
        foreach ($this->asked('/v1/refunds') as $asked) {
            $this->assertSame([$window, 100], [$asked['created'], $asked['limit']]);
            $this->assertSame(['data.charge', 'data.charge.refunds'], $asked['expand']);
        }
        foreach ($this->asked('/v1/checkout/sessions') as $asked) {
            $this->assertSame([$window, 'complete', 100], [$asked['created'], $asked['status'], $asked['limit']]);
            // The lines name the product of a sale made through Stripe's own link
            $this->assertSame(['data.line_items'], $asked['expand']);
        }
        $this->assertCount(3, $this->asked('/v1/checkout/sessions'));
    }

    public function test_refund_no_event_brought_is_added(): void
    {
        $ofProduct = ['metadata' => ['netsendo_product_id' => (string) $this->product()->id]];
        $this->charges = [$this->charge('ch_1', 2, $ofProduct)];
        $this->reconcile();
        $this->charges = [$this->charge('ch_1', 2, $ofProduct + ['amount_refunded' => 4000])];

        $result = $this->reconcile();

        $this->assertSame(0, $result['added']);
        $this->assertFalse($result['differences']);
        $this->assertSame(4000, $this->stored('ch_1')->amount_refunded);
        $this->assertSame([10000, -4000], $this->amounts());
        $this->sideEffects->shouldHaveReceived('afterRefund')->once();

        $this->reconcile();
        $this->assertSame([10000, -4000], $this->amounts());
        $this->sideEffects->shouldHaveReceived('afterRefund')->once();
    }

    public function test_session_that_never_arrived_runs_the_purchase_actions_once(): void
    {
        $this->charges = [$this->charge('ch_1', 2)];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 2)];

        $result = $this->reconcile();
        $this->reconcile();

        $this->assertSame(1, $result['added']);
        $payment = StripeTransaction::sole();
        $this->assertSame(['ch_1', 'cs_1', StripeProduct::sole()->id], [
            $payment->stripe_charge_id, $payment->stripe_session_id, $payment->stripe_product_id,
        ]);
        $this->assertSame([10000], $this->amounts());
        $this->sideEffects->shouldHaveReceived('afterPurchase')->once();
        $this->sideEffects->shouldNotHaveReceived('afterRefund');
    }

    public function test_event_that_comes_after_the_run_repeats_nothing(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 1)];
        $this->reconcile();
        $before = $this->rows();

        $this->deliver($this->event('evt_1', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
        $this->deliver($this->event('evt_2', 'charge.succeeded', $this->charges[0]), $this->connection)->assertOk();

        $this->assertSame($before, $this->rows());
        $this->sideEffects->shouldHaveReceived('afterPurchase')->once();
    }

    public function test_event_that_comes_during_the_run_is_neither_doubled_nor_lost(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 1)];
        $this->instead = function (string $path) {
            if ($path === '/v1/checkout/sessions') {
                $this->instead = null;
                $this->deliver($this->event('evt_1', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
            }

            return null;
        };

        $result = $this->reconcile();

        $this->assertSame(1, $result['added']);
        $this->assertSame([10000], $this->amounts());
        $this->sideEffects->shouldHaveReceived('afterPurchase')->once();
    }

    public function test_purchase_refunded_before_the_run_is_announced_before_its_refund(): void
    {
        $affiliates = $this->announceForReal();
        $this->sellAndRefund();

        $this->reconcile();
        $this->reconcile();

        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $affiliates->shouldHaveReceived('recordRefund')->once()->with('cs_1', 10000);
        $this->assertSame([10000, -10000], $this->amounts());
    }

    public function test_refund_waits_for_its_purchase_when_the_sessions_cannot_be_read(): void
    {
        $affiliates = $this->announceForReal();
        $this->sellAndRefund();
        $this->instead = fn (string $path) => $path === '/v1/checkout/sessions' ? $this->stripeError(500) : null;

        $this->assertReconcileThrows(ApiErrorException::class);

        $this->assertSame([], $this->announced());
        $affiliates->shouldNotHaveReceived('recordRefund');
        $this->assertTrue(StripeTransaction::sole()->hasRefundToAnnounce());
        $this->assertSame([10000, -10000], $this->amounts());

        $this->instead = null;
        $this->reconcile();
        $this->reconcile();

        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $affiliates->shouldHaveReceived('processStripeCheckoutSession')->once();
        $affiliates->shouldHaveReceived('recordRefund')->once()->with('cs_1', 10000);
        $this->assertFalse(StripeTransaction::sole()->hasRefundToAnnounce());
        $this->assertSame([10000, -10000], $this->amounts());
    }

    public function test_run_killed_after_the_charges_leaves_the_announcement_to_the_next_one(): void
    {
        $affiliates = $this->announceForReal();
        $this->sellAndRefund();
        $this->instead = fn (string $path) => $path === '/v1/checkout/sessions' ? throw new RuntimeException('Killed') : null;
        $this->assertReconcileThrows(RuntimeException::class);

        $this->instead = null;
        $this->reconcile();

        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $affiliates->shouldHaveReceived('recordRefund')->once();
    }

    public function test_refund_left_by_a_run_is_announced_once_by_its_event(): void
    {
        $affiliates = $this->announceForReal();
        $this->sellAndRefund();
        $this->instead = fn (string $path) => $path === '/v1/checkout/sessions' ? $this->stripeError(500) : null;
        $this->assertReconcileThrows(ApiErrorException::class);
        $this->instead = null;

        $this->deliver($this->event('evt_1', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
        $this->deliver($this->event('evt_2', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();
        $this->reconcile();

        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $affiliates->shouldHaveReceived('recordRefund')->once()->with('cs_1', 10000);
    }

    public function test_event_with_a_further_refund_announces_what_was_owed_as_well(): void
    {
        $affiliates = $this->announceForReal();
        $this->sellAndRefund(4000);
        $this->instead = fn (string $path) => $path === '/v1/checkout/sessions' ? $this->stripeError(500) : null;
        $this->assertReconcileThrows(ApiErrorException::class);
        $this->instead = null;
        $this->sellAndRefund(10000);

        $this->deliver($this->event('evt_1', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
        $this->deliver($this->event('evt_2', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();
        $this->assertFalse(StripeTransaction::sole()->hasRefundToAnnounce());
        $this->reconcile();

        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $affiliates->shouldHaveReceived('recordRefund')->once();
        $this->assertSame([10000, -4000, -6000], $this->amounts());
    }

    public function test_owed_announcement_is_found_outside_the_window_of_the_run(): void
    {
        $charge = $this->charge('ch_1', 2, [
            'amount_refunded' => 4000, 'metadata' => ['netsendo_product_id' => (string) $this->product()->id],
        ]);
        $stored = app(StripePayments::class)->recordCharge(
            $this->connection, Charge::constructFrom($charge), announced: false
        );
        $free = null;
        $this->sideEffects->shouldReceive('afterRefund')->andReturnUsing(function () use (&$free) {
            $free = Cache::lock("stripe:connection:{$this->connection->id}", 5)->get();
        });

        $this->reconcile(from: now()->subDay());
        $this->reconcile(from: now()->subDay());

        $this->sideEffects->shouldHaveReceived('afterRefund')->once()
            ->withArgs(fn (StripeTransaction $payment, bool $inFull) => $payment->is($stored) && !$inFull);
        $this->assertFalse($free, 'Announced without the lock of the connection');
    }

    public function test_refund_of_a_payment_without_a_product_stays_owed(): void
    {
        // Its checkout may still name the product, and the refund is announced after the purchase then
        $this->announceForReal();
        $this->sellAndRefund();
        [$session, $this->sessions] = [$this->sessions[0], []];
        $this->reconcile();
        $this->assertTrue(StripeTransaction::sole()->hasRefundToAnnounce());

        $this->deliver($this->event('evt_1', 'checkout.session.completed', $session), $this->connection)->assertOk();
        $this->reconcile();

        $this->assertSame(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
    }

    // --- When a refund was made ---

    public function test_old_refund_found_by_a_month_belongs_to_the_month_it_was_made_in(): void
    {
        $refundedAt = Carbon::parse('2026-11-20 10:00:00');
        $this->charges = [$this->charge('ch_1', 40, [
            'amount_refunded' => 4000,
            'refunds' => $this->refunds([
                ['created' => now()->subDay()->getTimestamp(), 'status' => 'failed'],
                ['created' => $refundedAt->getTimestamp()],
            ]),
        ])];

        $this->artisan('stripe:reconcile', ['--month' => '2026-11'])->assertSuccessful();

        $refund = RevenueEvent::where('amount', '<', 0)->sole();
        $this->assertEquals($refundedAt, $refund->occurred_at);
        $this->assertTrue($refund->from_history);
        $this->assertSame([6000, 0], [$this->revenueOf('2026-11'), $this->revenueOf('2026-12')]);
    }

    public function test_refund_made_late_on_the_last_day_belongs_to_that_month(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 03:40:00'));
        $refundedAt = Carbon::parse('2026-11-30 23:00:00');
        $this->charges = [$this->charge('ch_1', 2, [
            'amount_refunded' => 4000, 'refunds' => $this->refunds([['created' => $refundedAt->getTimestamp()]]),
        ])];

        $result = $this->reconcile();

        // The charge is in both lists and counted once
        $this->assertSame(
            ['stripe_paid' => 10000, 'netsendo_paid' => 10000, 'stripe_refunded' => 4000, 'netsendo_refunded' => 4000],
            $result['currencies']['PLN']
        );

        $refund = RevenueEvent::where('amount', '<', 0)->sole();
        $this->assertEquals($refundedAt, $refund->occurred_at);
        $this->assertFalse($refund->from_history);
    }

    public function test_refund_of_an_older_payment_is_found_on_the_day_it_was_made(): void
    {
        $charge = $this->charge('ch_1', 20, ['metadata' => ['netsendo_product_id' => (string) $this->product()->id]]);
        $this->travelTo(now()->subDays(20));
        $this->deliver($this->event('evt_1', 'charge.succeeded', $charge), $this->connection)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
        $refunds = ['amount_refunded' => 4000, 'refunds' => $this->refunds([
            ['created' => now()->subHours(20)->getTimestamp(), 'amount' => 1000],
            ['created' => now()->subDay()->getTimestamp(), 'amount' => 3000],
        ])];
        $this->charges = [$refunds + $charge, $this->charge('ch_2', 1)];

        $result = $this->reconcile();
        $this->reconcile();

        $this->assertSame([1, false], [$result['added'], $result['differences']]);
        // The older payment is outside the window, so neither side counts it
        $this->assertSame(
            ['stripe_paid' => 10000, 'netsendo_paid' => 10000, 'stripe_refunded' => 0, 'netsendo_refunded' => 0],
            $result['currencies']['PLN']
        );
        $refund = RevenueEvent::where('amount', '<', 0)->sole();
        $this->assertSame(-4000, $refund->amount);
        $this->assertEquals(now()->subHours(20), $refund->occurred_at);
        $this->assertFalse($refund->from_history);
        $this->sideEffects->shouldNotHaveReceived('afterPurchase');
        $this->sideEffects->shouldHaveReceived('afterRefund')->once();
        $this->assertFalse($this->stored('ch_1')->hasRefundToAnnounce());
    }

    public function test_refund_of_an_older_payment_takes_its_commission_back(): void
    {
        $this->sellWithCommission();
        $this->travelTo(now()->subDays(20));
        $charge = ['created' => now()->getTimestamp()] + $this->charges[0];
        $this->deliver($this->event('evt_1', 'charge.succeeded', ['amount_refunded' => 0, 'refunded' => false] + $charge), $this->connection)->assertOk();
        $this->deliver($this->event('evt_2', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
        $this->sessions = [];
        $this->charges = [['refunds' => $this->refunds([['created' => now()->subDay()->getTimestamp()]])] + $charge];

        $this->reconcile();
        $this->reconcile();

        $this->assertPurchaseAndRefundSettledOnce();
    }

    public function test_refund_of_ten_days_ago_is_booked_and_stays_unannounced(): void
    {
        $charge = $this->charge('ch_1', 20, ['metadata' => ['netsendo_product_id' => (string) $this->product()->id]]);
        $this->travelTo(now()->subDays(20));
        $this->deliver($this->event('evt_1', 'charge.succeeded', $charge), $this->connection)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
        $this->charges = [['amount_refunded' => 4000, 'refunds' => $this->refunds([
            ['created' => now()->subDays(10)->getTimestamp()],
        ])] + $charge];

        $this->artisan('stripe:reconcile', ['--days' => 35])->assertSuccessful();
        // What happens to the payment later does not make its refund a new one
        $dispute = ['id' => 'dp_1', 'object' => 'dispute', 'charge' => 'ch_1', 'amount' => 6000, 'currency' => 'pln', 'status' => 'lost'];
        $this->deliver($this->event('evt_2', 'charge.dispute.closed', $dispute), $this->connection)->assertOk();
        $this->reconcile();

        $this->assertSame([10000, -4000, -6000], $this->amounts());
        $this->assertEquals(now()->subDays(10), RevenueEvent::where('amount', -4000)->sole()->occurred_at);
        $this->assertTrue($this->stored('ch_1')->hasRefundToAnnounce());
        $this->assertNoActions();
    }

    public function test_recent_refund_of_a_payment_from_history_is_never_announced(): void
    {
        $this->charges = [$this->charge('ch_1', 20, [
            'metadata' => ['netsendo_product_id' => (string) $this->product()->id],
            'amount_refunded' => 4000, 'refunds' => $this->refunds([['created' => now()->subDay()->getTimestamp()]]),
        ])];

        $result = $this->reconcile();
        $this->reconcile();

        $this->assertTrue($this->stored('ch_1')->from_history);
        $this->assertSame([10000, -4000], $this->amounts());
        // Stored, but its time is outside the period
        $this->assertSame([0, []], [$result['added'], $result['currencies']]);
        $this->assertNoActions();
    }

    // --- A purchase that is announced after its refund ---

    public function test_commission_is_taken_back_when_the_refund_event_came_between_two_runs(): void
    {
        $this->sellWithCommission();
        $this->instead = fn (string $path) => $path === '/v1/checkout/sessions' ? $this->stripeError(500) : null;
        $this->assertReconcileThrows(ApiErrorException::class);
        $this->instead = null;
        $this->deliver($this->event('evt_1', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();
        $this->assertFalse(StripeTransaction::sole()->hasRefundToAnnounce());

        $this->reconcile();
        $this->assertPurchaseAndRefundSettledOnce();

        $this->reconcile();
        $this->deliver($this->event('evt_2', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
        $this->assertPurchaseAndRefundSettledOnce();
    }

    public function test_commission_is_taken_back_when_only_the_refund_event_arrived(): void
    {
        $this->sellWithCommission();
        $this->deliver($this->event('evt_1', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();

        $this->reconcile();
        $this->reconcile();

        $this->assertPurchaseAndRefundSettledOnce();
    }

    public function test_commission_is_taken_back_when_the_events_come_in_the_other_order(): void
    {
        $this->sellWithCommission();

        $this->deliver($this->event('evt_1', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();
        $this->deliver($this->event('evt_2', 'checkout.session.completed', $this->sessions[0]), $this->connection)->assertOk();
        $this->reconcile();

        $this->assertPurchaseAndRefundSettledOnce();
    }

    public function test_partly_refunded_purchase_keeps_its_commission(): void
    {
        $this->sellWithCommission(4000);
        $this->deliver($this->event('evt_1', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();

        $this->reconcile();

        $this->assertSame('pending', AffiliateCommission::sole()->status);
        $this->assertSame(0, AffiliateConversion::refunds()->count());
        $this->assertEqualsCanonicalizing(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
    }

    public function test_commission_is_taken_back_once_however_often_it_is_asked_for(): void
    {
        $this->sellWithCommission();
        $this->reconcile();

        app(AffiliateConversionService::class)->recordRefund('cs_1', 10000);

        $this->assertPurchaseAndRefundSettledOnce();
    }

    public function test_running_twice_changes_nothing(): void
    {
        $this->charges = [
            $this->charge('ch_1', 1, ['amount_refunded' => 4000]),
            $this->charge('ch_2', 2),
            $this->charge('ch_3', 2, ['currency' => 'jpy', 'amount' => 500, 'amount_captured' => 500]),
        ];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 1)];
        $first = $this->reconcile();
        $before = $this->rows();
        $this->travel(1)->hours();

        $second = $this->reconcile();

        $this->assertSame([3, 0], [$first['added'], $second['added']]);
        $this->assertSame($first['currencies'], $second['currencies']);
        $this->assertSame($before, $this->rows());
        $this->sideEffects->shouldHaveReceived('afterPurchase')->once();
        $this->sideEffects->shouldHaveReceived('afterRefund')->once();
    }

    public function test_checkout_without_a_payment_runs_its_actions_once_unless_it_is_old(): void
    {
        $free = ['amount_total' => 0, 'payment_status' => 'no_payment_required'];
        $this->sessions = [$this->checkout('cs_new', null, 1, $free), $this->checkout('cs_old', null, 40, $free)];

        $added = $this->reconcile()['added'] + $this->reconcile(from: now()->subDays(50))['added'];
        $again = $this->reconcile(from: now()->subDays(50));

        $this->assertSame([2, 0, false], [$added, $again['added'], $again['differences']]);
        $this->assertSame(
            ['cs_new' => false, 'cs_old' => true],
            StripeTransaction::orderBy('stripe_session_id')->pluck('from_history', 'stripe_session_id')->all()
        );
        $this->sideEffects->shouldHaveReceived('afterPurchase')->once();
    }

    // --- Payments of long ago ---

    public function test_old_session_found_by_a_month_is_booked_and_runs_no_actions(): void
    {
        $this->charges = [$this->charge('ch_1', 40, ['amount_refunded' => 4000])];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 40)];

        $this->artisan('stripe:reconcile', ['--month' => '2026-11'])->assertSuccessful();

        $payment = StripeTransaction::sole();
        $this->assertTrue($payment->from_history);
        $this->assertSame('cs_1', $payment->stripe_session_id);
        $this->assertSame([10000, -4000], $this->amounts());
        $this->assertNoActions();
    }

    public function test_old_checkout_without_a_charge_in_the_month_is_history_dated_at_the_checkout(): void
    {
        // Begun in the last minute of the month, paid in the next one
        $begun = Carbon::parse('2026-10-31 23:59:00');
        $session = $this->checkout('cs_1', 'ch_1', 1, ['created' => $begun->getTimestamp()]);
        $charge = $this->charge('ch_1', 1, ['created' => $begun->copy()->addMinutes(3)->getTimestamp()]);
        $this->sessions = [$session];
        $this->charges = [$charge];

        $this->artisan('stripe:reconcile', ['--month' => '2026-10'])->assertSuccessful();

        $payment = StripeTransaction::sole();
        $this->assertTrue($payment->from_history);
        $this->assertTrue(RevenueEvent::sole()->from_history);
        $this->assertEquals($begun, RevenueEvent::sole()->occurred_at);
        $this->assertFalse($this->connection->refresh()->reconcile_result['differences']);

        $this->artisan('stripe:reconcile', ['--month' => '2026-11'])->assertSuccessful();

        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame([10000], $this->amounts());
        $this->assertFalse($this->connection->refresh()->reconcile_result['differences']);
        $this->assertNoActions();
    }

    public function test_old_payment_known_as_it_happened_gets_no_late_actions(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 12:00:00'));
        $charge = $this->charge('ch_1', 0);
        $session = $this->checkout('cs_1', 'ch_1', 0);
        $this->deliver($this->event('evt_1', 'charge.succeeded', $charge), $this->connection)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-15 12:00:00'));
        $this->charges = [[
            'amount_refunded' => 4000,
            'refunds' => $this->refunds([['created' => Carbon::parse('2026-11-08 12:00:00')->getTimestamp()]]),
        ] + $charge];
        $this->sessions = [$session];

        $this->artisan('stripe:reconcile', ['--month' => '2026-11'])->assertSuccessful();

        $payment = StripeTransaction::sole();
        $this->assertFalse($payment->from_history);
        $this->assertSame('cs_1', $payment->stripe_session_id);
        $this->assertSame([10000, -4000], $this->amounts());
        $this->assertNoActions();
    }

    public function test_payment_known_from_its_session_only_is_not_doubled(): void
    {
        $payment = StripeTransaction::create([
            'user_id' => $this->owner->id, 'stripe_connection_id' => $this->connection->id,
            'stripe_product_id' => $this->product()->id, 'stripe_session_id' => 'cs_1',
            'customer_email' => 'anna@example.com', 'amount' => 10000, 'currency' => 'PLN', 'status' => 'completed',
            'payment_kind' => RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST, 'metadata' => ['mode' => 'subscription'],
        ]);
        app(SalesLedger::class)->syncTransaction($payment);
        $this->charges = [$this->charge('ch_1', 2)];
        $this->sessions = [$this->checkout('cs_1', null, 2, ['mode' => 'subscription', 'invoice' => 'in_1', 'subscription' => 'sub_1'])];
        $this->invoices = ['pi_ch_1' => $this->invoice('in_1')];

        $result = $this->reconcile();

        $this->assertSame(0, $result['added']);
        $this->assertFalse($result['differences']);
        $this->assertSame([$payment->id, 'ch_1'], [StripeTransaction::sole()->id, StripeTransaction::sole()->stripe_charge_id]);
        $this->assertSame([10000], $this->amounts());
        $this->assertNoActions();
    }

    // --- The comparison ---

    public function test_equal_sums_are_reported_as_no_differences(): void
    {
        $this->charges = [
            $this->charge('ch_1', 1, ['amount_refunded' => 4000]),
            $this->charge('ch_2', 2, ['amount_captured' => 7000]),
            $this->charge('ch_3', 2, ['currency' => 'jpy', 'amount' => 500, 'amount_captured' => 500]),
            $this->charge('ch_4', 2, ['captured' => false, 'amount_captured' => 0]),
        ];
        $updatedAt = $this->connection->updated_at;
        $this->travel(1)->minutes();

        $result = $this->reconcile();

        $this->assertSame([
            'from' => now()->subDays(3)->toISOString(),
            'to' => now()->toISOString(),
            'added' => 3,
            'differences' => false,
            'currencies' => [
                'JPY' => ['stripe_paid' => 500, 'netsendo_paid' => 500, 'stripe_refunded' => 0, 'netsendo_refunded' => 0],
                'PLN' => ['stripe_paid' => 17000, 'netsendo_paid' => 17000, 'stripe_refunded' => 4000, 'netsendo_refunded' => 4000],
            ],
        ], $result);
        $this->connection->refresh();
        $this->assertEquals($result, $this->connection->reconcile_result);
        $this->assertEquals(now(), $this->connection->reconciled_at);
        // To the settings page a newer one means that the keys changed
        $this->assertEquals($updatedAt, $this->connection->updated_at);
    }

    public function test_sums_that_differ_are_reported(): void
    {
        $this->charges = [$this->charge('ch_1', 1), $this->charge('ch_2', 2)];
        $this->reconcile();
        // Stripe no longer lists one of them, and the other was booked with another amount
        $this->charges = [$this->charge('ch_1', 1, ['amount' => 9000, 'amount_captured' => 9000])];

        $result = $this->reconcile();

        $this->assertTrue($result['differences']);
        $this->assertSame(
            ['stripe_paid' => 9000, 'netsendo_paid' => 20000, 'stripe_refunded' => 0, 'netsendo_refunded' => 0],
            $result['currencies']['PLN']
        );
        $this->assertTrue($this->connection->refresh()->reconcile_result['differences']);
    }

    public function test_event_between_the_reading_and_the_comparison_is_no_difference(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->instead = function (string $path) {
            if ($path === '/v1/checkout/sessions') {
                $this->instead = null;
                $this->charges = [$this->charge('ch_1', 1, ['amount_refunded' => 4000])];
                $this->deliver($this->event('evt_1', 'charge.refunded', $this->charges[0]), $this->connection)->assertOk();
            }

            return null;
        };

        $result = $this->reconcile();

        $this->assertSame([1, false], [$result['added'], $result['differences']]);
        $this->assertSame(
            ['stripe_paid' => 10000, 'netsendo_paid' => 10000, 'stripe_refunded' => 4000, 'netsendo_refunded' => 4000],
            $result['currencies']['PLN']
        );
    }

    public function test_payment_of_another_connection_is_no_difference(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->reconcile();
        $second = $this->stripeConnection(['user_id' => $this->owner->id, 'secret_key' => 'sk_test_2']);

        $result = $this->reconcile($second);

        $this->assertSame([0, false, []], [$result['added'], $result['differences'], $result['currencies']]);
        $this->assertSame([10000], $this->amounts());
    }

    public function test_window_takes_its_start_and_leaves_out_its_end(): void
    {
        $from = now()->subDays(2);
        $to = now()->subDay();
        $this->charges = [$this->charge('ch_end', 1), $this->charge('ch_start', 2)];
        $this->reconcile();

        $result = app(StripeReconciliation::class)->run($this->connection->fresh(), $from, $to);

        $this->assertSame(
            ['stripe_paid' => 10000, 'netsendo_paid' => 10000, 'stripe_refunded' => 0, 'netsendo_refunded' => 0],
            $result['currencies']['PLN']
        );
    }

    // --- A run that cannot finish ---

    public function test_missing_permission_ends_the_run_and_the_next_one_books_the_payment(): void
    {
        $this->reconcile();
        $reconciledAt = $this->connection->refresh()->reconciled_at;
        $this->travel(1)->hours();
        $this->charges = [$this->charge('ch_1', 1)];
        $this->instead = fn (string $path) => $path === '/v1/invoice_payments' ? $this->stripeError(403) : null;

        $this->assertReconcileThrows(PermissionException::class);

        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame(0, RevenueEvent::count());
        $this->connection->refresh();
        $this->assertEquals([
            'from' => now()->subDays(3)->toISOString(),
            'to' => now()->toISOString(),
            'error' => 'PermissionException',
            'failed_at' => now()->toISOString(),
        ], $this->connection->reconcile_result);
        $this->assertEquals($reconciledAt, $this->connection->reconciled_at);

        $this->instead = null;
        $result = $this->reconcile();

        $this->assertSame(1, $result['added']);
        $this->assertSame([10000], $this->amounts());
        $this->assertArrayNotHasKey('error', $this->connection->refresh()->reconcile_result);
        $this->assertEquals(now(), $this->connection->reconciled_at);
    }

    public function test_second_page_that_cannot_be_read_ends_the_run(): void
    {
        $this->charges = [$this->charge('ch_1', 1), $this->charge('ch_2', 1), $this->charge('ch_3', 1)];
        $this->instead = fn (string $path, array $params) => isset($params['starting_after']) ? $this->stripeError(500) : null;

        $this->assertReconcileThrows(ApiErrorException::class);

        $this->assertSame(2, StripeTransaction::count());
        $this->assertArrayHasKey('error', $this->connection->refresh()->reconcile_result);
        $this->assertNull($this->connection->reconciled_at);
    }

    public function test_connection_disconnected_during_the_run_gets_nothing_more(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->instead = function (string $path) {
            StripeConnection::whereKey($this->connection->id)->update(['disconnected_at' => now()]);

            return null;
        };

        $this->assertReconcileThrows(StripeConnectionUnusable::class);

        $this->assertSame(0, StripeTransaction::count());
    }

    public function test_sessions_that_take_too_long_end_the_run_until_the_next_one(): void
    {
        foreach (['cs_1', 'cs_2'] as $id) {
            StripeTransaction::create([
                'user_id' => $this->owner->id, 'stripe_connection_id' => $this->connection->id, 'stripe_session_id' => $id,
                'amount' => 10000, 'currency' => 'PLN', 'status' => 'completed',
            ]);
            $this->sessions[] = $this->checkout($id, "ch_{$id}", 2);
        }
        $this->instead = function (string $path) {
            $this->travel(str_contains($path, '/sessions/') ? 50 : 0)->seconds();

            return null;
        };

        try {
            (new ReconcileStripeConnection($this->connection->id))->handle(app(StripeReconciliation::class));
            $this->fail('The run did not stop');
        } catch (RuntimeException $e) {
            $this->assertSame('SessionsNotCompleted', class_basename($e));
        }

        $this->assertSame('SessionsNotCompleted', $this->connection->refresh()->reconcile_result['error']);
        $this->assertSame([], $this->asked('/v1/charges'));
        $this->assertSame(1, StripeTransaction::whereNotNull('stripe_payment_intent_id')->count());
    }

    // --- Room for events ---

    public function test_events_get_their_turn_during_a_page(): void
    {
        $this->pageSize = 100;
        for ($i = 1; $i <= 10; $i++) {
            $this->charges[] = $this->charge("ch_{$i}", 1);
        }
        $this->instead = function (string $path) {
            $this->travel($path === '/v1/invoice_payments' ? 300 : 0)->milliseconds();

            return null;
        };
        $free = [];
        Sleep::whenFakingSleep(function () use (&$free) {
            $lock = Cache::lock("stripe:connection:{$this->connection->id}", 5);
            $free[] = $lock->get();
            $lock->release();
        });

        $this->reconcile();

        $this->assertGreaterThanOrEqual(3, count($free));
        $this->assertNotContains(false, $free);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 300, count($free));
    }

    // --- The command ---

    public function test_error_of_one_connection_does_not_stop_the_others(): void
    {
        $second = $this->stripeConnection(['name' => 'Second', 'secret_key' => 'sk_test_2']);
        $this->instead = fn (string $path, array $params, array $headers) => str_contains(implode($headers), 'sk_test_1')
            ? $this->stripeError(500)
            : null;
        $this->charges = [$this->charge('ch_1', 1)];

        $this->artisan('stripe:reconcile')
            ->expectsOutputToContain('HTTP 500')
            ->doesntExpectOutputToContain('Refused')
            ->assertExitCode(Command::FAILURE);

        $this->assertArrayHasKey('error', $this->connection->refresh()->reconcile_result);
        $this->assertNull($this->connection->reconciled_at);
        $this->assertSame(1, $second->refresh()->reconcile_result['added']);
        $this->assertNotNull($second->reconciled_at);
    }

    public function test_month_option_compares_one_calendar_month(): void
    {
        config(['app.timezone' => 'Europe/Warsaw']);
        date_default_timezone_set('Europe/Warsaw');
        try {
            $this->charges = [
                $this->charge('ch_out', 1, ['created' => gmmktime(0, 0, 0, 12, 1, 2026)]),
                $this->charge('ch_last', 1, ['created' => gmmktime(23, 59, 59, 11, 30, 2026)]),
                $this->charge('ch_first', 1, ['created' => gmmktime(0, 0, 0, 11, 1, 2026)]),
            ];

            $this->assertSame(Command::SUCCESS, Artisan::call('stripe:reconcile', ['--month' => '2026-11']));
            $output = Artisan::output();
        } finally {
            date_default_timezone_set('UTC');
        }

        $window = ['gte' => gmmktime(0, 0, 0, 11, 1, 2026), 'lt' => gmmktime(0, 0, 0, 12, 1, 2026)];
        $this->assertSame($window, $this->asked('/v1/charges')[0]['created']);
        $this->assertSame($window, $this->asked('/v1/checkout/sessions')[0]['created']);
        $result = $this->connection->refresh()->reconcile_result;
        $this->assertSame(['2026-11-01T00:00:00.000000Z', '2026-12-01T00:00:00.000000Z'], [$result['from'], $result['to']]);
        $this->assertFalse($result['differences']);
        $this->assertSame(20000, $result['currencies']['PLN']['netsendo_paid']);
        $this->assertMatchesRegularExpression('/PLN\s*\|\s*20000\s*\|\s*20000\s*\|\s*0\s*\|\s*0/', $output);
    }

    public function test_month_that_is_not_over_is_compared_up_to_now(): void
    {
        $this->artisan('stripe:reconcile', ['--month' => '2026-12'])->assertSuccessful();

        $this->assertSame(now()->getTimestamp(), $this->asked('/v1/charges')[0]['created']['lt']);
        $this->assertSame(now()->toISOString(), $this->connection->refresh()->reconcile_result['to']);
    }

    public function test_wrong_options_ask_stripe_nothing(): void
    {
        foreach ([['--month' => '2026-13'], ['--month' => '11-2026'], ['--month' => '2027-01'], ['--days' => 'x'], ['--days' => '0']] as $options) {
            $this->artisan('stripe:reconcile', $options)->assertFailed();
        }
        $this->artisan('stripe:reconcile', ['--connection' => "{$this->connection->id}abc"])->assertExitCode(Command::FAILURE);
        $this->artisan('stripe:reconcile', ['--connection' => 999999])->assertExitCode(Command::FAILURE);
        $this->connection->update(['disconnected_at' => now()]);
        $this->artisan('stripe:reconcile', ['--connection' => $this->connection->id])->assertExitCode(Command::FAILURE);

        $this->assertSame([], $this->stripeRequests);
    }

    public function test_connection_option_takes_only_that_one(): void
    {
        $second = $this->stripeConnection(['secret_key' => 'sk_test_2']);

        $this->artisan('stripe:reconcile', ['--connection' => $second->id])->assertSuccessful();

        $this->assertNotNull($second->refresh()->reconciled_at);
        $this->assertNull($this->connection->refresh()->reconcile_result);
    }

    public function test_hourly_run_takes_only_connections_without_event_delivery(): void
    {
        $this->connection->update(['webhook_endpoint_id' => 'we_1']);
        $without = $this->stripeConnection(['secret_key' => 'sk_test_2']);

        $this->artisan('stripe:reconcile', ['--days' => 1, '--without-events' => true])->assertSuccessful();

        $this->assertNull($this->connection->refresh()->reconcile_result);
        $this->assertNotNull($without->refresh()->reconciled_at);
        $this->assertCount(1, $this->asked('/v1/charges'));
        $this->assertSame(now()->subDay()->getTimestamp(), $this->asked('/v1/charges')[0]['created']['gte']);
    }

    public function test_disconnected_connections_are_left_out(): void
    {
        $this->connection->update(['disconnected_at' => now()]);
        $keyless = $this->stripeConnection(['secret_key' => null]);
        $unreadable = $this->stripeConnection();
        DB::table('stripe_connections')->where('id', $unreadable->id)->update(['secret_key' => 'not encrypted']);

        $this->artisan('stripe:reconcile')->assertSuccessful();

        $this->assertSame([], $this->stripeRequests);
        foreach ([$this->connection, $keyless, $unreadable] as $connection) {
            $this->assertNull(DB::table('stripe_connections')->where('id', $connection->id)->value('reconcile_result'));
        }
    }

    public function test_is_scheduled_hourly_daily_and_weekly_and_sleeps_with_the_installation(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'stripe:reconcile'))->values();

        $this->assertSame(['40 3 * * *', '0 * * * *', '10 4 * * 0'], $events->pluck('expression')->all());
        $this->assertStringEndsWith('stripe:reconcile', $events[0]->command);
        $this->assertStringEndsWith('stripe:reconcile --days=1 --without-events', $events[1]->command);
        $this->assertStringEndsWith('stripe:reconcile --days=35', $events[2]->command);
        foreach ($events as $event) {
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->runInBackground);
            $this->assertStringEndsWith('cron-stripe-reconcile.log', $event->output);
        }
        $lines = file_get_contents(base_path('routes/console.php'));
        $this->assertLessThan(strpos($lines, "config('netsendo.dormant')"), strrpos($lines, 'stripe:reconcile'));
    }

    // --- The job ---

    public function test_job_reconciles_three_days_of_one_connection(): void
    {
        $this->charges = [$this->charge('ch_1', 2), $this->charge('ch_old', 4)];

        ReconcileStripeConnection::dispatch($this->connection->id);

        $this->assertSame(1, $this->connection->refresh()->reconcile_result['added']);
        $job = new ReconcileStripeConnection($this->connection->id);
        $this->assertSame([(string) $this->connection->id, 3600], [$job->uniqueId(), $job->uniqueFor]);
    }

    public function test_job_ends_quietly_without_the_connection(): void
    {
        $this->connection->update(['disconnected_at' => now()]);

        ReconcileStripeConnection::dispatchSync($this->connection->id);
        ReconcileStripeConnection::dispatchSync(999999);

        $this->assertSame([], $this->stripeRequests);
    }

    public function test_job_reports_a_database_error_without_the_address_it_quotes(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->mock(SalesLedger::class, function (MockInterface $ledger) {
            $ledger->shouldReceive('lockAccount')->andThrow(new PDOException('Duplicate entry anna@example.com'));
        });

        try {
            (new ReconcileStripeConnection($this->connection->id))->handle(app(StripeReconciliation::class));
            $this->fail('The job did not fail');
        } catch (PDOException $e) {
            $this->assertStringNotContainsString('anna@example.com', (string) $e);
        }
        $this->assertSame('PDOException', $this->connection->refresh()->reconcile_result['error']);
    }

    public function test_job_that_was_killed_leaves_an_error(): void
    {
        $this->reconcile();
        $reconciledAt = $this->connection->refresh()->reconciled_at;
        $updatedAt = $this->connection->updated_at;
        $this->travel(5)->minutes();

        (new ReconcileStripeConnection($this->connection->id))->failed(new TimeoutExceededException('Timed out'));

        $this->connection->refresh();
        $this->assertEquals(
            ['error' => 'TimeoutExceededException', 'failed_at' => now()->toISOString()],
            $this->connection->reconcile_result
        );
        $this->assertEquals([$reconciledAt, $updatedAt], [$this->connection->reconciled_at, $this->connection->updated_at]);

        // An error of an earlier run is not the one of this run
        $this->travel(5)->minutes();
        (new ReconcileStripeConnection($this->connection->id))->failed(new RuntimeException());
        $this->assertSame('RuntimeException', $this->connection->refresh()->reconcile_result['error']);
    }

    public function test_failed_job_keeps_the_error_of_its_run_and_nothing_of_stripes_text(): void
    {
        config(['queue.default' => 'database']);
        $this->instead = fn () => $this->stripeError(403);

        ReconcileStripeConnection::dispatch($this->connection->id);
        $this->artisan('queue:work', ['--once' => true]);

        $result = $this->connection->refresh()->reconcile_result;
        $this->assertSame('PermissionException', $result['error']);
        $this->assertArrayHasKey('from', $result);
        $exception = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('PermissionException (HTTP 403)', $exception);
        $this->assertStringNotContainsString('Refused', $exception);
    }

    public function test_sale_through_a_stripe_link_no_event_brought_is_a_sale_of_its_product(): void
    {
        $product = $this->product();
        $this->charges = [$this->charge('ch_1', 1)];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 1, ['metadata' => [], 'line_items' => $this->linesOf('prod_1')])];

        $this->reconcile();

        $this->assertSame($product->id, $this->stored('ch_1')->stripe_product_id);
        $this->assertSame('Membership', RevenueEvent::sole()->product_name);
        $this->sideEffects->shouldHaveReceived('afterPurchase')->once();
        $this->assertSame([], $this->asked('/v1/checkout/sessions/cs_1/line_items'));
    }

    public function test_payment_stored_without_a_product_is_named_once_its_product_is_known(): void
    {
        $this->charges = [$this->charge('ch_1', 1)];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 1, ['metadata' => [], 'line_items' => $this->linesOf('prod_1')])];
        // The helper made the product; NetSendo does not have it yet
        StripeProduct::query()->forceDelete();
        $this->reconcile();
        $this->assertNull($this->stored('ch_1')->stripe_product_id);

        // The owner brings the product in from Stripe, and the next run reads the same days
        $product = $this->product();
        $this->reconcile();

        $this->assertSame($product->id, $this->stored('ch_1')->stripe_product_id);
        $this->assertSame('Membership', RevenueEvent::sole()->product_name);
    }

    public function test_listed_checkout_of_something_else_is_no_warning(): void
    {
        $this->sessions = [$this->checkout('cs_1', null, 1, ['metadata' => []])];
        Log::spy();

        $this->reconcile();

        Log::shouldNotHaveReceived('warning');
    }

    // --- Helpers ---

    /** The product is bought in a checkout and the money returned, and no event says so. */
    private function sellAndRefund(int $refunded = 10000): void
    {
        $this->charges = [$this->charge('ch_1', 1, ['amount_refunded' => $refunded, 'refunded' => $refunded === 10000])];
        $this->sessions = [$this->checkout('cs_1', 'ch_1', 1)];
    }

    /** The same with a partner who earns from the purchase, and nothing of the side actions replaced. */
    private function sellWithCommission(int $refunded = 10000): void
    {
        $this->announceForReal();
        app()->forgetInstance(AffiliateConversionService::class);
        $program = AffiliateProgram::create(['user_id' => $this->owner->id, 'name' => 'Partners', 'status' => 'active']);
        $offer = AffiliateOffer::create([
            'program_id' => $program->id, 'name' => 'Offer', 'type' => 'external',
            'external_url' => 'https://example.com', 'is_active' => true,
        ]);
        $affiliate = Affiliate::create([
            'program_id' => $program->id, 'email' => 'partner@example.com', 'name' => 'Partner',
            'password' => 'secret-password', 'status' => 'approved',
        ]);
        $product = ['netsendo_product_id' => (string) $this->product()->id];

        $this->sellAndRefund($refunded);
        $this->charges[0]['metadata'] = $product;
        $this->sessions[0]['metadata'] = $product + ['affiliate_id' => (string) $affiliate->id, 'offer_id' => (string) $offer->id];
    }

    private function assertPurchaseAndRefundSettledOnce(): void
    {
        $this->assertSame(['reversed'], AffiliateCommission::pluck('status')->all());
        $this->assertSame([1, 1], [AffiliateConversion::purchases()->count(), AffiliateConversion::refunds()->count()]);
        $this->assertEqualsCanonicalizing(['stripe.purchase_completed', 'stripe.payment_refunded'], $this->announced());
        $this->assertSame([10000, -10000], $this->amounts());
    }

    /** @return list<string> the outgoing webhooks, in their order */
    private function announced(): array
    {
        return Queue::pushed(DispatchWebhookJob::class)->map(fn (DispatchWebhookJob $job) => $job->event)->all();
    }

    private function revenueOf(string $month): int
    {
        $from = Carbon::parse("{$month}-01");

        return (int) RevenueEvent::where('occurred_at', '>=', $from)->where('occurred_at', '<', $from->copy()->addMonth())->sum('amount');
    }

    private function refunds(array $refunds): array
    {
        return ['object' => 'list', 'has_more' => false, 'data' => array_map(
            fn (array $refund, int $i) => $refund + ['id' => "re_{$i}", 'object' => 'refund', 'status' => 'succeeded'],
            $refunds,
            array_keys($refunds)
        )];
    }

    /** @return list<array> the refunds of all charges, the newest first, each with its charge */
    private function refundsMade(): array
    {
        return collect($this->charges)
            ->flatMap(fn (array $charge) => array_map(
                fn (array $refund) => ['id' => "{$charge['id']}_{$refund['id']}", 'charge' => $charge] + $refund,
                $charge['refunds']['data'] ?? []
            ))
            ->sortByDesc('created')->values()->all();
    }

    private function reconcile(?StripeConnection $connection = null, ?CarbonInterface $from = null): array
    {
        return app(StripeReconciliation::class)->run(($connection ?? $this->connection)->fresh(), $from ?? now()->subDays(3));
    }

    private function assertReconcileThrows(string $exception): void
    {
        try {
            $this->reconcile();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }
        $this->fail('The run did not stop');
    }

    /** From here on the side actions are the real ones, with their ends replaced. */
    private function announceForReal(): MockInterface
    {
        Queue::fake([DispatchWebhookJob::class]);
        $affiliates = $this->spy(AffiliateConversionService::class);
        app()->forgetInstance(StripeSideEffects::class);
        app()->bind(StripeSideEffects::class, fn ($app) => $app->build(StripeSideEffects::class));
        Webhook::create([
            'user_id' => $this->owner->id, 'name' => 'Shop', 'url' => 'https://example.com/hook',
            'events' => ['stripe.purchase_completed', 'stripe.payment_refunded'], 'is_active' => true,
        ]);

        return $affiliates;
    }

    private function assertNoActions(): void
    {
        $this->sideEffects->shouldNotHaveReceived('afterPurchase');
        $this->sideEffects->shouldNotHaveReceived('afterRefund');
    }

    private function stored(string $chargeId): StripeTransaction
    {
        return StripeTransaction::where('stripe_charge_id', $chargeId)->sole();
    }

    /** @return list<int> of the ledger, in the order of booking */
    private function amounts(): array
    {
        return RevenueEvent::orderBy('id')->pluck('amount')->all();
    }

    /** Everything stored about payments, as the database has it. */
    private function rows(): array
    {
        return [
            DB::table('stripe_transactions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('revenue_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    /** @return list<array> the parameters of each request to an address */
    private function asked(string $path): array
    {
        return array_values(array_map(
            fn (array $request) => $request['params'],
            array_filter($this->stripeRequests, fn (array $request) => parse_url($request['url'], PHP_URL_PATH) === $path)
        ));
    }

    /** A part of a list as Stripe gives it. */
    private function page(string $path, array $items, array $params): array
    {
        $items = array_values(array_filter(
            $items,
            fn (array $item) => $item['created'] >= $params['created']['gte'] && $item['created'] < $params['created']['lt']
        ));
        $after = $params['starting_after'] ?? null;
        $start = $after === null ? 0 : array_search($after, array_column($items, 'id'), true) + 1;

        return [json_encode([
            'object' => 'list',
            'url' => $path,
            'data' => array_slice($items, $start, $this->pageSize),
            'has_more' => count($items) > $start + $this->pageSize,
        ]), 200, []];
    }

    private function product(): StripeProduct
    {
        return StripeProduct::first() ?? StripeProduct::create([
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Membership',
            'price' => 10000,
            'currency' => 'PLN',
            'type' => 'one_time',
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
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => "pi_{$id}",
            'receipt_email' => null,
            'refunded' => false,
            'status' => 'succeeded',
        ], $values);
    }

    /** A completed checkout of the product, paid by the charge. */
    private function checkout(string $id, ?string $chargeId, int $daysAgo, array $values = []): array
    {
        return array_replace([
            'id' => $id,
            'object' => 'checkout.session',
            'amount_total' => 10000,
            'created' => now()->subDays($daysAgo)->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'invoice' => null,
            'livemode' => false,
            'metadata' => ['netsendo_product_id' => (string) $this->product()->id],
            'mode' => 'payment',
            'payment_intent' => $chargeId === null ? null : "pi_{$chargeId}",
            'payment_status' => 'paid',
            'status' => 'complete',
            'subscription' => null,
            // A listed session comes with its lines
            'line_items' => ['object' => 'list', 'data' => [], 'has_more' => false],
        ], $values);
    }

    /** The lines of a session made through Stripe's own link: one, of this product at Stripe. */
    private function linesOf(string $stripeProductId): array
    {
        return ['object' => 'list', 'has_more' => false, 'data' => [[
            'id' => 'li_1',
            'object' => 'item',
            'quantity' => 1,
            'price' => ['id' => 'price_1', 'object' => 'price', 'product' => $stripeProductId],
        ]]];
    }

    private function invoice(string $id): array
    {
        return [
            'id' => $id,
            'object' => 'invoice',
            'billing_reason' => 'subscription_create',
            'lines' => ['object' => 'list', 'data' => [['id' => 'il_1', 'description' => '1 × Membership']]],
            'parent' => ['subscription_details' => ['subscription' => 'sub_1', 'metadata' => []]],
        ];
    }
}
