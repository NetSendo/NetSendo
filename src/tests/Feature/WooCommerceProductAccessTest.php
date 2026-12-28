<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WooCommerceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #145: a shop was shown as connected and its connection test passed, yet the product
 * picker answered HTTP 500 with the shop's own words, "Sorry, you cannot list resources".
 *
 * The test asked the shop for the index of its API, which WooCommerce gives to anyone, with or
 * without a key, and ignored the refusal of the one request that did need the key. Whether
 * products could be read was never checked. Two things lead there with a shop that works: a key
 * the shop does not know (WooCommerce then treats the request as anonymous, without saying so),
 * and a shop address that redirects between "www" and the bare domain (the HTTP client drops the
 * key when the host changes).
 *
 * The shops below answer the way WooCommerce does: see `wooCommerce()`.
 */
class WooCommerceProductAccessTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'ck_reader_0123456789abcdef';
    private const SECRET = 'cs_reader_fedcba9876543210';

    /** The shops that exist, by host. A test changes one to stand for a change made in the shop. */
    private array $shops = [];

    /** Every request that left NetSendo: where it went and which key travelled with it. */
    private array $requests = [];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->answer($request));

        $this->user = User::factory()->create();
    }

    // ---------------------------------------------------------------------------------------
    // The product listing of the template builder
    // ---------------------------------------------------------------------------------------

    public function test_a_read_only_key_lists_the_products_of_the_shop(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $response = $this->listProducts($this->user, ['store_id' => $store->id, 'per_page' => 2, 'page' => 1]);

        $response->assertOk()->assertJson([
            'success' => true,
            'connected' => true,
            'total' => 3,
            'total_pages' => 2,
            'has_more' => true,
            'store_id' => $store->id,
        ]);
        $this->assertSame(['Product 1', 'Product 2'], array_column($response->json('products'), 'name'));
        $this->assertSame(49.99, (float) $response->json('products.0.price'));
    }

    public function test_an_empty_catalogue_is_an_empty_list_and_not_an_error(): void
    {
        $this->shops['shop.test'] = ['products' => []];
        $store = $this->connectedStore($this->user);

        $this->listProducts($this->user, ['store_id' => $store->id])
            ->assertOk()
            ->assertJson(['success' => true, 'products' => [], 'total' => 0, 'total_pages' => 0, 'has_more' => false]);
    }

    public function test_a_key_the_shop_does_not_know_is_a_clear_refusal_and_not_a_server_error(): void
    {
        // The case of the issue: the shop answers 401 "you cannot list resources"
        $this->shops['shop.test'] = ['key' => 'ck_another_key', 'products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $response = $this->listProducts($this->user, ['store_id' => $store->id, 'per_page' => 2, 'page' => 1]);

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'connected' => true,
            'reason' => 'not_authenticated',
        ]);
        $this->assertStringStartsWith(__('settings.woocommerce.errors.not_authenticated'), $response->json('message'));
        $this->assertStringContainsString('HTTP 401, woocommerce_rest_cannot_view', $response->json('message'));
        $this->assertNothingSecretIn($response);
    }

    public function test_a_key_of_a_user_who_may_not_read_products_is_told_apart_from_an_unknown_key(): void
    {
        // WooCommerce knows the key, but it belongs to a customer account: 403, not 401
        $this->shops['shop.test'] = ['role' => 'customer', 'products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $response = $this->listProducts($this->user, ['store_id' => $store->id]);

        $response->assertStatus(422)->assertJson(['success' => false, 'reason' => 'no_permission']);
        $this->assertStringStartsWith(__('settings.woocommerce.errors.no_permission'), $response->json('message'));
        $this->assertNothingSecretIn($response);
    }

    #[DataProvider('rejectedKeys')]
    public function test_a_key_the_shop_rejects_outright_says_so(array $shop): void
    {
        $this->shops['shop.test'] = $shop + ['products' => $this->catalogue(1)];
        $store = $this->connectedStore($this->user);

        $response = $this->listProducts($this->user, ['store_id' => $store->id]);

        $response->assertStatus(422)->assertJson(['success' => false, 'reason' => 'key_rejected']);
        $this->assertNothingSecretIn($response);
    }

    public static function rejectedKeys(): array
    {
        return [
            'the secret does not belong to the key' => [['secret' => 'cs_some_other_secret']],
            'a write-only key' => [['permissions' => 'write']],
        ];
    }

    public function test_a_redirect_between_www_and_the_bare_domain_keeps_the_key(): void
    {
        // The shop is saved with "www", its server sends everything to the bare domain
        $this->shops['www.shop.test'] = ['redirect' => 'https://shop.test'];
        $this->shops['shop.test'] = ['products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user, 'https://www.shop.test');

        $response = $this->listProducts($this->user, ['store_id' => $store->id, 'per_page' => 2, 'page' => 1]);

        $response->assertOk()->assertJson(['success' => true, 'total' => 3]);
        $this->assertSame(['Product 1', 'Product 2'], array_column($response->json('products'), 'name'));

        $this->assertSame(
            [
                ['https://www.shop.test', '/wp-json/wc/v3/products', self::KEY . ':' . self::SECRET],
                ['https://shop.test', '/wp-json/wc/v3/products', self::KEY . ':' . self::SECRET],
            ],
            array_map(fn ($r) => [$r['origin'], $r['path'], $r['credentials']], $this->requests),
        );
        // The redirected request is the same question, not a shorter one
        $this->assertSame($this->requests[0]['query'], $this->requests[1]['query']);
        $this->assertStringContainsString('per_page=2', $this->requests[1]['query']);
    }

    #[DataProvider('foreignRedirects')]
    public function test_a_redirect_to_another_site_never_gets_the_key(string $storeUrl, string $from, string $to): void
    {
        $this->shops[$from] = ['redirect' => $to];
        $this->shops[parse_url($to, PHP_URL_HOST)] = ['products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user, $storeUrl);

        $response = $this->listProducts($this->user, ['store_id' => $store->id]);

        $response->assertStatus(422)->assertJson(['success' => false, 'reason' => 'redirected']);
        $this->assertStringContainsString($to, $response->json('message'));
        $this->assertNothingSecretIn($response);

        // One request, to the address the user entered; nothing followed the redirect
        $this->assertCount(1, $this->requests);
        $this->assertSame($storeUrl, $this->requests[0]['origin']);
    }

    public static function foreignRedirects(): array
    {
        return [
            'another domain' => ['https://shop.test', 'shop.test', 'https://elsewhere.test'],
            'another subdomain' => ['https://shop.test', 'shop.test', 'https://cdn.shop.test'],
            'from https down to http' => ['https://www.shop.test', 'www.shop.test', 'http://shop.test'],
        ];
    }

    public function test_a_shop_that_does_not_answer_in_time_is_a_timeout_not_a_refusal(): void
    {
        $this->shops['shop.test'] = [
            'connection_error' => 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received '
                . '(see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://shop.test/wp-json/wc/v3/products?page=1',
        ];
        $store = $this->connectedStore($this->user);

        $response = $this->listProducts($this->user, ['store_id' => $store->id]);

        $response->assertStatus(504)->assertJson(['success' => false, 'connected' => true, 'reason' => 'timeout']);
        $this->assertSame(__('settings.woocommerce.errors.timeout'), $response->json('message'));
        // Nothing of the HTTP client's own message: no address of the request, no library names
        $this->assertStringNotContainsString('cURL', $response->getContent());
        $this->assertStringNotContainsString('wp-json', $response->getContent());
        $this->assertNothingSecretIn($response);
    }

    public function test_a_shop_that_cannot_be_reached_is_told_apart_from_a_refused_key(): void
    {
        // No such host
        $store = $this->connectedStore($this->user, 'https://gone.test');

        $response = $this->listProducts($this->user, ['store_id' => $store->id]);

        $response->assertStatus(502)->assertJson(['success' => false, 'reason' => 'unreachable']);
        $this->assertSame(__('settings.woocommerce.errors.unreachable'), $response->json('message'));
    }

    #[DataProvider('answersThatAreNotWooCommerce')]
    public function test_an_answer_that_is_not_from_woocommerce_is_named_for_what_it_is(array $raw, int $status, string $reason): void
    {
        $this->shops['shop.test'] = ['raw' => $raw];
        $store = $this->connectedStore($this->user);

        $response = $this->listProducts($this->user, ['store_id' => $store->id]);

        $response->assertStatus($status)->assertJson(['success' => false, 'reason' => $reason]);
        // The page the shop sent is not passed on
        $this->assertStringNotContainsString('<html', $response->getContent());
    }

    public static function answersThatAreNotWooCommerce(): array
    {
        return [
            'a firewall page' => [[403, '<html><body>Access denied</body></html>'], 422, 'blocked'],
            'password protection of the whole site' => [[401, '<html><body>Authorization Required</body></html>'], 422, 'blocked'],
            'no REST API at this address' => [[404, '<html><body>Not found</body></html>'], 422, 'not_found'],
            'a page instead of data' => [[200, '<html><body>Maintenance</body></html>'], 422, 'invalid_response'],
            'the shop itself fails' => [[503, '<html><body>Service unavailable</body></html>'], 502, 'shop_error'],
        ];
    }

    public function test_store_id_picks_the_shop_its_address_and_its_own_key(): void
    {
        $this->shops['toys.test'] = ['key' => 'ck_toys', 'secret' => 'cs_toys', 'products' => $this->catalogue(2, 'Toy')];
        $this->shops['books.test'] = ['key' => 'ck_books', 'secret' => 'cs_books', 'products' => $this->catalogue(2, 'Book')];

        $toys = $this->connectedStore($this->user, 'https://toys.test', ['consumer_key' => 'ck_toys', 'consumer_secret' => 'cs_toys', 'is_default' => true]);
        $books = $this->connectedStore($this->user, 'https://books.test', ['consumer_key' => 'ck_books', 'consumer_secret' => 'cs_books', 'is_default' => false]);

        $response = $this->listProducts($this->user, ['store_id' => $books->id]);

        $response->assertOk()->assertJson(['success' => true, 'store_id' => $books->id]);
        $this->assertSame(['Book 1', 'Book 2'], array_column($response->json('products'), 'name'));
        $this->assertSame([['https://books.test', 'ck_books:cs_books']], $this->sentTo());

        // Without store_id: the default shop of the account, again with its own key
        $this->requests = [];
        $response = $this->listProducts($this->user);

        $response->assertOk()->assertJson(['store_id' => $toys->id]);
        $this->assertSame(['Toy 1', 'Toy 2'], array_column($response->json('products'), 'name'));
        $this->assertSame([['https://toys.test', 'ck_toys:cs_toys']], $this->sentTo());
    }

    public function test_a_shop_of_another_account_cannot_be_read_or_tested(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $stranger = User::factory()->create();

        // The product endpoints: as if there were no shop at all, and nothing is asked of the shop
        $this->listProducts($stranger, ['store_id' => $store->id])
            ->assertOk()
            ->assertJson(['success' => false, 'connected' => false])
            ->assertJsonMissingPath('products');
        $this->actingAs($stranger)->getJson("/api/templates/products/woocommerce/categories?store_id={$store->id}")
            ->assertJson(['success' => false, 'categories' => []]);
        $this->actingAs($stranger)->getJson("/api/templates/products/woocommerce/1?store_id={$store->id}")
            ->assertStatus(400)->assertJson(['success' => false]);
        $this->actingAs($stranger)->getJson("/api/templates/products/woocommerce/1/variations?store_id={$store->id}")
            ->assertStatus(400)->assertJson(['success' => false]);

        // The connection test and the status of the shop
        $this->actingAs($stranger)->postJson('/settings/woocommerce/test', ['store_id' => $store->id])
            ->assertJson(['success' => false, 'error' => __('settings.woocommerce.store_not_found')]);
        $this->actingAs($stranger)->getJson('/api/templates/products/connection-status')
            ->assertJson(['connected' => false, 'stores' => []]);

        $this->assertSame([], $this->requests, 'A request left for a shop of another account');
        $this->assertNotNull($store->fresh()->connection_verified_at);
    }

    public function test_a_stranger_with_a_shop_of_their_own_still_gets_only_their_own(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(2, 'Mine')];
        $this->shops['theirs.test'] = ['key' => 'ck_theirs', 'secret' => 'cs_theirs', 'products' => $this->catalogue(2, 'Theirs')];

        $mine = $this->connectedStore($this->user);
        $stranger = User::factory()->create();
        $theirs = $this->connectedStore($stranger, 'https://theirs.test', ['consumer_key' => 'ck_theirs', 'consumer_secret' => 'cs_theirs']);

        // Asking for my shop by its id does not fall back to their own default either
        $this->listProducts($stranger, ['store_id' => $mine->id])->assertJson(['connected' => false]);
        $this->assertSame([], $this->requests);

        $response = $this->listProducts($stranger, ['store_id' => $theirs->id]);
        $this->assertSame(['Theirs 1', 'Theirs 2'], array_column($response->json('products'), 'name'));
        $this->assertSame([['https://theirs.test', 'ck_theirs:cs_theirs']], $this->sentTo());
    }

    public function test_a_refusal_is_not_remembered_once_the_key_works_the_list_does(): void
    {
        $this->shops['shop.test'] = ['key' => 'ck_another_key', 'products' => $this->catalogue(2)];
        $store = $this->connectedStore($this->user);

        $this->listProducts($this->user, ['store_id' => $store->id])->assertStatus(422);

        // The owner of the shop creates the key NetSendo has
        $this->shops['shop.test']['key'] = self::KEY;

        $this->listProducts($this->user, ['store_id' => $store->id])->assertOk()->assertJson(['success' => true, 'total' => 2]);
    }

    public function test_after_the_address_and_the_key_change_nothing_of_the_old_shop_is_served(): void
    {
        $this->shops['old.test'] = ['products' => $this->catalogue(2, 'Old')];
        $this->shops['new.test'] = ['key' => 'ck_new', 'secret' => 'cs_new', 'products' => $this->catalogue(2, 'New')];
        $store = $this->connectedStore($this->user, 'https://old.test');

        $first = $this->listProducts($this->user, ['store_id' => $store->id]);
        $this->assertSame(['Old 1', 'Old 2'], array_column($first->json('products'), 'name'));

        $this->actingAs($this->user)->from('/settings/woocommerce')->put("/settings/woocommerce/{$store->id}", [
            'name' => 'Shop',
            'store_url' => 'https://new.test',
            'consumer_key' => 'ck_new',
            'consumer_secret' => 'cs_new',
        ])->assertSessionHas('success');

        $this->requests = [];
        $second = $this->listProducts($this->user, ['store_id' => $store->id]);

        $this->assertSame(['New 1', 'New 2'], array_column($second->json('products'), 'name'));
        $this->assertSame([['https://new.test', 'ck_new:cs_new']], $this->sentTo());
    }

    #[DataProvider('otherProductEndpoints')]
    public function test_the_other_product_endpoints_answer_a_refusal_the_same_way(string $path): void
    {
        $this->shops['shop.test'] = ['key' => 'ck_another_key', 'products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $response = $this->actingAs($this->user)->getJson("/api/templates/products/woocommerce{$path}?store_id={$store->id}");

        $response->assertStatus(422)->assertJson(['success' => false, 'reason' => 'not_authenticated']);
        $this->assertStringStartsWith(__('settings.woocommerce.errors.not_authenticated'), $response->json('message'));
        $this->assertNothingSecretIn($response);
    }

    public static function otherProductEndpoints(): array
    {
        return [
            'categories' => ['/categories'],
            'one product' => ['/1'],
            'variations of a product' => ['/1/variations'],
        ];
    }

    public function test_a_product_the_shop_does_not_have_is_not_found_and_variations_are_read(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $this->actingAs($this->user)->getJson("/api/templates/products/woocommerce/999?store_id={$store->id}")
            ->assertStatus(404)
            ->assertJson(['success' => false, 'message' => __('template_builder.product_not_found')]);

        // Product 2 of the fake shop is a variable one
        $response = $this->actingAs($this->user)->getJson("/api/templates/products/woocommerce/2/variations?store_id={$store->id}");

        $response->assertOk()->assertJson(['success' => true, 'is_variable' => true]);
        $this->assertSame(['Product 2 - Red', 'Product 2 - Blue'], array_column($response->json('variations'), 'name'));
    }

    // ---------------------------------------------------------------------------------------
    // The connection test and the "connected" status it sets
    // ---------------------------------------------------------------------------------------

    public function test_the_connection_test_fails_when_products_cannot_be_read_though_the_api_index_answers(): void
    {
        // What every shop does for a key it does not know: the index of the API is public
        $this->shops['shop.test'] = ['key' => 'ck_another_key', 'products' => $this->catalogue(3)];
        $store = $this->connectedStore($this->user);

        $response = $this->actingAs($this->user)->postJson('/settings/woocommerce/test', ['store_id' => $store->id]);

        $response->assertOk()->assertJson(['success' => false, 'reason' => 'not_authenticated', 'is_connected' => false]);
        $this->assertStringStartsWith(__('settings.woocommerce.errors.not_authenticated'), $response->json('error'));
        $this->assertNothingSecretIn($response);

        // "Connected" no longer says more than the test found
        $this->assertFalse($store->fresh()->isConnected());
        $this->actingAs($this->user)->getJson('/api/templates/products/connection-status')->assertJson(['connected' => false]);
    }

    public function test_the_connection_test_passes_for_a_key_that_reads_products_even_from_an_empty_shop(): void
    {
        $this->shops['shop.test'] = ['products' => [], 'currency' => 'EUR'];
        $store = $this->connectedStore($this->user);
        $store->update(['connection_verified_at' => null]);

        $response = $this->actingAs($this->user)->postJson('/settings/woocommerce/test', ['store_id' => $store->id]);

        $response->assertOk()->assertJson(['success' => true, 'is_connected' => true, 'store_info' => ['currency' => 'EUR']]);
        $this->assertTrue($store->fresh()->isConnected());
        $this->assertSame('EUR', $store->fresh()->store_info['currency']);

        // The test asked for what the listing asks for
        $this->assertContains('/wp-json/wc/v3/products', array_column($this->requests, 'path'));
    }

    public function test_the_connection_test_passes_when_only_the_details_of_the_shop_are_out_of_reach(): void
    {
        // A role that may read products but not the status report of the shop
        $this->shops['shop.test'] = ['role' => 'product_reader', 'products' => $this->catalogue(1)];
        $store = $this->connectedStore($this->user);

        $this->actingAs($this->user)->postJson('/settings/woocommerce/test', ['store_id' => $store->id])
            ->assertOk()
            ->assertJson(['success' => true, 'store_info' => ['name' => 'https://shop.test']]);
    }

    public function test_the_connection_test_tells_a_shop_that_is_down_from_a_refused_key_and_keeps_the_status(): void
    {
        $this->shops['shop.test'] = ['connection_error' => 'cURL error 7: Failed to connect to shop.test port 443 after 12 ms: Couldn\'t connect to server'];
        $store = $this->connectedStore($this->user);

        $response = $this->actingAs($this->user)->postJson('/settings/woocommerce/test', ['store_id' => $store->id]);

        $response->assertOk()->assertJson(['success' => false, 'reason' => 'unreachable', 'is_connected' => true]);
        $this->assertSame(__('settings.woocommerce.errors.unreachable'), $response->json('error'));

        // A shop that is down for a moment is not disconnected by pressing "Test"
        $this->assertTrue($store->fresh()->isConnected());
    }

    public function test_the_connection_test_of_a_shop_behind_a_www_redirect_passes(): void
    {
        $this->shops['shop.test'] = ['redirect' => 'https://www.shop.test'];
        $this->shops['www.shop.test'] = ['products' => $this->catalogue(1)];
        $store = $this->connectedStore($this->user);

        $this->actingAs($this->user)->postJson('/settings/woocommerce/test', ['store_id' => $store->id])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_keys_can_be_tried_before_they_are_saved_and_a_refusal_shows_none_of_them(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(1)];

        $response = $this->actingAs($this->user)->postJson('/settings/woocommerce/test', [
            'store_url' => 'https://shop.test',
            'consumer_key' => 'ck_mistyped_key',
            'consumer_secret' => 'cs_mistyped_secret',
        ]);

        $response->assertOk()->assertJson(['success' => false, 'reason' => 'not_authenticated']);
        $this->assertStringNotContainsString('ck_mistyped_key', $response->getContent());
        $this->assertStringNotContainsString('cs_mistyped_secret', $response->getContent());

        $this->actingAs($this->user)->postJson('/settings/woocommerce/test', [
            'store_url' => 'https://shop.test',
            'consumer_key' => self::KEY,
            'consumer_secret' => self::SECRET,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame(0, WooCommerceSettings::count());
    }

    public function test_a_new_shop_whose_key_is_refused_is_saved_as_not_connected_with_the_reason(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(1)];

        $response = $this->actingAs($this->user)->from('/settings/woocommerce')->post('/settings/woocommerce', [
            'name' => 'Shop',
            'store_url' => 'https://shop.test',
            'consumer_key' => 'ck_mistyped_key',
            'consumer_secret' => 'cs_mistyped_secret',
        ]);

        $response->assertRedirect('/settings/woocommerce');
        $error = session('error');
        $this->assertStringContainsString(__('settings.woocommerce.errors.not_authenticated'), $error);
        $this->assertStringNotContainsString('ck_mistyped_key', $error);
        $this->assertStringNotContainsString('cs_mistyped_secret', $error);

        $this->assertFalse(WooCommerceSettings::where('user_id', $this->user->id)->sole()->isConnected());
    }

    public function test_new_keys_are_tried_as_soon_as_they_are_saved_and_used_from_then_on(): void
    {
        // Connected under the old test with a key the shop never knew
        $this->shops['shop.test'] = ['products' => $this->catalogue(2)];
        $store = $this->connectedStore($this->user, 'https://shop.test', ['consumer_key' => 'ck_mistyped_key', 'consumer_secret' => 'cs_mistyped_secret']);

        $this->actingAs($this->user)->from('/settings/woocommerce')->put("/settings/woocommerce/{$store->id}", [
            'name' => 'Shop',
            'store_url' => 'https://shop.test',
            'consumer_key' => self::KEY,
            'consumer_secret' => self::SECRET,
        ])->assertSessionHas('success');

        $this->assertTrue($store->fresh()->isConnected());
        $this->assertSame([self::KEY . ':' . self::SECRET], array_values(array_unique(array_column($this->requests, 'credentials'))));

        $this->listProducts($this->user, ['store_id' => $store->id])->assertOk()->assertJson(['success' => true, 'total' => 2]);
    }

    public function test_saving_a_key_the_shop_refuses_disconnects_the_shop_and_says_why(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(2)];
        $store = $this->connectedStore($this->user);

        // Only the key is replaced: it is tried all the same, with the secret that is stored
        $response = $this->actingAs($this->user)->from('/settings/woocommerce')->put("/settings/woocommerce/{$store->id}", [
            'name' => 'Shop',
            'store_url' => 'https://shop.test',
            'consumer_key' => 'ck_mistyped_key',
        ]);

        $response->assertRedirect('/settings/woocommerce');
        $this->assertStringContainsString(__('settings.woocommerce.errors.not_authenticated'), session('error'));
        $this->assertFalse($store->fresh()->isConnected());
    }

    public function test_a_change_of_the_name_alone_asks_nothing_of_the_shop(): void
    {
        $this->shops['shop.test'] = ['products' => $this->catalogue(2)];
        $store = $this->connectedStore($this->user);

        $this->actingAs($this->user)->from('/settings/woocommerce')->put("/settings/woocommerce/{$store->id}", [
            'name' => 'Renamed',
            'store_url' => 'https://shop.test',
        ])->assertSessionHas('success');

        $this->assertSame([], $this->requests);
        $this->assertTrue($store->fresh()->isConnected());
        $this->assertSame('Renamed', $store->fresh()->name);
    }

    public function test_reconnecting_a_shop_whose_key_is_refused_says_why(): void
    {
        $this->shops['shop.test'] = ['role' => 'customer', 'products' => $this->catalogue(2)];
        $store = $this->connectedStore($this->user);
        $store->update(['is_active' => false, 'connection_verified_at' => null]);

        $response = $this->actingAs($this->user)->from('/settings/woocommerce')->post("/settings/woocommerce/{$store->id}/reconnect");

        $response->assertRedirect('/settings/woocommerce');
        $this->assertStringContainsString(__('settings.woocommerce.errors.no_permission'), session('error'));
        $this->assertFalse($store->fresh()->isConnected());
    }

    // ---------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------

    /** A shop saved and shown as connected, the way every shop saved before this fix was. */
    private function connectedStore(User $user, string $url = 'https://shop.test', array $attributes = []): WooCommerceSettings
    {
        $store = WooCommerceSettings::create(array_merge([
            'user_id' => $user->id,
            'name' => 'Shop',
            'store_url' => $url,
            'consumer_key' => self::KEY,
            'consumer_secret' => self::SECRET,
            'is_active' => true,
            'is_default' => true,
        ], $attributes));

        $store->markAsVerified(['currency' => 'PLN']);

        return $store;
    }

    private function listProducts(User $user, array $query = []): TestResponse
    {
        return $this->actingAs($user)->getJson('/api/templates/products/woocommerce?' . http_build_query($query));
    }

    private function catalogue(int $count, string $name = 'Product'): array
    {
        return array_map(fn (int $i) => [
            'id' => $i,
            'name' => "{$name} {$i}",
            'type' => $i === 2 ? 'variable' : 'simple',
            'sku' => "SKU-{$i}",
            'regular_price' => '49.99',
            'sale_price' => '',
            'price' => '49.99',
            'permalink' => "https://shop.test/product/{$i}",
            'short_description' => '<p>Short</p>',
            'images' => [['src' => "https://shop.test/img/{$i}.jpg"]],
            'categories' => [['id' => 5, 'name' => 'Toys']],
            'attributes' => [],
            'variations' => $i === 2 ? [21, 22] : [],
        ], $count > 0 ? range(1, $count) : []);
    }

    /** Where the requests went and with which key, one line per request, repeats left out. */
    private function sentTo(): array
    {
        return array_values(array_unique(
            array_map(fn ($r) => [$r['origin'], $r['credentials']], $this->requests),
            SORT_REGULAR,
        ));
    }

    private function assertNothingSecretIn(TestResponse $response): void
    {
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertStringNotContainsString(base64_encode(self::KEY . ':' . self::SECRET), $response->getContent());
        // The raw wording of the old answer
        $this->assertStringNotContainsString('WooCommerce API Error', $response->getContent());
    }

    private function answer(Request $request)
    {
        $url = parse_url($request->url());
        $host = $url['host'];
        $authorization = $request->header('Authorization')[0] ?? null;

        $this->requests[] = [
            'origin' => $url['scheme'] . '://' . $host,
            'path' => $url['path'] ?? '',
            'query' => $url['query'] ?? '',
            'credentials' => $authorization ? base64_decode(substr($authorization, 6)) : null,
        ];

        $shop = $this->shops[$host] ?? null;

        if ($shop === null) {
            return Http::failedConnection("cURL error 6: Could not resolve host: {$host}")($request);
        }

        if (isset($shop['connection_error'])) {
            return Http::failedConnection($shop['connection_error'])($request);
        }

        if (isset($shop['redirect'])) {
            return Http::response('', 301, [
                'Location' => $shop['redirect'] . ($url['path'] ?? '') . (isset($url['query']) ? '?' . $url['query'] : ''),
            ]);
        }

        if (isset($shop['raw'])) {
            return Http::response($shop['raw'][1], $shop['raw'][0], ['Content-Type' => 'text/html']);
        }

        return $this->wooCommerce($shop, substr($url['path'] ?? '', strlen('/wp-json/wc/v3')), $url['query'] ?? '', $authorization);
    }

    /**
     * What WooCommerce does with a request (its class-wc-rest-authentication.php and the
     * permission checks of its controllers):
     *  - the index of the API is public;
     *  - a key it does not know, or a request without the Authorization header, is simply
     *    anonymous: no error is raised for it;
     *  - a known key with the wrong secret, or without read permission, is rejected everywhere
     *    with `woocommerce_rest_authentication_error`;
     *  - listing products needs a user who may read them (Administrator, Shop manager);
     *    otherwise `woocommerce_rest_cannot_view`, 401 for an anonymous request, 403 for a
     *    known user.
     */
    private function wooCommerce(array $shop, string $route, string $query, ?string $authorization)
    {
        [$key, $secret] = $authorization
            ? explode(':', base64_decode(substr($authorization, 6)), 2) + [null, null]
            : [null, null];

        $known = $key !== null && $key === ($shop['key'] ?? self::KEY);

        if ($known && $secret !== ($shop['secret'] ?? self::SECRET)) {
            return $this->refusal('woocommerce_rest_authentication_error', 'Klucz prywatny klienta jest nieprawidłowy.', 401);
        }

        if ($known && ($shop['permissions'] ?? 'read') === 'write') {
            return $this->refusal('woocommerce_rest_authentication_error', 'Podany klucz API nie ma uprawnień do odczytu.', 401);
        }

        $role = $known ? ($shop['role'] ?? 'administrator') : null;
        $mayReadProducts = in_array($role, ['administrator', 'shop_manager', 'product_reader'], true);
        $mayManage = in_array($role, ['administrator', 'shop_manager'], true);
        $cannotView = fn () => $this->refusal('woocommerce_rest_cannot_view', 'Nie możesz wyświetlić listy zasobów.', $role === null ? 401 : 403);

        parse_str($query, $params);
        $products = $shop['products'] ?? [];

        if ($route === '' || $route === '/') {
            return Http::response(['namespace' => 'wc/v3', 'routes' => ['/wc/v3' => [], '/wc/v3/products' => []]]);
        }

        if ($route === '/system_status') {
            return $mayManage
                ? Http::response([
                    'environment' => ['site_url' => 'https://shop.test', 'version' => '9.4.2', 'wp_version' => '6.7'],
                    'settings' => ['currency' => $shop['currency'] ?? 'PLN', 'currency_symbol' => 'zł'],
                ])
                : $cannotView();
        }

        if ($route === '/products') {
            if (! $mayReadProducts) {
                return $cannotView();
            }

            $perPage = (int) ($params['per_page'] ?? 10);
            $page = (int) ($params['page'] ?? 1);

            return Http::response(
                array_slice($products, ($page - 1) * $perPage, $perPage),
                200,
                ['X-WP-Total' => count($products), 'X-WP-TotalPages' => (int) ceil(count($products) / $perPage)],
            );
        }

        if (! $mayReadProducts) {
            return $cannotView();
        }

        if ($route === '/products/categories') {
            return Http::response([['id' => 5, 'name' => 'Toys', 'count' => count($products)]]);
        }

        if (preg_match('#^/products/(\d+)(/variations)?$#', $route, $match) === 1) {
            $product = collect($products)->firstWhere('id', (int) $match[1]);

            if ($product === null) {
                return $this->refusal('woocommerce_rest_product_invalid_id', 'Nieprawidłowy identyfikator.', 404);
            }

            return isset($match[2])
                ? Http::response([
                    ['id' => 21, 'regular_price' => '59.99', 'sale_price' => '', 'attributes' => [['name' => 'Colour', 'option' => 'Red']]],
                    ['id' => 22, 'regular_price' => '59.99', 'sale_price' => '', 'attributes' => [['name' => 'Colour', 'option' => 'Blue']]],
                ])
                : Http::response($product);
        }

        return $this->refusal('rest_no_route', 'Nie znaleziono ścieżki pasującej do adresu URL i metody żądania.', 404);
    }

    private function refusal(string $code, string $message, int $status)
    {
        return Http::response(['code' => $code, 'message' => $message, 'data' => ['status' => $status]], $status);
    }
}
