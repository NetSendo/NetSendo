<?php

namespace Tests\Feature;

use App\Jobs\DispatchWebhookJob;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PolarWebhooks;
use Tests\TestCase;

/**
 * The receiver of Polar's webhooks (POST /webhooks/polar) against Polar's documentation as
 * read on 2026-12-27:
 *
 * - a delivery is signed with the Standard Webhooks headers (PolarWebhookSignatureTest has the
 *   details of the signature itself);
 * - order.paid is the event to fulfil a purchase on (webhooks/events), sent once the order is
 *   fully processed and paid: a paid order is the sale, for a one-time purchase, the first
 *   payment of a subscription and every renewal. A checkout update or a new subscription is
 *   not a payment;
 * - retries and redeliveries reuse the webhook-id header, and a handler must cope with
 *   seeing the same delivery again (webhooks/delivery).
 *
 * An older account holds the buyer's address, so anything booked "on the first account" or
 * linked by the address alone shows up there.
 */
class PolarWebhookDeliveryTest extends TestCase
{
    use PolarWebhooks;
    use RefreshDatabase;

    private const PRODUCT = 'b8d0f2a4-6c1e-4b3d-9f5a-7c9e1b3d5f06';

    private User $other;

    private User $owner;

    private PolarProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->savePolarWebhookSecret();

