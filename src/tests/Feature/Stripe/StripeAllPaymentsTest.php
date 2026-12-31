<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Models\EmailClick;
use App\Models\Message;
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
use App\Services\SalesFunnelService;
use App\Services\Stripe\InvoiceFacts;
use App\Services\Stripe\StripeConnections;
use App\Services\Stripe\StripePayments;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\CurlClient;
use Stripe\Invoice;
use Stripe\Stripe;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * Every succeeded, captured charge of a connected Stripe account is one payment
 * and one sale, whether or not it came through a NetSendo checkout.
 */
class StripeAllPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    /** Owns the connection. */
    private User $owner;

    /** On the owner's team, sells the product. */
    private User $seller;

    private StripeConnection $connection;

    private StripeProduct $product;

    private MockInterface $affiliates;

    private MockInterface $funnels;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        $this->owner = User::factory()->create();
        $this->seller = User::factory()->create();
        $this->seller->forceFill(['admin_user_id' => $this->owner->id])->save();
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
        $this->product = $this->product($this->connection, $this->seller);

        Queue::fake([DispatchWebhookJob::class]);
        foreach ([$this->owner, $this->seller] as $user) {
            Webhook::create([
                'user_id' => $user->id,
                'name' => 'Shop',
                'url' => 'https://example.com/hook',
                'events' => ['stripe.purchase_completed', 'stripe.payment_refunded'],
                'is_active' => true,
            ]);
        }
        $this->affiliates = $this->spy(AffiliateConversionService::class);
        $this->funnels = $this->spy(SalesFunnelService::class);
    }

    // --- Payments made outside NetSendo ---

    public function test_payment_made_outside_netsendo_is_booked_for_the_owner_of_the_connection(): void
    {
        $paidAt = now()->subHour();

        $this->send('charge.succeeded', $this->charge([
            'created' => $paidAt->getTimestamp(),
            'payment_intent' => null,
            'description' => 'Consulting',
        ]))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertNull($transaction->stripe_product_id);
        $this->assertSame($this->owner->id, $transaction->user_id);
        $this->assertSame($this->connection->id, $transaction->stripe_connection_id);
        $this->assertSame('ch_1', $transaction->stripe_charge_id);
        $this->assertSame(5000, $transaction->amount);
        $this->assertSame('PLN', $transaction->currency);
        $this->assertSame('completed', $transaction->status);
        $this->assertSame(['livemode' => false], $transaction->metadata);
        $this->assertEquals($paidAt, $transaction->paid_at);
        $this->assertFalse($transaction->from_history);

        $sale = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::KIND_SALE, $sale->kind);
        $this->assertSame($this->owner->id, $sale->user_id);
        $this->assertSame(5000, $sale->amount);
        $this->assertSame('PLN', $sale->currency);
        $this->assertSame('Consulting', $sale->product_name);
        $this->assertSame('anna@example.com', $sale->customer_email);
        $this->assertSame(RevenueEvent::PAYMENT_ONE_TIME, $sale->payment_kind);
        $this->assertEquals($paidAt, $sale->occurred_at);
        $this->assertFalse($sale->from_history);

        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
        $this->assertNoActions();
    }

    public function test_buyer_address_falls_back_to_the_stripe_customer(): void
    {
        $this->stripeAnswers(fn (string $method, string $url) => str_ends_with($url, '/v1/customers/cus_1')
            ? $this->stripeObject(['id' => 'cus_1', 'object' => 'customer', 'email' => 'jan@example.com', 'name' => 'Jan'])
            : $this->stripeList([]));
        $nobody = ['billing_details' => ['email' => null, 'name' => null], 'customer' => 'cus_1'];

        $this->send('charge.succeeded', $this->charge($nobody))->assertOk();
        $this->send('charge.succeeded', $this->charge([
            'id' => 'ch_2', 'payment_intent' => 'pi_2', 'receipt_email' => 'receipt@example.com',
        ] + $nobody))->assertOk();

        $this->assertSame(
            ['ch_1' => 'jan@example.com', 'ch_2' => 'receipt@example.com'],
            StripeTransaction::pluck('customer_email', 'stripe_charge_id')->all()
        );
        $this->assertSame('Jan', $this->stored('ch_1')->customer_name);
        $this->assertSame('cus_1', $this->stored('ch_1')->stripe_customer_id);
        $this->assertCount(1, array_filter($this->stripeRequests, fn (array $asked) => str_contains($asked['url'], '/customers/')));
    }

    public function test_customer_given_with_the_charge_is_not_asked_for(): void
    {
        $this->send('charge.succeeded', $this->charge([
            'payment_intent' => null,
            'billing_details' => ['email' => null, 'name' => null],
            'customer' => ['id' => 'cus_1', 'object' => 'customer', 'email' => 'jan@example.com', 'name' => 'Jan'],
        ]))->assertOk();

        $this->assertSame('jan@example.com', StripeTransaction::sole()->customer_email);
        $this->assertSame('cus_1', StripeTransaction::sole()->stripe_customer_id);
    }

    public function test_no_person_is_created_for_an_unknown_buyer(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        Subscriber::factory()->create(['user_id' => User::factory()->create()->id, 'email' => 'anna@example.com']);
        $people = Subscriber::count();

        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->assertSame($people, Subscriber::count());
        $this->assertSame('anna@example.com', RevenueEvent::sole()->customer_email);
        $this->assertNull(RevenueEvent::sole()->subscriber_id);
    }

    public function test_currency_without_minor_units_keeps_its_amount(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));

        $this->send('charge.succeeded', $this->charge(['currency' => 'jpy']))->assertOk();

        $this->assertSame(5000, RevenueEvent::sole()->amount);
        $this->assertSame('JPY', RevenueEvent::sole()->currency);
    }

    public function test_long_texts_and_identifiers_fit_their_columns(): void
    {
        // Only MySQL refuses what does not fit
        $sessionId = 'cs_test_' . str_repeat('a', 58);
        $this->stripeAnswers(fn () => $this->stripeList([]));

        $this->send('charge.succeeded', $this->charge([
            'description' => str_repeat('ż', 300),
            'billing_details' => ['email' => str_repeat('a', 300) . '@example.com', 'name' => str_repeat('ł', 300)],
        ]))->assertOk();
        $this->send('checkout.session.completed', $this->checkout(['id' => $sessionId]))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame(str_repeat('ż', 191), $transaction->description);
        $this->assertSame($sessionId, $transaction->stripe_session_id);
        $this->assertSame('anna@example.com', $transaction->customer_email);
    }

    // --- What is a sale ---

    public function test_authorised_charge_is_a_sale_only_when_captured(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));

        $this->send('charge.succeeded', $this->charge(['captured' => false, 'amount_captured' => 0]))->assertOk();
        $this->assertSame(0, StripeTransaction::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_PAID);

        $this->send('charge.captured', $this->charge(['amount' => 5000, 'amount_captured' => 3000]))->assertOk();
        $this->assertSame(3000, StripeTransaction::sole()->amount);
        $this->assertSame(3000, RevenueEvent::sole()->amount);
    }

    /** Older versions of Stripe's API report the part that was not captured as refunded. */
    #[DataProvider('partialCaptures')]
    public function test_part_that_was_not_captured_is_no_refund(?string $version, int $reported, int $refunded): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));

        $this->deliver(['api_version' => $version] + $this->event('evt_1', 'charge.captured', $this->charge([
            'amount' => 5000,
            'amount_captured' => 3000,
            'amount_refunded' => $reported,
        ])), $this->connection)->assertOk();

        $this->assertSame($refunded, StripeTransaction::sole()->amount_refunded);
        $this->assertSame($refunded === 3000 ? 'refunded' : 'completed', StripeTransaction::sole()->status);
        $this->assertSame(3000 - $refunded, (int) RevenueEvent::sum('amount'));
        $this->assertSame($refunded ? 2 : 1, RevenueEvent::count());
    }

    public static function partialCaptures(): array
    {
        return [
            'old version, nothing refunded' => ['2024-06-20', 2000, 0],
            'old version, a part refunded' => ['2024-06-20', 2500, 500],
            'old version, all refunded' => ['2024-06-20', 5000, 3000],
            'last version before the change' => ['2025-02-24.acacia', 2000, 0],
            'first version of the change' => ['2025-03-31.basil', 2000, 2000],
            'current version' => ['2026-02-25.clover', 500, 500],
            'version not named' => [null, 500, 500],
        ];
    }

    public function test_failed_and_pending_charges_are_skipped(): void
    {
        foreach (['failed', 'pending'] as $status) {
            $this->send('charge.succeeded', $this->charge(['status' => $status]))->assertOk();
            $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_PAID);
        }
        $this->send('charge.succeeded', $this->charge(['amount' => 0, 'amount_captured' => 0]))->assertOk();
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_ZERO_AMOUNT);

        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_reason_of_a_skip_does_not_stay_for_the_next_payment(): void
    {
        $payments = app(StripePayments::class);

        $this->assertNull($payments->recordCharge($this->connection, Charge::constructFrom($this->charge(['status' => 'failed']))));
        $this->assertSame(StripeEvent::REASON_NOT_PAID, $payments->lastSkipReason());

        $this->assertNotNull($payments->recordCharge($this->connection, Charge::constructFrom($this->charge(['payment_intent' => null]))));
        $this->assertNull($payments->lastSkipReason());
    }

    // --- One payment, several events ---

    public function test_charge_then_checkout_session_is_one_payment(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $contact = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'buyer@example.com']);
        $message = $this->clicked($contact);

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->assertSame($this->owner->id, RevenueEvent::sole()->user_id);
        $this->assertNoActions();

        $this->send('checkout.session.completed', $this->checkout([
            'customer_details' => ['email' => 'Buyer@example.com', 'name' => 'Buyer'],
        ]))->assertOk();

        $this->assertOnePaymentForTheProduct();
        $this->assertSame('Buyer@example.com', StripeTransaction::sole()->customer_email);
        $this->assertSame($contact->id, StripeTransaction::sole()->subscriber_id);
        // The entry follows the payment, and so does its credit
        $this->assertSame('buyer@example.com', RevenueEvent::sole()->customer_email);
        $this->assertSame($contact->id, RevenueEvent::sole()->subscriber_id);
        $this->assertSame($message->id, RevenueEvent::sole()->attributed_message_id);
    }

    public function test_checkout_session_then_charge_is_one_payment(): void
    {
        $this->send('checkout.session.completed', $this->checkout())->assertOk();
        $this->assertNull(StripeTransaction::sole()->paid_at);

        $paidAt = now()->subMinute();
        $this->send('charge.succeeded', $this->charge(['created' => $paidAt->getTimestamp()]))->assertOk();

        $this->assertOnePaymentForTheProduct();
        $this->assertEquals($paidAt, StripeTransaction::sole()->paid_at);
    }

    public function test_repeated_session_and_charge_change_nothing(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));

        foreach (range(1, 2) as $delivery) {
            $this->send('charge.succeeded', $this->charge())->assertOk();
            $this->send('checkout.session.completed', $this->checkout())->assertOk();
        }

        $this->assertOnePaymentForTheProduct();
    }

    public function test_two_payments_of_one_invoice_stay_two(): void
    {
        $this->stripeAnswers(fn () => $this->invoicePayment(['id' => 'in_1', 'billing_reason' => 'manual']));

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->send('charge.succeeded', $this->charge(['id' => 'ch_2', 'payment_intent' => 'pi_2', 'amount_captured' => 700]))->assertOk();

        $this->assertSame(['ch_1' => 5000, 'ch_2' => 700], StripeTransaction::pluck('amount', 'stripe_charge_id')->all());
        $this->assertSame(5700, (int) RevenueEvent::sum('amount'));
    }

    public function test_two_events_of_one_charge_at_once_give_one_row(): void
    {
        // The other delivery stores its row after this one found none: the buyer is looked up in between
        $stored = false;
        DB::listen(function (QueryExecuted $query) use (&$stored) {
            if (!$stored && str_contains($query->sql, 'subscribers')) {
                $stored = true;
                DB::table('stripe_transactions')->insert([
                    'user_id' => $this->owner->id,
                    'stripe_connection_id' => $this->connection->id,
                    'stripe_charge_id' => 'ch_1',
                    'amount' => 5000,
                    'status' => 'completed',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $this->send('charge.succeeded', $this->charge(['payment_intent' => null]))->assertOk();

        $this->assertTrue($stored);
        $this->assertSame(1, StripeTransaction::count());
        $this->assertSame(1, RevenueEvent::count());
    }

    /** An answer may take longer than the lock of the connection lasts. */
    #[DataProvider('slowQuestions')]
    public function test_session_stored_while_stripe_was_answering_is_the_same_payment(string $slow, bool $subscription): void
    {
        $session = $subscription ? $this->subscriptionSession() : $this->checkout();
        $this->stripeAnswers(function (string $method, string $url) use ($slow, $subscription, $session) {
            if (str_contains($url, $slow)) {
                app(StripePayments::class)->recordCheckoutSession($this->connection, Session::constructFrom($session));
            }

            return match (true) {
                str_contains($url, '/customers/') => $this->stripeObject(['id' => 'cus_1', 'object' => 'customer', 'email' => 'jan@example.com']),
                $subscription => $this->invoicePayment($this->invoice()),
                default => $this->stripeList([]),
            };
        });

        $this->send('charge.succeeded', $this->charge([
            'billing_details' => ['email' => null, 'name' => null],
            'customer' => 'cus_1',
        ]))->assertOk();

        $this->assertSame('cs_1', StripeTransaction::sole()->stripe_session_id);
        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame('anna@example.com', StripeTransaction::sole()->customer_email);
        $this->assertNotNull(StripeTransaction::sole()->paid_at);
        $this->assertSame(1, RevenueEvent::count());
    }

    public static function slowQuestions(): array
    {
        return [
            'invoice of a payment' => ['/invoice_payments', false],
            'customer of a payment' => ['/customers/', false],
            'invoice of a subscription' => ['/invoice_payments', true],
            'customer of a subscription' => ['/customers/', true],
        ];
    }

    public function test_charge_stored_while_its_session_is_being_stored_is_the_same_payment(): void
    {
        $stored = false;
        Event::listen(function (TransactionBeginning $event) use (&$stored) {
            if (!$stored) {
                $stored = true;
                DB::table('stripe_transactions')->insert([
                    'user_id' => $this->owner->id,
                    'stripe_connection_id' => $this->connection->id,
                    'stripe_charge_id' => 'ch_1',
                    'stripe_payment_intent_id' => 'pi_1',
                    'amount' => 5000,
                    'status' => 'completed',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $transaction = app(StripePayments::class)->recordCheckoutSession($this->connection, Session::constructFrom($this->checkout()));

        $this->assertTrue($stored);
        $this->assertTrue($transaction->firstSeenSession);
        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame('cs_1', StripeTransaction::sole()->stripe_session_id);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_questions_to_stripe_end_before_the_lock_does(): void
    {
        app(StripeConnections::class)->client($this->connection);

        $this->assertSame(5, CurlClient::instance()->getConnectTimeout());
        $this->assertSame(10, CurlClient::instance()->getTimeout());
        $this->assertSame(0, Stripe::getMaxNetworkRetries());
    }

    public function test_delayed_payment_is_booked_when_the_money_arrives(): void
    {
        $this->send('checkout.session.completed', $this->checkout(['payment_status' => 'unpaid']))->assertOk();
        $this->assertSame(0, StripeTransaction::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NOT_PAID);
        $this->assertNoActions();

        $this->send('checkout.session.async_payment_succeeded', $this->checkout())->assertOk();

        $this->assertSame(1, StripeTransaction::count());
        $this->assertSame(1, RevenueEvent::count());
        $this->assertPurchaseActionsRanOnce();
    }

    // --- The product ---

    public function test_charge_of_a_netsendo_link_names_the_product_by_itself(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));

        $this->send('charge.succeeded', $this->charge([
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
        ]))->assertOk();

        $this->assertSame($this->product->id, StripeTransaction::sole()->stripe_product_id);
        $this->assertSame($this->seller->id, StripeTransaction::sole()->user_id);
        $this->assertSame('Course', RevenueEvent::sole()->product_name);
        $this->assertNoActions();
    }

    public function test_product_of_another_connection_in_the_metadata_is_ignored(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $foreign = $this->product($this->stripeConnection(), $this->seller);

        // A session naming it is no sale of ours; the money still arrives with its charge
        $metadata = ['metadata' => ['netsendo_product_id' => (string) $foreign->id]];
        $this->send('checkout.session.completed', $this->checkout($metadata))->assertOk();
        $this->assertSame(0, StripeTransaction::count());
        $this->send('charge.succeeded', $this->charge($metadata))->assertOk();

        $this->assertNull(StripeTransaction::sole()->stripe_product_id);
        $this->assertSame($this->owner->id, StripeTransaction::sole()->user_id);
        $this->assertSame(1, RevenueEvent::count());
        $this->assertNoActions();
    }

    public function test_invoice_names_the_product_by_the_subscription_or_by_the_product_at_stripe(): void
    {
        $other = $this->product($this->connection, $this->owner, ['stripe_product_id' => 'prod_9', 'name' => 'Other']);
        $this->stripeAnswers(fn (string $method, string $url, array $params) => $this->invoicePayment(
            $params['payment']['payment_intent'] === 'pi_1'
                ? $this->invoice(['parent' => ['subscription_details' => [
                    'subscription' => 'sub_1',
                    'metadata' => ['netsendo_product_id' => (string) $this->product->id],
                ]]])
                : $this->invoice(['id' => 'in_2'])
        ));

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->send('charge.succeeded', $this->charge(['id' => 'ch_2', 'payment_intent' => 'pi_2']))->assertOk();

        $this->assertSame($this->product->id, $this->stored('ch_1')->stripe_product_id);
        $this->assertSame($other->id, $this->stored('ch_2')->stripe_product_id);
        $this->assertSame('1 × Membership', $this->stored('ch_2')->description);
    }

    // --- A product made in Stripe, sold through Stripe's own link ---

    public function test_sale_through_a_stripe_link_is_a_sale_of_the_product_it_names(): void
    {
        $this->product->update(['stripe_product_id' => 'prod_1']);
        $this->lineItemsName('prod_1');

        $this->send('checkout.session.completed', $this->checkout(['metadata' => []]))->assertOk();
        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->assertOnePaymentForTheProduct();
        $this->assertSame(['/v1/checkout/sessions/cs_1/line_items'], $this->pathsAsked());
    }

    public function test_charge_that_came_first_gets_the_product_with_its_session(): void
    {
        $this->product->update(['stripe_product_id' => 'prod_1']);
        $this->lineItemsName('prod_1');

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->assertNull(StripeTransaction::sole()->stripe_product_id);
        $this->assertNoActions();

        $this->send('checkout.session.completed', $this->checkout(['metadata' => []]))->assertOk();

        $this->assertOnePaymentForTheProduct();
    }

    public function test_session_of_a_product_netsendo_does_not_have_is_no_sale_of_a_product(): void
    {
        $this->product->update(['stripe_product_id' => 'prod_1']);
        $this->lineItemsName('prod_unknown');

        $this->send('checkout.session.completed', $this->checkout(['metadata' => []]))->assertOk();
        $this->assertSame(0, StripeTransaction::count());
        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->assertNull(StripeTransaction::sole()->stripe_product_id);
        $this->assertSame(1, RevenueEvent::count());
        $this->assertNoActions();
    }

    public function test_product_of_another_connection_is_not_taken_for_a_stripe_link(): void
    {
        $this->product($this->stripeConnection(), $this->seller, ['stripe_product_id' => 'prod_1']);
        $this->lineItemsName('prod_1');

        $this->send('checkout.session.completed', $this->checkout(['metadata' => []]))->assertOk();

        $this->assertSame(0, StripeTransaction::count());
        $this->assertNoActions();
    }

    public function test_line_items_that_came_with_the_session_are_not_asked_for_again(): void
    {
        $this->product->update(['stripe_product_id' => 'prod_1']);
        $session = Session::constructFrom($this->checkout(['metadata' => [], 'line_items' => $this->lineItems('prod_1')]));

        $transaction = app(StripePayments::class)->recordCheckoutSession($this->connection, $session, fromList: true);

        $this->assertSame($this->product->id, $transaction->stripe_product_id);
        $this->assertSame([], $this->stripeRequests);
    }

    public function test_connection_without_products_does_not_ask_about_line_items(): void
    {
        $this->product->forceDelete();

        $this->send('checkout.session.completed', $this->checkout(['metadata' => []]))->assertOk();

        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame([], $this->stripeRequests);
    }

    public function test_line_items_stripe_does_not_have_leave_the_session_without_product(): void
    {
        $this->product->update(['stripe_product_id' => 'prod_1']);
        $this->stripeAnswers(fn () => $this->stripeError(404));

        $this->send('checkout.session.completed', $this->checkout(['metadata' => []]))->assertOk();

        $this->assertSame(0, StripeTransaction::count());
        $this->assertNoActions();
    }

    // --- Subscriptions ---

    #[DataProvider('bothOrders')]
    public function test_first_subscription_payment_and_its_session_are_one_payment(bool $sessionFirst): void
    {
        $this->stripeAnswers(fn () => $this->invoicePayment($this->invoice()));
        $deliveries = [
            fn () => $this->send('checkout.session.completed', $this->subscriptionSession())->assertOk(),
            fn () => $this->send('charge.succeeded', $this->charge(['payment_intent' => 'pi_9']))->assertOk(),
        ];

        foreach ($sessionFirst ? $deliveries : array_reverse($deliveries) as $deliver) {
            $deliver();
        }

        $transaction = StripeTransaction::sole();
        $this->assertSame('cs_1', $transaction->stripe_session_id);
        $this->assertSame('ch_1', $transaction->stripe_charge_id);
        $this->assertSame('pi_9', $transaction->stripe_payment_intent_id);
        $this->assertSame('in_1', $transaction->stripe_invoice_id);
        $this->assertSame('sub_1', $transaction->stripe_subscription_id);
        $this->assertSame($this->product->id, $transaction->stripe_product_id);
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST, $transaction->payment_kind);
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_FIRST, RevenueEvent::sole()->payment_kind);
        $this->assertSame($this->seller->id, RevenueEvent::sole()->user_id);
        $this->assertPurchaseActionsRanOnce();
    }

    public static function bothOrders(): array
    {
        return ['session first' => [true], 'charge first' => [false]];
    }

    public function test_renewal_is_a_sale_of_its_own_credited_like_the_first_payment(): void
    {
        $contact = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);
        $message = $this->clicked($contact);
        $this->send('checkout.session.completed', $this->subscriptionSession())->assertOk();
        $this->assertSame($message->id, RevenueEvent::sole()->attributed_message_id);

        $this->travel(30)->days();
        $this->clicked($contact); // led to nothing new: the subscription was sold before
        $this->stripeAnswers(fn () => $this->invoicePayment($this->invoice([
            'id' => 'in_2',
            'billing_reason' => 'subscription_cycle',
        ])));
        $this->send('charge.succeeded', $this->charge(['id' => 'ch_2', 'payment_intent' => 'pi_2']))->assertOk();

        $renewal = $this->stored('ch_2');
        $this->assertSame(2, StripeTransaction::count());
        $this->assertSame($this->product->id, $renewal->stripe_product_id);
        $this->assertSame($this->seller->id, $renewal->user_id);
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL, $renewal->payment_kind);

        $sale = RevenueEvent::where('source_id', (string) $renewal->id)->sole();
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL, $sale->payment_kind);
        $this->assertSame($message->id, $sale->attributed_message_id);
        $this->assertSame(RevenueEvent::ATTRIBUTION_LAST_CLICK, $sale->attribution_type);
        $this->assertPurchaseActionsRanOnce();
    }

    // --- Refunds ---

    public function test_refund_of_a_payment_netsendo_never_saw_books_the_sale_and_the_refund(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $paidAt = now()->subDays(40);

        $this->send('charge.refunded', $this->charge([
            'amount' => 10000,
            'amount_captured' => 10000,
            'amount_refunded' => 4000,
            'created' => $paidAt->getTimestamp(),
        ]))->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertTrue($transaction->from_history);
        $this->assertSame(4000, $transaction->amount_refunded);
        $this->assertSame('completed', $transaction->status);

        [$sale, $refund] = RevenueEvent::orderBy('id')->get()->all();
        $this->assertSame(10000, $sale->amount);
        $this->assertEquals($paidAt, $sale->occurred_at);
        $this->assertTrue($sale->from_history);
        $this->assertSame(-4000, $refund->amount);
        $this->assertSame($sale->id, $refund->refund_of_id);
        $this->assertEquals(now(), $refund->occurred_at);
        $this->assertNoActions();
    }

    public function test_refund_before_the_session_moves_with_the_sale(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));

        $this->send('charge.refunded', $this->charge(['amount_refunded' => 5000, 'refunded' => true]))->assertOk();
        $this->send('charge.succeeded', $this->charge())->assertOk(); // the older event comes late
        $this->send('checkout.session.completed', $this->checkout())->assertOk();

        $transaction = StripeTransaction::sole();
        $this->assertSame('refunded', $transaction->status);
        $this->assertSame(5000, $transaction->amount_refunded);
        $this->assertSame([5000, -5000], RevenueEvent::orderBy('id')->pluck('amount')->all());
        $this->assertSame([$this->seller->id], RevenueEvent::distinct()->pluck('user_id')->all());
        $this->assertSame(['Course'], RevenueEvent::distinct()->pluck('product_name')->all());
    }

    public function test_refund_of_a_payment_without_a_product_is_not_announced(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->send('charge.refunded', $this->charge(['amount_refunded' => 5000, 'refunded' => true]))->assertOk();

        $this->assertSame(0, (int) RevenueEvent::sum('amount'));
        $this->assertNoActions();
    }

    // --- Questions to Stripe ---

    public function test_invoice_lookup_that_may_pass_makes_stripe_send_again(): void
    {
        $this->stripeAnswers(fn () => throw new ApiConnectionException('No connection'));

        $this->send('charge.succeeded', $this->charge())->assertStatus(500);

        $this->assertJournal(StripeEvent::STATE_ERROR, 'ApiConnectionException');
        $this->assertSame(0, StripeTransaction::count());
    }

    public function test_invoice_lookup_refused_books_a_one_time_payment(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(404));

        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->assertSame(RevenueEvent::PAYMENT_ONE_TIME, StripeTransaction::sole()->payment_kind);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_payment_waits_for_a_key_that_may_read_its_invoice(): void
    {
        $event = $this->event('evt_1', 'charge.succeeded', $this->charge());
        $this->stripeAnswers(fn () => $this->stripeError(403));

        $this->deliver($event, $this->connection)->assertStatus(500);

        $this->assertJournal(StripeEvent::STATE_ERROR, 'PermissionException');
        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame(0, RevenueEvent::count());

        $this->stripeAnswers(fn () => $this->stripeList([]));
        $this->deliver($event, $this->connection)->assertOk();
        $this->deliver($event, $this->connection)->assertOk();

        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
        $this->assertSame(1, StripeTransaction::count());
        $this->assertSame(1, RevenueEvent::count());
    }

    #[DataProvider('bothOrders')]
    public function test_first_subscription_payment_is_never_two_sales_without_the_permission(bool $sessionFirst): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(403));
        $charge = $this->event('evt_charge', 'charge.succeeded', $this->charge(['payment_intent' => 'pi_9']));
        $deliveries = [
            fn () => $this->send('checkout.session.completed', $this->subscriptionSession())->assertOk(),
            fn () => $this->deliver($charge, $this->connection)->assertStatus(500),
        ];

        foreach ($sessionFirst ? $deliveries : array_reverse($deliveries) as $deliver) {
            $deliver();
        }
        $this->assertSame(1, RevenueEvent::count());

        $this->stripeAnswers(fn () => $this->invoicePayment($this->invoice()));
        $this->deliver($charge, $this->connection)->assertOk();

        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame('cs_1', StripeTransaction::sole()->stripe_session_id);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_unknown_customer_leaves_the_payment_without_an_address(): void
    {
        $this->customerAnswers(fn () => $this->stripeError(404));

        $this->send('charge.succeeded', $this->chargeOfACustomer())->assertOk();

        $this->assertNull(StripeTransaction::sole()->customer_email);
        $this->assertSame(1, RevenueEvent::count());
    }

    /** Without the address the payment would never be recognised as the money of a shop order. */
    public function test_payment_waits_for_a_key_that_may_read_its_customer(): void
    {
        $event = $this->event('evt_1', 'charge.succeeded', $this->chargeOfACustomer());
        $this->customerAnswers(fn () => $this->stripeError(403));

        $this->deliver($event, $this->connection)->assertStatus(500);

        $this->assertJournal(StripeEvent::STATE_ERROR, 'PermissionException');
        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame(0, RevenueEvent::count());

        $this->customerAnswers(fn () => $this->stripeObject(['id' => 'cus_1', 'object' => 'customer', 'email' => 'jan@example.com']));
        $this->deliver($event, $this->connection)->assertOk();
        $this->deliver($event, $this->connection)->assertOk();

        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
        $this->assertSame('jan@example.com', StripeTransaction::sole()->customer_email);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_older_shape_of_an_invoice_is_read_too(): void
    {
        $facts = InvoiceFacts::from(Invoice::constructFrom([
            'id' => 'in_1',
            'billing_reason' => 'subscription_update',
            'subscription' => 'sub_1',
            'subscription_details' => ['metadata' => ['netsendo_product_id' => '7']],
            'lines' => ['object' => 'list', 'data' => [['id' => 'il_1', 'price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
        ]));

        $this->assertSame('sub_1', $facts->subscriptionId);
        $this->assertSame('prod_1', $facts->productRef);
        $this->assertSame(['netsendo_product_id' => '7'], $facts->metadata);
        $this->assertNull($facts->description);
        $this->assertSame(RevenueEvent::PAYMENT_SUBSCRIPTION_RENEWAL, $facts->paymentKind());
    }

    // --- Two connections ---

    public function test_charge_already_stored_for_another_connection_is_left_alone(): void
    {
        $other = $this->stripeConnection();
        $this->send('charge.succeeded', $this->charge(['payment_intent' => null]), $other)->assertOk();
        $before = StripeTransaction::sole()->getAttributes();

        $this->send('charge.refunded', $this->charge(['payment_intent' => null, 'amount_refunded' => 100]))->assertOk();

        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OTHER_CONNECTION);
        $this->assertSame($before, StripeTransaction::sole()->getAttributes());
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_payment_another_connection_knows_from_its_session_is_left_alone(): void
    {
        $other = $this->stripeConnection();
        $product = $this->product($other, $this->seller);
        $this->send('checkout.session.completed', $this->checkout([
            'metadata' => ['netsendo_product_id' => (string) $product->id],
        ]), $other)->assertOk();

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OTHER_CONNECTION);

        $this->send('charge.succeeded', $this->charge(), $other)->assertOk();
        $this->assertSame('ch_1', StripeTransaction::sole()->stripe_charge_id);
        $this->assertSame(1, RevenueEvent::count());
    }

    // --- Who else reads the transactions ---

    public function test_lists_of_product_payments_show_only_product_payments(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $this->product->update(['user_id' => $this->owner->id]);
        $this->send('checkout.session.completed', $this->checkout())->assertOk();
        $this->send('charge.succeeded', $this->charge(['id' => 'ch_2', 'payment_intent' => 'pi_2']))->assertOk();
        $this->assertSame(2, StripeTransaction::where('user_id', $this->owner->id)->count());

        $this->actingAs($this->owner)
            ->getJson(route('settings.stripe-products.all-transactions'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('transactions.0.stripe_session_id', 'cs_1');
    }

    public function test_auditor_counts_payments_by_the_day_they_were_paid(): void
    {
        $payment = ['user_id' => $this->owner->id, 'currency' => 'PLN', 'status' => 'completed'];
        StripeTransaction::create($payment + ['amount' => 90000, 'paid_at' => now()->subDays(200), 'from_history' => true]);
        StripeTransaction::create($payment + ['amount' => 1000, 'paid_at' => now()->subDays(89)]);
        StripeTransaction::create($payment + ['amount' => 200]); // known from its checkout only

        $metrics = Closure::bind(
            fn (User $user) => $this->calculateRevenueMetrics($user),
            app(CampaignAuditorService::class),
            CampaignAuditorService::class
        )($this->owner);

        $this->assertEquals(12, $metrics['total_revenue']);
        $this->assertSame(2, $metrics['total_transactions']);
    }

    // --- Helpers ---

    public function test_sale_known_from_its_checkout_is_dated_at_the_payment(): void
    {
        $paidAt = now()->startOfMonth()->subMinutes(2);
        $this->travelTo(now()->startOfMonth()->addMinutes(2));
        $this->send('checkout.session.completed', $this->checkout())->assertOk();
        $this->assertEquals(now(), RevenueEvent::sole()->occurred_at);

        $this->send('charge.succeeded', $this->charge(['created' => $paidAt->getTimestamp()]))->assertOk();
        $this->assertEquals($paidAt, RevenueEvent::sole()->occurred_at);

        // A later event finds the time known, and the refund has its own
        $this->travel(5)->days();
        $this->send('charge.refunded', $this->charge([
            'created' => $paidAt->getTimestamp(), 'amount_refunded' => 5000, 'refunded' => true,
        ]))->assertOk();
        $this->assertEquals($paidAt, RevenueEvent::query()->sales()->sole()->occurred_at);
        $this->assertEquals(now(), RevenueEvent::query()->refunds()->sole()->occurred_at);
    }

    public function test_refund_that_comes_without_its_list_keeps_the_known_refund(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
        $this->send('charge.refunded', $this->charge([
            'amount_refunded' => 1000, 'refunds' => ['object' => 'list', 'data' => [['id' => 're_1', 'object' => 'refund']]],
        ]))->assertOk();
        $this->send('charge.refunded', $this->charge(['amount_refunded' => 2000]))->assertOk();

        $this->assertSame([2000, 're_1'], [StripeTransaction::sole()->amount_refunded, StripeTransaction::sole()->metadata['refund_id']]);
    }

    private function send(string $type, array $object, ?StripeConnection $to = null): \Illuminate\Testing\TestResponse
    {
        return $this->deliver($this->event('evt_' . ++$this->events, $type, $object), $to ?? $this->connection);
    }

    private function charge(array $values = []): array
    {
        return array_replace([
            'id' => 'ch_1',
            'object' => 'charge',
            'amount' => 5000,
            'amount_captured' => 5000,
            'amount_refunded' => 0,
            'billing_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'captured' => true,
            'created' => now()->getTimestamp(),
            'currency' => 'pln',
            'customer' => null,
            'description' => null,
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => 'pi_1',
            'receipt_email' => null,
            'refunded' => false,
            'status' => 'succeeded',
        ], $values);
    }

    private function chargeOfACustomer(): array
    {
        return $this->charge(['billing_details' => ['email' => null, 'name' => null], 'customer' => 'cus_1']);
    }

    private function customerAnswers(Closure $answer): void
    {
        $this->stripeAnswers(fn (string $method, string $url) => str_contains($url, '/customers/')
            ? $answer()
            : $this->stripeList([]));
    }

    private function checkout(array $values = []): array
    {
        return array_replace([
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 5000,
            'currency' => 'pln',
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'livemode' => false,
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
            'mode' => 'payment',
            'payment_intent' => 'pi_1',
            'payment_status' => 'paid',
        ], $values);
    }

    /** The first payment of a subscription: the session names the invoice, not the payment. */
    private function subscriptionSession(): array
    {
        return $this->checkout([
            'mode' => 'subscription',
            'payment_intent' => null,
            'invoice' => 'in_1',
            'subscription' => 'sub_1',
        ]);
    }

    private function invoice(array $values = []): array
    {
        return array_replace([
            'id' => 'in_1',
            'object' => 'invoice',
            'billing_reason' => 'subscription_create',
            'lines' => ['object' => 'list', 'data' => [[
                'id' => 'il_1',
                'description' => '1 × Membership',
                'pricing' => ['price_details' => ['price' => 'price_9', 'product' => 'prod_9']],
            ]]],
            'parent' => ['subscription_details' => ['subscription' => 'sub_1', 'metadata' => []]],
        ], $values);
    }

    private function invoicePayment(array $invoice): array
    {
        return $this->stripeList([['id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => $invoice + ['object' => 'invoice']]]);
    }

    private function stripeObject(array $object): array
    {
        return [json_encode($object), 200, []];
    }

    private function product(StripeConnection $connection, User $seller, array $values = []): StripeProduct
    {
        return StripeProduct::create($values + [
            'user_id' => $seller->id,
            'stripe_connection_id' => $connection->id,
            'name' => 'Course',
            'price' => 5000,
            'currency' => 'PLN',
            'sales_funnel_id' => SalesFunnel::create(['user_id' => $seller->id, 'name' => 'Course funnel'])->id,
        ]);
    }

    private function clicked(Subscriber $contact): Message
    {
        $message = Message::factory()->create(['user_id' => $this->owner->id]);
        EmailClick::create([
            'message_id' => $message->id,
            'subscriber_id' => $contact->id,
            'url' => 'https://example.com/offer',
            'clicked_at' => now()->subDay(),
        ]);

        return $message;
    }

    private function stored(string $chargeId): StripeTransaction
    {
        return StripeTransaction::where('stripe_charge_id', $chargeId)->sole();
    }

    private function assertJournal(string $state, ?string $reason = null): void
    {
        $entry = StripeEvent::orderByDesc('id')->first();

        $this->assertSame([$state, $reason], [$entry->state, $entry->reason]);
    }

    private function assertOnePaymentForTheProduct(): void
    {
        $transaction = StripeTransaction::sole();
        $this->assertSame('cs_1', $transaction->stripe_session_id);
        $this->assertSame('ch_1', $transaction->stripe_charge_id);
        $this->assertSame($this->product->id, $transaction->stripe_product_id);
        $this->assertSame($this->seller->id, $transaction->user_id);

        $sale = RevenueEvent::sole();
        $this->assertSame($this->seller->id, $sale->user_id);
        $this->assertSame('Course', $sale->product_name);
        $this->assertSame(5000, $sale->amount);
        $this->assertPurchaseActionsRanOnce();
    }

    /** Stripe answers the question about the lines of a session: one line, of this product. */
    private function lineItemsName(string $stripeProductId): void
    {
        $this->stripeAnswers(fn (string $method, string $url) => str_ends_with(parse_url($url, PHP_URL_PATH), '/line_items')
            ? [json_encode($this->lineItems($stripeProductId)), 200, []]
            : $this->stripeList([]));
    }

    private function lineItems(string $stripeProductId): array
    {
        return ['object' => 'list', 'has_more' => false, 'data' => [[
            'id' => 'li_1',
            'object' => 'item',
            'quantity' => 1,
            'price' => ['id' => 'price_1', 'object' => 'price', 'product' => $stripeProductId],
        ]]];
    }

    /** @return list<string> the paths Stripe was asked for, in order */
    private function pathsAsked(): array
    {
        return array_map(fn (array $request) => parse_url($request['url'], PHP_URL_PATH), $this->stripeRequests);
    }

    private function assertPurchaseActionsRanOnce(): void
    {
        Queue::assertPushedTimes(DispatchWebhookJob::class, 1);
        $this->funnels->shouldHaveReceived('processPurchase')->once();
        $this->affiliates->shouldHaveReceived('processStripeCheckoutSession')->once();
    }

    private function assertNoActions(): void
    {
        Queue::assertNothingPushed();
        $this->funnels->shouldNotHaveReceived('processPurchase');
        $this->affiliates->shouldNotHaveReceived('processStripeCheckoutSession');
        $this->affiliates->shouldNotHaveReceived('recordRefund');
    }
}
