<?php

namespace Tests\Feature;

use App\Jobs\ProcessCalendlyWebhook;
use App\Models\CalendlyEvent;
use App\Models\CalendlyIntegration;
use App\Models\CrmContact;
use App\Models\Notification;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A Calendly webhook counts only when it is signed with the key of the connection it is for.
 *
 * Calendly never returns the key: NetSendo chooses it when it creates the subscription and has to
 * keep it. Connections made before that have no key and get one with a new subscription.
 */
class CalendlyWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.calendly.com';

    private const KEY = 'key-of-the-owner';

    private const OTHER_KEY = 'key-of-the-other-account';

    private User $owner;

    private User $otherOwner;

    private CalendlyIntegration $integration;

    private CalendlyIntegration $otherIntegration;

    /** @var list<string> What was asked of Calendly, as "METHOD path" */
    private array $asked = [];

    /** @var list<array> The subscriptions NetSendo asked for */
    private array $subscriptions = [];

    /** @var list<string> The Calendly users whose organization refuses a new subscription */
    private array $refused = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The other account is the older one: a lookup without an account finds its rows first
        $this->otherOwner = User::factory()->create();
        $this->owner = User::factory()->create();

        $this->otherIntegration = $this->connection($this->otherOwner, 'OTHER', self::OTHER_KEY);
        $this->integration = $this->connection($this->owner, 'MINE', self::KEY);

        Queue::fake()->except([ProcessCalendlyWebhook::class]);
    }

    private function connection(User $user, string $calendlyUser, ?string $key, array $extra = []): CalendlyIntegration
    {
        return CalendlyIntegration::create(array_merge([
            'user_id' => $user->id,
            'client_id' => 'client-id-for-tests',
            'client_secret' => 'client-secret-for-tests',
            'access_token' => 'token',
            'refresh_token' => 'refresh',
            'token_expires_at' => now()->addHours(2),
            'is_active' => true,
            'calendly_user_uri' => self::API . "/users/{$calendlyUser}",
            'calendly_organization_uri' => self::API . "/organizations/{$calendlyUser}",
            'webhook_id' => self::API . "/webhook_subscriptions/OLD-{$calendlyUser}",
            'webhook_signing_key' => $key,
            'settings' => CalendlyIntegration::getDefaultSettings(),
        ], $extra));
    }

    private function booking(?string $calendlyUser = 'MINE', array $extra = []): string
    {
        return json_encode(array_merge([
            'event' => 'invitee.created',
            'created_at' => now()->toIso8601String(),
            'created_by' => $calendlyUser ? self::API . "/users/{$calendlyUser}" : null,
            'payload' => [
                'uri' => self::API . '/scheduled_events/B1/invitees/I1',
                'email' => 'jan@example.com',
                'name' => 'Jan Żółć',
                'scheduled_event' => [
                    'uri' => self::API . '/scheduled_events/B1',
                    'name' => 'Demo call',
                    'event_type' => self::API . '/event_types/T1',
                    'start_time' => '2027-01-10T10:00:00.000000Z',
                    'end_time' => '2027-01-10T10:30:00.000000Z',
                ],
            ],
        ], $extra));
    }

    /** The header as Calendly makes it: the time and the HMAC of "time.body". */
    private static function sign(string $body, string $key, int $secondsAgo = 0): string
    {
        $time = time() - $secondsAgo;

        return "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", $key);
    }

    private function deliver(string $body, ?string $signature, array $query = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_CALENDLY_WEBHOOK_SIGNATURE'] = $signature;
        }

        return $this->call('POST', route('api.webhooks.calendly', $query), [], [], [], $server, $body);
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(0, CalendlyEvent::count());
        $this->assertSame(0, Subscriber::count());
        $this->assertSame(0, CrmContact::count());
    }

    /** Calendly's side: the consent, the user and the subscriptions. */
    private function fakeCalendly(array $subscription = ['state' => 'active'], int $createStatus = 201): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($subscription, $createStatus) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $this->asked[] = $request->method() . ' ' . $path;

            if ($request->method() === 'POST' && $path === '/webhook_subscriptions') {
                if ($createStatus !== 201 || in_array(basename($request['organization']), $this->refused, true)) {
                    return Http::response(['title' => 'Permission Denied', 'message' => 'You do not have permission'], 403);
                }

                $this->subscriptions[] = $request->data();

                // As documented: the key is not in the answer
                return Http::response(['resource' => [
                    'uri' => self::API . '/webhook_subscriptions/NEW-' . count($this->subscriptions),
                    'callback_url' => $request['url'],
                    'state' => 'active',
                ]], 201);
            }

            return match (true) {
                $path === '/oauth/token' => Http::response(['access_token' => 'new-token', 'refresh_token' => 'new-refresh', 'expires_in' => 7200]),
                $path === '/users/me' => Http::response(['resource' => [
                    'uri' => self::API . '/users/MINE',
                    'current_organization' => self::API . '/organizations/MINE',
                    'email' => 'anna@example.test',
                    'name' => 'Anna',
                ]]),
                $path === '/event_types' => Http::response(['collection' => [['uri' => self::API . '/event_types/T1', 'name' => 'Demo call']]]),
                $request->method() === 'DELETE' => Http::response(null, 204),
                default => $subscription === [] ? Http::response(null, 404) : Http::response(['resource' => $subscription]),
            };
        });
    }

    /** The user comes back from Calendly's consent screen. */
    private function finishConnecting(CalendlyIntegration $pending): TestResponse
    {
        return $this->actingAs($this->owner)
            ->withSession(['calendly_oauth_state' => 'state', 'calendly_integration_id' => $pending->id])
            ->get(route('settings.calendly.callback', ['state' => 'state', 'code' => 'code']));
    }

    /* The webhook address ------------------------------------------------------------------ */

    public function test_a_signed_booking_reaches_the_account_it_belongs_to(): void
    {
        $body = $this->booking('MINE');

        $this->deliver($body, self::sign($body, self::KEY))->assertOk();

        $this->assertSame($this->owner->id, CalendlyEvent::sole()->user_id);
        $this->assertSame('Jan Żółć', CalendlyEvent::sole()->invitee_name);
        $this->assertSame($this->owner->id, CrmContact::sole()->user_id);
    }

    /** @return array<string, array{callable(string): ?string}> */
    public static function badSignatures(): array
    {
        return [
            'none' => [fn (string $body) => null],
            'empty' => [fn (string $body) => ''],
            'not a signature' => [fn (string $body) => 'v1=abc'],
            'another key' => [fn (string $body) => self::sign($body, 'guess')],
            'an empty key' => [fn (string $body) => self::sign($body, '')],
            'the key of another account' => [fn (string $body) => self::sign($body, self::OTHER_KEY)],
            'made for another body' => [fn (string $body) => self::sign($body . ' ', self::KEY)],
            'too old' => [fn (string $body) => self::sign($body, self::KEY, 301)],
            'from the future' => [fn (string $body) => self::sign($body, self::KEY, -310)],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_a_request_without_a_valid_signature_is_refused(callable $signature): void
    {
        $body = $this->booking('MINE');

        $this->deliver($body, $signature($body))->assertUnauthorized();

        $this->assertNothingSaved();
    }

    public function test_a_calendly_user_nobody_connected_reaches_no_account(): void
    {
        foreach ([null, self::sign($body = $this->booking('STRANGER'), self::KEY), self::sign($body, self::OTHER_KEY)] as $signature) {
            $this->deliver($body, $signature)->assertUnauthorized();
        }

        $this->assertNothingSaved();
    }

    public function test_a_request_that_names_no_calendly_user_is_refused(): void
    {
        $body = $this->booking(null);

        $this->deliver($body, self::sign($body, self::KEY))->assertUnauthorized();

        $this->assertNothingSaved();
    }

    public function test_a_body_that_is_not_what_calendly_sends_is_refused(): void
    {
        foreach (['', 'null', '"text"', '{"created_by":["x"]}'] as $body) {
            $this->deliver($body, self::sign($body, self::KEY))->assertUnauthorized();
        }

        $this->assertNothingSaved();
    }

    public function test_a_connection_without_a_key_takes_nothing(): void
    {
        $this->integration->update(['webhook_signing_key' => null]);
        $body = $this->booking('MINE');

        foreach ([null, self::sign($body, ''), self::sign($body, self::KEY)] as $signature) {
            $this->deliver($body, $signature)->assertUnauthorized();
        }

        $this->assertNothingSaved();
    }

    public function test_an_inactive_connection_takes_nothing(): void
    {
        $this->integration->update(['is_active' => false]);
        $body = $this->booking('MINE');

        $this->deliver($body, self::sign($body, self::KEY))->assertUnauthorized();

        $this->assertNothingSaved();
    }

    public function test_one_calendly_user_connected_in_two_accounts_is_told_apart_by_the_key(): void
    {
        $this->otherIntegration->update(['calendly_user_uri' => $this->integration->calendly_user_uri]);
        $body = $this->booking('MINE');

        $this->deliver($body, self::sign($body, self::KEY))->assertOk();
        $this->assertSame([$this->owner->id], CalendlyEvent::pluck('user_id')->all());

        $this->deliver($body, self::sign($body, self::OTHER_KEY))->assertOk();
        $this->assertSame([$this->owner->id, $this->otherOwner->id], CalendlyEvent::orderBy('id')->pluck('user_id')->all());
    }

    public function test_only_the_signed_body_is_read(): void
    {
        $body = json_encode(['created_by' => self::API . '/users/MINE']);

        $this->deliver($body, self::sign($body, self::KEY), ['event' => 'invitee.created'])->assertBadRequest();

        $this->assertNothingSaved();
    }

    /* The key --------------------------------------------------------------------------------- */

    public function test_connecting_an_account_keeps_the_key_given_to_calendly(): void
    {
        $this->integration->delete();
        $pending = $this->connection($this->owner, 'x', null, [
            'access_token' => null, 'is_active' => false, 'calendly_user_uri' => null, 'webhook_id' => null,
        ]);
        $this->fakeCalendly();

        $this->finishConnecting($pending)->assertSessionHas('success');

        $key = $this->subscriptions[0]['signing_key'];
        $connection = $pending->fresh();
        $this->assertSame($key, $connection->webhook_signing_key);
        $this->assertSame(self::API . '/webhook_subscriptions/NEW-1', $connection->webhook_id);

        $body = $this->booking('MINE');
        $this->deliver($body, self::sign($body, $key))->assertOk();
        $this->assertSame($this->owner->id, CalendlyEvent::sole()->user_id);
    }

    public function test_the_key_is_encrypted_in_the_database_and_stays_out_of_the_page(): void
    {
        $key = bin2hex(random_bytes(32));
        $this->integration->update(['webhook_signing_key' => $key]);

        $stored = DB::table('calendly_integrations')->where('id', $this->integration->id)->value('webhook_signing_key');

        $this->assertStringNotContainsString($key, $stored);
        $this->assertSame($key, $this->integration->fresh()->webhook_signing_key);
        $this->assertArrayNotHasKey('webhook_signing_key', $this->integration->fresh()->toArray());
    }

    /* The way back for a connection without a key --------------------------------------------- */

    public function test_checking_the_webhook_gives_a_connection_without_a_key_a_new_subscription(): void
    {
        $this->integration->update(['webhook_signing_key' => null]);
        $this->fakeCalendly();

        $this->actingAs($this->owner)
            ->post(route('settings.calendly.test-webhook', $this->integration))
            ->assertSessionHas('success');

        $connection = $this->integration->fresh();
        $this->assertSame(self::API . '/webhook_subscriptions/NEW-1', $connection->webhook_id);
        $this->assertSame($this->subscriptions[0]['signing_key'], $connection->webhook_signing_key);

        // The old subscription goes only when the new one is in place
        $changes = array_values(array_filter($this->asked, fn (string $call) => !str_starts_with($call, 'GET')));
        $this->assertSame(['POST /webhook_subscriptions', 'DELETE /webhook_subscriptions/OLD-MINE'], $changes);

        $body = $this->booking('MINE');
        $this->deliver($body, self::sign($body, $connection->webhook_signing_key))->assertOk();
        $this->assertSame(self::OTHER_KEY, $this->otherIntegration->fresh()->webhook_signing_key);
    }

    public function test_every_subscription_gets_an_address_of_its_own(): void
    {
        // Calendly refuses a second subscription of one user with the same address (409)
        $this->integration->update(['webhook_signing_key' => null]);
        $this->otherIntegration->update(['webhook_signing_key' => null]);
        $this->fakeCalendly();

        $this->actingAs($this->owner)->post(route('settings.calendly.test-webhook', $this->integration));
        $this->actingAs($this->otherOwner)->post(route('settings.calendly.test-webhook', $this->otherIntegration));

        [$first, $second] = array_column($this->subscriptions, 'url');
        $this->assertNotSame($first, $second);
        $this->assertNotSame(route('api.webhooks.calendly'), $first);
        $this->assertStringStartsWith(route('api.webhooks.calendly'), $first);
        $this->assertNotSame($this->subscriptions[0]['signing_key'], $this->subscriptions[1]['signing_key']);
    }

    public function test_a_refusal_from_calendly_leaves_the_connection_as_it_was(): void
    {
        $this->integration->update(['webhook_signing_key' => null]);
        $this->fakeCalendly(createStatus: 403);

        $this->actingAs($this->owner)
            ->post(route('settings.calendly.test-webhook', $this->integration))
            ->assertSessionHas('error');

        $connection = $this->integration->fresh();
        $this->assertSame(self::API . '/webhook_subscriptions/OLD-MINE', $connection->webhook_id);
        $this->assertNull($connection->webhook_signing_key);
        $this->assertNotContains('DELETE /webhook_subscriptions/OLD-MINE', $this->asked);
    }

    public function test_a_subscription_calendly_switched_off_is_replaced(): void
    {
        $this->fakeCalendly(['state' => 'disabled']);

        $this->actingAs($this->owner)
            ->post(route('settings.calendly.test-webhook', $this->integration))
            ->assertSessionHas('success');

        $this->assertSame(self::API . '/webhook_subscriptions/NEW-1', $this->integration->fresh()->webhook_id);
        $this->assertSame($this->subscriptions[0]['signing_key'], $this->integration->fresh()->webhook_signing_key);
    }

    public function test_a_connection_switched_off_by_a_failed_refresh_works_again_after_the_check(): void
    {
        // A single failed token refresh, also a passing one, makes the connection inactive
        $this->integration->update(['is_active' => false, 'token_expires_at' => now()->subHour()]);
        $this->fakeCalendly();

        $this->actingAs($this->owner)
            ->post(route('settings.calendly.test-webhook', $this->integration))
            ->assertSessionHas('success');

        $body = $this->booking('MINE');
        $this->deliver($body, self::sign($body, self::KEY))->assertOk();
        $this->assertSame($this->owner->id, CalendlyEvent::sole()->user_id);
    }

    public function test_a_working_connection_is_left_alone(): void
    {
        $this->fakeCalendly();

        $this->actingAs($this->owner)
            ->post(route('settings.calendly.test-webhook', $this->integration))
            ->assertSessionHas('success');

        $this->assertSame([], $this->subscriptions);
        $this->assertSame(self::KEY, $this->integration->fresh()->webhook_signing_key);
    }

    public function test_the_page_marks_a_connection_that_takes_no_bookings(): void
    {
        $this->connection($this->owner, 'OLD', null);

        $this->actingAs($this->owner)
            ->get(route('settings.calendly.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('integrations.0.webhook_ready', true)
                ->where('integrations.1.webhook_ready', false)
                ->missing('integrations.0.webhook_signing_key'));
    }

    public function test_connecting_the_same_calendly_account_again_renews_the_connection(): void
    {
        // The consent was withdrawn: the old connection cannot get a new subscription by itself
        $this->integration->update(['is_active' => false, 'webhook_signing_key' => null]);
        $this->integration->updateSetting('crm.default_status', 'prospect');
        $pending = $this->connection($this->owner, 'x', null, [
            'client_id' => 'client-id-of-a-new-app',
            'access_token' => null, 'is_active' => false, 'calendly_user_uri' => null, 'webhook_id' => null,
        ]);
        $this->fakeCalendly();

        $this->finishConnecting($pending)->assertSessionHas('success');

        // One connection: with two, every booking would be saved twice
        $connection = CalendlyIntegration::where('user_id', $this->owner->id)->sole();
        $this->assertTrue($connection->is($this->integration));
        $this->assertTrue($connection->is_active);
        $this->assertSame('prospect', $connection->getSetting('crm.default_status'));
        $this->assertSame('client-id-of-a-new-app', $connection->client_id);
        $this->assertSame('new-token', $connection->access_token);
        $this->assertSame($this->subscriptions[0]['signing_key'], $connection->webhook_signing_key);
        $this->assertContains('DELETE /webhook_subscriptions/OLD-MINE', $this->asked);
        $this->assertNotNull($this->otherIntegration->fresh());
    }

    /* Renewal by itself after the update -------------------------------------------------------- */

    /** A subscription made before the key was kept, as Calendly shows it. */
    private function oldSubscription(string $host = ''): array
    {
        return [
            'state' => 'active',
            'callback_url' => $host ? "https://{$host}/api/webhooks/calendly" : route('api.webhooks.calendly'),
        ];
    }

    public function test_connections_without_a_key_are_renewed_by_themselves(): void
    {
        $this->integration->update(['webhook_signing_key' => null]);
        $this->otherIntegration->update(['webhook_signing_key' => null]);
        $working = $this->connection($this->owner, 'WORKING', 'its-key');
        $this->connection($this->owner, 'PENDING', null, ['access_token' => null, 'is_active' => false, 'webhook_id' => null]);
        $this->fakeCalendly($this->oldSubscription());

        $this->artisan('calendly:renew-webhooks')->assertSuccessful();

        $this->assertCount(2, $this->subscriptions);
        $this->assertSame('its-key', $working->fresh()->webhook_signing_key);

        foreach (['MINE' => $this->integration, 'OTHER' => $this->otherIntegration] as $calendlyUser => $connection) {
            $body = $this->booking($calendlyUser);
            $this->deliver($body, self::sign($body, $connection->fresh()->webhook_signing_key))->assertOk();
            $this->assertSame(1, CalendlyEvent::where('user_id', $connection->user_id)->count());
            $this->assertContains("DELETE /webhook_subscriptions/OLD-{$calendlyUser}", $this->asked);
        }

        // Done once: the next run asks Calendly for nothing
        $this->asked = [];
        $this->artisan('calendly:renew-webhooks')->assertSuccessful();
        $this->assertSame([], $this->asked);
        $this->assertSame(0, Notification::count());
    }

    public function test_one_refused_connection_does_not_stop_the_others(): void
    {
        $this->integration->update(['webhook_signing_key' => null]);
        $this->otherIntegration->update(['webhook_signing_key' => null]);
        $this->refused = ['OTHER'];
        $this->fakeCalendly($this->oldSubscription());

        $this->artisan('calendly:renew-webhooks')->assertSuccessful();

        $this->assertFalse($this->otherIntegration->fresh()->isWebhookReady());
        $this->assertTrue($this->integration->fresh()->isWebhookReady());
    }

    public function test_the_user_is_told_once_when_the_renewal_keeps_failing(): void
    {
        $this->owner->update(['locale' => 'pl']);
        $this->integration->update(['webhook_signing_key' => null, 'calendly_user_name' => 'Anna']);
        $this->refused = ['MINE'];
        $this->fakeCalendly($this->oldSubscription());

        // The first failure may be a passing one: tried again after an hour, not every five minutes
        $this->artisan('calendly:renew-webhooks');
        $asked = count($this->asked);
        $this->travel(5)->minutes();
        $this->artisan('calendly:renew-webhooks');
        $this->assertCount($asked, $this->asked);
        $this->assertSame(0, Notification::count());

        $this->travel(1)->hours();
        $this->artisan('calendly:renew-webhooks');

        $notification = Notification::sole();
        $this->assertSame($this->owner->id, $notification->user_id);
        $this->assertSame(Notification::TYPE_WARNING, $notification->type);
        $this->assertSame('/settings/calendly', $notification->action_url);
        $this->assertSame(__('notifications.calendly_renewal_failed', [], 'pl'), $notification->title);
        $this->assertStringContainsString('Anna', $notification->message);

        // From then on once a day, without telling again
        $asked = count($this->asked);
        $this->travel(2)->hours();
        $this->artisan('calendly:renew-webhooks');
        $this->assertCount($asked, $this->asked);

        $this->travel(1)->days();
        $this->integration->update(['token_expires_at' => now()->addHours(2)]);
        $this->artisan('calendly:renew-webhooks');
        $this->assertGreaterThan($asked, count($this->asked));
        $this->assertSame(1, Notification::count());
    }

    public function test_a_subscription_working_for_another_server_is_left_alone(): void
    {
        // A copy of the database on a test server must not take the bookings from the real one
        $this->integration->update(['webhook_signing_key' => null]);
        $this->fakeCalendly($this->oldSubscription('panel.example.com'));

        $this->artisan('calendly:renew-webhooks')->assertSuccessful();

        $this->assertSame([], $this->subscriptions);
        $this->assertNotContains('DELETE /webhook_subscriptions/OLD-MINE', $this->asked);
        $this->assertFalse($this->integration->fresh()->isWebhookReady());
    }

    public function test_the_renewal_runs_every_five_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($event) => str_contains((string) $event->command, 'calendly:renew-webhooks'));

        $this->assertSame('*/5 * * * *', $event->expression);
    }

    public function test_the_notification_is_worded_in_every_language(): void
    {
        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            foreach (['notifications.calendly_renewal_failed', 'notifications.calendly_renewal_failed_message'] as $key) {
                $this->assertTrue(trans()->hasForLocale($key, $locale), "{$key} is missing in {$locale}");
            }
        }
    }
}