        $this->other = User::factory()->create();
        Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => self::POLAR_BUYER]);

        $this->owner = User::factory()->create();
        $this->product = PolarProduct::create([
            'user_id' => $this->owner->id,
            'polar_product_id' => self::PRODUCT,
            'polar_price_id' => self::POLAR_PRICE,
            'name' => 'Course',
            'price' => 10000,
            'currency' => 'USD',
            'type' => 'one_time',
        ]);
    }

    private function paidOrder(array $order = []): array
    {
        return $this->polarEvent('order.paid', $this->polarOrder(self::PRODUCT, $order));
    }

    /** order.refunded carries the Order itself: the order number is `id`, there is no `order_id`. */
    private function refundedOrder(string $status = 'refunded', int $refunded = 9000, int $refundedTax = 2070): array
    {
        return $this->polarEvent('order.refunded', $this->polarOrder(self::PRODUCT, [
            'status' => $status,
            'refunded_amount' => $refunded,
            'refunded_tax_amount' => $refundedTax,
        ]));
    }

    // --- A signed delivery gets in, anything else does not -------------------------------

    public function test_a_paid_order_signed_the_way_polar_signs_is_recorded(): void
    {
        $this->deliverPolar($this->paidOrder())->assertOk();

        $transaction = PolarTransaction::sole();
        $this->assertSame($this->owner->id, $transaction->user_id);
        $this->assertSame($this->product->id, $transaction->polar_product_id);
        $this->assertSame(self::POLAR_ORDER, $transaction->polar_order_id);
        $this->assertSame(self::POLAR_CHECKOUT, $transaction->polar_checkout_id);
        $this->assertSame(self::POLAR_CUSTOMER, $transaction->polar_customer_id);
        $this->assertSame(self::POLAR_BUYER, $transaction->customer_email);
        $this->assertSame(self::POLAR_BUYER_NAME, $transaction->customer_name);
        $this->assertSame('USD', $transaction->currency);
        $this->assertSame('completed', $transaction->status);
    }

    public function test_the_recorded_amount_is_what_the_buyer_paid(): void
    {
        // total_amount is the sum after discounts, with tax, in cents. The order has no `amount`.
        $this->deliverPolar($this->paidOrder())->assertOk();

        $this->assertSame(11070, PolarTransaction::sole()->amount);
    }

    public static function signatureHeaders(): array
    {
        return [
            'no webhook-id' => ['HTTP_WEBHOOK_ID'],
            'no webhook-timestamp' => ['HTTP_WEBHOOK_TIMESTAMP'],
            'no webhook-signature' => ['HTTP_WEBHOOK_SIGNATURE'],
        ];
    }

    #[DataProvider('signatureHeaders')]
    public function test_a_delivery_that_lacks_a_signature_header_is_refused(string $missing): void
    {
        $body = json_encode($this->paidOrder());
        $headers = $this->polarHeaders($body, 'evt-1');
        unset($headers[$missing]);

        $this->postPolar($body, $headers)->assertStatus(403);

        $this->assertSame(0, PolarTransaction::count());
    }

    public function test_a_delivery_signed_with_another_secret_is_refused(): void
    {
        $body = json_encode($this->paidOrder());

        $this->postPolar($body, $this->polarHeaders($body, 'evt-1', secret: 'whsec_' . base64_encode('someone else')))
            ->assertStatus(403);

        $this->assertSame(0, PolarTransaction::count());
    }

    public function test_the_header_netsendo_used_to_expect_no_longer_opens_the_door(): void
    {
        $body = json_encode($this->paidOrder());

        $this->postPolar($body, ['HTTP_POLAR_SIGNATURE' => hash_hmac('sha256', $body, self::POLAR_SECRET)])
            ->assertStatus(403);

        $this->assertSame(0, PolarTransaction::count());
    }

    public function test_a_delivery_replayed_after_more_than_five_minutes_is_refused(): void
    {
        $this->deliverPolar($this->paidOrder(), sentAt: now()->getTimestamp() - 301)->assertStatus(403);

        $this->assertSame(0, PolarTransaction::count());
    }

    public static function bodiesThatAreNoEvent(): array
    {
        return [
            'not JSON' => ['order.paid'],
            'JSON without a type' => ['{"data":{"id":"x"}}'],
            'JSON without data' => ['{"type":"order.paid"}'],
        ];
    }

    #[DataProvider('bodiesThatAreNoEvent')]
    public function test_a_signed_body_that_is_no_event_is_answered_as_a_bad_request(string $body): void
    {
        $this->deliverPolar($body)->assertStatus(400);
    }

    // --- The sale is the paid order, once --------------------------------------------------

    public static function checkoutStatuses(): array
    {
        return [
            'opened' => ['open'],
            'the buyer clicked Pay' => ['confirmed'],
            'paid' => ['succeeded'],
            'expired' => ['expired'],
        ];
    }

    #[DataProvider('checkoutStatuses')]
    public function test_a_checkout_update_is_not_a_sale(string $status): void
    {
        $this->deliverPolar($this->polarEvent('checkout.updated', $this->polarCheckout(self::PRODUCT, $status)))
            ->assertOk();

        $this->assertSame(0, PolarTransaction::count());
    }

    public function test_one_purchase_is_recorded_once_whatever_events_come_with_it(): void
    {
        $checkout = fn (string $type, string $status) => $this->polarEvent($type, $this->polarCheckout(self::PRODUCT, $status));
        $order = fn (string $type, array $order = []) => $this->polarEvent($type, $this->polarOrder(self::PRODUCT, $order));

        $this->deliverPolar($checkout('checkout.created', 'open'))->assertOk();
        $this->deliverPolar($checkout('checkout.updated', 'confirmed'))->assertOk();
        $this->deliverPolar($checkout('checkout.updated', 'succeeded'))->assertOk();
        $this->deliverPolar($order('order.created', ['status' => 'pending', 'paid' => false]))->assertOk();
        $this->deliverPolar($order('order.updated'))->assertOk();
        $this->deliverPolar($order('order.paid'))->assertOk();

        $transaction = PolarTransaction::sole();
        $this->assertSame(self::POLAR_ORDER, $transaction->polar_order_id);
        $this->assertSame('one_time', $transaction->type);
    }

    public function test_a_new_subscription_is_recorded_once_by_its_first_paid_order(): void
    {
        $subscription = fn (string $type, string $status) => $this->polarEvent($type, $this->polarSubscriptionObject(self::PRODUCT, $status));
        $firstInvoice = ['billing_reason' => 'subscription_create', 'subscription_id' => self::POLAR_SUBSCRIPTION];

        $this->deliverPolar($subscription('subscription.created', 'incomplete'))->assertOk();
        $this->deliverPolar($this->polarEvent('order.created', $this->polarOrder(self::PRODUCT, $firstInvoice + ['status' => 'pending', 'paid' => false])))->assertOk();
        $this->deliverPolar($subscription('subscription.active', 'active'))->assertOk();
        $this->deliverPolar($subscription('subscription.updated', 'active'))->assertOk();
        $this->deliverPolar($this->paidOrder($firstInvoice))->assertOk();

        $transaction = PolarTransaction::sole();
        $this->assertSame('subscription', $transaction->type);
        $this->assertSame(self::POLAR_SUBSCRIPTION, $transaction->polar_subscription_id);
        $this->assertSame(11070, $transaction->amount);
    }

    public function test_a_subscription_nobody_has_paid_for_yet_is_not_a_sale(): void
    {
        // Polar sends it before the first payment went through; the status may not be active yet
        $this->deliverPolar($this->polarEvent('subscription.created', $this->polarSubscriptionObject(self::PRODUCT, 'trialing')))
            ->assertOk();

        $this->assertSame(0, PolarTransaction::count());
    }

    public static function billingReasons(): array
    {
        return [
            'one-time purchase' => ['purchase', 'one_time'],
            'first payment of a subscription' => ['subscription_create', 'subscription'],
            'renewal' => ['subscription_cycle', 'renewal'],
            'charge for a changed plan' => ['subscription_update', 'renewal'],
            'usage charged between renewals' => ['subscription_meter_cycle', 'renewal'],
        ];
    }

    #[DataProvider('billingReasons')]
    public function test_the_kind_of_sale_follows_the_orders_billing_reason(string $billingReason, string $type): void
    {
        $this->deliverPolar($this->paidOrder(['billing_reason' => $billingReason]))->assertOk();

        $this->assertSame($type, PolarTransaction::sole()->type);
    }

    public function test_a_redelivered_paid_order_is_recorded_and_announced_once(): void
    {
        Queue::fake();
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Sales',
            'url' => 'https://example.com/hook',
            'events' => ['polar.order_paid'],
            'is_active' => true,
        ]);

        // A redelivery is the same event with the same webhook-id (webhooks/delivery)
        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertOk();
        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertOk();

        $this->assertSame(1, PolarTransaction::count());
        Queue::assertPushed(DispatchWebhookJob::class, 1);
    }

    public function test_a_paid_order_redelivered_after_its_refund_does_not_undo_the_refund(): void
    {
        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertOk();
        $this->deliverPolar($this->refundedOrder())->assertOk();

        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertOk();

        $this->assertSame('refunded', PolarTransaction::sole()->status);
    }

    public function test_an_order_without_a_number_is_not_recorded(): void
    {
        // It could never be told apart from its own redelivery
        $this->deliverPolar($this->paidOrder(['id' => null]))->assertOk();

        $this->assertSame(0, PolarTransaction::count());
    }

    public function test_a_delivery_that_is_still_being_processed_is_not_processed_a_second_time(): void
    {
        // A retry can arrive while the first attempt is still running (Polar waits 10 seconds)
        $inFlight = Cache::lock('polar-webhook:evt-order-paid', 60);
        $this->assertTrue($inFlight->get());

        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertStatus(409);
        $this->assertSame(0, PolarTransaction::count());

        $inFlight->release();

        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertOk();
        $this->assertSame(1, PolarTransaction::count());
    }

    public function test_a_delivery_that_could_not_be_recorded_is_answered_with_an_error_so_polar_retries(): void
    {
        // Only a 2xx answer counts as delivered; Polar retries everything else
        PolarTransaction::creating(fn () => throw new \RuntimeException('the database is away'));

        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertStatus(500);
        $this->assertSame(0, PolarTransaction::count());

        PolarTransaction::flushEventListeners();

        $this->deliverPolar($this->paidOrder(), 'evt-order-paid')->assertOk();
        $this->assertSame(1, PolarTransaction::count());
    }

    // --- Who bought ------------------------------------------------------------------------

    public function test_the_buyer_is_linked_among_the_subscribers_of_the_products_account(): void
    {
        $buyer = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => self::POLAR_BUYER]);

        $this->deliverPolar($this->paidOrder())->assertOk();

        $this->assertSame($buyer->id, PolarTransaction::sole()->subscriber_id);
    }

    public function test_a_buyer_the_products_account_does_not_have_is_linked_to_nobody(): void
    {
        // Only the other account has this address
        $this->deliverPolar($this->paidOrder())->assertOk();

        $this->assertNull(PolarTransaction::sole()->subscriber_id);
    }

    public function test_the_buyers_data_stays_out_of_the_log(): void
    {
        Log::spy();

        $this->deliverPolar($this->paidOrder())->assertOk();
        $this->deliverPolar($this->polarEvent('checkout.updated', $this->polarCheckout(self::PRODUCT, 'succeeded')))->assertOk();
        $this->deliverPolar($this->polarEvent('subscription.canceled', $this->polarSubscriptionObject(self::PRODUCT, 'active')))->assertOk();
        $this->deliverPolar($this->polarEvent('subscription.revoked', $this->polarSubscriptionObject(self::PRODUCT, 'canceled')))->assertOk();

        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level, [
                \Mockery::any(),
                \Mockery::on(fn ($context) => str_contains(json_encode($context), self::POLAR_BUYER)
                    || str_contains(json_encode($context), self::POLAR_BUYER_NAME)
                    || str_contains(json_encode($context), 'Testowa')),
            ]);
        }
    }

    // --- Refunds ---------------------------------------------------------------------------

    /** A sale recorded without an order number, as every checkout and subscription row was. */
    private function saleWithoutAnOrderNumber(): PolarTransaction
    {
        return PolarTransaction::create([
            'user_id' => $this->owner->id,
            'polar_product_id' => $this->product->id,
            'polar_order_id' => null,
            'customer_email' => 'someone-else@example.com',
            'amount' => 5000,
            'currency' => 'USD',
            'status' => 'completed',
            'type' => 'one_time',
        ]);
    }

    public function test_a_refunded_order_marks_its_own_sale_refunded(): void
    {
        $unrelated = $this->saleWithoutAnOrderNumber();
        $this->deliverPolar($this->paidOrder())->assertOk();

        $this->deliverPolar($this->refundedOrder())->assertOk();

        $sale = PolarTransaction::where('polar_order_id', self::POLAR_ORDER)->sole();
        $this->assertSame('refunded', $sale->status);
        $this->assertNotNull($sale->refunded_at);
        $this->assertSame('completed', $unrelated->fresh()->status);
    }

    public function test_a_refund_of_an_order_that_was_never_recorded_touches_no_other_sale(): void
    {
        $unrelated = $this->saleWithoutAnOrderNumber();

        $this->deliverPolar($this->refundedOrder())->assertOk();

        $this->assertSame('completed', $unrelated->fresh()->status);
        $this->assertNull($unrelated->fresh()->refunded_at);
    }

    public function test_a_redelivered_refund_is_announced_once(): void
    {
        $this->deliverPolar($this->paidOrder())->assertOk();
        Queue::fake();
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Refunds',
            'url' => 'https://example.com/hook',
            'events' => ['polar.order_refunded'],
            'is_active' => true,
        ]);

        $this->deliverPolar($this->refundedOrder(), 'evt-order-refunded')->assertOk();
        $refundedAt = PolarTransaction::sole()->refunded_at;
        $this->travel(10)->minutes();
        $this->deliverPolar($this->refundedOrder(), 'evt-order-refunded')->assertOk();

        $this->assertTrue($refundedAt->equalTo(PolarTransaction::sole()->refunded_at));
        Queue::assertPushed(DispatchWebhookJob::class, 1);
    }

    public function test_a_second_partial_refund_of_the_same_order_is_announced_too(): void
    {
        $this->deliverPolar($this->paidOrder())->assertOk();
        Queue::fake();
        Webhook::create([
            'user_id' => $this->owner->id,
            'name' => 'Refunds',
            'url' => 'https://example.com/hook',
            'events' => ['polar.order_refunded'],
            'is_active' => true,
        ]);

        $this->deliverPolar($this->refundedOrder('partially_refunded', 3000, 690))->assertOk();
        $this->deliverPolar($this->refundedOrder('partially_refunded', 5000, 1150))->assertOk();

        $this->assertSame(5000, PolarTransaction::sole()->metadata['refunded_amount']);
        Queue::assertPushed(DispatchWebhookJob::class, 2);
    }

    public function test_a_refund_that_names_no_order_touches_no_sale(): void
    {
        // "where order id = null" would find every sale recorded without one
        $unrelated = $this->saleWithoutAnOrderNumber();
        $event = $this->refundedOrder();
        $event['data']['id'] = null;

        $this->deliverPolar($event)->assertOk();

        $this->assertSame('completed', $unrelated->fresh()->status);
        $this->assertNull($unrelated->fresh()->refunded_at);
    }

    public function test_a_partly_refunded_order_stays_a_sale_and_keeps_the_refunded_sum(): void
    {
        $this->deliverPolar($this->paidOrder())->assertOk();

        // order.refunded is sent for a partial refund too
        $this->deliverPolar($this->refundedOrder('partially_refunded', 3000, 690))->assertOk();

        $sale = PolarTransaction::sole();
        $this->assertSame('completed', $sale->status);
        $this->assertNull($sale->refunded_at);
        $this->assertSame(3000, $sale->metadata['refunded_amount']);
    }
}
