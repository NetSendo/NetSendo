<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\PolarProduct;
use App\Models\SalesFunnel;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\Subscriber;
use App\Models\TpayProduct;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\PolarService;
use App\Services\Stripe\StripeServices;
use App\Services\StripeService;
use App\Services\TpayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * What a purchase of a product with a sales funnel does, end to end: the
 * public buy link, the payment provider's webhook, the funnel's list.
 * None of it could run before a funnel could be assigned to a product.
 *
 * Not covered, because it does not work yet: a Polar purchase (its webhook
 * never calls the funnel) and the funnel's purchase tag.
 */
class SalesFunnelPurchasePathTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private ContactList $list;

    private SalesFunnel $funnel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->funnel = SalesFunnel::create([
            'user_id' => $this->owner->id,
            'name' => 'Course buyers',
            'target_list_id' => $this->list->id,
        ]);
    }

    private function product(string $model, array $attributes = []): StripeProduct|PolarProduct|TpayProduct
    {
        return $model::create(array_merge([
            'user_id' => $this->owner->id,
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
            'sales_funnel_id' => $this->funnel->id,
        ], $attributes));
    }

    private function assertBuyerIsOnTheFunnelList(string $email): Subscriber
    {
        $subscriber = Subscriber::where('email', $email)->where('user_id', $this->owner->id)->first();
        $this->assertNotNull($subscriber, 'the buyer was not saved as a subscriber of the funnel owner');

        $membership = $subscriber->contactLists()->where('contact_list_id', $this->list->id)->first();
        $this->assertNotNull($membership, 'the buyer was not added to the funnel list');
        $this->assertSame('active', $membership->pivot->status);

        return $subscriber;
    }

    public function test_a_stripe_purchase_adds_the_buyer_to_the_funnel_list(): void
    {
        $connection = $this->stripeConnection(['user_id' => $this->owner->id, 'answers_legacy_url' => true]);
        $product = $this->product(StripeProduct::class, ['stripe_connection_id' => $connection->id]);

        $payload = json_encode([
            'id' => 'evt_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_test_1',
                'object' => 'checkout.session',
                'metadata' => [
                    'netsendo_product_id' => (string) $product->id,
                    'netsendo_user_id' => (string) $this->owner->id,
                ],
                'customer_details' => ['email' => 'buyer@example.com', 'name' => 'Anna Nowak'],
                'amount_total' => 9900,
                'currency' => 'pln',
                'payment_status' => 'paid',
                'mode' => 'payment',
                'payment_intent' => 'pi_1',
            ]],
        ]);
        $timestamp = time();
        $signature = "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test');

        $this->call('POST', route('webhooks.stripe'), [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $this->assertSame(1, StripeTransaction::where('stripe_product_id', $product->id)->count());
        $subscriber = $this->assertBuyerIsOnTheFunnelList('buyer@example.com');
        $this->assertSame('Anna', $subscriber->first_name);
        $this->assertSame('Nowak', $subscriber->last_name);
    }

    public function test_a_tpay_purchase_adds_the_buyer_to_the_funnel_list(): void
    {
        $product = $this->product(TpayProduct::class);
        TpayTransaction::create([
            'user_id' => $this->owner->id,
            'tpay_product_id' => $product->id,
            'tpay_transaction_id' => 'TR-ABC-1',
            'customer_email' => 'buyer@example.com',
            'customer_name' => 'Anna Nowak',
            'amount' => 9900,
            'currency' => 'PLN',
            'status' => 'pending',
            'tr_crc' => 'ns_crc_1',
        ]);
        // Both signature checks are mocked: this test is about what a paid notification sets off
        $this->partialMock(TpayService::class, function ($mock) {
            $mock->shouldReceive('verifyJwsSignature')->andReturn(true);
            $mock->shouldReceive('verifyMd5Sum')->andReturn(true);
        });

        $this->post(route('webhooks.tpay'), [
            'tr_id' => 'TR-ABC-1',
            'tr_crc' => 'ns_crc_1',
            'tr_status' => 'TRUE',
            'tr_amount' => '99.00',
            'tr_email' => 'buyer@example.com',
            'md5sum' => 'checked-by-the-mock',
        ], ['X-JWS-Signature' => 'checked-by-the-mock'])->assertOk();

        $this->assertSame('completed', TpayTransaction::firstOrFail()->status);
        $this->assertBuyerIsOnTheFunnelList('buyer@example.com');
    }

    public static function providers(): array
    {
        return [
            'stripe' => ['stripe', StripeProduct::class, StripeService::class],
            'polar' => ['polar', PolarProduct::class, PolarService::class],
            'tpay' => ['tpay', TpayProduct::class, TpayService::class],
        ];
    }

    #[DataProvider('providers')]
    public function test_the_buy_link_sends_the_buyer_back_to_the_funnel_after_payment(string $type, string $model, string $service): void
    {
        $product = $this->product($model, $type === 'stripe'
            ? ['stripe_connection_id' => $this->stripeConnection(['user_id' => $this->owner->id])->id]
            : []);
        $success = route('sales-funnel.success', ['funnel' => $this->funnel->id]);

        $checkout = $this->mock($service, fn ($mock) => $mock->shouldReceive('getCheckoutUrl')->once()
            ->withArgs(fn ($sold, $options) => $sold->is($product) && str_starts_with($options['success_url'] ?? '', $success . '?'))
            ->andReturn('https://pay.test/checkout'));

        // The Stripe service is built for the connection of the product
        if ($type === 'stripe') {
            $this->mock(StripeServices::class)->shouldReceive('for')->andReturn($checkout);
        }

        $this->get(route('sales-funnel.checkout', ['type' => $type, 'product' => $product->id]))
            ->assertRedirect('https://pay.test/checkout');
    }
}
