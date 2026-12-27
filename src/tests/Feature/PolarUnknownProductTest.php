<?php

namespace Tests\Feature;

use App\Jobs\DispatchWebhookJob;
use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Polar is connected once for the whole instance, so a payment can arrive for a product no
 * account here has. Such a payment belongs to nobody: it must not land on any account.
 * The other account is created first, and it holds a product, the buyer's address and a
 * webhook for every Polar event, so anything booked "on the first account" shows up there.
 */
class PolarUnknownProductTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'polar-test-secret';

    private const BUYER = 'buyer@example.com';

    private User $other;

    private User $owner;

    private PolarProduct $product;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::updateOrCreate(
            ['key' => 'polar_webhook_secret'],
            ['value' => Crypt::encryptString(self::SECRET)],
        );

        $this->other = User::factory()->create();
        $this->productOf($this->other, 'prod_other', 'price_other');
        Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => self::BUYER]);
        Webhook::create([
            'user_id' => $this->other->id,
            'name' => 'Sales',
            'url' => 'https://example.com/hook',
            'secret' => 'hook-secret',
            'events' => ['polar.checkout_completed', 'polar.order_paid', 'polar.subscription_created'],
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create();
        $this->product = $this->productOf($this->owner, 'prod_known', 'price_known');
    }

    private function productOf(User $user, ?string $polarProductId, ?string $polarPriceId): PolarProduct
    {
        return PolarProduct::create([
            'user_id' => $user->id,
            'polar_product_id' => $polarProductId,
            'polar_price_id' => $polarPriceId,
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'USD',
            'type' => 'one_time',
        ]);
    }

    /** The event as Polar sends it, for the given product and price (null leaves the field out). */
    private function event(string $type, ?string $polarProductId, ?string $polarPriceId): array
    {
        $data = match ($type) {
            'checkout.updated' => [
                'id' => 'co_1',
                'product_id' => $polarProductId,
                'product_price_id' => $polarPriceId,
                'customer_id' => 'cus_1',
                'customer_email' => self::BUYER,
                'customer_name' => 'Anna Buyer',
                'amount' => 9900,
                'currency' => 'usd',
            ],
            'order.paid' => [
                'id' => 'ord_1',
                'product_id' => $polarProductId,
                'customer_id' => 'cus_1',
                'customer' => ['email' => self::BUYER, 'name' => 'Anna Buyer'],
                'amount' => 9900,
                'currency' => 'usd',
            ],
            'subscription.created' => [
                'id' => 'sub_1',
                'product_id' => $polarProductId,
                'customer_id' => 'cus_1',
                'customer' => ['email' => self::BUYER, 'name' => 'Anna Buyer'],
                'amount' => 9900,
                'currency' => 'usd',
            ],
        };

        return ['type' => $type, 'id' => 'evt_1', 'data' => array_filter($data, fn ($value) => $value !== null)];
    }

    private function deliver(array $event): TestResponse
    {
        $payload = json_encode($event);

        return $this->call('POST', '/webhooks/polar', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_POLAR_SIGNATURE' => hash_hmac('sha256', $payload, self::SECRET),
        ], $payload);
    }

    public static function paymentEvents(): array
    {
        return [
            'checkout' => ['checkout.updated'],
            'paid order' => ['order.paid'],
            'new subscription' => ['subscription.created'],
        ];
    }

    #[DataProvider('paymentEvents')]
    public function test_a_payment_for_an_unknown_product_is_booked_on_no_account(string $type): void
    {
        Queue::fake();
        Log::spy();

        $this->deliver($this->event($type, 'prod_unknown', 'price_unknown'))->assertOk();

        $this->assertSame(0, PolarTransaction::count());
        Queue::assertNotPushed(DispatchWebhookJob::class);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'unknown product')
                && ($context['event'] ?? null) === $type
                && in_array('prod_unknown', $context, true))
            ->once();
    }

    #[DataProvider('paymentEvents')]
    public function test_a_payment_that_names_no_product_is_not_booked_on_a_product_without_a_polar_id(string $type): void
    {
        // A product whose Polar ids were never saved: "where id = null" would find it
        PolarProduct::where('user_id', $this->other->id)
            ->update(['polar_product_id' => null, 'polar_price_id' => null]);
        Queue::fake();
        Log::spy();

        $this->deliver($this->event($type, null, null))->assertOk();

        $this->assertSame(0, PolarTransaction::count());
        Queue::assertNotPushed(DispatchWebhookJob::class);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'unknown product')
                && ($context['event'] ?? null) === $type)
            ->once();
    }

    #[DataProvider('paymentEvents')]
    public function test_the_log_of_a_skipped_payment_does_not_name_the_buyer(string $type): void
    {
        Log::spy();

        $this->deliver($this->event($type, 'prod_unknown', 'price_unknown'))->assertOk();

        Log::shouldNotHaveReceived('warning', [
            \Mockery::any(),
            \Mockery::on(fn ($context) => str_contains(json_encode($context), self::BUYER)
                || str_contains(json_encode($context), 'Anna Buyer')),
        ]);
    }

    #[DataProvider('paymentEvents')]
    public function test_a_payment_for_a_known_product_is_booked_on_the_account_that_owns_it(string $type): void
    {
        $this->deliver($this->event($type, 'prod_known', 'price_known'))->assertOk();

        $transaction = PolarTransaction::sole();
        $this->assertSame($this->owner->id, $transaction->user_id);
        $this->assertSame($this->product->id, $transaction->polar_product_id);
        $this->assertSame(9900, $transaction->amount);
    }
}
