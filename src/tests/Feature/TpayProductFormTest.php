<?php

namespace Tests\Feature;

use App\Models\SalesFunnel;
use App\Models\TpayProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Tpay product form could not create a product: it never sent the
 * required product type and the refusal was not shown. It also sent the price
 * as typed (whole currency) while prices are kept in minor units (grosze), so
 * "99" became a product for 0,99 PLN.
 */
class TpayProductFormTest extends TestCase
{
    use RefreshDatabase;

    private function formRequest(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Course',
            'description' => '',
            'price' => 9950,
            'currency' => 'PLN',
            'is_active' => true,
            'type' => 'one_time',
        ], $overrides);
    }

    private function pageSource(): string
    {
        return file_get_contents(resource_path('js/Pages/Settings/TpayProducts/Index.vue'));
    }

    public function test_a_product_is_created_from_what_the_form_sends(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('settings.tpay-products.store'), $this->formRequest())
            ->assertRedirect(route('settings.tpay-products.index'))
            ->assertSessionHasNoErrors();

        $product = TpayProduct::firstOrFail();
        $this->assertSame($user->id, $product->user_id);
        $this->assertSame(9950, $product->price);
        $this->assertSame('one_time', $product->type);
        $this->assertSame('99,50 PLN', $product->formatted_price);
    }

    public function test_a_product_can_be_created_switched_off(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('settings.tpay-products.store'), $this->formRequest(['is_active' => false]))
            ->assertSessionHasNoErrors();

        $this->assertFalse(TpayProduct::firstOrFail()->is_active);
    }

    public function test_a_product_is_active_when_the_request_does_not_say(): void
    {
        $user = User::factory()->create();
        $request = $this->formRequest();
        unset($request['is_active']);

        $this->actingAs($user)
            ->post(route('settings.tpay-products.store'), $request)
            ->assertSessionHasNoErrors();

        $this->assertTrue(TpayProduct::firstOrFail()->is_active);
    }

    public function test_the_product_type_has_to_be_sent(): void
    {
        $user = User::factory()->create();
        $request = $this->formRequest();
        unset($request['type']);

        $this->actingAs($user)
            ->post(route('settings.tpay-products.store'), $request)
            ->assertSessionHasErrors('type');

        $this->assertSame(0, TpayProduct::count());
    }

    public function test_the_price_is_taken_in_minor_units_only(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('settings.tpay-products.store'), $this->formRequest(['price' => 99.5]))
            ->assertSessionHasErrors('price');

        $this->assertSame(0, TpayProduct::count());
    }

    public function test_a_product_is_updated_from_what_the_form_sends(): void
    {
        $user = User::factory()->create();
        $funnel = SalesFunnel::create(['user_id' => $user->id, 'name' => 'After purchase']);
        $product = TpayProduct::create([
            'user_id' => $user->id,
            'name' => 'Course',
            'price' => 9950,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
            'sales_funnel_id' => $funnel->id,
        ]);

        $request = $this->formRequest(['name' => 'Course 2', 'price' => 12900, 'is_active' => false]);
        unset($request['type']);

        $this->actingAs($user)
            ->put(route('settings.tpay-products.update', $product), $request)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('Course 2', $product->name);
        $this->assertSame(12900, $product->price);
        $this->assertFalse($product->is_active);
        // The form has no funnel field: the funnel chosen in the tab stays
        $this->assertSame($funnel->id, $product->sales_funnel_id);
    }

    public function test_the_product_list_gets_the_price_in_minor_units_and_as_text(): void
    {
        $user = User::factory()->create();
        TpayProduct::create([
            'user_id' => $user->id,
            'name' => 'Course',
            'price' => 9950,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
        ]);

        $this->actingAs($user)->get(route('settings.tpay-products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.0.price', 9950)
                ->where('products.0.formatted_price', '99,50 PLN'));
    }

    /**
     * The three tests below read the page's source: the project has no
     * JavaScript test runner, the form itself is checked in a browser.
     */
    public function test_the_form_sends_the_product_type(): void
    {
        $this->assertMatchesRegularExpression('/type:\s*"one_time"/', $this->pageSource());
    }

    public function test_the_form_does_not_send_the_price_as_typed(): void
    {
        $page = $this->pageSource();

        $this->assertStringNotContainsString('price: form.price,', $page);
        $this->assertSame(2, substr_count($page, 'price: toMinorUnits(data.price)'), 'create and update convert the price');
        $this->assertStringContainsString('form.price = (product.price / 100).toFixed(2);', $page);
    }

    public function test_the_page_shows_prices_and_refusals(): void
    {
        $page = $this->pageSource();

        // The list prints the text the server formats, as the funnel tab does
        $this->assertStringContainsString('{{ product.formatted_price }}', $page);
        $this->assertStringNotContainsString('product.price,', $page);
        foreach (['name', 'price', 'currency', 'error'] as $field) {
            $this->assertStringContainsString('form.errors.' . $field, $page);
        }
    }
}
