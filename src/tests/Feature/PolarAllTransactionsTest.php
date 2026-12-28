<?php

namespace Tests\Feature;

use App\Models\PolarProduct;
use App\Models\PolarTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /settings/polar-products/all-transactions: every Polar sale of the signed-in account,
 * newest first. The other account is created first and has a sale of its own.
 */
class PolarAllTransactionsTest extends TestCase
{
    use RefreshDatabase;

    private User $other;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        $this->saleOf($this->other, 'Their course', 'ord-other', '2026-12-03 10:00:00');

        $this->owner = User::factory()->create();
    }

    private function saleOf(User $user, string $productName, string $polarOrderId, string $at): PolarTransaction
    {
        $product = PolarProduct::create([
            'user_id' => $user->id,
            'polar_product_id' => 'prod-' . $polarOrderId,
            'name' => $productName,
            'price' => 10000,
            'currency' => 'USD',
            'type' => 'one_time',
        ]);

        $transaction = PolarTransaction::create([
            'user_id' => $user->id,
            'polar_product_id' => $product->id,
            'polar_order_id' => $polarOrderId,
            'customer_email' => 'buyer@example.com',
            'amount' => 11070,
            'currency' => 'USD',
            'status' => 'completed',
            'type' => 'one_time',
        ]);
        $transaction->forceFill(['created_at' => $at])->save();

        return $transaction;
    }

    public function test_the_list_shows_the_accounts_own_sales_newest_first(): void
    {
        $older = $this->saleOf($this->owner, 'Course', 'ord-1', '2026-12-01 10:00:00');
        $newer = $this->saleOf($this->owner, 'Workshop', 'ord-2', '2026-12-02 10:00:00');

        $response = $this->actingAs($this->owner)
            ->getJson(route('settings.polar-products.all-transactions'));

        $response->assertOk();
        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        $this->assertSame('Workshop', $response->json('data.0.product.name'));
    }

    public function test_an_account_without_polar_sales_gets_an_empty_list(): void
    {
        $this->actingAs($this->owner)
            ->getJson(route('settings.polar-products.all-transactions'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
