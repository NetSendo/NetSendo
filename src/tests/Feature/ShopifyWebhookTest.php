<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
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

        $response = $this->webhook('orders/paid', $this->order(), $strangerKey);

        $this->assertNotTrue($response->json('success'));
        $this->assertNothingRecorded();
    }

    public function test_a_failed_webhook_does_not_log_the_api_key_record(): void
    {
        Log::spy();

        // No e-mail in the order: the handler fails and logs the payload
        $this->webhook('orders/paid', ['id' => 1, 'netsendo_list_id' => $this->list->id], $this->plainKey)
            ->assertStatus(500)
            ->assertJson(['success' => false]);

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => $message === 'Shopify webhook error'
                && $context['payload'] === ['id' => 1, 'netsendo_list_id' => $this->list->id])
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
