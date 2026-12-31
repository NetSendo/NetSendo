<?php

namespace Tests\Feature\Stripe;

use App\Models\RevenueEvent;
use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * Every Stripe connection has its own webhook address and secret, and what
 * arrives there changes only what belongs to that connection.
 */
class StripeConnectionWebhookTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private StripeConnection $a;

    private StripeConnection $b;

    private StripeProduct $productOfA;

    private StripeProduct $productOfB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->a = $this->stripeConnection([
            'user_id' => $this->owner->id,
            'webhook_secret' => 'whsec_a',
            'legacy_webhook_secret' => 'whsec_old',
            'answers_legacy_url' => true,
        ]);
        $this->b = $this->stripeConnection(['user_id' => $this->owner->id, 'webhook_secret' => 'whsec_b']);
        $this->productOfA = $this->product($this->a);
        $this->productOfB = $this->product($this->b);
    }

    public function test_addresses_are_open_to_requests_without_a_csrf_token(): void
    {
        // Outside of tests Laravel checks the token of every other POST
        $this->app['env'] = 'production';

        $this->deliver($this->checkout($this->productOfA), $this->a)->assertOk();
        $this->deliver($this->checkout($this->productOfA), secret: 'whsec_old')->assertOk();
    }

    public function test_connection_names_its_address(): void
    {
        $this->assertSame(url("/webhooks/stripe/{$this->a->webhook_key}"), $this->a->webhookUrl());
    }

    public function test_event_is_checked_with_the_secret_of_its_connection(): void
    {
        $this->deliver($this->checkout($this->productOfA), $this->a)->assertOk();

        $this->assertSame($this->a->id, StripeTransaction::sole()->stripe_connection_id);
        $this->assertSame($this->productOfA->id, StripeTransaction::sole()->stripe_product_id);
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_event_signed_for_another_connection_is_refused(): void
    {
        $this->deliver($this->checkout($this->productOfA), $this->b, 'whsec_a')->assertStatus(400);

        $this->assertSame(0, StripeTransaction::count());
        $this->assertSame(0, RevenueEvent::count());
        $this->assertNull($this->b->fresh()->last_event_at);
    }

    public function test_old_address_reaches_the_first_connection(): void
    {
        $this->deliver($this->checkout($this->productOfA), secret: 'whsec_old')->assertOk();

        $this->assertSame($this->a->id, StripeTransaction::sole()->stripe_connection_id);
    }

    public function test_unknown_address_and_disconnected_connection_are_not_found(): void
    {
        $unknown = (new StripeConnection)->forceFill(['webhook_key' => 'nobody', 'webhook_secret' => 'whsec_a']);
        $this->deliver($this->checkout($this->productOfA), $unknown)->assertNotFound();

        $this->a->update(['disconnected_at' => now()]);
        $this->deliver($this->checkout($this->productOfA), $this->a)->assertNotFound();

        $this->assertSame(0, StripeTransaction::count());
    }

    public function test_connection_without_an_api_key_still_takes_its_events(): void
    {
        $this->a->update(['secret_key' => null]);

        $this->deliver($this->checkout($this->productOfA), $this->a)->assertOk();

        $this->assertSame(1, StripeTransaction::count());
    }

    public function test_bad_signature_is_refused_even_when_nothing_of_the_connection_can_be_read(): void
    {
        DB::table('stripe_connections')->where('id', $this->a->id)
            ->update(['secret_key' => 'unreadable', 'webhook_secret' => 'unreadable']);

        $this->deliver($this->checkout($this->productOfA), $this->a)->assertStatus(400);
    }

    public function test_session_naming_a_product_of_another_connection_does_not_sell_it(): void
    {
        $this->deliver($this->checkout($this->productOfB), $this->a)->assertOk();

        $this->assertSame(0, StripeTransaction::where('stripe_product_id', $this->productOfB->id)->count());
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_refund_does_not_touch_a_payment_of_another_connection(): void
    {
        $this->deliver($this->checkout($this->productOfB), $this->b)->assertOk();
        $before = StripeTransaction::sole()->getAttributes();

        $this->deliver($this->refund(), $this->a)->assertOk();

        $this->assertSame($before, StripeTransaction::sole()->getAttributes());
        $this->assertSame(0, RevenueEvent::query()->refunds()->count());

        $this->deliver($this->refund(), $this->b)->assertOk();
        $this->assertSame(1000, StripeTransaction::sole()->amount_refunded);
    }

    public function test_last_event_time_is_kept(): void
    {
        $this->travelTo(now()->startOfSecond());
        $changed = $this->a->updated_at->toDateTimeString();
        $event = $this->event('evt_1', 'customer.created', ['id' => 'cus_1', 'object' => 'customer']);

        $this->travel(5)->seconds();
        $first = now();
        $this->deliver($event, $this->a)->assertOk();
        $this->assertEquals($first, $this->a->fresh()->last_event_at);

        $this->travel(59)->seconds();
        $this->deliver($event, $this->a)->assertOk();
        $this->assertEquals($first, $this->a->fresh()->last_event_at);

        $this->travel(1)->seconds();
        $this->deliver($event, $this->a)->assertOk();
        $this->assertEquals(now(), $this->a->fresh()->last_event_at);

        $this->assertSame($changed, $this->a->fresh()->updated_at->toDateTimeString());
        $this->assertNull($this->b->fresh()->last_event_at);
    }

    // --- Helpers ---

    private function product(StripeConnection $connection): StripeProduct
    {
        return StripeProduct::create([
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $connection->id,
            'name' => 'Course',
            'price' => 1000,
            'currency' => 'PLN',
        ]);
    }

    private function checkout(StripeProduct $product): array
    {
        return $this->event('evt_1', 'checkout.session.completed', [
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 1000,
            'currency' => 'pln',
            'payment_intent' => 'pi_1',
            'payment_status' => 'paid',
            'metadata' => ['netsendo_product_id' => (string) $product->id],
        ]);
    }

    private function refund(): array
    {
        return $this->event('evt_2', 'charge.refunded', [
            'id' => 'ch_1',
            'object' => 'charge',
            'amount' => 1000,
            'amount_captured' => 1000,
            'amount_refunded' => 1000,
            'captured' => true,
            'currency' => 'pln',
            'payment_intent' => 'pi_1',
            'refunded' => true,
            'status' => 'succeeded',
        ]);
    }
}
