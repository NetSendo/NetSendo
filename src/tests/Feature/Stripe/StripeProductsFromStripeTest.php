<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ReconcileStripeConnection;
use App\Models\StripeConnection;
use App\Models\StripeProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * Products that exist in the Stripe account are brought into NetSendo, all of them or the
 * chosen ones. A product made in Stripe stays Stripe's: pages already sell it through
 * Stripe's own links, so NetSendo changes and archives nothing of it there.
 */
class StripeProductsFromStripeTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    private StripeConnection $connection;

    /** @var list<array> what Stripe has, newest first as Stripe lists */
    private array $products = [];

    /** @var list<array> */
    private array $prices = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([ReconcileStripeConnection::class]);
        $this->owner = User::factory()->create();
        $this->connection = $this->stripeConnection(['user_id' => $this->owner->id]);
        $this->stripeHas('prod_course', 'Course', 'price_course', 19900);
        $this->stripeHas('prod_book', 'Book', 'price_book', 4900);
        $this->stripeLists();
    }

    // --- What Stripe has ---

    public function test_the_catalogue_lists_the_products_of_stripe_with_their_price(): void
    {
        $this->product(['stripe_product_id' => 'prod_book', 'name' => 'Book']);

        $catalogue = $this->catalogue()->assertOk()->json();

        $this->assertSame([
            [
                'stripe_product_id' => 'prod_course', 'name' => 'Course', 'description' => null,
                'price' => 19900, 'currency' => 'PLN', 'type' => 'one_time', 'prices_count' => 1,
                'in_netsendo' => false,
            ],
            [
                'stripe_product_id' => 'prod_book', 'name' => 'Book', 'description' => null,
                'price' => 4900, 'currency' => 'PLN', 'type' => 'one_time', 'prices_count' => 1,
                'in_netsendo' => true,
            ],
        ], $catalogue['products']);
        $this->assertSame(0, $catalogue['without_price']);
        $this->assertSame(0, StripeProduct::where('stripe_product_id', 'prod_course')->count());
    }

    public function test_every_page_of_products_and_prices_is_read(): void
    {
        $this->products = $this->prices = [];
        foreach (range(1, 5) as $i) {
            $this->stripeHas("prod_{$i}", "Product {$i}", "price_{$i}", 1000 * $i);
        }
        $this->stripeLists(perPage: 2);

        $response = $this->catalogue();
        $this->assertSame(200, $response->status(), $response->getContent());
        $catalogue = $response->json();

        $this->assertCount(5, $catalogue['products']);
        $this->assertSame([1000, 2000, 3000, 4000, 5000], array_column($catalogue['products'], 'price'));
        $this->assertCount(3, $this->asked('/v1/products'));
        $this->assertCount(3, $this->asked('/v1/prices'));
        foreach ([...$this->asked('/v1/products'), ...$this->asked('/v1/prices')] as $asked) {
            $this->assertSame(['true', 100], [$asked['active'], $asked['limit']]);
        }
    }

    public function test_a_subscription_and_a_product_without_a_price_are_told_apart(): void
    {
        $this->stripeHas('prod_club', 'Club', 'price_club', 9900, recurring: true);
        $this->products[] = ['id' => 'prod_bare', 'object' => 'product', 'name' => 'Bare', 'description' => null, 'default_price' => null, 'metadata' => []];
        $this->stripeLists();

        $catalogue = $this->catalogue()->json();

        $this->assertSame(
            ['prod_course' => 'one_time', 'prod_book' => 'one_time', 'prod_club' => 'subscription'],
            array_column($catalogue['products'], 'type', 'stripe_product_id')
        );
        $this->assertSame(1, $catalogue['without_price']);
    }

    public function test_the_default_price_is_the_price_of_a_product_with_several(): void
    {
        $this->prices[] = ['id' => 'price_course_sale', 'object' => 'price', 'product' => 'prod_course', 'unit_amount' => 9900, 'currency' => 'pln', 'recurring' => null];
        $this->products[0]['default_price'] = 'price_course';
        $this->stripeLists();

        $course = $this->catalogue()->json('products.0');
        $this->bringIn(['prod_course']);

        $this->assertSame([19900, 2], [$course['price'], $course['prices_count']]);
        $this->assertSame('price_course', StripeProduct::sole()->stripe_price_id);
        $this->assertSame(19900, StripeProduct::sole()->price);
    }

    public function test_catalogue_of_another_accounts_connection_is_refused(): void
    {
        $foreign = $this->stripeConnection();
        $this->noStripeCalls();

        $this->actingAs($this->owner)
            ->getJson(route('settings.stripe-products.catalogue', ['stripe_connection_id' => $foreign->id]))
            ->assertStatus(422);
    }

    public function test_catalogue_says_when_stripe_cannot_be_asked(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(401));

        $this->catalogue()->assertStatus(422)->assertJsonStructure(['error']);
    }

    // --- Bringing in ---

    public function test_only_the_chosen_products_are_brought_in(): void
    {
        $this->bringIn(['prod_book'])->assertSessionHasNoErrors();

        $product = StripeProduct::sole();
        $this->assertSame(
            ['prod_book', 'price_book', 'Book', 4900, 'PLN', 'one_time', $this->connection->id, $this->owner->id],
            [
                $product->stripe_product_id, $product->stripe_price_id, $product->name, $product->price,
                $product->currency, $product->type, $product->stripe_connection_id, $product->user_id,
            ]
        );
    }

    public function test_without_a_choice_every_product_is_brought_in(): void
    {
        $this->bringIn()->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['prod_course', 'prod_book'], StripeProduct::pluck('stripe_product_id')->all());
    }

    public function test_a_chosen_product_stripe_no_longer_lists_is_left_out(): void
    {
        $this->bringIn(['prod_book', 'prod_gone'])->assertSessionHasNoErrors();

        $this->assertSame(['prod_book'], StripeProduct::pluck('stripe_product_id')->all());
    }

    public function test_an_empty_choice_brings_nothing_in(): void
    {
        $this->actingAs($this->owner)
            ->post(route('settings.stripe-products.sync'), ['stripe_connection_id' => $this->connection->id, 'products' => []])
            ->assertSessionHasErrors('products');

        $this->assertSame(0, StripeProduct::count());
    }

    public function test_bringing_in_again_brings_the_product_up_to_date_and_makes_no_second_one(): void
    {
        $this->bringIn(['prod_book']);
        $this->products[1]['name'] = 'Book, second edition';
        $this->prices[1]['unit_amount'] = 5900;
        $this->stripeLists();

        $this->bringIn(['prod_book']);

        $product = StripeProduct::sole();
        $this->assertSame(['Book, second edition', 5900], [$product->name, $product->price]);
    }

    public function test_a_product_deleted_in_netsendo_comes_back_when_chosen(): void
    {
        $this->bringIn(['prod_book']);
        StripeProduct::sole()->delete();

        $this->bringIn(['prod_book']);

        $this->assertSame(1, StripeProduct::count());
        $this->assertTrue(StripeProduct::sole()->is_active);
    }

    public function test_the_payments_of_the_last_days_are_compared_after_products_came_in(): void
    {
        $this->bringIn(['prod_book']);

        Queue::assertPushed(ReconcileStripeConnection::class, fn (ReconcileStripeConnection $job) => $job->connectionId === $this->connection->id);
    }

    public function test_nothing_is_compared_when_no_product_came_in(): void
    {
        $this->bringIn(['prod_gone']);

        Queue::assertNotPushed(ReconcileStripeConnection::class);
    }

    // --- Whose product it is ---

    public function test_a_product_made_in_stripe_is_marked_and_netsendos_own_is_not(): void
    {
        $own = $this->product(['stripe_product_id' => 'prod_course', 'name' => 'Course']);
        $this->products[0]['metadata'] = ['netsendo_user_id' => (string) $this->owner->id];
        // Brought in by an older NetSendo, which did not keep where a product was made
        $older = $this->product(['stripe_product_id' => 'prod_book', 'name' => 'Book']);
        $this->stripeHas('prod_new', 'New', 'price_new', 1000);
        $this->stripeLists();

        $this->bringIn();

        $this->assertFalse($own->fresh()->managed_in_stripe);
        $this->assertTrue($older->fresh()->managed_in_stripe);
        $this->assertTrue(StripeProduct::where('stripe_product_id', 'prod_new')->sole()->managed_in_stripe);
    }

    public function test_a_product_made_in_stripe_is_not_changed_there(): void
    {
        $this->bringIn(['prod_book']);
        $product = StripeProduct::sole();
        $this->noStripeCalls();

        $this->actingAs($this->owner)
            ->put(route('settings.stripe-products.update', $product), [
                'name' => 'Another name', 'description' => 'Another', 'price' => 100, 'currency' => 'EUR', 'is_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame(['Book', 4900, 'PLN', 'price_book'], [$product->name, $product->price, $product->currency, $product->stripe_price_id]);
        $this->assertFalse($product->is_active);
    }

    public function test_deleting_a_product_made_in_stripe_leaves_it_in_stripe(): void
    {
        $this->bringIn(['prod_book']);
        $product = StripeProduct::sole();
        $this->noStripeCalls();

        $this->actingAs($this->owner)
            ->delete(route('settings.stripe-products.destroy', $product))
            ->assertSessionHasNoErrors();

        $this->assertSoftDeleted($product);
    }

    public function test_the_products_screen_says_which_products_are_stripes(): void
    {
        $this->bringIn(['prod_book']);
        $this->product(['stripe_product_id' => 'prod_own', 'name' => 'Own']);

        $this->actingAs($this->owner)
            ->get(route('settings.stripe-products.index'))
            ->assertInertia(fn ($page) => $page
                ->where('products', fn ($products) => collect($products)->pluck('managed_in_stripe', 'name')->sortKeys()->all()
                    === ['Book' => true, 'Own' => false]));
    }

    // --- Helpers ---

    private function catalogue(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)
            ->getJson(route('settings.stripe-products.catalogue', ['stripe_connection_id' => $this->connection->id]));
    }

    /** @param list<string>|null $products the chosen ones, or null for all */
    private function bringIn(?array $products = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->post(
            route('settings.stripe-products.sync'),
            ['stripe_connection_id' => $this->connection->id] + ($products === null ? [] : ['products' => $products])
        );
    }

    private function product(array $attributes = []): StripeProduct
    {
        return StripeProduct::create($attributes + [
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $this->connection->id,
            'stripe_price_id' => 'price_old',
            'name' => 'Product',
            'price' => 1000,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
        ]);
    }

    private function stripeHas(string $id, string $name, string $priceId, int $amount, bool $recurring = false): void
    {
        $this->products[] = ['id' => $id, 'object' => 'product', 'name' => $name, 'description' => null, 'default_price' => null, 'metadata' => []];
        $this->prices[] = [
            'id' => $priceId, 'object' => 'price', 'product' => $id, 'unit_amount' => $amount, 'currency' => 'pln',
            'recurring' => $recurring ? ['interval' => 'month'] : null,
        ];
    }

    /** Stripe lists its products and its prices, a page at a time. */
    private function stripeLists(int $perPage = 100): void
    {
        $this->stripeRequests = [];
        $this->stripeAnswers(function (string $method, string $url, array $params) use ($perPage) {
            $path = parse_url($url, PHP_URL_PATH);
            $all = match ($path) {
                '/v1/products' => $this->products,
                '/v1/prices' => $this->prices,
                default => $this->fail("Stripe was asked for {$url}"),
            };
            $after = $params['starting_after'] ?? null;
            $from = $after === null ? 0 : array_search($after, array_column($all, 'id'), true) + 1;

            // The library asks for the next page at the address the list names
            return [json_encode([
                'object' => 'list',
                'url' => $path,
                'data' => array_slice($all, $from, $perPage),
                'has_more' => $from + $perPage < count($all),
            ]), 200, []];
        });
    }

    /** @return list<array> the parameters of the requests to a path */
    private function asked(string $path): array
    {
        return array_values(array_map(
            fn (array $request) => $request['params'],
            array_filter($this->stripeRequests, fn (array $request) => parse_url($request['url'], PHP_URL_PATH) === $path)
        ));
    }
}
