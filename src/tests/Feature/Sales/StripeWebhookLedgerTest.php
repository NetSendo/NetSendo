<?php

namespace Tests\Feature\Sales;

use App\Jobs\DispatchWebhookJob;
use App\Models\RevenueEvent;
use App\Models\SalesFunnel;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use App\Services\AffiliateConversionService;
use App\Services\CampaignAuditorService;
use App\Services\Sales\SalesLedger;
use App\Services\SalesFunnelService;
use App\Services\WebhookDispatcher;
use Closure;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Stripe\Exception\ApiConnectionException;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * Stripe repeats an event until it gets a 2xx answer, may send it twice and
 * does not keep the order. Every payment and refund has to reach the sales
 * ledger once, and what follows a purchase has to happen once.
 */
class StripeWebhookLedgerTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private StripeConnection $connection;

    private StripeProduct $product;

    private MockInterface $affiliates;

    private MockInterface $funnels;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->connection = $this->stripeConnection([
            'user_id' => $this->owner->id,
            'answers_legacy_url' => true,
            'legacy_webhook_secret' => 'whsec_test',
        ]);
        $this->product = StripeProduct::create([
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Course',
            'price' => 49700,
            'currency' => 'PLN',
            'sales_funnel_id' => SalesFunnel::create(['user_id' => $this->owner->id, 'name' => 'Course funnel'])->id,
        ]);

        Queue::fake([DispatchWebhookJob::class]);
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Shop',
            'url' => 'https://example.com/hook',
            'events' => ['stripe.purchase_completed', 'stripe.payment_refunded'],
            'is_active' => true,
        ]);
        $this->affiliates = $this->spy(AffiliateConversionService::class);
        $this->funnels = $this->spy(SalesFunnelService::class);
    }

    // --- Payments ---

    public function test_payment_is_in_the_ledger_right_after_the_webhook(): void
    {
        $this->deliver($this->checkout())->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame('cs_1', $transaction->stripe_session_id);
        $this->assertSame('pi_1', $transaction->stripe_payment_intent_id);
        $this->assertSame('completed', $transaction->status);
        $this->assertSame('PLN', $transaction->currency);
        $this->assertSame(
            ['livemode' => true, 'mode' => 'payment', 'payment_status' => 'paid'],
            collect($transaction->metadata)->sortKeys()->all()
        );

        $sale = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::KIND_SALE, $sale->kind);
        $this->assertSame(49700, $sale->amount);
        $this->assertSame('PLN', $sale->currency);
        $this->assertSame('stripe', $sale->source);
        $this->assertSame((string) $transaction->id, $sale->source_id);
        $this->assertSame('Course', $sale->product_name);
    }

    public function test_repeated_delivery_changes_nothing(): void
    {
        $this->deliver($this->checkout())->assertOk();
        $this->deliver($this->checkout())->assertOk();

        $this->assertSame(1, StripeTransaction::count());
        $this->assertSame(1, RevenueEvent::count());
        $this->assertPurchaseActionsRanOnce();
    }

    public function test_simultaneous_deliveries_of_one_session_count_once(): void
    {
        // The other delivery stores its row when this one is about to
        $this->onFirst(TransactionBeginning::class, fn () => DB::table('stripe_transactions')->insert([
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $this->connection->id,
            'stripe_session_id' => 'cs_1',
            'amount' => 49700,
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        $this->deliver($this->checkout())->assertOk();

        $this->assertSame(1, StripeTransaction::count());
        $this->assertSame(1, RevenueEvent::count());
        Queue::assertNothingPushed();
    }

    public function test_repeated_delivery_keeps_the_row_and_books_a_missing_entry(): void
    {
        $this->deliver($this->checkout());
        RevenueEvent::query()->delete();
        $before = StripeTransaction::sole()->getAttributes();
        $this->product->update(['user_id' => User::factory()->create()->id]);

        // Another event about the same session: the first one is not handled again
        $this->deliver($this->checkout(
            ['customer_details' => ['email' => 'other@example.com', 'name' => 'Other']],
            'evt_checkout_again'
        ))->assertOk();

        $this->assertSame($before, StripeTransaction::sole()->getAttributes());
        $this->assertSame($this->owner->id, RevenueEvent::sole()->user_id);
        $this->assertPurchaseActionsRanOnce();
    }

    public function test_unpaid_session_is_not_a_sale(): void
    {
        $this->deliver($this->checkout(['payment_status' => 'unpaid']))->assertOk();

        $this->assertNothingStored();
    }

    public function test_free_checkout_keeps_the_transaction_without_an_entry(): void
    {
        $this->deliver($this->checkout([
            'payment_status' => 'no_payment_required',
            'amount_total' => 0,
            'payment_intent' => null,
        ]))->assertOk();

        $this->assertSame(0, StripeTransaction::sole()->amount);
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_session_without_amount_and_currency_is_stored_as_zero(): void
    {
        $this->deliver($this->checkout(['amount_total' => null, 'currency' => null]))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame(0, $transaction->amount);
        $this->assertSame('PLN', $transaction->currency);
    }

    public function test_owner_comes_from_the_product(): void
    {
        $other = User::factory()->create();

        $this->deliver($this->checkout(['metadata' => [
            'netsendo_product_id' => (string) $this->product->id,
            'netsendo_user_id' => (string) $other->id,
        ]]))->assertOk();
        $this->deliver($this->checkout([
            'id' => 'cs_2',
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
        ]))->assertOk();

        $this->assertSame([$this->owner->id, $this->owner->id], StripeTransaction::pluck('user_id')->all());
        $this->assertSame([$this->owner->id, $this->owner->id], RevenueEvent::pluck('user_id')->all());
    }

    public function test_buyer_is_linked_within_the_account(): void
    {
        $contact = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);

        $this->deliver($this->checkout(['customer_details' => ['email' => 'Anna@Example.com', 'name' => 'Anna']]))->assertOk();

        $this->assertSame($contact->id, StripeTransaction::sole()->subscriber_id);
        $this->assertSame($contact->id, RevenueEvent::sole()->subscriber_id);
    }

    public function test_buyer_of_another_account_is_not_linked(): void
    {
        Subscriber::factory()->create(['user_id' => User::factory()->create()->id, 'email' => 'anna@example.com']);

        $this->deliver($this->checkout())->assertOk();

        $this->assertNull(StripeTransaction::sole()->subscriber_id);
        $this->assertNull(RevenueEvent::sole()->subscriber_id);
    }

    public function test_archived_product_still_books_its_payment(): void
    {
        $this->product->delete();

        $this->deliver($this->checkout())->assertOk();

        $this->assertSame($this->product->id, StripeTransaction::sole()->stripe_product_id);
        $this->assertSame(49700, RevenueEvent::sole()->amount);
        $this->assertSame('Course', RevenueEvent::sole()->product_name);
        Queue::assertPushedTimes(DispatchWebhookJob::class, 1);
    }

    public function test_session_of_no_known_product_is_skipped(): void
    {
        $this->deliver($this->checkout(['metadata' => []]))->assertOk();
        $this->deliver($this->checkout(['metadata' => ['netsendo_product_id' => '999999']]))->assertOk();

        $this->assertNothingStored();
    }

    public function test_long_buyer_name_is_cut_to_the_column(): void
    {
        $this->deliver($this->checkout(['customer_details' => ['email' => null, 'name' => str_repeat('ł', 300)]]))->assertOk();

        $this->assertSame(str_repeat('ł', 255), StripeTransaction::sole()->customer_name);
    }

    public function test_ids_are_read_from_text_and_from_expanded_objects(): void
    {
        $ids = ['payment_intent' => 'pi_1', 'invoice' => 'in_1', 'subscription' => 'sub_1', 'customer' => 'cus_1'];

        $this->deliver($this->checkout(['id' => 'cs_1'] + $ids))->assertOk();
        $this->deliver($this->checkout(['id' => 'cs_2'] + array_map(fn (string $id) => ['id' => $id], $ids)))->assertOk();

        foreach (StripeTransaction::all() as $transaction) {
            $this->assertSame('pi_1', $transaction->stripe_payment_intent_id);
            $this->assertSame('in_1', $transaction->stripe_invoice_id);
            $this->assertSame('sub_1', $transaction->stripe_subscription_id);
            $this->assertSame('cus_1', $transaction->stripe_customer_id);
        }
        $this->assertSame(2, StripeTransaction::count());
    }

    // --- Refunds ---

    public function test_partial_refund_keeps_the_payment_completed(): void
    {
        $this->deliver($this->checkout());

        $this->deliver($this->refund(10000))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame('completed', $transaction->status);
        $this->assertSame(10000, $transaction->amount_refunded);
        $this->assertSame('ch_1', $transaction->stripe_charge_id);
        $this->assertSame('payment', $transaction->metadata['mode']);
        $this->assertArrayHasKey('refund_id', $transaction->metadata);
        $this->assertNotEmpty($transaction->metadata['refunded_at']);
        $this->assertSame([-10000], $this->refundEntries());

        $this->affiliates->shouldNotHaveReceived('recordRefund');
        $this->assertWebhooks('stripe.payment_refunded', [['completed', 10000]]);
    }

    public function test_full_refund_marks_the_payment_refunded(): void
    {
        $this->deliver($this->checkout());
        $this->deliver($this->refund(10000));

        $this->deliver($this->refund(49700, ['refunded' => true]))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame('refunded', $transaction->status);
        $this->assertSame(49700, $transaction->amount_refunded);
        $this->assertSame([-10000, -39700], $this->refundEntries());

        $this->affiliates->shouldHaveReceived('recordRefund')->once()->with('cs_1', 49700);
        $this->assertWebhooks('stripe.payment_refunded', [['completed', 10000], ['refunded', 49700]]);
    }

    public function test_repeated_refund_event_adds_nothing(): void
    {
        $this->deliver($this->checkout());

        $this->deliver($this->refund(49700, ['refunded' => true]))->assertOk();
        $this->deliver($this->refund(49700, ['refunded' => true]))->assertOk();
        $this->deliver($this->refund(10000))->assertOk(); // an older event that comes late

        $this->assertSame('refunded', StripeTransaction::sole()->status);
        $this->assertSame([-49700], $this->refundEntries());
        $this->assertWebhooks('stripe.payment_refunded', [['refunded', 49700]]);
        $this->affiliates->shouldHaveReceived('recordRefund')->once();
    }

    public function test_refund_stored_by_another_delivery_meanwhile_is_not_reported_again(): void
    {
        $this->deliver($this->checkout());

        // The other delivery finishes after this one has found the payment
        $this->onFirst('eloquent.retrieved: ' . StripeTransaction::class, fn () => DB::table('stripe_transactions')
            ->update(['amount_refunded' => 49700, 'status' => 'refunded']));
        $this->deliver($this->refund(49700, ['refunded' => true]))->assertOk();

        $this->assertWebhooks('stripe.payment_refunded', []);
        $this->affiliates->shouldNotHaveReceived('recordRefund');
    }

    public function test_refund_never_exceeds_the_payment(): void
    {
        $this->deliver($this->checkout());

        $this->deliver($this->refund(60000))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame(49700, $transaction->amount_refunded);
        $this->assertSame('refunded', $transaction->status);
        $this->assertSame([-49700], $this->refundEntries());
    }

    public function test_subscription_refund_is_matched_by_invoice_from_the_event(): void
    {
        $this->deliver($this->subscriptionCheckout());

        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9', 'invoice' => 'in_1']))->assertOk();

        $this->assertSame('pi_9', StripeTransaction::sole()->stripe_payment_intent_id);
        $this->assertSame([-10000], $this->refundEntries());
    }

    public function test_subscription_refund_is_matched_by_invoice_lookup(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([['id' => 'inpay_1', 'invoice' => 'in_1']]));
        $this->deliver($this->subscriptionCheckout());

        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertOk();

        $this->assertSame('pi_9', StripeTransaction::sole()->stripe_payment_intent_id);
        $this->assertSame([-10000], $this->refundEntries());
    }

    public function test_invoice_lookup_asks_stripe_about_the_payment(): void
    {
        $asked = [];
        $this->stripeAnswers(function (string $method, string $url, array $params) use (&$asked) {
            $asked[] = [$method, parse_url($url, PHP_URL_PATH), $params];

            return $this->stripeList([['id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => 'in_1']]);
        });
        $this->deliver($this->subscriptionCheckout());

        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertOk();

        $this->assertSame([[
            'get',
            '/v1/invoice_payments',
            ['payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_9'], 'limit' => 1, 'expand' => ['data.invoice']],
        ]], $asked);
        $this->assertSame([-10000], $this->refundEntries());
    }

    public function test_refund_is_matched_by_charge_and_stored_ids_stay(): void
    {
        $this->deliver($this->subscriptionCheckout(['payment_intent' => 'pi_1']));
        $this->deliver($this->refund(10000));

        $this->deliver($this->refund(20000, ['payment_intent' => 'pi_9', 'invoice' => 'in_9']))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame(20000, $transaction->amount_refunded);
        $this->assertSame('pi_1', $transaction->stripe_payment_intent_id);
        $this->assertSame('in_1', $transaction->stripe_invoice_id);
    }

    public function test_refund_of_an_unknown_payment_is_a_payment_of_its_own(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $this->deliver($this->checkout());

        $this->deliver($this->refund(10000, ['id' => 'ch_9', 'payment_intent' => 'pi_9']))->assertOk();

        $this->assertSame(0, StripeTransaction::where('stripe_session_id', 'cs_1')->sole()->amount_refunded);
        $this->assertSame(10000, StripeTransaction::where('stripe_charge_id', 'ch_9')->sole()->amount_refunded);
        $this->assertSame(2, RevenueEvent::query()->sales()->count());
        $this->assertSame([-10000], $this->refundEntries());
        $this->assertWebhooks('stripe.payment_refunded', []);
    }

    public function test_charge_without_a_payment_intent_does_not_hit_a_subscription(): void
    {
        $this->deliver($this->subscriptionCheckout(['invoice' => null]));

        $this->deliver($this->refund(49700, ['payment_intent' => null, 'refunded' => true]))->assertOk();

        $subscription = StripeTransaction::where('stripe_session_id', 'cs_1')->sole();
        $this->assertSame('completed', $subscription->status);
        $this->assertSame(0, $subscription->amount_refunded);
        $this->assertSame(
            (string) StripeTransaction::where('stripe_charge_id', 'ch_1')->sole()->id,
            RevenueEvent::query()->refunds()->sole()->refundOf->source_id
        );
    }

    #[DataProvider('passingLookupErrors')]
    public function test_refund_waits_when_stripe_cannot_be_asked_now(int|string $error): void
    {
        $this->deliver($this->subscriptionCheckout());
        $this->stripeAnswers(fn () => is_int($error) ? $this->stripeError($error) : throw new $error('No connection'));

        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertStatus(500);
        $this->assertSame([], $this->refundEntries());

        $this->stripeAnswers(fn () => $this->stripeList([['id' => 'inpay_1', 'invoice' => 'in_1']]));
        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertOk();
        $this->assertSame([-10000], $this->refundEntries());
    }

    public static function passingLookupErrors(): array
    {
        return [
            'no connection' => [ApiConnectionException::class],
            'key to be replaced' => [401],
            'key without the permission' => [403],
            'too many requests' => [429],
            'failure at Stripe' => [503],
        ];
    }

    #[DataProvider('lastingLookupErrors')]
    public function test_refund_is_of_a_one_time_payment_when_stripe_refuses_the_question(int $status): void
    {
        $this->deliver($this->subscriptionCheckout());
        $this->stripeAnswers(fn () => $this->stripeError($status));

        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertOk();

        $this->assertSame(0, StripeTransaction::where('stripe_session_id', 'cs_1')->sole()->amount_refunded);
        $unnamed = StripeTransaction::where('stripe_charge_id', 'ch_1')->sole();
        $this->assertSame(RevenueEvent::PAYMENT_ONE_TIME, $unnamed->payment_kind);
        $this->assertSame([-10000], $this->refundEntries());
    }

    public static function lastingLookupErrors(): array
    {
        return ['question not understood' => [400], 'unknown payment' => [404]];
    }

    public function test_refund_waits_for_a_key_to_ask_stripe_with(): void
    {
        $this->connection->update(['secret_key' => null]);
        $this->deliver($this->subscriptionCheckout());

        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertStatus(500);

        $this->assertSame([], $this->refundEntries());
        $entry = StripeEvent::where('type', 'charge.refunded')->sole();
        $this->assertSame(StripeEvent::STATE_ERROR, $entry->state);
        $this->assertSame('StripeConnectionUnusable', $entry->reason);

        $this->connection->update(['secret_key' => 'sk_test_1']);
        $this->stripeAnswers(fn () => $this->stripeList([['id' => 'inpay_1', 'invoice' => 'in_1']]));
        $this->deliver($this->refund(10000, ['payment_intent' => 'pi_9']))->assertOk();
        $this->assertSame([-10000], $this->refundEntries());
    }

    // --- Failures ---

    public function test_failed_booking_answers_with_an_error_and_leaves_nothing(): void
    {
        $this->breakLedger(new RuntimeException('internal detail'));

        $response = $this->deliver($this->checkout());

        $response->assertStatus(500);
        $this->assertStringNotContainsString('internal detail', $response->getContent());
        $this->assertNothingStored();

        $this->app->forgetInstance(SalesLedger::class);
        $this->deliver($this->checkout())->assertOk();

        $this->assertSame(1, StripeTransaction::count());
        $this->assertSame(1, RevenueEvent::count());
        $this->assertPurchaseActionsRanOnce();
    }

    public function test_failed_refund_booking_is_taken_again(): void
    {
        $this->deliver($this->checkout());
        $this->breakLedger(new RuntimeException('internal detail'));

        $this->deliver($this->refund(49700, ['refunded' => true]))->assertStatus(500);

        $this->assertSame('completed', StripeTransaction::sole()->status);
        $this->assertSame(0, StripeTransaction::sole()->amount_refunded);
        $this->assertWebhooks('stripe.payment_refunded', []);

        $this->app->forgetInstance(SalesLedger::class);
        $this->deliver($this->refund(49700, ['refunded' => true]))->assertOk();

        $this->assertSame([-49700], $this->refundEntries());
        $this->assertWebhooks('stripe.payment_refunded', [['refunded', 49700]]);
        $this->affiliates->shouldHaveReceived('recordRefund')->once();
    }

    public function test_failed_side_actions_do_not_change_the_answer(): void
    {
        $this->mock(WebhookDispatcher::class)->shouldReceive('dispatch')->twice()->andThrow(new RuntimeException('webhook'));
        $this->funnels->shouldReceive('processPurchase')->once()->andThrow(new \Error('funnel'));
        $this->affiliates->shouldReceive('processStripeCheckoutSession')->once()->andThrow(new RuntimeException('commission'));
        $this->affiliates->shouldReceive('recordRefund')->once()->andThrow(new RuntimeException('commission'));

        $this->deliver($this->checkout())->assertOk();
        $this->deliver($this->refund(49700, ['refunded' => true]))->assertOk();

        $this->assertSame('refunded', StripeTransaction::sole()->status);
        $this->assertSame(0, (int) RevenueEvent::money()->sum('amount'));
    }

    public function test_log_names_the_error_but_not_the_buyer(): void
    {
        $databaseError = new QueryException('mysql', 'insert into t values (?)', ['anna@example.com'], new PDOException('gone away'));
        $lines = [];
        Log::listen(function (MessageLogged $line) use (&$lines) {
            $lines[] = $line->message . ' ' . json_encode($line->context);
        });

        $this->breakLedger($databaseError);
        $this->deliver($this->checkout())->assertStatus(500);
        $this->app->forgetInstance(SalesLedger::class);
        $this->affiliates->shouldReceive('processStripeCheckoutSession')->andThrow($databaseError);
        $this->deliver($this->checkout())->assertOk();

        $log = implode("\n", $lines);
        $this->assertSame(2, substr_count($log, 'QueryException'));
        $this->assertStringContainsString('evt_checkout', $log);
        $this->assertStringNotContainsString('anna@example.com', $log);
        foreach (preg_grep('/^Stripe webhook/', $lines) as $line) {
            $this->assertStringContainsString('"connection_id":' . $this->connection->id, $line);
        }
    }

    // --- Sums that read the transactions ---

    public function test_partial_refund_lowers_the_revenue_of_the_product(): void
    {
        $this->deliver($this->checkout());
        $this->deliver($this->refund(10000));

        $this->assertSame(39700, $this->product->total_revenue);
        $this->assertSame(1, $this->product->sales_count);
    }

    public function test_partial_refund_lowers_the_revenue_in_the_campaign_audit(): void
    {
        $this->deliver($this->checkout());
        $this->deliver($this->refund(10000));

        $metrics = Closure::bind(
            fn (User $user) => $this->calculateRevenueMetrics($user),
            app(CampaignAuditorService::class),
            CampaignAuditorService::class
        )($this->owner);

        $this->assertEquals(397, $metrics['total_revenue']);
        $this->assertSame(1, $metrics['total_transactions']);
    }

    // --- Helpers ---

    private function checkout(array $session = [], ?string $eventId = null): array
    {
        $object = array_replace([
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 49700,
            'currency' => 'pln',
            'customer' => null,
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'customer_email' => null,
            'invoice' => null,
            'livemode' => true,
            'metadata' => [
                'netsendo_product_id' => (string) $this->product->id,
                'netsendo_user_id' => (string) $this->owner->id,
            ],
            'mode' => 'payment',
            'payment_intent' => 'pi_1',
            'payment_status' => 'paid',
            'subscription' => null,
        ], $session);

        return $this->event($eventId ?? $this->eventId('evt_checkout', $object), 'checkout.session.completed', $object);
    }

    /** The same content is the same event delivered again, other content another event. */
    private function eventId(string $prefix, array $object): string
    {
        return $prefix . '_' . substr(md5(json_encode($object)), 0, 12);
    }

    /** The first payment of a subscription: the session names the invoice, not the payment. */
    private function subscriptionCheckout(array $session = []): array
    {
        return $this->checkout($session + [
            'mode' => 'subscription',
            'payment_intent' => null,
            'invoice' => 'in_1',
            'subscription' => 'sub_1',
        ]);
    }

    /** Current versions of Stripe's API send the charge without "invoice" and "refunds". */
    private function refund(int $amountRefunded, array $charge = []): array
    {
        $object = array_replace([
            'id' => 'ch_1',
            'object' => 'charge',
            'amount' => 49700,
            'amount_captured' => 49700,
            'amount_refunded' => $amountRefunded,
            'captured' => true,
            'currency' => 'pln',
            'payment_intent' => 'pi_1',
            'refunded' => false,
            'status' => 'succeeded',
        ], $charge);

        return $this->event($this->eventId('evt_refund', $object), 'charge.refunded', $object);
    }

    private function breakLedger(\Throwable $error): void
    {
        $ledger = $this->mock(SalesLedger::class);
        $ledger->shouldReceive('lockAccount');
        $ledger->shouldReceive('syncTransaction')->andThrow($error);
    }

    /** Run the callback the first time the event is fired. */
    private function onFirst(string $event, Closure $callback): void
    {
        $fired = false;
        $this->app['events']->listen($event, function () use (&$fired, $callback) {
            if (!$fired) {
                $fired = true;
                $callback();
            }
        });
    }

    /** @return list<int> */
    private function refundEntries(): array
    {
        return RevenueEvent::query()->refunds()->orderBy('id')->pluck('amount')->all();
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame(0, RevenueEvent::count());
        Queue::assertNothingPushed();
        $this->funnels->shouldNotHaveReceived('processPurchase');
        $this->affiliates->shouldNotHaveReceived('processStripeCheckoutSession');
    }

    private function assertPurchaseActionsRanOnce(): void
    {
        $this->assertWebhooks('stripe.purchase_completed', [['completed', 0]]);
        $this->funnels->shouldHaveReceived('processPurchase')->once();
        $this->affiliates->shouldHaveReceived('processStripeCheckoutSession')->once();
    }

    /** @param list<array{string, int}> $expected status and refunded amount of every outgoing webhook */
    private function assertWebhooks(string $event, array $expected): void
    {
        $sent = Queue::pushed(DispatchWebhookJob::class, fn (DispatchWebhookJob $job) => $job->event === $event)
            ->map(fn (DispatchWebhookJob $job) => [$job->data['status'], $job->data['amount_refunded']]);

        $this->assertSame($expected, $sent->values()->all());
    }
}
