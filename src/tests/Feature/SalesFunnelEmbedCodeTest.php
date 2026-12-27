<?php

namespace Tests\Feature;

use App\Models\PolarProduct;
use App\Models\SalesFunnel;
use App\Models\StripeProduct;
use App\Models\TpayProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Sales Funnels tab gives a "buy" button for a product that has a funnel.
 * Tpay products had neither the tab nor the button: the button code was
 * refused for anything but Stripe and Polar.
 */
class SalesFunnelEmbedCodeTest extends TestCase
{
    use RefreshDatabase;

    private const MODELS = [
        'stripe' => StripeProduct::class,
        'polar' => PolarProduct::class,
        'tpay' => TpayProduct::class,
    ];

    public static function productTypes(): array
    {
        return [
            'stripe' => ['stripe'],
            'polar' => ['polar'],
            'tpay' => ['tpay'],
        ];
    }

    private function product(string $type, User $owner, SalesFunnel $funnel): Model
    {
        return self::MODELS[$type]::create([
            'user_id' => $owner->id,
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
            'sales_funnel_id' => $funnel->id,
        ]);
    }

    private function funnel(User $owner): SalesFunnel
    {
        return SalesFunnel::create(['user_id' => $owner->id, 'name' => 'After purchase']);
    }

    private function embedCode(User $as, string $type, int $productId, int $funnelId)
    {
        return $this->actingAs($as)->postJson(route('settings.sales-funnels.embed-code'), [
            'product_type' => $type,
            'product_id' => $productId,
            'funnel_id' => $funnelId,
        ]);
    }

    #[DataProvider('productTypes')]
    public function test_the_button_code_links_to_the_buy_page_of_the_product(string $type): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $product = $this->product($type, $user, $funnel);

        $buyUrl = route('sales-funnel.checkout', ['type' => $type, 'product' => $product->id]);

        $response = $this->embedCode($user, $type, $product->id, $funnel->id)
            ->assertOk()
            ->assertJsonPath('checkout_url', $buyUrl);

        $this->assertStringContainsString('href="' . $buyUrl . '"', $response->json('embed_code'));
    }

    public function test_the_button_code_is_refused_for_an_unknown_provider(): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $product = $this->product('tpay', $user, $funnel);

        $this->embedCode($user, 'paypal', $product->id, $funnel->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_type');
    }

    public function test_the_button_code_is_refused_for_another_accounts_funnel(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->product('tpay', $user, $this->funnel($user));

        $this->embedCode($user, 'tpay', $product->id, $this->funnel($other)->id)
            ->assertStatus(422)
            ->assertJsonPath('error', 'Invalid funnel');
    }

    public function test_the_tpay_products_page_sends_what_the_funnel_tab_shows(): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $this->product('tpay', $user, $funnel);

        $this->actingAs($user)->get(route('settings.tpay-products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/TpayProducts/Index')
                ->where('products.0.name', 'Course')
                ->where('products.0.sales_funnel_id', $funnel->id)
                ->where('products.0.formatted_price', '99,00 PLN'));
    }

    /**
     * No JavaScript test runner in the project: the page is checked in a
     * browser, and this keeps the tab from being dropped from it unnoticed.
     */
    public function test_the_tpay_products_page_has_the_sales_funnels_tab(): void
    {
        $page = file_get_contents(resource_path('js/Pages/Settings/TpayProducts/Index.vue'));

        $this->assertMatchesRegularExpression(
            '/<SalesFunnelTab\s+product-type="tpay"\s+:products="products"/',
            $page
        );
    }
}
