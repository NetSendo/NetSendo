<?php

namespace Tests\Feature;

use App\Events\TagAdded;
use App\Models\PolarProduct;
use App\Models\SalesFunnel;
use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\Subscriber;
use App\Models\Tag;
use App\Models\TpayTransaction;
use App\Models\User;
use App\Services\PolarService;
use App\Services\SalesFunnelService;
use App\Services\Stripe\StripePayments;
use App\Services\TpayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Stripe\Checkout\Session;
use Tests\TestCase;

/**
 * The same address can be a subscriber of several accounts, so a payment on one
 * account must never be linked to another account's subscriber.
 */
class PaymentSubscriberAccountScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $accountA;
    private Subscriber $subscriberA;
    private Subscriber $subscriberB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountA = User::factory()->create();
        $accountB = User::factory()->create();

        // B's subscriber comes first: an unscoped first() would pick it.
        $this->subscriberB = Subscriber::factory()->create([
            'user_id' => $accountB->id,
            'email' => 'same@example.com',
        ]);
        $this->subscriberA = Subscriber::factory()->create([
            'user_id' => $this->accountA->id,
            'email' => 'same@example.com',
        ]);
    }

    public function test_stripe_links_the_buyer_of_the_products_account(): void
    {
        $connection = StripeConnection::create(['user_id' => $this->accountA->id, 'name' => 'Stripe']);
        $product = StripeProduct::create([
            'user_id' => $this->accountA->id,
            'stripe_connection_id' => $connection->id,
            'name' => 'Course',
            'price' => 1000,
        ]);

        $session = Session::constructFrom([
            'id' => 'cs_test_1',
            'payment_intent' => 'pi_1',
            'amount_total' => 1000,
            'currency' => 'pln',
            'payment_status' => 'paid',
            'mode' => 'payment',
            'metadata' => [
                'netsendo_product_id' => $product->id,
                'netsendo_user_id' => $this->accountA->id,
            ],
            'customer_details' => ['email' => 'same@example.com', 'name' => 'X'],
        ]);

        $transaction = app(StripePayments::class)->recordCheckoutSession($connection, $session);

        $this->assertSame($this->subscriberA->id, $transaction->subscriber_id);
    }

    public function test_polar_links_the_buyer_of_the_products_account(): void
    {
        $product = $this->polarProduct();

        $transaction = app(PolarService::class)->handleOrderPaid(['data' => [
            'id' => 'order_1',
            'product_id' => $product->polar_product_id,
            'total_amount' => 1000,
            'currency' => 'usd',
            'customer' => ['email' => 'same@example.com'],
        ]]);

        $this->assertSame($this->subscriberA->id, $transaction->subscriber_id);
    }

    public function test_tpay_links_the_buyer_of_the_transactions_account(): void
    {
        TpayTransaction::create([
            'user_id' => $this->accountA->id,
            'customer_email' => 'same@example.com',
            'amount' => 1000,
            'tr_crc' => 'crc1',
        ]);

        $transaction = app(TpayService::class)->handleTransactionNotification([
            'tr_id' => 'T1',
            'tr_crc' => 'crc1',
            'tr_status' => 'TRUE',
            'tr_email' => 'same@example.com',
        ]);

        $this->assertSame($this->subscriberA->id, $transaction->subscriber_id);
    }

    public function test_purchase_tag_stays_inside_the_funnels_account(): void
    {
        $funnel = SalesFunnel::create([
            'user_id' => $this->accountA->id,
            'name' => 'Checkout',
            'purchase_tag' => 'bought',
        ]);
        // B already has a tag of the same name: a lookup by name alone would attach it to A.
        Tag::create(['user_id' => $this->subscriberB->user_id, 'name' => 'bought']);

        app(SalesFunnelService::class)->processPurchase($funnel, 'same@example.com');

        $this->assertSame(['bought'], $this->subscriberA->tags()->pluck('name')->all());
        $this->assertSame([$this->accountA->id], $this->subscriberA->tags()->pluck('tags.user_id')->all());
        $this->assertSame([], $this->subscriberB->tags()->pluck('name')->all());
    }

    public function test_a_repeated_purchase_tags_the_buyer_once(): void
    {
        Event::fake([TagAdded::class]);
        $funnel = SalesFunnel::create([
            'user_id' => $this->accountA->id,
            'name' => 'Checkout',
            'purchase_tag' => 'bought',
        ]);

        app(SalesFunnelService::class)->processPurchase($funnel, 'same@example.com');
        app(SalesFunnelService::class)->processPurchase($funnel, 'same@example.com');

        $this->assertSame(1, $this->subscriberA->tags()->count());
        Event::assertDispatchedTimes(TagAdded::class, 1);
    }

    private function polarProduct(): PolarProduct
    {
        return PolarProduct::create([
            'user_id' => $this->accountA->id,
            'polar_product_id' => 'prod_a',
            'polar_price_id' => 'price_a',
            'name' => 'Course',
            'price' => 1000,
        ]);
    }
}
