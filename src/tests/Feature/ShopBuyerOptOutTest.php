<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What a shop order does to a buyer who had opted out. It used to put everybody back on the
 * list of the order. Now only the block on the address gives way: somebody who unsubscribed
 * from that list, bounced on it or was set inactive stays so.
 *
 * Both accounts know the buyer; the order belongs to the owner's shop.
 */
class ShopBuyerOptOutTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private User $owner;

    private ContactList $list;

    private Subscriber $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([SubscriberSignedUp::class]);

        $this->other = User::factory()->create();
        Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => self::EMAIL]);

        $this->owner = User::factory()->create();
        $this->list = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->buyer = Subscriber::factory()->create([
            'user_id' => $this->owner->id,
            'email' => self::EMAIL,
            'first_name' => 'Ania',
        ]);
    }

    public static function shops(): array
    {
        return [
            'WooCommerce, completed' => ['woocommerce', 'order_completed'],
            'WooCommerce, pending' => ['woocommerce', 'order_pending'],
            'Shopify, paid' => ['shopify', 'orders/paid'],
            'Shopify, created' => ['shopify', 'orders/create'],
        ];
    }

    private function order(string $shop, string $event, ?string $placedAt = null, string $email = self::EMAIL): TestResponse
    {
        return $shop === 'woocommerce'
            ? $this->deliver($shop, [
                'event' => $event,
                'email' => $email,
                'first_name' => 'Anna',
                'list_id' => $this->list->id,
                'order_id' => 4711,
                'order_total' => '199.00',
            ] + ($placedAt ? ['order_date' => $placedAt] : []))
            : $this->deliver($shop, [
                'id' => 4711,
                'email' => $email,
                'total_price' => '199.00',
                'currency' => 'PLN',
                'billing_address' => ['first_name' => 'Anna'],
                'netsendo_list_id' => $this->list->id,
            ] + ($placedAt ? ['created_at' => $placedAt] : []), $event);
    }

    private function deliver(string $shop, array $payload, ?string $topic = null): TestResponse
    {
        ['key' => $key] = ApiKey::generate($this->owner->id, 'Shop', ['subscribers:write']);

        return $this->postJson("/webhooks/{$shop}", $payload, array_filter([
            'Authorization' => "Bearer {$key}",
            'X-Shopify-Topic' => $topic,
        ]));
    }

    /** The order itself is kept whatever the buyer had chosen: the contact, and the sale once paid. */
    private function assertOrderSaved(TestResponse $response, string $event): void
    {
        $response->assertOk()->assertJson(['success' => true, 'subscriber_id' => $this->buyer->id]);
        $this->assertSame('Anna', $this->buyer->fresh()->first_name);
        $this->assertSame(
            in_array($event, ['order_completed', 'orders/paid'], true) ? 1 : 0,
            RevenueEvent::where('user_id', $this->owner->id)->count()
        );
    }

    private function membership(?Subscriber $person = null): ?string
    {
        return ($person ?? $this->buyer)->contactLists()->whereKey($this->list->id)->first()?->pivot->status;
    }

    private function isBlocked(User $account): bool
    {
        return SuppressionList::isSuppressed($account->id, self::EMAIL);
    }

    // ==================== The list ====================

    #[DataProvider('shops')]
    public function test_an_order_does_not_undo_an_unsubscription(string $shop, string $event): void
    {
        $leftAt = now()->subYear()->startOfSecond();
        $this->buyer->contactLists()->attach($this->list, ['status' => 'unsubscribed', 'unsubscribed_at' => $leftAt]);

        $this->assertOrderSaved($this->order($shop, $event), $event);

        $this->assertSame('unsubscribed', $this->membership());
        $this->assertTrue($leftAt->equalTo(Carbon::parse($this->buyer->contactLists()->first()->pivot->unsubscribed_at)));
        Event::assertNotDispatched(SubscriberSignedUp::class);
    }

    #[DataProvider('shops')]
    public function test_an_order_does_not_revive_an_address_that_bounced_on_the_list(string $shop, string $event): void
    {
        $this->buyer->contactLists()->attach($this->list, ['status' => 'bounced', 'soft_bounce_count' => 3]);

        $this->assertOrderSaved($this->order($shop, $event), $event);

        $this->assertSame('bounced', $this->membership());
        $this->assertSame(3, (int) $this->buyer->contactLists()->first()->pivot->soft_bounce_count);
        Event::assertNotDispatched(SubscriberSignedUp::class);
    }

    #[DataProvider('shops')]
    public function test_an_unsubscription_from_another_list_does_not_keep_the_buyer_off_this_one(string $shop, string $event): void
    {
        $left = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->buyer->contactLists()->attach($left, ['status' => 'unsubscribed']);

        $this->assertOrderSaved($this->order($shop, $event), $event);

        $this->assertSame('active', $this->membership());
        $this->assertSame('unsubscribed', $this->buyer->contactLists()->findOrFail($left->id)->pivot->status);
        Event::assertDispatchedTimes(SubscriberSignedUp::class, 1);
    }

    #[DataProvider('shops')]
    public function test_an_order_does_not_make_an_inactive_person_active(string $shop, string $event): void
    {
        $this->buyer->update(['is_active_global' => false]);

        $this->assertOrderSaved($this->order($shop, $event), $event);

        $this->assertFalse($this->buyer->fresh()->is_active_global);
    }

    // ==================== The blocklist ====================

    #[DataProvider('shops')]
    public function test_an_order_takes_the_address_off_the_blocklist(string $shop, string $event): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');
        SuppressionList::suppress($this->other->id, self::EMAIL, 'complaint');

        $this->assertOrderSaved($this->order($shop, $event), $event);

        $this->assertFalse($this->isBlocked($this->owner));
        $this->assertSame('active', $this->membership());
        Event::assertDispatchedTimes(SubscriberSignedUp::class, 1);

        // They bought in one account's shop: the other one's block is not theirs to lift
        $this->assertTrue($this->isBlocked($this->other));
    }

    #[DataProvider('shops')]
    public function test_a_buyer_whose_data_was_erased_is_a_new_contact(string $shop, string $event): void
    {
        // Erasure leaves no row, only the blocked address
        $this->buyer->forceDelete();
        SuppressionList::suppress($this->owner->id, self::EMAIL);

        // The shop passes the address as the person typed it
        $this->order($shop, $event, email: 'Anna@Example.com')->assertOk();

        $this->assertFalse($this->isBlocked($this->owner));
        $this->assertSame('active', $this->membership(Subscriber::where('user_id', $this->owner->id)->sole()));
    }

    #[DataProvider('shops')]
    public function test_a_lifted_block_leaves_the_unsubscription(string $shop, string $event): void
    {
        $this->buyer->contactLists()->attach($this->list, ['status' => 'unsubscribed']);
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'api');

        $this->assertOrderSaved($this->order($shop, $event), $event);

        $this->assertFalse($this->isBlocked($this->owner));
        $this->assertSame('unsubscribed', $this->membership());
        Event::assertNotDispatched(SubscriberSignedUp::class);
    }

    #[DataProvider('shops')]
    public function test_an_order_from_before_the_block_does_not_lift_it(string $shop, string $event): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');

        // Later by the clock on the wall of the shop, an hour earlier in fact
        $placedAt = now()->subHour()->setTimezone('+05:00')->toIso8601String();
        $this->assertOrderSaved($this->order($shop, $event, $placedAt), $event);

        $this->assertTrue($this->isBlocked($this->owner));
        $this->assertNull($this->membership());
        Event::assertNotDispatched(SubscriberSignedUp::class);
    }

    #[DataProvider('shops')]
    public function test_an_order_placed_after_the_block_lifts_it_also_when_reported_late(string $shop, string $event): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');
        $placedAt = now()->addHour()->setTimezone('-05:00')->toIso8601String();
        $this->travel(3)->days();

        $this->assertOrderSaved($this->order($shop, $event, $placedAt), $event);

        $this->assertFalse($this->isBlocked($this->owner));
        $this->assertSame('active', $this->membership());
    }

    // ==================== What each shop sends ====================

    public function test_woocommerce_order_date_must_be_a_date(): void
    {
        $this->order('woocommerce', 'order_completed', 'yesterday-ish')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order_date');
    }

    /** Shopify gives up on a webhook that keeps failing, and a repeat would not mend the date. */
    #[DataProvider('unreadableDates')]
    public function test_a_shopify_order_with_an_unreadable_date_is_saved(mixed $createdAt): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');

        $this->deliver('shopify', [
            'id' => 4711,
            'email' => self::EMAIL,
            'created_at' => $createdAt,
            'netsendo_list_id' => $this->list->id,
        ], 'orders/create')->assertOk();

        $this->assertSame('active', $this->membership());
    }

    public static function unreadableDates(): array
    {
        return ['text' => ['yesterday-ish'], 'list' => [['2026-12-28']], 'nothing' => [null]];
    }

    /** Shopify reports a first-time buyer as a new customer too, next to the order. */
    public function test_a_new_shopify_customer_stays_unsubscribed(): void
    {
        $this->buyer->contactLists()->attach($this->list, ['status' => 'unsubscribed']);

        $this->newShopifyCustomer()->assertOk();

        $this->assertSame('unsubscribed', $this->membership());
    }

    public function test_an_account_in_the_shop_is_not_an_order_and_lifts_no_block(): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');

        $this->newShopifyCustomer()->assertOk()->assertJson(['subscriber_id' => $this->buyer->id]);

        $this->assertTrue($this->isBlocked($this->owner));
        $this->assertNull($this->membership());
        Event::assertNotDispatched(SubscriberSignedUp::class);
    }

    private function newShopifyCustomer(): TestResponse
    {
        return $this->deliver('shopify', [
            'id' => 99,
            'email' => self::EMAIL,
            'created_at' => now()->addMinute()->toIso8601String(),
            'netsendo_list_id' => $this->list->id,
        ], 'customers/create');
    }
}
