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

    public function test_order_keeps_its_currency(): void
    {
        $this->webhook($this->order(['order_total' => '99,00', 'currency' => 'eur']), $this->plainKey)->assertOk();
        $this->webhook($this->order(['order_id' => 4712]), $this->plainKey)->assertOk();

        [$euro, $default] = RevenueEvent::orderBy('id')->get()->all();
        $this->assertSame(9900, $euro->amount);
        $this->assertSame('EUR', $euro->currency);
        $this->assertSame('PLN', $default->currency);
    }

    /** @return array<string, array{mixed}> */
    public static function unusableCurrencies(): array
    {
        return ['a word' => ['euro'], 'an object' => [['code' => 'EUR']], 'a number' => [978]];
    }

    #[DataProvider('unusableCurrencies')]
    public function test_an_order_in_an_unusable_currency_keeps_the_contact_and_books_nothing(mixed $currency): void
    {
        Event::fake([SubscriberSignedUp::class]);
        Log::spy();

        $this->webhook($this->order(['currency' => $currency]), $this->plainKey)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(1, $this->list->subscribers()->count());
        $this->assertSame(0, RevenueEvent::count());
        Event::assertDispatched(SubscriberSignedUp::class);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $context === [
                'user_id' => $this->user->id,
                'order_id' => 4711,
                'subscriber_id' => Subscriber::sole()->id,
            ])
            ->once();
    }

    public function test_an_empty_currency_is_the_default_one(): void
    {
        $this->webhook($this->order(['currency' => '']), $this->plainKey)->assertOk();

        $this->assertSame('PLN', RevenueEvent::sole()->currency);
    }

    public function test_a_negative_refund_total_counts_as_its_amount(): void
    {
        $this->webhook($this->order(), $this->plainKey)->assertOk();

        $this->webhook($this->refund(['refund_total' => '-40.00']), $this->plainKey)
            ->assertOk()
            ->assertJson(['refund_recorded' => true]);

        $this->assertSame(-4000, RevenueEvent::query()->refunds()->sole()->amount);
    }

    /** @return array<string, array{string}> */
    public static function unreadableTotals(): array
    {
        return ['with a currency' => ['99.00 PLN'], 'with a space' => ['1 234,56'], 'zero' => ['0.00']];
    }

    #[DataProvider('unreadableTotals')]
    public function test_a_refund_total_that_is_not_an_amount_is_rejected(string $total): void
    {
        $this->webhook($this->order(), $this->plainKey)->assertOk();

        $this->webhook($this->refund(['refund_total' => $total]), $this->plainKey)
            ->assertStatus(422)
            ->assertJsonValidationErrors('refund_total');

        $this->assertSame(0, RevenueEvent::query()->refunds()->count());
    }

    public function test_order_refunded_lowers_the_order(): void
    {
        $this->webhook($this->order(), $this->plainKey)->assertOk();
        $contact = Subscriber::sole()->getAttributes();

        $this->webhook($this->refund(), $this->plainKey)
            ->assertOk()
            ->assertExactJson(['success' => true, 'refund_recorded' => true]);

        $this->assertSame(-4000, RevenueEvent::query()->refunds()->sole()->amount);
        $this->assertSame($contact, Subscriber::sole()->getAttributes(), 'The contact was changed');
    }

    public function test_each_refund_id_is_one_refund(): void
    {
        $this->webhook($this->order(), $this->plainKey)->assertOk();

        $this->webhook($this->refund(['refund_total' => '10,50', 'refund_id' => 91]), $this->plainKey)->assertOk();
        $this->webhook($this->refund(['refund_total' => '10,50', 'refund_id' => 91]), $this->plainKey)
            ->assertOk()
            ->assertJson(['refund_recorded' => false]);
        $this->webhook($this->refund(['refund_total' => '10,50', 'refund_id' => '92']), $this->plainKey)->assertOk();

        $this->assertSame([-1050, -1050], RevenueEvent::query()->refunds()->pluck('amount')->all());
    }

    public function test_a_refund_of_an_unknown_order_creates_nothing(): void
    {
        $this->webhook($this->refund(), $this->plainKey)->assertOk()->assertJson(['refund_recorded' => false]);

        $this->assertNothingRecorded();
    }

    public function test_a_refund_needs_the_order_and_the_amount(): void
    {
        $this->webhook(['event' => 'order_refunded', 'refund_id' => str_repeat('9', 101)], $this->plainKey)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order_id', 'refund_total', 'refund_id']);
    }

    public function test_a_refund_the_ledger_cannot_record_is_to_be_sent_again(): void
    {
        $this->mock(SalesLedger::class, fn ($ledger) => $ledger->shouldReceive('recordOrderRefund')
            ->andThrow(new \RuntimeException('secret detail buyer@example.com')));
        Log::spy();

        $response = $this->webhook($this->refund(), $this->plainKey);

        $response->assertStatus(500)->assertJson(['success' => false]);
        $this->assertStringNotContainsString('secret detail', $response->getContent());
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'example.com'))
            ->once();
    }

    private function refund(array $overrides = []): array
    {
        return $overrides + ['event' => 'order_refunded', 'order_id' => 4711, 'refund_total' => '40.00'];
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
