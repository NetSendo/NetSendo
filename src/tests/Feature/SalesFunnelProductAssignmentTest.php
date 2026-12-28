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
 * A sales funnel could not be attached to a payment product from the panel:
 * the Sales Funnels tab sent only {sales_funnel_id} to the product update
 * routes, which either rejected the request (Stripe, Tpay: name, price and
 * currency are required) or accepted it and ignored the field (Polar). Nothing
 * wrote sales_funnel_id for Stripe or Polar products at all.
 */
class SalesFunnelProductAssignmentTest extends TestCase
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

    private function product(string $type, User $owner, array $attributes = []): Model
    {
        return self::MODELS[$type]::create(array_merge([
            'user_id' => $owner->id,
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
            'is_active' => true,
        ], $attributes));
    }

    private function funnel(User $owner, string $name = 'After purchase'): SalesFunnel
    {
        return SalesFunnel::create(['user_id' => $owner->id, 'name' => $name]);
    }

    private function assign(User $as, string $type, int $productId, ?int $funnelId)
    {
        return $this->actingAs($as)->postJson(route('settings.sales-funnels.assign'), [
            'product_type' => $type,
            'product_id' => $productId,
            'funnel_id' => $funnelId,
        ]);
    }

    #[DataProvider('productTypes')]
    public function test_a_funnel_is_assigned_to_the_accounts_own_product(string $type): void
    {
        $user = User::factory()->create();
        $product = $this->product($type, $user);
        $funnel = $this->funnel($user);

        $this->assign($user, $type, $product->id, $funnel->id)
            ->assertOk()
            ->assertJsonPath('product.id', $product->id)
            ->assertJsonPath('product.sales_funnel_id', $funnel->id);

        $this->assertSame($funnel->id, $product->fresh()->sales_funnel_id);
    }

    #[DataProvider('productTypes')]
    public function test_the_assignment_is_cleared_with_an_empty_funnel(string $type): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $product = $this->product($type, $user, ['sales_funnel_id' => $funnel->id]);

        $this->assign($user, $type, $product->id, null)
            ->assertOk()
            ->assertJsonPath('product.sales_funnel_id', null);

        $this->assertNull($product->fresh()->sales_funnel_id);
    }

    #[DataProvider('productTypes')]
    public function test_another_accounts_product_is_refused(string $type): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $funnel = $this->funnel($user);
        $foreignProduct = $this->product($type, $other);

        $this->assign($user, $type, $foreignProduct->id, $funnel->id)->assertForbidden();

        $this->assertNull($foreignProduct->fresh()->sales_funnel_id);
    }

    #[DataProvider('productTypes')]
    public function test_another_accounts_product_cannot_be_detached_from_its_funnel(string $type): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $foreignFunnel = $this->funnel($other);
        $foreignProduct = $this->product($type, $other, ['sales_funnel_id' => $foreignFunnel->id]);

        $this->assign($user, $type, $foreignProduct->id, null)->assertForbidden();

        $this->assertSame($foreignFunnel->id, $foreignProduct->fresh()->sales_funnel_id);
    }

    #[DataProvider('productTypes')]
    public function test_another_accounts_funnel_is_refused(string $type): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $ownFunnel = $this->funnel($user);
        $foreignFunnel = $this->funnel($other, 'Theirs');
        $product = $this->product($type, $user, ['sales_funnel_id' => $ownFunnel->id]);

        $this->assign($user, $type, $product->id, $foreignFunnel->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('funnel_id');

        // The earlier assignment stays as it was
        $this->assertSame($ownFunnel->id, $product->fresh()->sales_funnel_id);
    }

    public function test_a_funnel_that_does_not_exist_is_refused_like_a_foreign_one(): void
    {
        $user = User::factory()->create();
        $product = $this->product('stripe', $user);

        $this->assign($user, 'stripe', $product->id, 999999)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('funnel_id');

        $this->assertNull($product->fresh()->sales_funnel_id);
    }

    public function test_the_product_is_looked_up_in_its_own_provider(): void
    {
        // Product ids repeat across the three tables: a Polar id must not reach a Stripe product
        $user = User::factory()->create();
        $other = User::factory()->create();
        $funnel = $this->funnel($user);
        $foreignStripe = $this->product('stripe', $other);
        $ownPolar = $this->product('polar', $user);
        // MySQL keeps counting ids between tests, so the match is set, not assumed
        $ownPolar->forceFill(['id' => $foreignStripe->id])->save();
        $this->assertSame($foreignStripe->id, $ownPolar->fresh()->id);

        $this->assign($user, 'polar', $ownPolar->id, $funnel->id)->assertOk();

        $this->assertSame($funnel->id, $ownPolar->fresh()->sales_funnel_id);
        $this->assertNull($foreignStripe->fresh()->sales_funnel_id);
    }

    public function test_a_missing_product_answers_not_found(): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);

        $this->assign($user, 'stripe', 999999, $funnel->id)->assertNotFound();
    }

    public function test_an_unknown_product_type_is_refused(): void
    {
        $user = User::factory()->create();
        $product = $this->product('stripe', $user);
        $funnel = $this->funnel($user);

        $this->assign($user, 'paypal', $product->id, $funnel->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_type');
    }

    public function test_the_funnel_field_has_to_be_sent(): void
    {
        // A request without funnel_id must not be read as "clear the funnel"
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $product = $this->product('stripe', $user, ['sales_funnel_id' => $funnel->id]);

        $this->actingAs($user)->postJson(route('settings.sales-funnels.assign'), [
            'product_type' => 'stripe',
            'product_id' => $product->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('funnel_id');

        $this->assertSame($funnel->id, $product->fresh()->sales_funnel_id);
    }

    public function test_a_guest_cannot_assign_a_funnel(): void
    {
        $user = User::factory()->create();
        $product = $this->product('stripe', $user);
        $funnel = $this->funnel($user);

        $this->postJson(route('settings.sales-funnels.assign'), [
            'product_type' => 'stripe',
            'product_id' => $product->id,
            'funnel_id' => $funnel->id,
        ])->assertUnauthorized();

        $this->assertNull($product->fresh()->sales_funnel_id);
    }

    public function test_the_answer_says_what_happened_in_the_users_language(): void
    {
        $user = User::factory()->create(['locale' => 'en']);
        $product = $this->product('stripe', $user);
        $funnel = $this->funnel($user);

        $this->assign($user, 'stripe', $product->id, $funnel->id)
            ->assertJsonPath('message', 'Funnel assigned to the product.');
        $this->assign($user, 'stripe', $product->id, null)
            ->assertJsonPath('message', 'Funnel removed from the product.');

        $other = User::factory()->create();
        $this->assign($user, 'stripe', $product->id, $this->funnel($other)->id)
            ->assertJsonPath('errors.funnel_id.0', 'This funnel does not exist on your account.');
    }

    public function test_the_assignment_texts_exist_in_all_four_languages(): void
    {
        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            foreach (['assigned', 'unassigned', 'invalid_funnel'] as $key) {
                $this->assertNotSame("sales_funnels.{$key}", trans("sales_funnels.{$key}", [], $locale), "{$locale}: sales_funnels.{$key} is missing");
            }

            // Shown by the Sales Funnels tab when saving fails
            $panel = json_decode(file_get_contents(resource_path("js/locales/{$locale}.json")), true);
            $this->assertNotEmpty($panel['sales_funnels']['assign_failed'] ?? null, "{$locale}.json: sales_funnels.assign_failed is missing");
        }
    }

    public function test_the_tpay_product_form_refuses_another_accounts_funnel_on_update(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $foreignFunnel = $this->funnel($other, 'Theirs');
        $product = $this->product('tpay', $user);

        $this->actingAs($user)->put(route('settings.tpay-products.update', $product), [
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'sales_funnel_id' => $foreignFunnel->id,
        ])->assertSessionHasErrors('sales_funnel_id');

        $this->assertNull($product->fresh()->sales_funnel_id);
    }

    public function test_the_tpay_product_form_refuses_another_accounts_funnel_on_create(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $foreignFunnel = $this->funnel($other, 'Theirs');

        $this->actingAs($user)->post(route('settings.tpay-products.store'), [
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
            'sales_funnel_id' => $foreignFunnel->id,
        ])->assertSessionHasErrors('sales_funnel_id');

        $this->assertSame(0, TpayProduct::count());
    }

    public function test_the_tpay_product_form_still_takes_the_accounts_own_funnel(): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);

        $this->actingAs($user)->post(route('settings.tpay-products.store'), [
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
            'sales_funnel_id' => $funnel->id,
        ])->assertSessionHasNoErrors();
        $product = TpayProduct::firstOrFail();
        $this->assertSame($funnel->id, $product->sales_funnel_id);

        $second = $this->funnel($user, 'Second');
        $this->actingAs($user)->put(route('settings.tpay-products.update', $product), [
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'sales_funnel_id' => $second->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($second->id, $product->fresh()->sales_funnel_id);
    }

    public function test_the_stripe_products_page_shows_which_funnel_a_product_has(): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $this->product('stripe', $user, ['sales_funnel_id' => $funnel->id]);

        $this->actingAs($user)->get(route('settings.stripe-products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/StripeProducts/Index')
                ->where('products.0.sales_funnel_id', $funnel->id));
    }

    public function test_the_polar_products_page_shows_which_funnel_a_product_has(): void
    {
        $user = User::factory()->create();
        $funnel = $this->funnel($user);
        $this->product('polar', $user, ['sales_funnel_id' => $funnel->id, 'currency' => 'USD']);

        $this->actingAs($user)->get(route('settings.polar-products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/PolarProducts/Index')
                ->where('products.data.0.sales_funnel_id', $funnel->id)
                // The tab prints the price under the product name
                ->where('products.data.0.formatted_price', '99.00 USD'));
    }
}
