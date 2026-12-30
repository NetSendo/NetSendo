<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ImportStripeHistory;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Services\Stripe\StripeEventTypes;
use App\Services\Stripe\StripeWebhookSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Util\ApiVersion;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * NetSendo sets up the event delivery of a connection at Stripe by itself, keeps
 * its secret, replaces it when it can no longer be used and removes it on
 * disconnect.
 */
class StripeWebhookSetupTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private const TYPES = [
        'charge.succeeded', 'charge.captured', 'charge.refunded',
        'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed',
        'checkout.session.completed', 'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed', 'checkout.session.expired',
        'payment_intent.payment_failed', 'invoice.payment_failed', 'invoice.paid',
        'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted',
        'customer.subscription.paused', 'customer.subscription.resumed',
    ];

    private User $owner;

    /** @var array<string, array> Stripe's delivery endpoints, by id */
    private array $endpoints = [];

    /** @var array<string, array> answer to one request instead of the usual one, by "method path" */
    private array $refusals = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe' => []]);
        Bus::fake([ImportStripeHistory::class]);
        $this->siteAt('https://crm.example.com');
        $this->owner = User::factory()->create();
    }

    public function test_the_list_of_handled_events(): void
    {
        $this->assertEqualsCanonicalizing(self::TYPES, StripeEventTypes::HANDLED);
    }

    public function test_new_connection_gets_its_event_delivery_set_up(): void
    {
        $this->stripe();

        $response = $this->add();

        $response->assertSessionHasNoErrors()->assertSessionHas(
            'success',
            __('stripe.connection_added') . ' ' . __('stripe.events_ready')
        );
        $connection = StripeConnection::sole();
        $created = $this->sent('post', '/v1/webhook_endpoints');
        $this->assertCount(1, $created);
        $this->assertSame($connection->webhookUrl(), $created[0]['params']['url']);
        $this->assertStringStartsWith('https://crm.example.com/webhooks/stripe/', $created[0]['params']['url']);
        $this->assertEqualsCanonicalizing(self::TYPES, $created[0]['params']['enabled_events']);
        $this->assertSame('2026-02-25.clover', $created[0]['params']['api_version']);
        $this->assertSame('NetSendo', $created[0]['params']['description']);
        $this->assertSame('we_1', $connection->webhook_endpoint_id);
        $this->assertSame('whsec_made_1', $connection->webhook_secret);
        $this->assertSame(ApiVersion::CURRENT, $connection->webhook_api_version);
        $this->assertStringNotContainsString(
            'whsec_made_1',
            DB::table('stripe_connections')->value('webhook_secret') . json_encode(session()->all())
        );
    }

    public function test_second_run_creates_nothing(): void
    {
        $this->stripe();
        $connection = $this->connection();

        $this->assertReady($connection);
        $this->assertReady($connection);

        $this->assertCount(1, $this->sent('post', '/v1/webhook_endpoints'));
        $this->assertCount(1, $this->sent('get', '/v1/webhook_endpoints/we_1'));
        $this->assertSame([], $this->sent('post', '/v1/webhook_endpoints/we_1'));
    }

    public function test_missing_event_types_are_added(): void
    {
        $connection = $this->connection($this->ours());
        $this->endpoint('we_old', $connection, ['enabled_events' => ['charge.succeeded', 'payout.paid']]);
        $this->stripe();

        $this->assertReady($connection);

        $updated = $this->sent('post', '/v1/webhook_endpoints/we_old');
        $this->assertCount(1, $updated);
        // What the owner added there stays
        $this->assertEqualsCanonicalizing(
            [...self::TYPES, 'payout.paid'],
            $updated[0]['params']['enabled_events']
        );
        $this->assertSame([], $this->sent('post', '/v1/webhook_endpoints'));
        $this->assertSame('whsec_test', $connection->refresh()->webhook_secret);
    }

    public function test_delivery_that_is_switched_off_or_points_elsewhere_is_put_right(): void
    {
        $connection = $this->connection($this->ours());
        $this->endpoint('we_old', $connection, ['status' => 'disabled', 'url' => 'https://before.example.com/hook']);
        $this->stripe();

        $this->assertReady($connection);

        $params = $this->sent('post', '/v1/webhook_endpoints/we_old')[0]['params'];
        $this->assertSame($connection->webhookUrl(), $params['url']);
        // Booleans reach Stripe as words
        $this->assertSame('false', $params['disabled']);
    }

    public static function unusableDeliveries(): array
    {
        return [
            'made for another API version' => [['webhook_api_version' => '2024-01-01']],
            'its secret is gone' => [['webhook_secret' => null]],
        ];
    }

    #[DataProvider('unusableDeliveries')]
    public function test_delivery_that_cannot_be_used_is_replaced(array $state): void
    {
        $connection = $this->connection($state + $this->ours());
        $this->endpoint('we_old', $connection);
        $this->stripe();

        $this->assertReady($connection);

        $connection->refresh();
        $this->assertSame('we_1', $connection->webhook_endpoint_id);
        $this->assertSame('whsec_made_1', $connection->webhook_secret);
        $this->assertSame(ApiVersion::CURRENT, $connection->webhook_api_version);
        $this->assertCount(1, $this->sent('delete', '/v1/webhook_endpoints/we_old'));
        $this->assertSame(['we_1'], array_keys($this->endpoints));
    }

    public function test_secret_that_cannot_be_read_counts_as_gone(): void
    {
        $connection = $this->connection($this->ours());
        DB::table('stripe_connections')->where('id', $connection->id)->update(['webhook_secret' => 'not encrypted']);
        $this->endpoint('we_old', $connection);
        $this->stripe();

        $this->assertReady($connection);

        $this->assertSame('whsec_made_1', $connection->refresh()->webhook_secret);
    }

    public function test_new_delivery_stays_when_the_old_one_cannot_be_removed(): void
    {
        Log::spy();
        $connection = $this->connection(['webhook_api_version' => '2024-01-01'] + $this->ours());
        $this->endpoint('we_old', $connection);
        $this->refusals['delete /v1/webhook_endpoints/we_old'] = $this->stripeError(500);
        $this->stripe();

        $this->assertReady($connection);

        $this->assertSame('we_1', $connection->refresh()->webhook_endpoint_id);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_delivery_removed_at_stripe_is_made_again(): void
    {
        $connection = $this->connection($this->ours());
        $this->stripe();

        $this->assertReady($connection);

        $this->assertSame('we_1', $connection->refresh()->webhook_endpoint_id);
        $this->assertSame('whsec_made_1', $connection->webhook_secret);
    }

    public function test_key_without_the_permission_leads_to_the_manual_way(): void
    {
        Log::spy();
        $this->refusals['get /v1/webhook_endpoints'] = $this->stripeError(403);
        $this->stripe();
        $connection = $this->connection();
        $before = DB::table('stripe_connections')->where('id', $connection->id)->first();

        $this->assertSame(['state' => 'manual', 'reason' => 'permission'], $this->ensure($connection));

        $this->assertEquals($before, DB::table('stripe_connections')->where('id', $connection->id)->first());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['connection_id'] === $connection->id
                && $context['status'] === 403
                && !str_contains($message . json_encode($context), 'Refused')
        );
    }

    public static function refusedCreations(): array
    {
        $error = fn (int $status, array $error) => [json_encode(['error' => $error]), $status, []];

        return [
            'no permission' => [$error(403, ['message' => 'Refused']), 'permission'],
            'address parameter' => [$error(400, ['message' => 'Invalid URL', 'param' => 'url']), 'address'],
            'address code' => [$error(400, ['message' => 'Invalid URL', 'code' => 'url_invalid']), 'address'],
            'too many deliveries' => [
                $error(400, ['message' => 'You have reached the maximum of 16 test webhook endpoints.']),
                'limit',
            ],
            'key refused' => [$error(401, ['message' => 'Refused']), 'error'],
            'Stripe is down' => [$error(500, ['message' => 'Refused']), 'error'],
            'something else' => [$error(400, ['message' => 'Refused']), 'error'],
        ];
    }

    #[DataProvider('refusedCreations')]
    public function test_refused_delivery_saves_nothing(array $answer, string $reason): void
    {
        $this->refusals['post /v1/webhook_endpoints'] = $answer;
        $this->stripe();
        $connection = $this->connection();

        $this->assertSame(['state' => 'manual', 'reason' => $reason], $this->ensure($connection));

        $connection->refresh();
        $this->assertNull($connection->webhook_endpoint_id);
        $this->assertNull($connection->webhook_api_version);
        $this->assertSame('whsec_test', $connection->webhook_secret);
    }

    public function test_connection_without_a_usable_key_is_not_an_exception(): void
    {
        $connection = $this->connection(['secret_key' => null]);

        $this->assertSame(['state' => 'manual', 'reason' => 'error'], $this->ensure($connection));
    }

    public function test_address_that_is_not_https_is_not_sent_to_stripe(): void
    {
        $this->siteAt('http://crm.example.com');

        $this->assertSame(['state' => 'manual', 'reason' => 'address'], $this->ensure($this->connection()));
        $this->assertSame([], $this->stripeRequests);
    }

    public function test_sign_in_with_stripe_is_always_manual(): void
    {
        $connection = $this->connection(['mode' => 'oauth', 'stripe_account_id' => 'acct_1']);

        $this->assertSame(['state' => 'manual', 'reason' => 'oauth'], $this->ensure($connection));
        $this->assertSame([], $this->stripeRequests);
    }

    public function test_delivery_made_by_hand_at_the_same_address_is_not_doubled(): void
    {
        $connection = $this->connection(['webhook_secret' => null]);
        $this->endpoint('we_hand', $connection, ['description' => null]);
        $this->stripe();

        $this->assertSame(['state' => 'manual', 'reason' => 'existing_endpoint'], $this->ensure($connection));

        $this->assertSame('100', (string) $this->sent('get', '/v1/webhook_endpoints')[0]['params']['limit']);
        $this->assertSame([], array_filter($this->stripeRequests, fn (array $request) => $request['method'] !== 'get'));
        $this->assertNull($connection->refresh()->webhook_endpoint_id);
    }

    public function test_delivery_made_by_hand_with_its_secret_gets_the_missing_events(): void
    {
        $connection = $this->connection();
        $this->endpoint('we_hand', $connection, ['description' => 'Mine', 'enabled_events' => ['charge.succeeded']]);
        $this->stripe();

        $this->assertReady($connection);

        $this->assertEqualsCanonicalizing(
            self::TYPES,
            $this->sent('post', '/v1/webhook_endpoints/we_hand')[0]['params']['enabled_events']
        );
        $this->assertSame([], $this->sent('post', '/v1/webhook_endpoints'));
        $connection->refresh();
        // Not made here, so a disconnect leaves it alone
        $this->assertNull($connection->webhook_endpoint_id);
        $this->assertSame('whsec_test', $connection->webhook_secret);
    }

    public static function storedSecrets(): array
    {
        return [
            'no secret' => [null],
            // As on a connection moved over from the old settings, after an answer that never arrived
            'a secret of something else' => ['whsec_test'],
        ];
    }

    #[DataProvider('storedSecrets')]
    public function test_delivery_netsendo_made_and_does_not_know_is_replaced(?string $secret): void
    {
        $connection = $this->connection(['webhook_secret' => $secret]);
        $this->endpoint('we_lost', $connection);
        $this->stripe();

        $this->assertReady($connection);

        $connection->refresh();
        $this->assertSame('we_1', $connection->webhook_endpoint_id);
        $this->assertSame('whsec_made_1', $connection->webhook_secret);
        $this->assertSame(ApiVersion::CURRENT, $connection->webhook_api_version);
        $this->assertSame(['we_1'], array_keys($this->endpoints));
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), $connection)->assertOk();
    }

    public function test_lost_answer_of_a_creation_is_repaired_and_the_old_address_keeps_working(): void
    {
        $this->stripe();
        $connection = $this->connection(['answers_legacy_url' => true, 'webhook_secret' => 'whsec_copied']);
        $this->endpoint('we_lost', $connection);

        $this->assertReady($connection);

        $connection->refresh();
        $this->assertSame('whsec_copied', $connection->legacy_webhook_secret);
        $this->assertSame('whsec_made_1', $connection->webhook_secret);
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), secret: 'whsec_copied')->assertOk();
    }

    public function test_delivery_made_by_hand_decides_over_one_netsendo_left_there(): void
    {
        $connection = $this->connection();
        $this->endpoint('we_lost', $connection);
        $this->endpoint('we_hand', $connection, ['description' => null, 'enabled_events' => ['charge.succeeded']]);
        $this->stripe();

        $this->assertReady($connection);

        $this->assertCount(1, $this->sent('post', '/v1/webhook_endpoints/we_hand'));
        $this->assertSame([], $this->sent('post', '/v1/webhook_endpoints'));
        $this->assertSame(['we_lost', 'we_hand'], array_keys($this->endpoints));
        $this->assertSame('whsec_test', $connection->refresh()->webhook_secret);
    }

    public function test_secret_typed_over_netsendos_delivery_is_put_right_by_the_next_setup(): void
    {
        $this->stripe();
        $connection = $this->connection();
        $this->assertReady($connection);

        $this->actingAs($this->owner)
            ->put(route('settings.stripe.connections.update', $connection), [
                'name' => 'Stripe',
                'webhook_secret' => 'whsec_typed',
            ])
            ->assertSessionHasNoErrors();

        $connection->refresh();
        $this->assertNull($connection->webhook_endpoint_id);
        $this->assertNull($connection->webhook_api_version);
        $this->assertSame('whsec_typed', $connection->webhook_secret);
        // Saving only stores it
        $this->assertCount(1, $this->sent('post', '/v1/webhook_endpoints'));

        $this->assertReady($connection);

        $connection->refresh();
        $this->assertSame('we_2', $connection->webhook_endpoint_id);
        $this->assertSame(['we_2'], array_keys($this->endpoints));
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), $connection)->assertOk();
        $this->deliver($this->chargeEvent('evt_2', 'ch_2'), $connection, 'whsec_typed')->assertStatus(400);
    }

    public function test_revival_with_a_typed_secret_replaces_the_delivery_left_at_stripe(): void
    {
        $this->stripe();
        $this->add()->assertSessionHasNoErrors();
        $connection = StripeConnection::sole();
        $this->refusals['delete /v1/webhook_endpoints/we_1'] = $this->stripeError(500);
        $this->disconnect($connection)->assertSessionHasNoErrors();
        $this->assertSame('we_1', $connection->refresh()->webhook_endpoint_id);
        $this->refusals = [];

        $this->add(['webhook_secret' => 'whsec_typed'])
            ->assertSessionHas('success', __('stripe.connection_added') . ' ' . __('stripe.events_ready'));

        $connection->refresh();
        $this->assertTrue($connection->isActive());
        $this->assertSame('we_2', $connection->webhook_endpoint_id);
        $this->assertSame('whsec_made_2', $connection->webhook_secret);
        $this->assertSame(['we_2'], array_keys($this->endpoints));
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), $connection)->assertOk();
    }

    public function test_setup_waits_for_one_that_is_already_running(): void
    {
        $connection = $this->connection();
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Cache::lock("stripe:setup:{$connection->id}", 60)->get();

        $this->assertSame(['state' => 'manual', 'reason' => 'error'], $this->ensure($connection));
        $this->assertSame([], $this->stripeRequests);
    }

    public function test_old_address_keeps_working_after_the_setup(): void
    {
        $this->stripe();
        $connection = $this->connection(['answers_legacy_url' => true, 'legacy_webhook_secret' => 'whsec_old']);

        $this->assertReady($connection);

        $connection->refresh();
        $this->assertSame('whsec_old', $connection->legacy_webhook_secret);
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), secret: 'whsec_old')->assertOk();
        $this->deliver($this->chargeEvent('evt_2', 'ch_2'), $connection)->assertOk();
        $this->assertSame('whsec_made_1', $connection->webhook_secret);
        $this->assertSame(2, StripeTransaction::count());
    }

    public function test_secret_the_old_address_relied_on_is_kept_for_it(): void
    {
        $this->stripe();
        // No secret of its own: the old address was verified with the only one there was
        $connection = $this->connection(['answers_legacy_url' => true, 'webhook_secret' => 'whsec_typed']);

        $this->assertReady($connection);

        $this->assertSame('whsec_typed', $connection->refresh()->legacy_webhook_secret);
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), secret: 'whsec_typed')->assertOk();
    }

    public function test_event_that_arrives_on_both_addresses_is_handled_once(): void
    {
        $this->stripe();
        $connection = $this->connection(['answers_legacy_url' => true, 'legacy_webhook_secret' => 'whsec_old']);
        $this->assertReady($connection);
        $connection->refresh();

        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), secret: 'whsec_old')->assertOk();
        $this->deliver($this->chargeEvent('evt_1', 'ch_1'), $connection)->assertOk();

        $this->assertSame(1, StripeEvent::count());
        $this->assertSame(1, StripeTransaction::count());
    }

    public function test_disconnecting_removes_the_delivery_netsendo_made(): void
    {
        $this->stripe();
        $connection = $this->connection();
        $this->assertReady($connection);

        $this->disconnect($connection)->assertSessionHasNoErrors();

        $this->assertCount(1, $this->sent('delete', '/v1/webhook_endpoints/we_1'));
        $connection->refresh();
        $this->assertFalse($connection->isActive());
        $this->assertNull($connection->webhook_endpoint_id);
        $this->assertNull($connection->webhook_api_version);
    }

    public function test_connection_is_disconnected_even_when_the_delivery_cannot_be_removed(): void
    {
        Log::spy();
        $connection = $this->connection($this->ours());
        $this->refusals['delete /v1/webhook_endpoints/we_old'] = $this->stripeError(500);
        $this->stripe();

        $this->disconnect($connection)->assertSessionHasNoErrors();

        $connection->refresh();
        $this->assertFalse($connection->isActive());
        $this->assertNull($connection->secret_key);
        $this->assertSame('we_old', $connection->webhook_endpoint_id);
        $this->assertSame(ApiVersion::CURRENT, $connection->webhook_api_version);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_delivery_already_gone_at_stripe_is_forgotten_on_disconnect(): void
    {
        $connection = $this->connection($this->ours());
        $this->stripe();

        $this->disconnect($connection)->assertSessionHasNoErrors();

        $this->assertNull($connection->refresh()->webhook_endpoint_id);
    }

    public function test_disconnecting_asks_nothing_when_netsendo_made_no_delivery(): void
    {
        $this->disconnect($this->connection(['stripe_account_id' => 'acct_1']))->assertSessionHasNoErrors();

        $this->assertSame([], $this->stripeRequests);
    }

    public function test_owner_sets_the_delivery_up_from_the_settings(): void
    {
        $this->stripe();
        $connection = $this->connection();

        $this->setUpEvents($connection)
            ->assertRedirect(route('settings.stripe.index'))
            ->assertSessionHas('success', __('stripe.events_ready'));
    }

    public function test_manual_way_is_explained_to_the_owner(): void
    {
        $connection = $this->connection(['mode' => 'oauth', 'stripe_account_id' => 'acct_1']);

        $this->setUpEvents($connection)->assertSessionHas('error', __('stripe.events_manual_oauth'));
    }

    public function test_only_the_owner_of_an_active_connection_sets_the_delivery_up(): void
    {
        $connection = $this->connection();

        $this->setUpEvents($connection, User::factory()->create(['admin_user_id' => $this->owner->id]))->assertForbidden();
        $this->setUpEvents($connection, User::factory()->create())->assertForbidden();
        $connection->update(['disconnected_at' => now()]);
        $this->setUpEvents($connection)->assertNotFound();
        $this->assertSame([], $this->stripeRequests);
    }

    // --- Helpers ---

    private function siteAt(string $root): void
    {
        URL::forceRootUrl($root);
        URL::forceScheme(parse_url($root, PHP_URL_SCHEME));
    }

    private function connection(array $attributes = []): StripeConnection
    {
        return $this->stripeConnection($attributes + ['user_id' => $this->owner->id]);
    }

    /** A connection whose delivery NetSendo made earlier. */
    private function ours(): array
    {
        return ['webhook_endpoint_id' => 'we_old', 'webhook_api_version' => ApiVersion::CURRENT];
    }

    private function endpoint(string $id, StripeConnection $connection, array $attributes = []): void
    {
        $this->endpoints[$id] = $attributes + [
            'id' => $id,
            'object' => 'webhook_endpoint',
            'url' => $connection->webhookUrl(),
            'enabled_events' => self::TYPES,
            'description' => 'NetSendo',
            'status' => 'enabled',
        ];
    }

    /** Answers as Stripe does for the account and its delivery endpoints. */
    private function stripe(): void
    {
        $this->stripeAnswers(function (string $method, string $url, array $params) {
            $path = parse_url($url, PHP_URL_PATH);

            if ($refusal = $this->refusals["{$method} {$path}"] ?? null) {
                return $refusal;
            }

            $ok = fn (array $body) => [json_encode($body), 200, []];

            if ($path === '/v1/account') {
                return $ok(['id' => 'acct_1', 'object' => 'account']);
            }

            if ($path === '/v1/webhook_endpoints') {
                if ($method === 'get') {
                    return $this->stripeList(array_values($this->endpoints));
                }

                $number = count($this->sent('post', '/v1/webhook_endpoints'));
                $made = ['id' => "we_{$number}", 'object' => 'webhook_endpoint', 'status' => 'enabled'] + $params;
                $this->endpoints["we_{$number}"] = $made;

                // Stripe names the secret only here
                return $ok($made + ['secret' => "whsec_made_{$number}"]);
            }

            $id = basename($path);

            if (!str_starts_with($path, '/v1/webhook_endpoints/')) {
                $this->fail("No answer for {$method} {$path}");
            }

            if (!isset($this->endpoints[$id])) {
                return $this->stripeError(404);
            }

            if ($method === 'delete') {
                unset($this->endpoints[$id]);

                return $ok(['id' => $id, 'object' => 'webhook_endpoint', 'deleted' => true]);
            }

            return $ok($this->endpoints[$id]);
        });
    }

    private function sent(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->stripeRequests,
            fn (array $request) => $request['method'] === $method && parse_url($request['url'], PHP_URL_PATH) === $path
        ));
    }

    private function ensure(StripeConnection $connection): array
    {
        return app(StripeWebhookSetup::class)->ensure($connection);
    }

    private function assertReady(StripeConnection $connection): void
    {
        $this->assertSame(['state' => 'ready', 'reason' => null], $this->ensure($connection));
    }

    private function add(array $values = []): TestResponse
    {
        return $this->actingAs($this->owner)->post(
            route('settings.stripe.connections.store'),
            $values + ['name' => 'Stripe', 'secret_key' => 'sk_test_A']
        );
    }

    private function disconnect(StripeConnection $connection): TestResponse
    {
        return $this->actingAs($this->owner)->delete(route('settings.stripe.connections.destroy', $connection));
    }

    private function setUpEvents(StripeConnection $connection, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->post(route('settings.stripe.connections.events-setup', $connection));
    }

    /** A payment that needs no further question to Stripe. */
    private function chargeEvent(string $eventId, string $chargeId): array
    {
        return $this->event($eventId, 'charge.succeeded', [
            'id' => $chargeId,
            'object' => 'charge',
            'status' => 'succeeded',
            'captured' => true,
            'amount' => 1000,
            'amount_captured' => 1000,
            'amount_refunded' => 0,
            'currency' => 'pln',
            'created' => time(),
            'payment_intent' => null,
            'billing_details' => ['email' => 'buyer@example.com', 'name' => 'Buyer'],
        ]);
    }
}
