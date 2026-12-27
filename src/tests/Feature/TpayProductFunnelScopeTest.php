<?php

namespace Tests\Feature;

use App\Models\SalesFunnel;
use App\Models\TpayProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A payment on a product runs the product's sales funnel, so a product must not
 * take another account's funnel.
 */
class TpayProductFunnelScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private SalesFunnel $ownFunnel;
    private SalesFunnel $foreignFunnel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->ownFunnel = SalesFunnel::create(['user_id' => $this->user->id, 'name' => 'Mine']);
        $this->foreignFunnel = SalesFunnel::create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Theirs',
        ]);
    }

    public function test_a_product_cannot_be_created_with_another_accounts_funnel(): void
    {
        $this->actingAs($this->user)
            ->post(route('settings.tpay-products.store'), $this->payload($this->foreignFunnel))
            ->assertSessionHasErrors('sales_funnel_id');

        $this->assertSame(0, TpayProduct::count());
    }

    public function test_a_product_cannot_be_moved_to_another_accounts_funnel(): void
    {
        $product = $this->product();

        $this->actingAs($this->user)
            ->put(route('settings.tpay-products.update', $product), $this->payload($this->foreignFunnel))
            ->assertSessionHasErrors('sales_funnel_id');

        $this->assertSame($this->ownFunnel->id, $product->fresh()->sales_funnel_id);
    }

    public function test_a_product_takes_a_funnel_of_its_own_account(): void
    {
        $this->actingAs($this->user)
            ->post(route('settings.tpay-products.store'), $this->payload($this->ownFunnel))
            ->assertSessionHasNoErrors();

        $product = TpayProduct::sole();
        $this->assertSame($this->ownFunnel->id, $product->sales_funnel_id);

        $other = SalesFunnel::create(['user_id' => $this->user->id, 'name' => 'Mine too']);

        $this->actingAs($this->user)
            ->put(route('settings.tpay-products.update', $product), $this->payload($other))
            ->assertSessionHasNoErrors();

        $this->assertSame($other->id, $product->fresh()->sales_funnel_id);
    }

    private function product(): TpayProduct
    {
        return TpayProduct::create([
            'user_id' => $this->user->id,
            'name' => 'Course',
            'price' => 1000,
            'sales_funnel_id' => $this->ownFunnel->id,
        ]);
    }

    private function payload(SalesFunnel $funnel): array
    {
        return [
            'name' => 'Course',
            'price' => 1000,
            'currency' => 'PLN',
            'type' => 'one_time',
            'sales_funnel_id' => $funnel->id,
        ];
    }
}
