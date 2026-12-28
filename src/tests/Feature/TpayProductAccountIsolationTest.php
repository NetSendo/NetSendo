<?php

namespace Tests\Feature;

use App\Models\SalesFunnel;
use App\Models\TpayProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A Tpay product can only be attached to a sales funnel of the same account: a purchase
 * subscribes the buyer to the funnel's list and shows its thank-you page.
 * Both accounts hold a funnel with the same name; the other account's is the older one.
 */
class TpayProductAccountIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private SalesFunnel $theirFunnel;

    private SalesFunnel $myFunnel;

    protected function setUp(): void
    {
        parent::setUp();

        $other = User::factory()->create();
        $this->theirFunnel = SalesFunnel::create(['user_id' => $other->id, 'name' => 'Course']);
        $this->owner = User::factory()->create();
        $this->myFunnel = SalesFunnel::create(['user_id' => $this->owner->id, 'name' => 'Course']);
    }

    private function product(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Course',
            'price' => 9900,
            'currency' => 'PLN',
            'type' => 'one_time',
        ];
    }

    public function test_a_product_cannot_be_created_on_another_accounts_sales_funnel(): void
    {
        $this->actingAs($this->owner)
            ->post(route('settings.tpay-products.store'), $this->product(['sales_funnel_id' => $this->theirFunnel->id]))
            ->assertSessionHasErrors('sales_funnel_id');

        $this->assertSame(0, TpayProduct::count());
    }

    public function test_a_product_is_created_on_the_accounts_own_sales_funnel(): void
    {
        $this->actingAs($this->owner)
            ->post(route('settings.tpay-products.store'), $this->product(['sales_funnel_id' => $this->myFunnel->id]))
            ->assertSessionHasNoErrors();

        $product = TpayProduct::sole();
        $this->assertSame($this->myFunnel->id, $product->sales_funnel_id);
        $this->assertSame($this->owner->id, $product->user_id);
    }

    public function test_a_product_cannot_be_moved_to_another_accounts_sales_funnel(): void
    {
        $product = TpayProduct::create($this->product(['user_id' => $this->owner->id, 'sales_funnel_id' => $this->myFunnel->id]));

        $this->actingAs($this->owner)
            ->put(route('settings.tpay-products.update', $product), $this->product(['sales_funnel_id' => $this->theirFunnel->id]))
            ->assertSessionHasErrors('sales_funnel_id');

        $this->assertSame($this->myFunnel->id, $product->refresh()->sales_funnel_id);
    }

    public function test_a_product_keeps_its_own_sales_funnel_on_update(): void
    {
        $product = TpayProduct::create($this->product(['user_id' => $this->owner->id]));

        $this->actingAs($this->owner)
            ->put(route('settings.tpay-products.update', $product), $this->product(['name' => 'Course 2', 'sales_funnel_id' => $this->myFunnel->id]))
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('Course 2', $product->name);
        $this->assertSame($this->myFunnel->id, $product->sales_funnel_id);
    }
}
