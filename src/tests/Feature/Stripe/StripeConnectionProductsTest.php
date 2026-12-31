<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ReconcileStripeConnection;
use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\StripeTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * A product is sold on one Stripe connection of the account, and everything
 * asked of Stripe about it is asked with the key of that connection.
 */
class StripeConnectionProductsTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    // --- Creating ---

    public function test_product_is_created_on_the_chosen_connection(): void
    {
        $this->connection('sk_test_A');
        $b = $this->connection('sk_test_B');
        $this->stripeCreates();

        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.store'), $this->form(['stripe_connection_id' => $b->id]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.stripe-products.index'));

        $this->assertSame(['sk_test_B', 'sk_test_B'], $this->keysUsed());
        $this->assertSame($b->id, StripeProduct::sole()->stripe_connection_id);
    }

    public function test_connection_may_be_left_out_when_the_account_has_one(): void
    {
        $connection = $this->connection('sk_test_A');
        $this->stripeCreates();

        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.store'), $this->form())
            ->assertSessionHasNoErrors();

        $this->assertSame($connection->id, StripeProduct::sole()->stripe_connection_id);
    }

    public function test_connection_has_to_be_named_when_the_account_has_two(): void
    {
        $this->connection('sk_test_A');
        $this->connection('sk_test_B');

        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.store'), $this->form())
            ->assertSessionHasErrors(['stripe_connection_id' => __('stripe.connection_missing')]);

        $this->assertSame(0, StripeProduct::count());
    }

    public function test_connection_of_another_account_is_refused(): void
    {
        $this->connection('sk_test_A');
        $foreign = $this->stripeConnection(['secret_key' => 'sk_test_other']);

        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.store'), $this->form(['stripe_connection_id' => $foreign->id]))
            ->assertSessionHasErrors('stripe_connection_id');

        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.sync'), ['stripe_connection_id' => $foreign->id])
            ->assertSessionHasErrors('stripe_connection_id');

        $this->assertSame([], $this->stripeRequests);
        $this->assertSame(0, StripeProduct::count());
    }

    public function test_team_member_uses_the_connections_of_the_account(): void
    {
        $connection = $this->connection('sk_test_A');
        $member = User::factory()->create();
        $member->forceFill(['admin_user_id' => $this->owner->id])->save();
        $this->stripeCreates();

        $this->actingAs($member)
            ->post(route('settings.stripe-products.store'), $this->form())
            ->assertSessionHasNoErrors();

        $product = StripeProduct::sole();
        $this->assertSame($member->id, $product->user_id);
        $this->assertSame($connection->id, $product->stripe_connection_id);
        $this->assertSame(['sk_test_A', 'sk_test_A'], $this->keysUsed());
    }

    public function test_products_screen_lists_the_connections_without_their_keys(): void
    {
        $connection = $this->connection('sk_test_A', ['name' => 'Shop']);
        $this->connection('sk_test_off', ['disconnected_at' => now()]);
        $this->stripeConnection();
        $this->product($connection);

        $this->withoutVite()->actingAs($this->owner)
            ->get(route('settings.stripe-products.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connections', [['id' => $connection->id, 'name' => 'Shop', 'livemode' => false]])
                ->where('products.0.connection_name', 'Shop'));
    }

    // --- Paying ---

    public function test_checkout_goes_to_the_connection_of_the_product(): void
    {
        $a = $this->connection('sk_test_A');
        $this->connection('sk_test_B');
        $once = $this->product($a);
        $monthly = $this->product($a, ['type' => 'subscription']);
        $this->stripeCreates();

        $this->get("/checkout/stripe/{$once->id}")->assertRedirect('https://checkout.stripe.test/cs_1');
        $this->get("/checkout/stripe/{$monthly->id}")->assertRedirect('https://checkout.stripe.test/cs_1');

        $this->assertSame(['sk_test_A', 'sk_test_A'], $this->keysUsed());

        $names = fn (StripeProduct $product) => [
            'netsendo_product_id' => $product->id,
            'netsendo_user_id' => $this->owner->id,
            'netsendo_connection_id' => $a->id,
        ];
        [$first, $second] = array_column($this->stripeRequests, 'params');

        $this->assertEquals($names($once), $first['metadata']);
        $this->assertEquals($names($once), $first['payment_intent_data']['metadata']);
        $this->assertArrayNotHasKey('subscription_data', $first);
        $this->assertEquals($names($monthly), $second['metadata']);
        $this->assertEquals($names($monthly), $second['subscription_data']['metadata']);
        $this->assertArrayNotHasKey('payment_intent_data', $second);
    }

    public function test_product_of_a_disconnected_connection_cannot_be_paid_for(): void
    {
        $product = $this->product($this->connection('sk_test_A', ['disconnected_at' => now()]));
        $without = $this->product(null);
        $keyless = $this->product($this->connection(null));

        $this->get("/checkout/stripe/{$product->id}")->assertNotFound();
        $this->get("/checkout/stripe/{$without->id}")->assertNotFound();
        $this->get("/checkout/stripe/{$keyless->id}")->assertNotFound();

        $this->assertSame([], $this->stripeRequests);
    }

    public function test_product_without_a_usable_connection_cannot_be_changed_in_stripe(): void
    {
        $product = $this->product($this->connection('sk_test_A', ['disconnected_at' => now()]));

        $this->actingAs($this->owner)
            ->put(route('settings.stripe-products.update', $product), $this->form(['name' => 'New']))
            ->assertSessionHasErrors(['error' => __('stripe.connection_missing')]);
        $this->actingAs($this->owner)
            ->delete(route('settings.stripe-products.destroy', $product))
            ->assertSessionHasErrors(['error' => __('stripe.connection_missing')]);
        $this->actingAs($this->owner)
            ->postJson(route('settings.stripe-products.checkout-url', $product))
            ->assertStatus(422)
            ->assertExactJson(['error' => __('stripe.connection_missing')]);

        $this->assertSame('Course', $product->fresh()->name);
        $this->assertNotSoftDeleted($product);
    }

    // --- Sync ---

    public function test_sync_reads_one_connection_and_marks_its_products(): void
    {
        // The comparison that follows asks Stripe too
        Queue::fake([ReconcileStripeConnection::class]);
        $a = $this->connection('sk_test_A');
        $b = $this->connection('sk_test_B');
        $untouched = $this->product($a, ['stripe_product_id' => 'prod_a']);
        $known = $this->product(null, ['stripe_product_id' => 'prod_known']);
        $this->stripeAnswers(function (string $method, string $url) {
            if (str_ends_with($url, '/v1/products')) {
                return $this->stripeList([
                    ['id' => 'prod_known', 'object' => 'product', 'name' => 'Known', 'description' => null],
                    ['id' => 'prod_new', 'object' => 'product', 'name' => 'New', 'description' => null],
                ]);
            }

            return $this->stripeList([
                ['id' => 'price_1', 'object' => 'price', 'product' => 'prod_known', 'unit_amount' => 1000, 'currency' => 'pln', 'recurring' => null],
                ['id' => 'price_2', 'object' => 'price', 'product' => 'prod_new', 'unit_amount' => 1000, 'currency' => 'pln', 'recurring' => null],
            ]);
        });

        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.sync'), ['stripe_connection_id' => $b->id])
            ->assertSessionHasNoErrors();

        // The prices and the products, each list once
        $this->assertSame(['sk_test_B', 'sk_test_B'], $this->keysUsed());
        $this->assertSame($b->id, $known->fresh()->stripe_connection_id);
        $this->assertSame($b->id, StripeProduct::where('stripe_product_id', 'prod_new')->sole()->stripe_connection_id);
        $this->assertSame($a->id, $untouched->fresh()->stripe_connection_id);
    }

    public function test_sync_without_a_connection_says_so(): void
    {
        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.sync'))
            ->assertSessionHasErrors(['stripe_connection_id' => __('stripe.connection_missing')]);
    }

    // --- Moved from the settings ---

    public function test_product_moved_from_the_old_settings_keeps_working_for_its_owner(): void
    {
        $connection = $this->connection('sk_test_A');
        // The settings were shared by the installation, so another account sold on them
        $other = User::factory()->create();
        $product = $this->product($connection, ['user_id' => $other->id]);
        $this->stripeCreates();

        $this->actingAs($other)
            ->postJson(route('settings.stripe-products.checkout-url', $product))
            ->assertOk()
            ->assertJson(['url' => 'https://checkout.stripe.test/cs_1']);
        $this->actingAs($other)
            ->put(route('settings.stripe-products.update', $product), $this->form(['name' => 'New', 'price' => 2000]))
            ->assertSessionHasNoErrors();
        $this->assertSame('New', $product->fresh()->name);
        $this->actingAs($other)
            ->delete(route('settings.stripe-products.destroy', $product))
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted($product);
        $this->assertSame(['sk_test_A'], array_values(array_unique($this->keysUsed())));

        $asked = count($this->stripeRequests);
        $this->actingAs($other)
            ->post(route('settings.stripe-products.store'), $this->form())
            ->assertSessionHasErrors(['stripe_connection_id' => __('stripe.connection_missing')]);
        $this->assertCount($asked, $this->stripeRequests);
    }

    // --- Old webhook address ---

    public function test_old_webhook_address_takes_events_for_the_legacy_connection(): void
    {
        $connection = $this->connection('sk_test_A', [
            'answers_legacy_url' => true,
            'webhook_secret' => 'whsec_keyed',
            'legacy_webhook_secret' => 'whsec_old',
        ]);
        $product = $this->product($connection);
        $event = $this->event('evt_1', 'checkout.session.completed', [
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'amount_total' => 1000,
            'currency' => 'pln',
            'payment_status' => 'paid',
            'metadata' => ['netsendo_product_id' => $product->id],
        ]);

        $this->deliver($event, secret: 'whsec_keyed')->assertStatus(400);
        $this->deliver($event, secret: 'whsec_old')->assertOk();

        $this->assertSame($connection->id, StripeTransaction::sole()->stripe_connection_id);
    }

    public function test_old_webhook_address_falls_back_to_the_secret_of_the_connection(): void
    {
        $this->connection('sk_test_A', ['answers_legacy_url' => true]);

        $this->deliver($this->event('evt_1', 'customer.created', ['id' => 'cus_1', 'object' => 'customer']))->assertOk();
    }

    public function test_old_webhook_address_is_gone_without_an_active_legacy_connection(): void
    {
        $this->connection('sk_test_A');
        $this->connection('sk_test_B', ['answers_legacy_url' => true, 'disconnected_at' => now()]);

        $this->deliver($this->event('evt_1', 'customer.created', ['id' => 'cus_1', 'object' => 'customer']))
            ->assertNotFound();
    }

    public function test_event_cannot_be_signed_for_a_connection_without_a_secret(): void
    {
        $this->connection('sk_test_A', ['answers_legacy_url' => true, 'webhook_secret' => null]);

        $this->deliver($this->event('evt_1', 'customer.created', ['id' => 'cus_1', 'object' => 'customer']), secret: '')
            ->assertStatus(400);
    }

    // --- Helpers ---

    private function connection(?string $key, array $attributes = []): StripeConnection
    {
        return $this->stripeConnection($attributes + ['user_id' => $this->owner->id, 'secret_key' => $key]);
    }

    private function product(?StripeConnection $connection, array $attributes = []): StripeProduct
    {
        return StripeProduct::create($attributes + [
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $connection?->id,
            'stripe_product_id' => 'prod_1',
            'stripe_price_id' => 'price_1',
            'name' => 'Course',
            'price' => 1000,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
        ]);
    }

    private function form(array $values = []): array
    {
        return $values + ['name' => 'Course', 'price' => 1000, 'currency' => 'PLN', 'type' => 'one_time'];
    }

    /** Stripe accepts whatever is created or changed. */
    private function stripeCreates(): void
    {
        $this->stripeAnswers(function (string $method, string $url) {
            $object = match (true) {
                str_contains($url, '/checkout/sessions') => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/cs_1'],
                str_contains($url, '/prices') => ['id' => 'price_2', 'object' => 'price'],
                default => ['id' => 'prod_1', 'object' => 'product'],
            };

            return [json_encode($object), 200, []];
        });
    }

    /** The key each request to Stripe was made with, in order. */
    private function keysUsed(): array
    {
        return array_map(function (array $request) {
            $header = current(preg_grep('/^Authorization:/', $request['headers']));

            return str_replace('Authorization: Bearer ', '', $header);
        }, $this->stripeRequests);
    }
}
