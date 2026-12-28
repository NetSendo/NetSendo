<?php

namespace Tests\Feature;

use App\Events\SubscriberSignedUp;
use App\Models\ApiKey;
use App\Models\ContactList;
use App\Models\RevenueEvent;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * POST /webhooks/woocommerce looked the bearer key up in `api_keys.key` and
 * `api_keys.is_active`, columns the table never had (it stores `key_hash` and
 * `expires_at`). On MySQL every call ended in "Unknown column" (HTTP 500); on
 * SQLite the unknown identifiers fall back to string literals, so the lookup
 * matched nothing and the answer was 401. No order reached the list or the
 * revenue ledger. The webhook now authenticates the way the REST API does
 * (ApiKeyAuth) and asks for `subscribers:write`, as POST /api/v1/subscribers.
 */
class WooCommerceWebhookTest extends TestCase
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

    public function test_a_valid_key_adds_the_buyer_to_the_list_and_records_the_revenue(): void
    {
        Event::fake([SubscriberSignedUp::class]);

        $response = $this->webhook($this->order(), $this->plainKey);

        $response->assertOk()->assertJson(['success' => true]);

        $subscriber = Subscriber::where('user_id', $this->user->id)->where('email', 'buyer@example.com')->first();
        $this->assertNotNull($subscriber, 'The buyer was not saved as a subscriber of the key owner');
        $this->assertSame($subscriber->id, $response->json('subscriber_id'));
        $this->assertSame('Anna', $subscriber->first_name);
        $this->assertSame('woocommerce', $subscriber->source);

        $membership = $subscriber->contactLists()->where('contact_lists.id', $this->list->id)->first();
        $this->assertNotNull($membership, 'The buyer was not added to the list');
        $this->assertSame('active', $membership->pivot->status);
        $this->assertSame('woocommerce', $membership->pivot->source);

        // Autoresponders and automations of the list start from this event
        Event::assertDispatched(
            SubscriberSignedUp::class,
            fn (SubscriberSignedUp $event) => $event->subscriber->is($subscriber)
                && $event->list->is($this->list)
                && $event->source === 'woocommerce'
        );

        $revenue = RevenueEvent::where('user_id', $this->user->id)->first();
        $this->assertNotNull($revenue, 'The completed order did not reach the revenue ledger');
        $this->assertSame(RevenueEvent::SOURCE_WOOCOMMERCE, $revenue->source);
        $this->assertSame("{$this->user->id}:4711", $revenue->source_id);
        $this->assertSame(19900, $revenue->amount);
        $this->assertSame('PLN', $revenue->currency);
        $this->assertSame('buyer@example.com', $revenue->customer_email);
        $this->assertSame($subscriber->id, $revenue->subscriber_id);

        // The key shows as used in the panel, as after a REST API call
        $this->assertNotNull($this->key->fresh()->last_used_at);
    }

    public function test_the_same_order_sent_twice_is_one_revenue_event(): void
    {
        $this->webhook($this->order(), $this->plainKey)->assertOk();
        $this->webhook($this->order(), $this->plainKey)->assertOk();

        $this->assertSame(1, RevenueEvent::count());
        $this->assertSame(1, Subscriber::count());
    }

    public function test_a_pending_order_adds_the_buyer_without_revenue(): void
    {
        $this->webhook($this->order(['event' => 'order_pending']), $this->plainKey)->assertOk();

        $this->assertSame(1, $this->list->subscribers()->count());
        $this->assertSame(0, RevenueEvent::count());
    }

    public function test_a_request_without_a_key_is_rejected(): void
    {
        $this->webhook($this->order())->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_an_unknown_key_is_rejected(): void
    {
        $this->webhook($this->order(), 'ns_live_' . str_repeat('x', 32))->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_the_stored_hash_is_not_accepted_as_a_key(): void
    {
        $this->webhook($this->order(), $this->key->key_hash)->assertUnauthorized();

        $this->assertNothingRecorded();
    }

    public function test_an_expired_key_is_rejected(): void
    {
        $this->key->update(['expires_at' => now()->subMinute()]);

        $this->webhook($this->order(), $this->plainKey)->assertUnauthorized();

        $this->assertNothingRecorded();
        $this->assertNull($this->key->fresh()->last_used_at);
    }

    public function test_a_key_that_expires_later_still_works(): void
    {
        $this->key->update(['expires_at' => now()->addDay()]);

        $this->webhook($this->order(), $this->plainKey)->assertOk();
    }

    public function test_a_key_without_subscribers_write_is_refused(): void
    {
        $readOnly = ApiKey::generate($this->user->id, 'Read only', ['subscribers:read', 'lists:read'])['key'];

        $this->webhook($this->order(), $readOnly)->assertForbidden();

        $this->assertNothingRecorded();
    }

    public function test_a_key_of_another_account_cannot_write_to_this_list(): void
    {
        $stranger = User::factory()->create();
        $strangerKey = ApiKey::generate($stranger->id, 'Other shop', ['subscribers:write'])['key'];

        $response = $this->webhook($this->order(), $strangerKey);

        $this->assertNotTrue($response->json('success'));
        $this->assertNothingRecorded();
    }

    private function order(array $overrides = []): array
    {
        return $overrides + [
            'event' => 'order_completed',
            'email' => 'buyer@example.com',
            'first_name' => 'Anna',
            'last_name' => 'Nowak',
            'list_id' => $this->list->id,
            'order_id' => 4711,
            'product_id' => 12,
            'product_name' => 'Course',
            'order_total' => '199.00',
        ];
    }

    private function webhook(array $payload, ?string $bearer = null): TestResponse
    {
        return $this->postJson('/webhooks/woocommerce', $payload, $bearer ? ['Authorization' => "Bearer {$bearer}"] : []);
    }

    private function assertNothingRecorded(): void
    {
        $this->assertSame(0, Subscriber::count(), 'A subscriber was created');
        $this->assertSame(0, $this->list->subscribers()->count(), 'Somebody was added to the list');
        $this->assertSame(0, RevenueEvent::count(), 'A revenue event was recorded');
    }
}
