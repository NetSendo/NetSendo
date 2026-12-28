<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Sales\SalesLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /webhooks/shopify never got past its first two queries. The bearer key
 * was looked up in `api_keys.key` / `api_keys.is_active` (the table stores
 * `key_hash` and `expires_at`), and the buyer in `subscribers.contact_list_id`,
 * a column dropped when list membership moved to the contact_list_subscriber
 * pivot. On MySQL both are "Unknown column"; on SQLite the unknown identifiers
 * fall back to string literals, so the key lookup matched nothing (401).
 *
 * The webhook now authenticates the way the REST API does (ApiKeyAuth) with
 * `subscribers:write`, and saves the buyer in the key owner's account.
 */
class ShopifyWebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ContactList $list;
    private ApiKey $key;
    private string $plainKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->list = ContactList::factory()->create(['user_id' => $this->user->id]);

        ['key' => $this->plainKey, 'model' => $this->key] = ApiKey::generate($this->user->id, 'Shop', ['subscribers:write']);
    }

    public function test_a_valid_key_adds_the_buyer_of_a_paid_order_to_the_list(): void
    {
        Event::fake([SubscriberSignedUp::class]);

        $response = $this->webhook('orders/paid', $this->order(), $this->plainKey);

        $response->assertOk()->assertJson(['success' => true, 'topic' => 'orders/paid', 'is_new' => true]);

        $subscriber = Subscriber::where('user_id', $this->user->id)->where('email', 'buyer@example.com')->first();
        $this->assertNotNull($subscriber, 'The buyer was not saved as a subscriber of the key owner');
        $this->assertSame($subscriber->id, $response->json('subscriber_id'));
        $this->assertSame('Anna', $subscriber->first_name);
        $this->assertSame('Nowak', $subscriber->last_name);
        $this->assertSame('shopify', $subscriber->source);

        $membership = $subscriber->contactLists()->where('contact_lists.id', $this->list->id)->first();
        $this->assertNotNull($membership, 'The buyer was not added to the list');
        $this->assertSame('active', $membership->pivot->status);
        $this->assertSame('shopify', $membership->pivot->source);

        // Autoresponders and automations of the list start from this event
        Event::assertDispatched(
            SubscriberSignedUp::class,
            fn (SubscriberSignedUp $event) => $event->subscriber->is($subscriber)
                && $event->list->is($this->list)
                && $event->source === 'shopify'
        );

        // The key shows as used in the panel, as after a REST API call
        $this->assertNotNull($this->key->fresh()->last_used_at);
    }

    public function test_a_new_customer_is_added_to_the_list(): void
    {
        $response = $this->webhook('customers/create', [
            'id' => 5001,
            'email' => 'new@example.com',
            'first_name' => 'Jan',
            'last_name' => 'Kowalski',
            'netsendo_list_id' => $this->list->id,
        ], $this->plainKey);

        $response->assertOk()->assertJson(['success' => true, 'is_new' => true]);

        $subscriber = Subscriber::where('user_id', $this->user->id)->where('email', 'new@example.com')->first();
        $this->assertNotNull($subscriber);
        $this->assertSame('Jan', $subscriber->first_name);
        $this->assertTrue($this->list->subscribers()->whereKey($subscriber->id)->exists());
    }

    public function test_a_contact_the_account_already_has_is_reused(): void
    {
        $otherList = ContactList::factory()->create(['user_id' => $this->user->id]);
        $existing = Subscriber::factory()->create([
            'user_id' => $this->user->id,
            'email' => 'buyer@example.com',
            'first_name' => 'Old',
        ]);
        $existing->contactLists()->attach($otherList->id, ['status' => 'active', 'subscribed_at' => now()]);

        $response = $this->webhook('orders/paid', $this->order(), $this->plainKey);

        $response->assertOk()->assertJson(['success' => true, 'is_new' => false, 'subscriber_id' => $existing->id]);

        $this->assertSame(1, Subscriber::where('email', 'buyer@example.com')->count());
        $this->assertSame('Anna', $existing->fresh()->first_name);
        $this->assertTrue($this->list->subscribers()->whereKey($existing->id)->exists());
        $this->assertTrue($otherList->subscribers()->whereKey($existing->id)->exists());
    }

    public function test_a_request_without_a_key_is_rejected(): void
    {
        $this->webhook('orders/paid', $this->order())->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_an_unknown_key_is_rejected(): void
    {
        $this->webhook('orders/paid', $this->order(), 'ns_live_' . str_repeat('x', 32))->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_the_stored_hash_is_not_accepted_as_a_key(): void
    {
        $this->webhook('orders/paid', $this->order(), $this->key->key_hash)->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_an_expired_key_is_rejected(): void
    {
        $this->key->update(['expires_at' => now()->subMinute()]);

        $this->webhook('orders/paid', $this->order(), $this->plainKey)->assertUnauthorized();

        $this->assertNothingRecorded();
        $this->assertNull($this->key->fresh()->last_used_at);
    }

    public function test_a_key_without_subscribers_write_is_refused(): void
    {
        $readOnly = ApiKey::generate($this->user->id, 'Read only', ['subscribers:read', 'lists:read'])['key'];

        $this->webhook('orders/paid', $this->order(), $readOnly)->assertForbidden();

        $this->assertNothingRecorded();
    }

    public function test_a_key_of_another_account_cannot_write_to_this_list(): void
    {
        $stranger = User::factory()->create();
        $strangerKey = ApiKey::generate($stranger->id, 'Other shop', ['subscribers:write'])['key'];

        // The sale is the key owner's own; the list is not
        $this->webhook('orders/paid', $this->order(), $strangerKey)->assertOk()->assertJson(['contact_saved' => false]);
        $this->webhook('orders/create', $this->order(), $strangerKey)->assertStatus(500)->assertJson(['success' => false]);

        $this->assertSame($stranger->id, RevenueEvent::sole()->user_id);
        $this->assertNothingRecorded();
    }

    public function test_a_failed_webhook_does_not_log_the_api_key_record(): void
    {
        Log::spy();

        // No e-mail and no total in the order: the handler fails and logs it
        $this->webhook('orders/paid', ['id' => 1, 'netsendo_list_id' => $this->list->id], $this->plainKey)
            ->assertStatus(500)
            ->assertJson(['success' => false]);

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => $message === 'Shopify webhook error'
                // Neither the payload (the buyer's data) nor the key record
                && array_keys($context) === ['error', 'topic', 'user_id', 'shopify_id'])
            ->once();
    }

    public function test_a_valid_key_without_a_topic_is_a_bad_request(): void
    {
        $this->postJson('/webhooks/shopify', $this->order(), ['Authorization' => "Bearer {$this->plainKey}"])
            ->assertStatus(400);

        $this->assertNothingRecorded();
    }

    public function test_a_wrong_shopify_signature_is_rejected_when_a_secret_is_set(): void
    {
        config(['services.shopify.webhook_secret' => 'shpss_test_secret']);

        $this->webhook('orders/paid', $this->order(), $this->plainKey, ['X-Shopify-Hmac-SHA256' => base64_encode('forged')])
            ->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_a_correct_shopify_signature_is_accepted(): void
    {
        config(['services.shopify.webhook_secret' => 'shpss_test_secret']);

        $signature = base64_encode(hash_hmac('sha256', json_encode($this->order()), 'shpss_test_secret', true));

        $this->webhook('orders/paid', $this->order(), $this->plainKey, ['X-Shopify-Hmac-SHA256' => $signature])
            ->assertOk()
            ->assertJson(['success' => true]);
    }

    public function test_paid_order_is_a_sale(): void
    {
        $order = ['total_price' => '199.00', 'currency' => 'USD'] + $this->order();

        $this->webhook('orders/create', $order, $this->plainKey)->assertOk();
        $this->assertSame(0, RevenueEvent::count());

        $this->webhook('orders/paid', $order, $this->plainKey)->assertOk();
        $this->webhook('orders/paid', $order, $this->plainKey)->assertOk();
        $this->webhook('orders/create', $order, $this->plainKey)->assertOk();

        $sale = RevenueEvent::sole();
        $this->assertSame(RevenueEvent::SOURCE_SHOPIFY, $sale->source);
        $this->assertSame("{$this->user->id}:820982911946154508", $sale->source_id);
        $this->assertSame($this->user->id, $sale->user_id);
        $this->assertSame(19900, $sale->amount);
        $this->assertSame('USD', $sale->currency);
        $this->assertSame('buyer@example.com', $sale->customer_email);
        $this->assertSame(Subscriber::sole()->id, $sale->subscriber_id);
        $this->assertNull($sale->product_name);
    }

    public function test_a_test_order_is_not_a_sale(): void
    {
        $this->webhook('orders/paid', ['test' => true] + $this->order(), $this->plainKey)->assertOk();

        $this->assertSame(0, RevenueEvent::count());
        $this->assertSame(1, Subscriber::count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function ordersWithoutAUsableContact(): array
    {
        return [
            'no e-mail' => [['email' => null, 'customer' => null], 'No email found in order data'],
            'no list' => [['netsendo_list_id' => null], 'No list_id provided. Include netsendo_list_id in webhook configuration.'],
            'a list the account does not have' => [['netsendo_list_id' => 999999], 'List not found or access denied'],
        ];
    }

    #[DataProvider('ordersWithoutAUsableContact')]
    public function test_a_booked_order_whose_contact_cannot_be_saved_is_not_asked_for_again(array $overrides, string $reason): void
    {
        Log::spy();

        // The second time the sale is in the ledger already
        foreach (['first', 'repeated'] as $delivery) {
            $this->webhook('orders/paid', $overrides + $this->order(), $this->plainKey)
                ->assertOk()
                ->assertExactJson([
                    'success' => true,
                    'topic' => 'orders/paid',
                    'sale_recorded' => true,
                    'contact_saved' => false,
                    'message' => $reason,
                ]);
        }

        $this->assertSame(19900, RevenueEvent::sole()->amount);
        $this->assertNothingRecorded();
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => $message === 'Shopify webhook error'
                && $context === [
                    'error' => $reason,
                    'topic' => 'orders/paid',
                    'user_id' => $this->user->id,
                    'order_id' => 820982911946154508,
                ])
            ->twice();
    }

    #[DataProvider('ordersWithoutAUsableContact')]
    public function test_an_order_without_a_usable_contact_and_without_a_sale_is_an_error(array $overrides, string $reason): void
    {
        $order = $overrides + $this->order();

        $this->webhook('orders/create', $order, $this->plainKey)
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'error' => $reason]);
        $this->webhook('orders/paid', ['test' => true] + $order, $this->plainKey)
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'error' => $reason]);

        $this->assertSame(0, RevenueEvent::count());
        $this->assertNothingRecorded();
    }

    public function test_a_booked_order_whose_contact_failed_to_save_is_to_be_sent_again(): void
    {
        Subscriber::creating(fn () => throw new \RuntimeException('database is away'));

        $this->webhook('orders/paid', $this->order(), $this->plainKey)
            ->assertStatus(500)
            ->assertExactJson(['success' => false, 'error' => 'database is away']);

        $this->assertSame(1, RevenueEvent::count());
        $this->assertNothingRecorded();
    }

    public function test_a_sale_the_ledger_cannot_record_stops_before_the_contact(): void
    {
        $this->mock(SalesLedger::class, fn ($ledger) => $ledger->shouldReceive('recordOrder')
            ->andThrow(new \RuntimeException('secret detail buyer@example.com')));
        Log::spy();

        $response = $this->webhook('orders/paid', $this->order(), $this->plainKey);

        $response->assertStatus(500)->assertJson(['success' => false]);
        $this->assertStringNotContainsString('secret detail', $response->getContent());
        $this->assertNothingRecorded();
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'example.com'))
            ->once();
    }

    /** @return array<string, array{mixed}> */
    public static function unusableCurrencies(): array
    {
        return ['a word' => ['EURO'], 'an object' => [['code' => 'EUR']], 'a number' => [978]];
    }

    #[DataProvider('unusableCurrencies')]
    public function test_a_paid_order_in_an_unusable_currency_keeps_the_contact_and_books_nothing(mixed $currency): void
    {
        Log::spy();

        $this->webhook('orders/paid', ['currency' => $currency] + $this->order(), $this->plainKey)
            ->assertOk()
            ->assertJson(['success' => true, 'is_new' => true]);

        $this->assertSame(1, $this->list->subscribers()->count());
        $this->assertSame(0, RevenueEvent::count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $context === [
                'user_id' => $this->user->id,
                'order_id' => 820982911946154508,
            ])
            ->once();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unusableRefunds(): array
    {
        $refund = ['kind' => 'refund', 'status' => 'success', 'amount' => '10.00', 'currency' => 'USD'];
        $huge = ['amount' => '90000000000000000'] + $refund;

        return [
            'refund id as an object' => [['id' => ['email' => 'buyer@example.com']]],
            'order id as an object' => [['order_id' => ['email' => 'buyer@example.com']]],
            'order id as a boolean' => [['order_id' => true]],
            'amount as an array' => [['transactions' => [$refund, ['amount' => ['10.00']] + $refund]]],
            'amount as a boolean' => [['transactions' => [['amount' => true] + $refund]]],
            'amount that is not a number' => [['transactions' => [$refund, ['amount' => 'ten'] + $refund]]],
            'currency as an array' => [['transactions' => [['currency' => ['USD']] + $refund]]],
            'amounts whose sum overflows' => [['transactions' => [$huge, $huge]]],
        ];
    }

    #[DataProvider('unusableRefunds')]
    public function test_an_unusable_refund_is_not_asked_for_again(array $overrides): void
    {
        $this->sell();
        Log::spy();

        $this->webhook('refunds/create', $overrides + $this->refund(), $this->plainKey)
            ->assertOk()
            ->assertExactJson(['success' => true, 'topic' => 'refunds/create', 'refund_recorded' => false]);

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $context['user_id'] === $this->user->id
                && ! str_contains(json_encode($context), 'example.com'))
            ->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_refund_sums_successful_refund_transactions(): void
    {
        $this->sell();

        $this->webhook('refunds/create', $this->refund(), $this->plainKey)
            ->assertOk()
            ->assertExactJson(['success' => true, 'topic' => 'refunds/create', 'refund_recorded' => true]);
        $this->webhook('refunds/create', $this->refund(), $this->plainKey)
            ->assertOk()
            ->assertJson(['refund_recorded' => false]);

        $refund = RevenueEvent::query()->refunds()->sole();
        $this->assertSame(-4194, $refund->amount);
        $this->assertSame("{$this->user->id}:820982911946154508:refund:509562969", $refund->source_id);
    }

    public function test_only_refund_transactions_that_succeeded_count(): void
    {
        $this->sell();

        $this->webhook('refunds/create', $this->refund([
            ['kind' => 'refund', 'status' => 'success', 'amount' => '10.00', 'currency' => null],
            ['kind' => 'refund', 'status' => 'success', 'amount' => '5.50', 'currency' => 'USD'],
            ['kind' => 'void', 'status' => 'success', 'amount' => '7.00', 'currency' => 'EUR'],
            ['kind' => 'refund', 'status' => 'pending', 'amount' => '3.00', 'currency' => 'EUR'],
        ]), $this->plainKey)->assertOk()->assertJson(['refund_recorded' => true]);

        $this->assertSame(-1550, RevenueEvent::query()->refunds()->sole()->amount);
    }

    public function test_a_refund_without_money_or_of_an_unknown_order_books_nothing(): void
    {
        $this->sell();

        foreach ([$this->refund([]), ['order_id' => 12] + $this->refund()] as $payload) {
            $this->webhook('refunds/create', $payload, $this->plainKey)
                ->assertOk()
                ->assertJson(['success' => true, 'refund_recorded' => false]);
        }

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
    }

    public function test_a_refund_in_another_currency_is_not_booked(): void
    {
        $this->sell();

        $this->webhook('refunds/create', $this->refund([
            ['kind' => 'refund', 'status' => 'success', 'amount' => '10.00', 'currency' => 'EUR'],
        ]), $this->plainKey)->assertOk()->assertJson(['refund_recorded' => false]);

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
    }

    public function test_a_refund_with_transactions_in_two_currencies_is_not_booked(): void
    {
        $this->sell();
        Log::spy();

        $this->webhook('refunds/create', $this->refund([
            ['kind' => 'refund', 'status' => 'success', 'amount' => '10.00', 'currency' => 'USD'],
            ['kind' => 'refund', 'status' => 'success', 'amount' => '10.00', 'currency' => 'EUR'],
        ]), $this->plainKey)->assertOk()->assertJson(['refund_recorded' => false]);

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $context['refund_id'] === 509562969
                && $context['user_id'] === $this->user->id)
            ->once();
    }

    public function test_a_refund_the_ledger_cannot_record_is_to_be_sent_again(): void
    {
        $this->mock(SalesLedger::class, fn ($ledger) => $ledger->shouldReceive('recordOrderRefund')
            ->andThrow(new \RuntimeException('secret detail')));

        $response = $this->webhook('refunds/create', $this->refund(), $this->plainKey);

        $response->assertStatus(500)->assertJson(['success' => false]);
        $this->assertStringNotContainsString('secret detail', $response->getContent());
    }

    /** A paid order in USD, the one refund() gives money back for. */
    private function sell(): void
    {
        $this->webhook('orders/paid', ['currency' => 'USD'] + $this->order(), $this->plainKey)->assertOk();
    }

    private function refund(?array $transactions = null): array
    {
        return [
            'id' => 509562969,
            'order_id' => 820982911946154508,
            'transactions' => $transactions ?? [
                ['kind' => 'refund', 'status' => 'success', 'amount' => '41.94', 'currency' => 'USD'],
                ['kind' => 'refund', 'status' => 'failure', 'amount' => '10.00', 'currency' => 'USD'],
            ],
        ];
    }

    private function order(): array
    {
        return [
            'id' => 820982911946154508,
            'order_number' => 1001,
            'email' => 'buyer@example.com',
            'total_price' => '199.00',
            'currency' => 'PLN',
            'customer' => ['id' => 5001, 'email' => 'buyer@example.com', 'first_name' => 'Anna', 'last_name' => 'Nowak'],
            'billing_address' => ['first_name' => 'Anna', 'last_name' => 'Nowak'],
            'netsendo_list_id' => $this->list->id,
        ];
    }

    private function webhook(string $topic, array $payload, ?string $bearer = null, array $headers = []): TestResponse
    {
        return $this->postJson('/webhooks/shopify', $payload, $headers + ['X-Shopify-Topic' => $topic] + (
            $bearer ? ['Authorization' => "Bearer {$bearer}"] : []
        ));
    }

    private function assertNothingRecorded(): void
    {
        $this->assertSame(0, Subscriber::count(), 'A subscriber was created');
        $this->assertSame(0, $this->list->subscribers()->count(), 'Somebody was added to the list');
    }
}
