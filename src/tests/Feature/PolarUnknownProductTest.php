<?php

namespace Tests\Feature;

use App\Jobs\DispatchWebhookJob;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PolarWebhooks;
use Tests\TestCase;

/**
 * Polar is connected once for the whole instance, so a payment can arrive for a product no
 * account here has. Such a payment belongs to nobody: it must not land on any account.
 * The other account is created first, and it holds a product, the buyer's address and a
 * webhook for every Polar event, so anything booked "on the first account" shows up there.
 *
 * A payment is a paid order (order.paid): a one-time purchase, the first payment of a
 * subscription or a renewal. The checkout and subscription events that come with a purchase
 * are delivered here too, because they used to be booked as payments.
 */
class PolarUnknownProductTest extends TestCase
{
    use PolarWebhooks;
    use RefreshDatabase;

    private const KNOWN = 'b8d0f2a4-6c1e-4b3d-9f5a-7c9e1b3d5f06';

    private const UNKNOWN = 'e2a4c6e8-0b1d-4f3a-8c5e-9a1c3e5a7c08';

    private User $other;

    private User $owner;

    private PolarProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->savePolarWebhookSecret();

        $this->other = User::factory()->create();
        $this->productOf($this->other, 'f1b3d5f7-9a0c-4e2b-8d4f-6b8d0f2a4c09', 'a3c5e7a9-1b2d-4f4c-9e6a-8c0e2a4c6e0a');
        Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => self::POLAR_BUYER]);
        Webhook::create([
            'user_id' => $this->other->id,
            'name' => 'Sales',
            'url' => 'https://example.com/hook',
            'secret' => 'hook-secret',
            'events' => ['polar.order_paid', 'polar.order_refunded', 'polar.checkout_completed', 'polar.subscription_created'],
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create();
        $this->product = $this->productOf($this->owner, self::KNOWN, self::POLAR_PRICE);
    }

    private function productOf(User $user, ?string $polarProductId, ?string $polarPriceId): PolarProduct
    {
        return PolarProduct::create([
            'user_id' => $user->id,
            'polar_product_id' => $polarProductId,
            'polar_price_id' => $polarPriceId,
            'name' => 'Course',
            'price' => 10000,
            'currency' => 'USD',
            'type' => 'one_time',
        ]);
    }

    /** The event as Polar sends it, about the given product (null: the event names none). */
    private function event(string $kind, ?string $polarProductId): array
    {
        $subscriptionInvoice = ['subscription_id' => self::POLAR_SUBSCRIPTION];

        return match ($kind) {
            'purchase' => $this->polarEvent('order.paid', $this->polarOrder($polarProductId)),
            'first subscription payment' => $this->polarEvent('order.paid', $this->polarOrder(
                $polarProductId, ['billing_reason' => 'subscription_create'] + $subscriptionInvoice
            )),
            'renewal' => $this->polarEvent('order.paid', $this->polarOrder(
                $polarProductId, ['billing_reason' => 'subscription_cycle'] + $subscriptionInvoice
            )),
            'paid checkout' => $this->polarEvent('checkout.updated', $this->polarCheckout($polarProductId, 'succeeded')),
            'new subscription' => $this->polarEvent('subscription.created', $this->polarSubscriptionObject($polarProductId, 'active')),
        };
    }

    public static function paidOrders(): array
    {
        return [
            'one-time purchase' => ['purchase'],
            'first payment of a subscription' => ['first subscription payment'],
            'renewal' => ['renewal'],
        ];
    }

    public static function everythingAboutAPurchase(): array
    {
        return self::paidOrders() + [
            'paid checkout' => ['paid checkout'],
            'new subscription' => ['new subscription'],
        ];
    }

    #[DataProvider('everythingAboutAPurchase')]
    public function test_a_payment_for_an_unknown_product_is_booked_on_no_account(string $kind): void
    {
        Queue::fake();

        $this->deliverPolar($this->event($kind, self::UNKNOWN))->assertOk();

        $this->assertSame(0, PolarTransaction::count());
        Queue::assertNotPushed(DispatchWebhookJob::class);
    }

    #[DataProvider('paidOrders')]
    public function test_a_payment_for_an_unknown_product_is_logged_as_skipped(string $kind): void
    {
        Log::spy();

        $this->deliverPolar($this->event($kind, self::UNKNOWN))->assertOk();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'unknown product')
                && ($context['event'] ?? null) === 'order.paid'
                && in_array(self::UNKNOWN, $context, true))
            ->once();
    }

    #[DataProvider('paidOrders')]
    public function test_a_payment_that_names_no_product_is_not_booked_on_a_product_without_a_polar_id(string $kind): void
    {
        // A product whose Polar ids were never saved: "where id = null" would find it
        PolarProduct::where('user_id', $this->other->id)
            ->update(['polar_product_id' => null, 'polar_price_id' => null]);
        Queue::fake();
        Log::spy();

        $this->deliverPolar($this->event($kind, null))->assertOk();

        $this->assertSame(0, PolarTransaction::count());
        Queue::assertNotPushed(DispatchWebhookJob::class);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'unknown product')
                && ($context['event'] ?? null) === 'order.paid')
            ->once();
    }

    #[DataProvider('everythingAboutAPurchase')]
    public function test_the_log_of_a_skipped_payment_does_not_name_the_buyer(string $kind): void
    {
        Log::spy();

        $this->deliverPolar($this->event($kind, self::UNKNOWN))->assertOk();

        foreach (['info', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level, [
                \Mockery::any(),
                \Mockery::on(fn ($context) => str_contains(json_encode($context), self::POLAR_BUYER)
                    || str_contains(json_encode($context), self::POLAR_BUYER_NAME)),
            ]);
        }
    }

    #[DataProvider('paidOrders')]
    public function test_a_payment_for_a_known_product_is_booked_on_the_account_that_owns_it(string $kind): void
    {
        $this->deliverPolar($this->event($kind, self::KNOWN))->assertOk();

        $transaction = PolarTransaction::sole();
        $this->assertSame($this->owner->id, $transaction->user_id);
        $this->assertSame($this->product->id, $transaction->polar_product_id);
        $this->assertSame(11070, $transaction->amount);
    }
}
