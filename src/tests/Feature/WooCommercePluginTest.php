<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\Funnel;
use App\Models\FunnelStep;
use App\Models\FunnelSubscriber;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\SuppressionList;
use App\Models\User;
use App\Models\WooCommerceSettings;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\WooCommerce\PluginShop;
use Tests\TestCase;

/**
 * The NetSendo for WooCommerce plugin named the list `list_id`, POST /api/v1/subscribers asks for
 * `contact_list_id`, and every order was refused with a 422 the shop owner never saw: the order
 * was marked as sent all the same. Here the plugin itself runs (PluginShop) and its requests
 * reach the application, so the two cannot drift apart again unnoticed.
 *
 * Both accounts have the buyer among their contacts; the shop belongs to the owner.
 */
class WooCommercePluginTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'anna@example.com';

    private User $other;

    private User $owner;

    private ContactList $purchased;

    private ContactList $unpaid;

    private Subscriber $buyer;

    private string $key;

    /** @var list<array{status: int, body: string}|array{error: string}> answers given instead of the application's, first to last */
    private array $trouble = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = User::factory()->create();
        ContactList::factory()->create(['user_id' => $this->other->id]);
        Subscriber::factory()->create(['user_id' => $this->other->id, 'email' => self::EMAIL]);

        $this->owner = User::factory()->create();
        $this->purchased = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->unpaid = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->buyer = Subscriber::factory()->create(['user_id' => $this->owner->id, 'email' => self::EMAIL]);
        $this->key = ApiKey::generate($this->owner->id, 'Shop', ['subscribers:write'])['key'];
    }

    // ==================== A paid order ====================

    public function test_a_paid_order_puts_the_buyer_on_the_list_and_the_sale_in_the_ledger(): void
    {
        $shop = $this->shop()
            ->order(4711, [12 => 'Course'], ['total' => '199.00', 'currency' => 'EUR'])
            ->happens('status', 4711, 'processing')
            ->run();

        $this->assertSame('active', $this->membership($this->purchased));

        $sale = RevenueEvent::sole();
        $this->assertSame($this->owner->id, $sale->user_id);
        $this->assertSame($this->buyer->id, $sale->subscriber_id);
        $this->assertSame([19900, 'EUR', 'Course'], [$sale->amount, $sale->currency, $sale->product_name]);

        $this->assertNotEmpty($shop->meta[4711]['_netsendo_purchase_processed']);
        $this->assertSame([], $shop->tasks);
        $this->assertCount(1, $shop->notes[4711]);

        $this->assertSame(0, Subscriber::where('user_id', $this->other->id)->sole()->contactLists()->count());
    }

    public function test_an_order_that_is_paid_and_then_completed_is_sent_once(): void
    {
        $shop = $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'processing')
            ->happens('status', 4711, 'completed')
            ->run();

        $this->assertCount(1, $shop->requests);
    }

    public function test_an_order_of_two_products_with_lists_of_their_own_is_one_sale_of_the_whole_amount(): void
    {
        $course = ContactList::factory()->create(['user_id' => $this->owner->id]);

        $shop = $this->shop()
            ->product(12, ['purchase' => $course->id])
            ->order(4711, [12 => 'Course', 13 => ['Shirt - red', 'Shirt - blue']], ['total' => '340.50'])
            ->happens('status', 4711, 'completed')
            ->run();

        $this->assertSame('active', $this->membership($course));
        $this->assertSame('active', $this->membership($this->purchased));

        $sale = RevenueEvent::sole();
        $this->assertSame([34050, 'Course, Shirt - red, Shirt - blue'], [$sale->amount, $sale->product_name]);

        // Once per list, not once per product
        $this->assertCount(2, $shop->requests);
    }

    public function test_an_order_of_products_with_very_long_names_is_not_refused(): void
    {
        $this->shop()
            ->order(4711, [12 => str_repeat('ż', 200), 13 => str_repeat('ó', 200)])
            ->happens('status', 4711, 'completed')
            ->run();

        $this->assertSame('active', $this->membership($this->purchased));
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_two_shops_of_one_account_may_have_orders_of_the_same_number(): void
    {
        foreach (['https://shop.example' => '199.00', 'https://second.example/shop' => '50.00'] as $url => $total) {
            $this->shop($url)->order(4711, overrides: ['total' => $total])->happens('status', 4711, 'completed')->run();
        }

        $this->assertSame([19900, 5000], RevenueEvent::orderBy('id')->pluck('amount')->all());
    }

    public function test_a_shop_without_a_list_sends_nothing(): void
    {
        $shop = $this->shop(settings: ['default_purchase_list_id' => ''])
            ->order(4711)
            ->happens('status', 4711, 'completed')
            ->run();

        $this->assertSame([], $shop->requests);
        $this->assertSame([], $shop->tasks);
    }

    // ==================== An unpaid order ====================

    /** @return array<string, array{string}> */
    public static function checkouts(): array
    {
        return ['the classic checkout' => ['checkout'], 'the block checkout' => ['block_checkout']];
    }

    #[DataProvider('checkouts')]
    public function test_an_order_still_unpaid_after_half_an_hour_puts_the_buyer_on_the_unpaid_list(string $checkout): void
    {
        $shop = $this->shop()->order(4711)->happens($checkout, 4711)->run();

        // Every order is unpaid at the checkout: the payment comes after it
        $this->assertSame([], $shop->requests);
        $this->assertSame([1800], array_column($shop->tasks, 'delay'));

        $shop = $this->shop()->order(4711)->happens($checkout, 4711)->happens('run_tasks')->run();

        $this->assertSame('active', $this->membership($this->unpaid));
        $this->assertNull($this->membership($this->purchased));
        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame([], $shop->tasks);
        $this->assertCount(1, $shop->notes[4711]);
    }

    public function test_an_order_paid_within_half_an_hour_is_never_reported_as_unpaid(): void
    {
        $shop = $this->shop()
            ->order(4711)
            ->happens('checkout', 4711)
            ->happens('status', 4711, 'processing')
            ->happens('run_tasks')
            ->run();

        $this->assertCount(1, $shop->requests);
        $this->assertNull($this->membership($this->unpaid));
        $this->assertSame('active', $this->membership($this->purchased));
    }

    public function test_an_order_that_waits_for_a_bank_transfer_is_not_reported_as_unpaid(): void
    {
        $shop = $this->shop()
            ->order(4711)
            ->happens('checkout', 4711)
            ->happens('status', 4711, 'on-hold')
            ->happens('run_tasks')
            ->run();

        $this->assertSame([], $shop->requests);
    }

    /** The cart changed after a failed payment, so the shop made a new order of it. */
    public function test_a_buyer_who_paid_another_order_since_is_not_reported_as_unpaid(): void
    {
        $shop = $this->shop()
            ->order(4711)
            ->order(4712)
            ->happens('checkout', 4711)
            ->happens('status', 4712, 'processing')
            ->happens('run_tasks')
            ->run();

        $this->assertCount(1, $shop->requests);
        $this->assertNull($this->membership($this->unpaid));
    }

    public function test_an_earlier_purchase_does_not_hide_an_unpaid_order(): void
    {
        $this->shop()
            ->order(4710, overrides: ['status' => 'completed', 'created' => now()->subWeek()->toIso8601String()])
            ->order(4711)
            ->order(4712, overrides: ['status' => 'completed', 'email' => 'somebody.else@example.com'])
            ->happens('checkout', 4711)
            ->happens('run_tasks')
            ->run();

        $this->assertSame('active', $this->membership($this->unpaid));
    }

    public function test_a_second_attempt_at_the_checkout_starts_the_half_hour_again(): void
    {
        $shop = $this->shop()->order(4711)->happens('checkout', 4711)->happens('checkout', 4711)->run();

        $this->assertCount(1, $shop->tasks);
    }

    public function test_a_shop_without_a_list_for_unpaid_orders_plans_nothing(): void
    {
        $shop = $this->shop(settings: ['default_pending_list_id' => ''])->order(4711)->happens('checkout', 4711)->run();

        $this->assertSame([], $shop->tasks);
    }

    public function test_an_unpaid_order_that_was_refused_goes_again_until_it_is_paid(): void
    {
        $this->trouble = array_fill(0, 2, ['status' => 503, 'body' => '']);

        $shop = $this->shop()
            ->order(4711)
            ->happens('checkout', 4711)
            ->happens('run_tasks')
            ->happens('run_tasks')
            ->happens('status', 4711, 'completed')
            ->happens('run_tasks')
            ->run();

        $this->assertSame(
            ['order_pending', 'order_pending', 'order_completed'],
            array_map(fn (array $request) => json_decode($request['body'], true)['event'], $shop->requests)
        );
        $this->assertSame([], $shop->tasks);
    }

    public function test_a_buyer_who_pays_leaves_the_unpaid_list_and_its_reminders(): void
    {
        $reminders = $this->funnelOf($this->unpaid);
        $another = $this->funnelOf(ContactList::factory()->create(['user_id' => $this->owner->id]));
        FunnelSubscriber::enroll($another, $this->buyer);

        $shop = $this->shop()->order(4711)->happens('checkout', 4711)->happens('run_tasks');
        $shop->run();
        $this->assertSame('active', $this->membership($this->unpaid));
        $this->assertSame('waiting', $this->enrollment($reminders));

        $shop->happens('status', 4711, 'processing')->run();

        $this->assertNull($this->membership($this->unpaid));
        $this->assertSame('active', $this->membership($this->purchased));
        $this->assertSame('exited', $this->enrollment($reminders));
        $this->assertSame('active', $this->enrollment($another));
    }

    public function test_a_buyer_who_signed_up_to_the_unpaid_list_stays_on_it(): void
    {
        $this->buyer->contactLists()->attach($this->unpaid, ['status' => 'active', 'source' => 'form']);

        $this->shop()->order(4711)->happens('status', 4711, 'processing')->run();

        $this->assertSame('active', $this->membership($this->unpaid));
    }

    public function test_a_buyer_who_unsubscribed_from_the_unpaid_list_stays_unsubscribed_after_paying(): void
    {
        $this->shop()->order(4711)->happens('checkout', 4711)->happens('run_tasks')->run();
        $this->buyer->unsubscribeFromList($this->unpaid->id);

        $this->shop()->order(4711)->happens('status', 4711, 'processing')->run();

        $this->assertSame('unsubscribed', $this->membership($this->unpaid));
    }

    public function test_a_list_that_serves_unpaid_and_paid_orders_keeps_the_buyer(): void
    {
        $second = ContactList::factory()->create(['user_id' => $this->owner->id]);

        // The unpaid list of the first product is where buyers of the second one belong
        $this->shop()
            ->product(12, ['purchase' => $second->id, 'pending' => $this->unpaid->id])
            ->product(13, ['purchase' => $this->unpaid->id, 'pending' => $this->unpaid->id])
            ->order(4711, [13 => 'Book', 12 => 'Course'])
            ->happens('checkout', 4711)
            ->happens('run_tasks')
            ->happens('status', 4711, 'processing')
            ->run();

        $this->assertSame('active', $this->membership($this->unpaid));
        $this->assertSame('active', $this->membership($second));
    }

    public function test_an_order_takes_the_buyer_off_no_list_of_another_account(): void
    {
        $foreign = ContactList::factory()->create(['user_id' => $this->other->id]);
        $contact = Subscriber::where('user_id', $this->other->id)->sole();
        $contact->contactLists()->attach($foreign, ['status' => 'active', 'source' => 'woocommerce_unpaid']);
        $reminders = $this->funnelOf($foreign);
        FunnelSubscriber::enroll($reminders, $contact);

        $this->shop(settings: ['default_pending_list_id' => (string) $foreign->id])
            ->order(4711)
            ->happens('status', 4711, 'processing')
            ->run();

        $this->assertSame('active', $contact->contactLists()->sole()->pivot->status);
        $this->assertSame('active', $this->enrollment($reminders));
        $this->assertSame('active', $this->membership($this->purchased));
    }

    // ==================== A refund ====================

    public function test_refunds_lower_the_sale(): void
    {
        $shop = $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'completed')
            ->happens('refund', 4711, ['id' => 57, 'amount' => '10.50'])
            ->happens('refund', 4711, ['id' => 58, 'amount' => '10.50'])
            ->run();

        $this->assertSame([-1050, -1050], RevenueEvent::query()->refunds()->pluck('amount')->all());
        $this->assertCount(3, $shop->requests);
        $this->assertCount(3, $shop->notes[4711]);
    }

    public function test_a_refund_that_was_refused_goes_again(): void
    {
        $this->trouble = [null, ['status' => 503, 'body' => '']];

        $shop = $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'completed')
            ->happens('refund', 4711, ['id' => 57, 'amount' => '10.50'])
            ->happens('run_tasks')
            ->run();

        $this->assertSame(-1050, RevenueEvent::query()->refunds()->sole()->amount);
        $this->assertSame([], $shop->tasks);
    }

    public function test_a_refund_waits_until_netsendo_knows_the_order(): void
    {
        $this->trouble = [['status' => 503, 'body' => '']];

        $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'processing')
            ->happens('refund', 4711, ['id' => 57, 'amount' => '10.50'])
            ->happens('run_tasks')
            ->run();

        $this->assertSame(19900, RevenueEvent::query()->sales()->sole()->amount);
        $this->assertSame(-1050, RevenueEvent::query()->refunds()->sole()->amount);
    }

    public function test_an_order_paid_back_before_netsendo_took_it_is_not_sent(): void
    {
        $this->trouble = [['status' => 503, 'body' => '']];

        $shop = $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'processing')
            ->happens('refund', 4711, ['id' => 57, 'amount' => '199.00'])
            ->happens('status', 4711, 'refunded')
            ->happens('run_tasks')
            ->run();

        $this->assertCount(1, $shop->requests);
        $this->assertSame(0, RevenueEvent::count());
    }

    /** WooCommerce writes one when goods come back to the stock and no money goes out. */
    public function test_a_refund_of_nothing_is_not_reported(): void
    {
        $shop = $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'completed')
            ->happens('refund', 4711, ['id' => 57, 'amount' => '0.00'])
            ->run();

        $this->assertCount(1, $shop->requests);
        $this->assertSame([], $shop->tasks);
    }

    // ==================== What the buyer had chosen ====================

    public function test_a_buyer_who_unsubscribed_from_the_list_stays_off_it(): void
    {
        $this->buyer->contactLists()->attach($this->purchased, ['status' => 'unsubscribed']);

        $shop = $this->shop()->order(4711)->happens('status', 4711, 'completed')->run();

        $this->assertSame('unsubscribed', $this->membership($this->purchased));
        $this->assertSame(1, RevenueEvent::count());
        $this->assertNotEmpty($shop->meta[4711]['_netsendo_purchase_processed']);
    }

    public function test_an_order_lifts_the_block_on_the_address_only_when_placed_after_it(): void
    {
        SuppressionList::suppress($this->owner->id, self::EMAIL, 'complaint');

        // By the clock on the wall of the shop the first one is later than the block
        $this->shop()
            ->order(4711, overrides: ['created' => now()->subHour()->setTimezone('+05:00')->toIso8601String()])
            ->happens('status', 4711, 'completed')
            ->run();
        $this->assertNull($this->membership($this->purchased));

        $this->shop()
            ->order(4712, overrides: ['created' => now()->addHour()->setTimezone('-05:00')->toIso8601String()])
            ->happens('status', 4712, 'completed')
            ->run();
        $this->assertSame('active', $this->membership($this->purchased));
    }

    // ==================== An order NetSendo did not take ====================

    public function test_a_refused_order_is_not_marked_as_sent_and_goes_again(): void
    {
        $this->trouble = [['status' => 401, 'body' => '{"error":"Unauthorized","message":"API key has expired"}']];

        $shop = $this->shop()->order(4711)->happens('status', 4711, 'completed')->run();

        $this->assertArrayNotHasKey('_netsendo_purchase_processed', $shop->meta[4711]);
        $this->assertCount(1, $shop->tasks);
        $this->assertCount(1, $shop->notes[4711]);
        $this->assertStringContainsString('API key has expired', $shop->notes[4711][0]);
        $this->assertSame(0, RevenueEvent::count());

        $this->trouble = [['error' => 'cURL error 28: timed out']];

        $shop = $this->shop()
            ->order(4711)
            ->happens('status', 4711, 'completed')
            ->happens('run_tasks')
            ->run();

        $this->assertNotEmpty($shop->meta[4711]['_netsendo_purchase_processed']);
        $this->assertSame([], $shop->tasks);
        $this->assertSame('active', $this->membership($this->purchased));
        $this->assertSame(1, RevenueEvent::count());
    }

    public function test_only_the_list_that_was_refused_is_sent_again(): void
    {
        $course = ContactList::factory()->create(['user_id' => $this->owner->id]);
        $this->trouble = [null, ['status' => 503, 'body' => '<html>Maintenance</html>']];

        $shop = $this->shop()
            ->product(12, ['purchase' => $course->id])
            ->order(4711, [12 => 'Course', 13 => 'Book'])
            ->happens('status', 4711, 'completed')
            ->happens('run_tasks')
            ->run();

        $this->assertSame(
            [$course->id, $this->purchased->id, $this->purchased->id],
            array_map(fn (array $request) => json_decode($request['body'], true)['list_id'], $shop->requests)
        );
        $this->assertSame('active', $this->membership($this->purchased));
        $this->assertNotEmpty($shop->meta[4711]['_netsendo_purchase_processed']);
    }

    public function test_the_shop_stops_asking_after_a_few_days_and_the_owner_can_send_the_order_again(): void
    {
        $down = array_fill(0, 6, ['status' => 500, 'body' => '']);
        $this->trouble = $down;

        $shop = $this->shop()->order(4711)->happens('status', 4711, 'processing');
        foreach (range(1, 7) as $ignored) {
            $shop->happens('run_tasks');
        }
        $shop->run();

        $this->assertCount(6, $shop->requests);
        $this->assertSame([], $shop->tasks);
        $this->assertArrayNotHasKey('_netsendo_purchase_processed', $shop->meta[4711]);
        $this->assertCount(2, $shop->notes[4711], 'One note when it starts, one when it gives up');

        // The same again, and then the owner completes the order
        $this->trouble = $down;
        $shop->happens('status', 4711, 'completed')->run();

        $this->assertNotEmpty($shop->meta[4711]['_netsendo_purchase_processed']);
        $this->assertSame('active', $this->membership($this->purchased));
    }

    // ==================== Shops with the plugin up to 1.1.1 ====================

    public function test_a_paid_order_of_the_old_plugin_is_handled_like_any_other(): void
    {
        $this->connectedStore($this->other, 'https://shop.example', 'USD');
        $this->connectedStore($this->owner, 'https://second.example', 'GBP');
        $this->connectedStore($this->owner, 'http://www.Shop.example/', 'EUR');

        // The old plugin sends an order once per product
        foreach (['Course' => 12, 'Book' => 13] as $name => $productId) {
            $this->oldPlugin(['product_id' => $productId, 'product_name' => $name])->assertSuccessful();
        }

        $this->assertSame('active', $this->membership($this->purchased));

        $sale = RevenueEvent::sole();
        $this->assertSame($this->owner->id, $sale->user_id);
        $this->assertSame($this->buyer->id, $sale->subscriber_id);
        $this->assertSame([19900, 'EUR', 'Course'], [$sale->amount, $sale->currency, $sale->product_name]);
        $this->assertSame(0, Subscriber::where('user_id', $this->other->id)->sole()->contactLists()->count());
    }

    public function test_an_order_of_the_old_plugin_from_a_shop_that_is_not_connected_is_in_pln(): void
    {
        $this->connectedStore($this->owner, 'https://second.example', 'GBP');

        $this->oldPlugin()->assertSuccessful();
        $this->oldPlugin(['order_id' => 4712], userAgent: 'curl/8')->assertSuccessful();

        $this->assertSame(['PLN', 'PLN'], RevenueEvent::pluck('currency')->all());
    }

    public function test_an_order_of_the_old_plugin_respects_what_the_buyer_had_chosen(): void
    {
        $this->buyer->contactLists()->attach($this->purchased, ['status' => 'unsubscribed']);

        $this->oldPlugin()->assertSuccessful();

        $this->assertSame('unsubscribed', $this->membership($this->purchased));
        $this->assertSame(1, RevenueEvent::count());
    }

    /** That plugin reports every order as unpaid, just before the payment. */
    public function test_an_unpaid_order_of_the_old_plugin_is_still_refused(): void
    {
        $this->oldPlugin(['order_total' => null, 'order_status' => 'pending'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('contact_list_id');

        $this->assertNull($this->membership($this->purchased));
    }

    public function test_other_requests_without_a_list_are_still_refused(): void
    {
        foreach ([['source' => 'my-form'], ['source' => ['woocommerce']], ['order_id' => null]] as $fields) {
            $this->oldPlugin($fields)->assertUnprocessable()->assertJsonValidationErrors('contact_list_id');
        }

        $this->assertNull($this->membership($this->purchased));
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_the_old_plugin_needs_a_key_that_may_write(): void
    {
        $this->key = ApiKey::generate($this->owner->id, 'Reader', ['subscribers:read'])['key'];

        $this->oldPlugin()->assertForbidden();

        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_after_the_plugin_is_updated_an_earlier_order_is_not_sent_again_but_its_refund_is(): void
    {
        $this->oldPlugin()->assertSuccessful();

        $this->shop()
            ->order(4711, overrides: ['status' => 'processing', 'meta' => ['_netsendo_purchase_processed' => 1766900000]])
            ->happens('status', 4711, 'completed')
            ->happens('refund', 4711, ['id' => 57, 'amount' => '10.50'])
            ->run();

        $this->assertSame([19900, -1050], RevenueEvent::orderBy('id')->pluck('amount')->all());
    }

    // ==================== Helpers ====================

    /** An order as the plugin up to 1.1.1 reports it, from its add_subscriber(). */
    private function oldPlugin(array $fields = [], string $userAgent = 'WordPress/6.8; https://shop.example'): TestResponse
    {
        return $this->postJson('/api/v1/subscribers', [
            'email' => self::EMAIL,
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
            'list_id' => (string) $this->purchased->id,
            'status' => 'active',
            'custom_fields' => array_filter($fields + [
                'source' => 'woocommerce',
                'order_id' => 4711,
                'product_id' => 12,
                'product_name' => 'Course',
                'order_total' => '199.00',
            ], fn ($value) => $value !== null),
        ], ['Authorization' => "Bearer {$this->key}", 'User-Agent' => $userAgent]);
    }

    private function connectedStore(User $user, string $url, string $currency): void
    {
        WooCommerceSettings::create([
            'user_id' => $user->id,
            'name' => 'Shop',
            'store_url' => $url,
            'consumer_key' => 'ck_test',
            'consumer_secret' => 'cs_test',
            'is_active' => true,
        ])->markAsVerified(['currency' => $currency]);
    }

    /** A funnel that starts when somebody joins the list. */
    private function funnelOf(ContactList $list): Funnel
    {
        $funnel = Funnel::factory()->active()->create([
            'user_id' => $list->user_id,
            'trigger_type' => Funnel::TRIGGER_LIST_SIGNUP,
            'trigger_list_id' => $list->id,
        ]);
        $wait = $funnel->steps()->create(['type' => FunnelStep::TYPE_DELAY, 'name' => 'Wait', 'delay_value' => 1, 'delay_unit' => 'days']);
        $funnel->steps()->create(['type' => FunnelStep::TYPE_START, 'name' => 'Start', 'next_step_id' => $wait->id]);

        return $funnel;
    }

    private function enrollment(Funnel $funnel): string
    {
        return FunnelSubscriber::where('funnel_id', $funnel->id)->sole()->status;
    }

    private function shop(string $url = 'https://shop.example', array $settings = []): PluginShop
    {
        return new PluginShop($settings + [
            'api_url' => 'https://netsendo.example',
            'api_key' => $this->key,
            'default_purchase_list_id' => (string) $this->purchased->id,
            'default_pending_list_id' => (string) $this->unpaid->id,
        ], $this->netsendo(), $url);
    }

    /** The application, unless the next answer is one of the trouble. */
    private function netsendo(): Closure
    {
        return function (array $request) {
            if ($answer = array_shift($this->trouble)) {
                return $answer;
            }

            $this->assertStringStartsWith('https://netsendo.example/', $request['url']);
            $response = $this->postJson(
                parse_url($request['url'], PHP_URL_PATH),
                json_decode($request['body'], true),
                $request['headers']
            );

            return ['status' => $response->status(), 'body' => $response->getContent()];
        };
    }

    private function membership(ContactList $list): ?string
    {
        return $this->buyer->contactLists()->whereKey($list->id)->first()?->pivot->status;
    }
}
