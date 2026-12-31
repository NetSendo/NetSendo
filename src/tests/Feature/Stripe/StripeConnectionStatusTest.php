<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ImportStripeHistory;
use App\Jobs\ReconcileStripeConnection;
use App\Models\StripeConnection;
use App\Models\StripeEvent;
use App\Models\User;
use App\Services\Stripe\StripeEventTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Util\ApiVersion;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * What the Stripe settings page says about each connection: its event delivery, the
 * history import, the last check with Stripe and the journal of its events.
 */
class StripeConnectionStatusTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.stripe' => []]);
        Bus::fake([ImportStripeHistory::class, ReconcileStripeConnection::class]);
        $this->owner = User::factory()->create();
    }

    // --- The page ---

    public function test_page_shows_the_state_of_each_connection(): void
    {
        $ready = $this->connection([
            'webhook_endpoint_id' => 'we_secret_id',
            'webhook_api_version' => ApiVersion::CURRENT,
            'legacy_webhook_secret' => 'whsec_old',
            'last_event_at' => '2026-12-29 10:00:00',
            'history_state' => StripeConnection::HISTORY_DONE,
            'history_from' => '2025-12-29 09:00:00',
            'history_done_at' => '2026-12-29 09:10:00',
            'history_cursor' => 'ch_cursor',
            'reconciled_at' => '2026-12-29 04:00:00',
            'reconcile_result' => [
                'from' => '2026-12-26T04:00:00.000000Z',
                'to' => '2026-12-29T04:00:00.000000Z',
                'added' => 2,
                'differences' => true,
                'currencies' => ['PLN' => [
                    'stripe_paid' => 10000, 'netsendo_paid' => 9000, 'stripe_refunded' => 0, 'netsendo_refunded' => 0,
                ]],
            ],
        ]);
        $manual = $this->connection([
            'history_state' => StripeConnection::HISTORY_FAILED,
            'history_error' => 'PermissionException',
            'reconciled_at' => '2026-12-27 04:00:00',
            // A job that was killed says no period
            'reconcile_result' => ['error' => 'TimeoutExceededException', 'failed_at' => '2026-12-29T05:00:00.000000Z'],
        ]);
        $missing = $this->connection([
            'webhook_secret' => null,
            'webhook_endpoint_id' => 'we_without_secret',
            'webhook_api_version' => '2020-01-01',
        ]);

        $response = $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('webhook_events', StripeEventTypes::HANDLED)
            ->where('connections.0.id', $ready->id)
            ->where('connections.0.last_event_at', $ready->last_event_at->toISOString())
            ->where('connections.0.events_setup', ['state' => 'ready', 'api_version_current' => true])
            ->where('connections.0.has_legacy_delivery', true)
            ->where('connections.0.history.state', 'done')
            ->where('connections.0.history.from', $ready->history_from->toISOString())
            ->where('connections.0.history.done_at', $ready->history_done_at->toISOString())
            ->where('connections.0.history.error', null)
            ->where('connections.0.reconciliation.at', $ready->reconciled_at->toISOString())
            ->where('connections.0.reconciliation.from', '2026-12-26T04:00:00.000000Z')
            ->where('connections.0.reconciliation.to', '2026-12-29T04:00:00.000000Z')
            ->where('connections.0.reconciliation.added', 2)
            ->where('connections.0.reconciliation.differences', true)
            ->where('connections.0.reconciliation.currencies.PLN.netsendo_paid', 9000)
            ->where('connections.0.reconciliation.error', null)
            ->where('connections.1.id', $manual->id)
            ->where('connections.1.events_setup', ['state' => 'manual', 'api_version_current' => false])
            ->where('connections.1.has_legacy_delivery', false)
            ->where('connections.1.last_event_at', null)
            ->where('connections.1.history.state', 'failed')
            ->where('connections.1.history.error', 'PermissionException')
            // The last check could not finish: nothing may read as "no differences"
            ->where('connections.1.reconciliation.error', 'TimeoutExceededException')
            ->where('connections.1.reconciliation.failed_at', '2026-12-29T05:00:00.000000Z')
            ->where('connections.1.reconciliation.differences', null)
            ->where('connections.1.reconciliation.currencies', [])
            ->where('connections.1.reconciliation.from', null)
            ->where('connections.1.reconciliation.at', $manual->reconciled_at->toISOString())
            ->where('connections.2.id', $missing->id)
            ->where('connections.2.events_setup.state', 'missing')
            ->where('connections.2.history.state', null)
            ->where('connections.2.reconciliation.at', null)
            ->where('connections.2.reconciliation.differences', null)
            ->where('connections.2.reconciliation.error', null));

        $json = json_encode($response->viewData('page'));
        foreach (['we_secret_id', 'we_without_secret', 'ch_cursor', 'whsec_', 'sk_test_'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json);
        }
    }

    // --- The journal ---

    public function test_journal_lists_the_newest_events_first_and_filters_by_state(): void
    {
        $connection = $this->connection();
        $this->entry($connection, 'evt_old', ['occurred_at' => '2026-12-27 10:00:00']);
        $this->entry($connection, 'evt_new', [
            'occurred_at' => '2026-12-29 10:00:00',
            'type' => 'charge.succeeded',
            'state' => StripeEvent::STATE_SKIPPED,
            'reason' => StripeEvent::REASON_ZERO_AMOUNT,
            'object_id' => 'ch_1',
            'attempts' => 2,
        ]);
        $this->entry($connection, 'evt_mid', [
            'occurred_at' => '2026-12-28 10:00:00',
            'state' => StripeEvent::STATE_ERROR,
            'reason' => 'SomethingUnheardOfException',
            'type' => 'new.kind_of_event',
            'object_id' => 'zz_1',
        ]);
        $this->entry($this->connection(), 'evt_elsewhere');

        $this->journal($connection)
            ->assertOk()
            ->assertJsonPath('pagination', ['current_page' => 1, 'last_page' => 1, 'total' => 3])
            ->assertJsonPath('events.0.state', 'skipped')
            ->assertJsonPath('events.0.type', 'charge.succeeded')
            ->assertJsonPath('events.0.type_label', 'Payment taken')
            ->assertJsonPath('events.0.reason', 'zero_amount')
            ->assertJsonPath('events.0.reason_label', 'The amount is zero')
            ->assertJsonPath('events.0.object_id', 'ch_1')
            ->assertJsonPath('events.0.object_url', 'https://dashboard.stripe.com/test/payments/ch_1')
            ->assertJsonPath('events.0.attempts', 2)
            ->assertJsonPath('events.0.occurred_at', StripeEvent::where('event_id', 'evt_new')->sole()->occurred_at->toISOString())
            // What has no words stays as it is stored, and what has no page no link
            ->assertJsonPath('events.1.type_label', 'new.kind_of_event')
            ->assertJsonPath('events.1.reason_label', 'SomethingUnheardOfException')
            ->assertJsonPath('events.1.object_url', null)
            ->assertJsonPath('events.2.reason', null)
            ->assertJsonPath('events.2.reason_label', null)
            ->assertJsonPath('events.2.object_url', null);

        $this->journal($connection, ['state' => 'error'])
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('events.0.type', 'new.kind_of_event');
        $this->journal($connection, ['state' => 'nonsense'])->assertStatus(422);
    }

    public function test_journal_comes_in_pages_of_fifty(): void
    {
        $connection = $this->connection();
        for ($i = 0; $i < 51; $i++) {
            $this->entry($connection, "evt_{$i}", ['object_id' => "ch_{$i}", 'occurred_at' => now()->subMinutes(51 - $i)]);
        }

        $this->journal($connection)->assertJsonCount(50, 'events')
            ->assertJsonPath('pagination', ['current_page' => 1, 'last_page' => 2, 'total' => 51])
            ->assertJsonPath('events.0.object_id', 'ch_50');
        $this->journal($connection, ['page' => 2])->assertJsonCount(1, 'events')
            ->assertJsonPath('events.0.object_id', 'ch_0');
    }

    public function test_every_handled_type_and_every_reason_has_words_in_all_languages(): void
    {
        $reasons = collect((new \ReflectionClass(StripeEvent::class))->getConstants())
            ->filter(fn ($value, string $name) => str_starts_with($name, 'REASON_'))
            ->values();
        $this->assertCount(18, StripeEventTypes::HANDLED);

        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            $types = trans('stripe.event_types', [], $locale);
            foreach (StripeEventTypes::HANDLED as $type) {
                $this->assertNotEmpty($types[$type] ?? null, "{$locale}: no words for {$type}");
            }
            $words = trans('stripe.event_reasons', [], $locale);
            foreach ($reasons as $reason) {
                $this->assertNotEmpty($words[$reason] ?? null, "{$locale}: no words for {$reason}");
            }
        }
    }

    public function test_journal_speaks_the_language_of_the_user(): void
    {
        $this->owner->update(['locale' => 'pl']);
        $connection = $this->connection();
        $this->entry($connection, 'evt_1', ['type' => 'charge.succeeded']);

        $this->journal($connection)->assertJsonPath('events.0.type_label', 'Pobrana płatność');
    }

    #[DataProvider('dashboardObjects')]
    public function test_journal_links_each_kind_of_object_to_stripe(string $id, string $path): void
    {
        $connection = $this->connection(['livemode' => true]);
        $this->entry($connection, 'evt_1', ['object_id' => $id]);

        $this->journal($connection)->assertJsonPath('events.0.object_url', "https://dashboard.stripe.com/{$path}");
    }

    public static function dashboardObjects(): array
    {
        return [
            ['ch_1', 'payments/ch_1'],
            ['py_1', 'payments/py_1'],
            ['pi_1', 'payments/pi_1'],
            // Stripe documents no page of its own for a session
            ['cs_live_1', 'search?query=cs_live_1'],
            ['in_1', 'invoices/in_1'],
            ['sub_1', 'subscriptions/sub_1'],
            ['dp_1', 'disputes/dp_1'],
            ['du_1', 'disputes/du_1'],
            ['cus_1', 'customers/cus_1'],
        ];
    }

    public function test_journal_searches_for_a_session_in_test_mode(): void
    {
        $connection = $this->connection();
        $this->entry($connection, 'evt_1', ['object_id' => 'cs_test_1']);

        $this->journal($connection)
            ->assertJsonPath('events.0.object_url', 'https://dashboard.stripe.com/test/search?query=cs_test_1');
    }

    #[DataProvider('failedRuns')]
    public function test_a_failed_run_is_named_in_words_when_there_are_any(string $error, ?string $words): void
    {
        $this->connection([
            'history_state' => StripeConnection::HISTORY_FAILED,
            'history_error' => $error,
            'reconcile_result' => ['error' => $error, 'failed_at' => '2026-12-29T05:00:00.000000Z'],
        ]);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('connections.0.history.error_label', $words)
            ->where('connections.0.reconciliation.error_label', $words));
    }

    public static function failedRuns(): array
    {
        return [
            ['RateLimitException', 'Stripe asked to slow down'],
            ['TimeoutExceededException', 'It took too long'],
            ['SessionsNotCompleted', 'Not all payments could be read in the time given'],
            ['SomethingUnheardOfException', null],
        ];
    }

    public function test_journal_of_another_account_is_refused(): void
    {
        $theirs = $this->connection(['user_id' => User::factory()->create()->id]);
        $this->entry($theirs, 'evt_1');

        $this->journal($theirs)->assertForbidden();
        $this->post(route('settings.stripe.connections.reconcile', $theirs))->assertForbidden();
        Bus::assertNothingDispatched();
    }

    public function test_journal_holds_no_address(): void
    {
        $connection = $this->connection();
        $this->deliver($this->event('evt_1', 'checkout.session.expired', [
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'status' => 'expired',
            'payment_status' => 'unpaid',
            'customer_details' => ['email' => 'buyer@example.com', 'name' => 'Jane Buyer'],
            'customer_email' => 'buyer@example.com',
            'amount_total' => 1000,
            'currency' => 'pln',
            'metadata' => [],
        ]), $connection)->assertOk();

        $content = $this->journal($connection)->assertOk()->assertJsonCount(1, 'events')->getContent();

        $this->assertStringNotContainsString('buyer@', $content);
        $this->assertStringNotContainsString('Jane Buyer', $content);
        $this->assertSame(
            ['id', 'type', 'type_label', 'state', 'reason', 'reason_label', 'object_id', 'object_url', 'occurred_at', 'attempts'],
            array_keys(json_decode($content, true)['events'][0])
        );
    }

    // --- Who may start what ---

    public function test_team_member_reads_the_journal_and_cannot_start_anything(): void
    {
        $connection = $this->connection();
        $this->entry($connection, 'evt_1');
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->journal($connection, user: $member)->assertOk()->assertJsonCount(1, 'events');
        foreach (['reconcile', 'history', 'events-setup'] as $action) {
            $this->actingAs($member)->post(route("settings.stripe.connections.{$action}", $connection))->assertForbidden();
        }
        Bus::assertNothingDispatched();
    }

    public function test_owner_starts_a_check_and_the_job_is_queued(): void
    {
        $connection = $this->connection();

        $this->actingAs($this->owner)->post(route('settings.stripe.connections.reconcile', $connection))
            ->assertRedirect(route('settings.stripe.index'))
            ->assertSessionHas('success', __('stripe.check_started'));

        Bus::assertDispatched(ReconcileStripeConnection::class, fn ($job) => $job->connectionId === $connection->id);
    }

    public function test_a_disconnected_connection_is_not_checked(): void
    {
        $connection = $this->connection(['disconnected_at' => now()]);

        $this->actingAs($this->owner)->post(route('settings.stripe.connections.reconcile', $connection))->assertNotFound();
        Bus::assertNothingDispatched();
    }

    private function connection(array $attributes = []): StripeConnection
    {
        return $this->stripeConnection($attributes + ['user_id' => $this->owner->id]);
    }

    private function entry(StripeConnection $connection, string $eventId, array $attributes = []): void
    {
        StripeEvent::create($attributes + [
            'stripe_connection_id' => $connection->id,
            'event_id' => $eventId,
            'type' => 'charge.succeeded',
            'occurred_at' => now(),
            'state' => StripeEvent::STATE_ACCEPTED,
        ]);
    }

    private function page(): TestResponse
    {
        return $this->actingAs($this->owner)->get(route('settings.stripe.index'));
    }

    private function journal(StripeConnection $connection, array $query = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->owner)
            ->getJson(route('settings.stripe.connections.events', ['connection' => $connection] + $query));
    }
}
