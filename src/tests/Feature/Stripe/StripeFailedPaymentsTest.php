<?php

namespace Tests\Feature\Stripe;

use App\Jobs\DispatchWebhookJob;
use App\Models\SalesFunnel;
use App\Models\SalesReactionItem;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeProduct;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\AffiliateConversionService;
use App\Services\SalesFunnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * Payments that failed or were given up wait as items to react to, and close
 * themselves when the money arrives.
 */
class StripeFailedPaymentsTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    /** A real Checkout Session id is this long. */
    private const SESSION = 'cs_live_a1ktpYCEmXiK8Lm2nQpRsTuVwXyZ0123456789abcdefghijklmnopqrstuvw';

    private User $owner;

    private User $seller;

    private StripeConnection $connection;

    private StripeProduct $product;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        $this->owner = User::factory()->create();
        $this->seller = User::factory()->create(['admin_user_id' => $this->owner->id]);
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
        $this->product = StripeProduct::create([
            'user_id' => $this->seller->id,
            'stripe_connection_id' => $this->connection->id,
            'name' => 'Course',
            'price' => 5000,
            'currency' => 'PLN',
            'sales_funnel_id' => SalesFunnel::create(['user_id' => $this->seller->id, 'name' => 'Funnel'])->id,
        ]);

        Queue::fake([DispatchWebhookJob::class]);
        $this->spy(AffiliateConversionService::class);
        $this->spy(SalesFunnelService::class);
    }

    public function test_failed_payment_opens_an_item_with_the_person_and_the_amount(): void
    {
        $this->noInvoices();
        $person = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => 'anna@example.com']);

        $this->send('payment_intent.payment_failed', $this->intent())->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::KIND_PAYMENT_FAILED, $item->kind);
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertSame('stripe:pi_1:failed', $item->external_key);
        $this->assertSame('stripe', $item->source);
        $this->assertSame($this->owner->id, $item->user_id);
        $this->assertSame($this->connection->id, $item->stripe_connection_id);
        $this->assertSame($person->id, $item->subscriber_id);
        $this->assertSame('anna@example.com', $item->customer_email);
        $this->assertSame('Anna Nowak', $item->customer_name);
        $this->assertSame(5000, $item->amount);
        $this->assertSame('PLN', $item->currency);
        $this->assertSame('https://dashboard.stripe.com/test/payments/pi_1', $item->provider_url);
        $this->assertEquals(now(), $item->occurred_at);
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    public function test_item_of_a_product_belongs_to_its_seller(): void
    {
        $this->noInvoices();

        $this->send('payment_intent.payment_failed', $this->intent([
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
        ]))->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame($this->seller->id, $item->user_id);
        $this->assertSame('Course', $item->product_name);
    }

    public function test_address_of_a_failed_payment_falls_back_to_the_receipt_and_the_customer(): void
    {
        $this->stripeAnswers(fn (string $method, string $url) => str_contains($url, '/customers/')
            ? [json_encode(['id' => 'cus_1', 'object' => 'customer', 'email' => 'jan@example.com', 'name' => 'Jan']), 200, []]
            : $this->stripeList([]));
        $nobody = ['last_payment_error' => null, 'customer' => 'cus_1'];

        $this->send('payment_intent.payment_failed', $this->intent($nobody))->assertOk();
        $this->send('payment_intent.payment_failed', $this->intent(
            ['id' => 'pi_2', 'receipt_email' => 'receipt@example.com'] + $nobody
        ))->assertOk();

        $this->assertSame(
            ['stripe:pi_1:failed' => 'jan@example.com', 'stripe:pi_2:failed' => 'receipt@example.com'],
            SalesReactionItem::orderBy('id')->pluck('customer_email', 'external_key')->all()
        );
        $this->assertSame('Jan', SalesReactionItem::orderBy('id')->first()->customer_name);
    }

    public function test_failed_payment_without_any_address_is_skipped(): void
    {
        $this->noInvoices();

        $this->send('payment_intent.payment_failed', $this->intent(['last_payment_error' => null]))->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NO_BUYER_ADDRESS);
    }

    public function test_stripe_not_answering_keeps_the_failed_payment_for_later(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(500));

        $this->send('payment_intent.payment_failed', $this->intent())->assertStatus(500);

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertSame(StripeEvent::STATE_ERROR, StripeEvent::sole()->state);
    }

    public function test_failed_invoice_payment_is_one_item_not_two(): void
    {
        $this->invoiceOfEveryPayment();

        $this->send('payment_intent.payment_failed', $this->intent())->assertOk();
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_HANDLED_BY_INVOICE);
        $this->send('invoice.payment_failed', $this->invoice(['next_payment_attempt' => now()->addDays(3)->getTimestamp()]))
            ->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::KIND_RENEWAL_FAILED, $item->kind);
        $this->assertSame('stripe:in_1:failed', $item->external_key);
        $this->assertSame('anna@example.com', $item->customer_email);
        $this->assertSame(5000, $item->amount);
        $this->assertEquals(now()->addDays(3), $item->due_at);
        $this->assertSame('https://dashboard.stripe.com/test/invoices/in_1', $item->provider_url);
    }

    public function test_failed_invoice_outside_a_subscription_is_a_failed_payment(): void
    {
        $this->send('invoice.payment_failed', $this->invoice(['parent' => null]))->assertOk();

        $this->assertSame(SalesReactionItem::KIND_PAYMENT_FAILED, SalesReactionItem::sole()->kind);
    }

    public function test_item_closes_when_the_invoice_is_paid(): void
    {
        $this->send('invoice.payment_failed', $this->invoice())->assertOk();
        $this->send('invoice.paid', $this->invoice(['amount_remaining' => 0]))->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, $item->state);
        $this->assertSame('paid', $item->resolution);
        $this->assertJournal(StripeEvent::STATE_ACCEPTED);
    }

    public function test_item_closes_when_the_same_payment_succeeds(): void
    {
        $this->noInvoices();

        $this->send('payment_intent.payment_failed', $this->intent())->assertOk();
        $this->send('charge.succeeded', $this->charge())->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, $item->state);
        $this->assertSame('paid', $item->resolution);
    }

    public function test_item_closes_when_the_checkout_of_the_payment_arrives_before_its_charge(): void
    {
        $this->noInvoices();

        $this->send('payment_intent.payment_failed', $this->intent())->assertOk();
        $this->send('checkout.session.completed', $this->checkout([
            'payment_intent' => 'pi_1', 'payment_status' => 'paid', 'status' => 'complete',
        ]))->assertOk();

        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);
    }

    public function test_failure_that_arrives_after_the_payment_succeeded_opens_nothing(): void
    {
        $this->noInvoices();
        $failed = $this->event('evt_late', 'payment_intent.payment_failed', $this->intent(), now()->subMinute()->getTimestamp());

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->deliver($failed, $this->connection)->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OUT_OF_DATE);
    }

    public function test_invoice_failure_that_arrives_after_the_invoice_was_paid_opens_nothing(): void
    {
        $this->invoiceOfEveryPayment();
        $failed = $this->event('evt_late', 'invoice.payment_failed', $this->invoice(), now()->subMinute()->getTimestamp());

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->deliver($failed, $this->connection)->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OUT_OF_DATE);
    }

    public function test_expired_checkout_with_an_address_opens_an_item(): void
    {
        $this->send('checkout.session.expired', $this->checkout())->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::KIND_CHECKOUT_EXPIRED, $item->kind);
        $this->assertSame('stripe:' . self::SESSION . ':expired', $item->external_key);
        $this->assertSame('anna@example.com', $item->customer_email);
        $this->assertSame('Anna Nowak', $item->customer_name);
        $this->assertSame('Course', $item->product_name);
        $this->assertSame($this->seller->id, $item->user_id);
        $this->assertSame(5000, $item->amount);
        $this->assertNull($item->provider_url);
    }

    public function test_product_of_another_connection_is_not_named(): void
    {
        $other = $this->stripeConnection(['user_id' => User::factory()->create()->id]);

        $this->send('checkout.session.expired', $this->checkout(), $other)->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame($other->user_id, $item->user_id);
        $this->assertNull($item->product_name);
    }

    public function test_expired_checkout_without_an_address_is_skipped(): void
    {
        $this->send('checkout.session.expired', $this->checkout(['customer_details' => null]))->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_NO_BUYER_ADDRESS);
    }

    public function test_expired_checkout_closes_when_the_buyer_pays_later(): void
    {
        $this->send('checkout.session.expired', $this->checkout())->assertOk();
        $this->send('checkout.session.completed', $this->checkout([
            'id' => 'cs_2', 'payment_status' => 'paid', 'status' => 'complete',
        ]))->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, $item->state);
        $this->assertSame('paid', $item->resolution);
    }

    public function test_checkout_that_expires_after_the_buyer_paid_in_another_one_opens_nothing(): void
    {
        $this->send('checkout.session.completed', $this->checkout([
            'id' => 'cs_2', 'payment_status' => 'paid', 'status' => 'complete',
        ]))->assertOk();
        $this->send('checkout.session.expired', $this->checkout(['created' => now()->subHours(2)->getTimestamp()]))
            ->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OUT_OF_DATE);
    }

    public function test_delayed_payment_that_failed_opens_an_item(): void
    {
        $this->send('checkout.session.async_payment_failed', $this->checkout([
            'status' => 'complete', 'payment_intent' => 'pi_1',
        ]))->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::KIND_PAYMENT_FAILED, $item->kind);
        $this->assertSame('stripe:pi_1:failed', $item->external_key);
        $this->assertSame('https://dashboard.stripe.com/test/payments/pi_1', $item->provider_url);
    }

    public function test_delayed_payment_without_a_payment_intent_is_known_by_its_session(): void
    {
        $this->send('checkout.session.async_payment_failed', $this->checkout(['status' => 'complete']))->assertOk();

        $this->assertSame('stripe:' . self::SESSION . ':failed', SalesReactionItem::sole()->external_key);
    }

    public function test_old_checkout_seen_now_does_not_close_a_newer_item(): void
    {
        $this->send('checkout.session.expired', $this->checkout())->assertOk();
        $this->send('checkout.session.completed', $this->paidCheckout([
            'created' => now()->subDays(30)->getTimestamp(),
        ]))->assertOk();

        $this->assertSame(SalesReactionItem::STATE_OPEN, SalesReactionItem::sole()->state);
    }

    public function test_old_charge_seen_now_does_not_close_a_newer_item(): void
    {
        $this->noInvoices();

        $this->send('checkout.session.expired', $this->checkout())->assertOk();
        $this->send('charge.succeeded', ['created' => now()->subDays(30)->getTimestamp()] + $this->charge())->assertOk();

        $this->assertSame(SalesReactionItem::STATE_OPEN, SalesReactionItem::sole()->state);
    }

    #[DataProvider('bothOrders')]
    public function test_failed_delayed_payment_reported_twice_is_one_item(bool $sessionFirst): void
    {
        $this->noInvoices();
        $events = [
            ['payment_intent.payment_failed', $this->intent()],
            ['checkout.session.async_payment_failed', $this->checkout(['status' => 'complete', 'payment_intent' => 'pi_1'])],
        ];

        foreach ($sessionFirst ? array_reverse($events) : $events as [$type, $object]) {
            $this->send($type, $object)->assertOk();
        }

        $item = SalesReactionItem::sole();
        $this->assertSame('stripe:pi_1:failed', $item->external_key);
        $this->assertSame(SalesReactionItem::KIND_PAYMENT_FAILED, $item->kind);
        $this->assertSame('Course', $item->product_name);
        $this->assertSame($this->seller->id, $item->user_id);
        $this->assertSame(5000, $item->amount);
    }

    public static function bothOrders(): array
    {
        return ['payment intent first' => [false], 'session first' => [true]];
    }

    public function test_declined_card_and_then_an_expired_checkout_is_one_item(): void
    {
        $this->noInvoices();

        $this->send('payment_intent.payment_failed', $this->intent())->assertOk();
        $this->send('checkout.session.expired', $this->checkout(['payment_intent' => 'pi_1']))->assertOk();

        $this->assertSame('stripe:pi_1:failed', SalesReactionItem::sole()->external_key);
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_ALREADY_AN_ITEM);
    }

    public function test_failed_payment_closes_when_the_buyer_pays_in_a_new_checkout(): void
    {
        $this->noInvoices();

        $this->send('payment_intent.payment_failed', $this->intent())->assertOk();
        $this->send('checkout.session.completed', $this->paidCheckout(['payment_intent' => 'pi_2']))->assertOk();

        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);
        $this->assertSame('paid', SalesReactionItem::sole()->resolution);
    }

    public function test_payment_of_something_else_than_a_netsendo_product_closes_the_expired_checkout(): void
    {
        $this->noInvoices();

        $this->send('checkout.session.expired', $this->checkout())->assertOk();
        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);
    }

    public function test_renewal_of_a_subscription_does_not_close_what_was_given_up(): void
    {
        $amount = ['amount' => 9900, 'amount_captured' => 9900];
        $this->invoiceOfEveryPayment();

        $this->send('checkout.session.expired', $this->checkout(['amount_total' => 9900]))->assertOk();
        $this->send('charge.succeeded', $amount + $this->charge())->assertOk();
        $this->assertSame(SalesReactionItem::STATE_OPEN, SalesReactionItem::sole()->state);

        $this->noInvoices();
        $this->send('charge.succeeded', $amount + ['id' => 'ch_2', 'payment_intent' => 'pi_2'] + $this->charge())->assertOk();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);
    }

    public function test_late_invoice_failure_closes_when_the_checkout_of_the_invoice_arrives(): void
    {
        $this->invoiceOfEveryPayment();

        $this->send('invoice.paid', $this->invoice())->assertOk();
        $this->send('invoice.payment_failed', $this->invoice())->assertOk();
        $this->assertSame(SalesReactionItem::STATE_OPEN, SalesReactionItem::sole()->state);

        // Of another address and amount, so that only the invoice connects the two
        $this->send('checkout.session.completed', $this->paidCheckout([
            'mode' => 'subscription', 'invoice' => 'in_1', 'subscription' => 'sub_1',
            'amount_total' => 4000, 'customer_details' => ['email' => 'jan@example.com', 'name' => 'Jan'],
        ]))->assertOk();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);

        $this->send('charge.succeeded', $this->charge())->assertOk();
        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);
    }

    public function test_late_invoice_failure_closes_when_the_charge_of_the_invoice_arrives(): void
    {
        $this->invoiceOfEveryPayment();

        $this->send('invoice.paid', $this->invoice())->assertOk();
        // Another address and amount: only the invoice ties the two together
        $this->send('invoice.payment_failed', $this->invoice(['customer_email' => 'billing@example.com', 'amount_remaining' => 4000]))
            ->assertOk();
        $this->send('charge.succeeded', $this->charge())->assertOk();

        $this->assertSame(SalesReactionItem::STATE_RESOLVED, SalesReactionItem::sole()->state);
    }

    public function test_delayed_failure_that_arrives_after_the_buyer_paid_in_another_checkout_opens_nothing(): void
    {
        $this->send('checkout.session.completed', $this->paidCheckout())->assertOk();
        $this->send('checkout.session.async_payment_failed', $this->checkout([
            'status' => 'complete', 'payment_intent' => 'pi_1', 'created' => now()->subHours(2)->getTimestamp(),
        ]))->assertOk();

        $this->assertSame(0, SalesReactionItem::count());
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OUT_OF_DATE);
    }

    public function test_another_connection_does_not_change_the_item(): void
    {
        $other = $this->stripeConnection(['user_id' => User::factory()->create()->id]);

        $this->send('invoice.payment_failed', $this->invoice())->assertOk();
        $this->send('invoice.payment_failed', $this->invoice(['amount_remaining' => 1]), $other)->assertOk();
        $this->assertJournal(StripeEvent::STATE_SKIPPED, StripeEvent::REASON_OTHER_CONNECTION);
        $this->send('invoice.paid', $this->invoice(), $other)->assertOk();

        $item = SalesReactionItem::sole();
        $this->assertSame(SalesReactionItem::STATE_OPEN, $item->state);
        $this->assertSame(5000, $item->amount);
    }

    private function send(string $type, array $object, ?StripeConnection $to = null): TestResponse
    {
        // The time of the frozen clock: on its own the event takes the real one
        $event = $this->event('evt_' . ++$this->events, $type, $object, now()->getTimestamp());

        return $this->deliver($event, $to ?? $this->connection);
    }

    private function noInvoices(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([]));
    }

    private function invoiceOfEveryPayment(): void
    {
        $this->stripeAnswers(fn () => $this->stripeList([
            ['id' => 'inpay_1', 'object' => 'invoice_payment', 'invoice' => $this->invoice()],
        ]));
    }

    private function intent(array $values = []): array
    {
        return array_replace([
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'amount' => 5000,
            'currency' => 'pln',
            'customer' => null,
            'receipt_email' => null,
            'metadata' => [],
            'last_payment_error' => [
                'payment_method' => ['billing_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak']],
            ],
        ], $values);
    }

    private function invoice(array $values = []): array
    {
        return array_replace([
            'id' => 'in_1',
            'object' => 'invoice',
            'amount_remaining' => 5000,
            'currency' => 'pln',
            'customer_email' => 'anna@example.com',
            'customer_name' => 'Anna Nowak',
            'billing_reason' => 'subscription_cycle',
            'next_payment_attempt' => null,
            'parent' => ['subscription_details' => ['subscription' => 'sub_1', 'metadata' => []]],
        ], $values);
    }

    private function charge(): array
    {
        return [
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
            'livemode' => false,
            'metadata' => [],
            'payment_intent' => 'pi_1',
            'status' => 'succeeded',
        ];
    }

    private function checkout(array $values = []): array
    {
        return array_replace([
            'id' => self::SESSION,
            'object' => 'checkout.session',
            'amount_total' => 5000,
            'currency' => 'pln',
            'created' => now()->getTimestamp(),
            'customer' => null,
            'customer_email' => null,
            'customer_details' => ['email' => 'anna@example.com', 'name' => 'Anna Nowak'],
            'metadata' => ['netsendo_product_id' => (string) $this->product->id],
            'mode' => 'payment',
            'payment_intent' => null,
            'payment_status' => 'unpaid',
            'status' => 'expired',
        ], $values);
    }

    private function paidCheckout(array $values = []): array
    {
        return $this->checkout($values + ['id' => 'cs_2', 'payment_status' => 'paid', 'status' => 'complete']);
    }

    private function assertJournal(string $state, ?string $reason = null): void
    {
        $entry = StripeEvent::orderByDesc('id')->first();

        $this->assertSame([$state, $reason], [$entry->state, $entry->reason]);
    }
}
