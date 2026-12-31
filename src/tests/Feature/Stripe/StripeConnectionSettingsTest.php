<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ImportStripeHistory;
use App\Models\RevenueEvent;
use App\Models\Setting;
use App\Models\StripeConnection;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Services\Stripe\StripeConnections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Stripe\Concerns\TalksToStripe;
use Tests\TestCase;

/**
 * The Stripe settings page: the accounts connected to the NetSendo account, who
 * may change them, and which keys are accepted.
 */
class StripeConnectionSettingsTest extends TestCase
{
    use RefreshDatabase;
    use TalksToStripe;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.stripe' => []]);
        Bus::fake([ImportStripeHistory::class]);
        $this->owner = User::factory()->create();
    }

    // --- The list and who may change it ---

    public function test_owner_adds_two_connections_and_sees_both(): void
    {
        $this->accounts(['sk_test_A' => 'acct_1', 'rk_test_B' => 'acct_2']);

        $this->add(['name' => 'Shop', 'publishable_key' => 'pk_test_A', 'webhook_secret' => 'whsec_A'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.stripe.index'));
        $this->add(['name' => 'Courses', 'secret_key' => 'rk_test_B'])->assertSessionHasNoErrors();

        $first = StripeConnection::orderBy('id')->first();
        $response = $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/StripeSettings/Index')
            ->has('connections', 2)
            ->has('connections.0', fn (AssertableInertia $connection) => $connection
                ->where('id', $first->id)
                ->where('name', 'Shop')
                ->where('mode', 'api_key')
                ->where('livemode', false)
                ->where('stripe_account_id', 'acct_1')
                ->where('publishable_key', 'pk_test_A')
                ->where('has_secret_key', true)
                ->where('has_webhook_secret', true)
                ->where('webhook_url', $first->webhookUrl())
                ->where('answers_legacy_url', false)
                ->where('legacy_webhook_url', null)
                ->where('products_count', 0)
                ->has('created_at')
                ->has('updated_at')
                ->where('owner_name', $this->owner->name)
                ->where('can_manage', true)
                ->where('last_event_at', null)
                ->where('events_setup', ['state' => 'manual', 'api_version_current' => false])
                ->where('has_legacy_delivery', false)
                ->has('history')
                ->has('reconciliation'))
            ->where('connections.1.name', 'Courses')
            ->where('connections.1.has_webhook_secret', false)
            ->where('can_create', true));

        $json = json_encode($response->viewData('page'));
        foreach (['sk_test_', 'rk_', 'whsec_'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_the_connection_behind_the_old_address_shows_it(): void
    {
        $this->connection(['answers_legacy_url' => true]);

        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('connections.0.answers_legacy_url', true)
            ->where('connections.0.legacy_webhook_url', route('webhooks.stripe')));
    }

    public function test_team_member_sees_the_list_and_cannot_change_it(): void
    {
        $connection = $this->connection();
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->page($member)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('connections', 1)
            ->where('connections.0.can_manage', false)
            ->where('platform.can_manage', false)
            ->where('can_create', false));

        $this->add([], $member)->assertForbidden();
        $this->change($connection, [], $member)->assertForbidden();
        $this->handOver($connection, 'new@example.com', $member)->assertForbidden();
        $this->actingAs($member)->postJson(route('settings.stripe.connections.test', $connection))->assertForbidden();
        $this->disconnect($connection, $member)->assertForbidden();
        $this->actingAs($member)->post(route('settings.stripe.platform.update'), ['client_id' => 'ca_1'])->assertForbidden();
        $this->assertTrue($connection->refresh()->isActive());
    }

    public function test_another_account_sees_nothing_and_cannot_touch_it(): void
    {
        $connection = $this->connection();
        $other = User::factory()->create();

        $this->page($other)->assertInertia(fn (AssertableInertia $page) => $page->has('connections', 0));

        $this->change($connection, [], $other)->assertForbidden();
        $this->handOver($connection, $other->email, $other)->assertForbidden();
        $this->actingAs($other)->postJson(route('settings.stripe.connections.test', $connection))->assertForbidden();
        $this->disconnect($connection, $other)->assertForbidden();
        $this->assertSame('Stripe', $connection->refresh()->name);
    }

    public function test_page_opens_when_a_stored_key_cannot_be_read(): void
    {
        $connection = $this->connection();
        $this->breakKeyOf($connection);

        $this->page()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('connections.0.has_secret_key', true));
    }

    // --- Adding ---

    public function test_key_stripe_refuses_is_not_stored(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(401));

        $this->add()->assertSessionHasErrors(['secret_key' => __('stripe.invalid_api_key')]);

        $this->assertSame(0, StripeConnection::count());
    }

    public function test_key_is_not_stored_when_stripe_does_not_answer(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(500));

        $this->add()->assertSessionHasErrors(['secret_key' => __('stripe.connection_error')]);

        $this->assertSame(0, StripeConnection::count());
    }

    public function test_keys_of_the_wrong_kind_are_refused_without_asking_stripe(): void
    {
        $this->add(['name' => str_repeat('a', 81), 'secret_key' => 'pk_test_1', 'publishable_key' => 'sk_test_1', 'webhook_secret' => 'we_1'])
            ->assertSessionHasErrors(['name', 'secret_key', 'publishable_key', 'webhook_secret']);
        $this->add(['secret_key' => 'sk_test_1 sk_test_2'])->assertSessionHasErrors('secret_key');

        $this->assertSame(0, StripeConnection::count());
    }

    public function test_restricted_key_without_account_access_is_accepted(): void
    {
        $this->accounts(['rk_test_1' => null]);

        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasNoErrors();

        $this->assertNull(StripeConnection::sole()->stripe_account_id);
        $this->assertSame(['/v1/account', '/v1/balance', '/v1/invoice_payments', '/v1/customers'], $this->pathsAsked());
    }

    public function test_restricted_key_that_reads_neither_is_refused(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(403));

        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasErrors(['secret_key' => __('stripe.key_permissions')]);

        $this->assertSame(0, StripeConnection::count());
    }

    public function test_same_stripe_account_cannot_be_connected_twice(): void
    {
        $this->accounts(['sk_test_A' => 'acct_1', 'sk_test_B' => 'acct_1']);
        $this->add()->assertSessionHasNoErrors();

        $this->add(['secret_key' => 'sk_test_B'])->assertSessionHasErrors([
            'secret_key' => __('stripe.connection_duplicate_named', ['name' => StripeConnection::sole()->name]),
        ]);
        $this->add(['secret_key' => 'sk_test_B'], User::factory()->create())
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate')]);

        $this->assertSame('sk_test_A', StripeConnection::sole()->secret_key);
    }

    public function test_same_key_cannot_be_added_twice_when_its_account_is_unknown(): void
    {
        $this->accounts(['rk_test_1' => null]);
        $this->connection(['secret_key' => 'rk_test_1']);

        $this->add(['secret_key' => 'rk_test_1'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate')]);

        $this->assertSame(1, StripeConnection::count());
    }

    public function test_same_key_cannot_be_added_twice_when_it_stopped_naming_its_account(): void
    {
        $this->accounts(['rk_test_1' => null]);
        $this->connection(['secret_key' => 'rk_test_1', 'stripe_account_id' => 'acct_1']);

        $duplicate = ['secret_key' => __('stripe.connection_duplicate')];
        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasErrors($duplicate);
        $this->add(['secret_key' => 'rk_test_1'], User::factory()->create())->assertSessionHasErrors($duplicate);

        $this->assertSame(1, StripeConnection::count());
    }

    public function test_test_and_live_keys_of_one_account_are_two_connections(): void
    {
        $this->accounts(['sk_test_A' => 'acct_1', 'sk_live_A' => 'acct_1']);

        $this->add()->assertSessionHasNoErrors();
        $this->add(['secret_key' => 'sk_live_A'])->assertSessionHasNoErrors();

        $this->assertSame([false, true], StripeConnection::orderBy('id')->pluck('livemode')->all());
    }

    public function test_reconnecting_the_same_stripe_account_revives_the_old_connection(): void
    {
        $this->accounts(['sk_test_A' => 'acct_1', 'sk_test_B' => 'acct_1']);
        $this->add();
        $connection = StripeConnection::sole();
        $transaction = $this->transaction($connection);
        $this->disconnect($connection);

        $this->add(['name' => 'Back again', 'secret_key' => 'sk_test_B', 'webhook_secret' => 'whsec_B'])
            ->assertSessionHasNoErrors();

        $revived = StripeConnection::sole();
        $this->assertSame($connection->id, $revived->id);
        $this->assertTrue($revived->isActive());
        $this->assertSame('Back again', $revived->name);
        $this->assertSame('sk_test_B', $revived->secret_key);
        $this->assertSame('whsec_B', $revived->webhook_secret);
        $this->assertSame($connection->webhook_key, $revived->webhook_key);
        $this->assertSame($transaction->getAttributes(), $transaction->fresh()->getAttributes());
    }

    public function test_connection_another_account_disconnected_is_not_revived(): void
    {
        $this->accounts(['sk_test_A' => 'acct_1']);
        $old = $this->connection(['user_id' => User::factory()->create()->id, 'stripe_account_id' => 'acct_1', 'disconnected_at' => now()]);

        $this->add()->assertSessionHasNoErrors();

        $this->assertFalse($old->refresh()->isActive());
        $this->assertSame($this->owner->id, StripeConnection::active()->sole()->user_id);
    }

    // --- Changing ---

    public function test_empty_secrets_keep_what_is_stored(): void
    {
        $connection = $this->connection(['publishable_key' => 'pk_test_1']);

        $this->change($connection, ['name' => 'Renamed', 'secret_key' => '', 'webhook_secret' => ''])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.stripe.index'));

        $connection->refresh();
        $this->assertSame('Renamed', $connection->name);
        $this->assertSame('sk_test_1', $connection->secret_key);
        $this->assertSame('whsec_test', $connection->webhook_secret);
        $this->assertSame('pk_test_1', $connection->publishable_key);
    }

    public function test_new_key_is_checked_and_names_the_account(): void
    {
        $this->accounts(['sk_test_2' => 'acct_1']);
        $connection = $this->connection();
        $shown = fn () => $this->page()->viewData('page')['props']['connections'][0]['updated_at'];
        $before = $shown();
        $this->travel(5)->seconds();

        $this->change($connection, ['secret_key' => 'sk_test_bad'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.invalid_api_key')]);
        $this->change($connection, ['secret_key' => 'sk_test_2', 'webhook_secret' => 'whsec_2', 'publishable_key' => 'pk_test_2'])
            ->assertSessionHasNoErrors();

        $connection->refresh();
        $this->assertSame('sk_test_2', $connection->secret_key);
        $this->assertSame('whsec_2', $connection->webhook_secret);
        $this->assertSame('pk_test_2', $connection->publishable_key);
        $this->assertSame('acct_1', $connection->stripe_account_id);
        $this->assertNotSame($before, $shown());
    }

    public function test_new_key_has_to_belong_to_the_same_account_and_mode(): void
    {
        $this->accounts(['sk_test_2' => 'acct_2']);
        $connection = $this->connection(['stripe_account_id' => 'acct_1']);

        $this->change($connection, ['secret_key' => 'sk_test_2'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.key_other_account')]);
        $this->change($connection, ['secret_key' => 'sk_live_1'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.key_other_mode')]);
        $this->assertSame('sk_test_1', $connection->refresh()->secret_key);
    }

    public function test_new_key_that_cannot_name_its_account_is_refused_when_the_account_is_known(): void
    {
        $this->accounts(['rk_test_1' => null]);
        $known = $this->connection(['stripe_account_id' => 'acct_1']);
        $unknown = $this->connection(['secret_key' => 'rk_test_2']);

        $this->change($known, ['secret_key' => 'rk_test_1'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.key_account_unreadable')]);
        $this->assertSame(['Stripe', 'sk_test_1'], [$known->refresh()->name, $known->secret_key]);

        $this->change($unknown, ['secret_key' => 'rk_test_1'])->assertSessionHasNoErrors();
        $this->assertSame('rk_test_1', $unknown->refresh()->secret_key);
    }

    public function test_new_key_of_another_connection_is_refused_when_it_cannot_name_its_account(): void
    {
        $this->accounts(['rk_test_1' => null]);
        $this->connection(['secret_key' => 'rk_test_1', 'stripe_account_id' => 'acct_1']);
        $unknown = $this->connection(['secret_key' => 'rk_test_2']);

        $this->change($unknown, ['secret_key' => 'rk_test_1'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate')]);

        $this->assertSame('rk_test_2', $unknown->refresh()->secret_key);
    }

    public function test_new_key_cannot_make_a_second_connection_of_one_account(): void
    {
        $this->accounts(['sk_test_2' => 'acct_1']);
        $this->connection(['stripe_account_id' => 'acct_1']);
        $unknown = $this->connection(['secret_key' => 'rk_test_1']);

        $this->change($unknown, ['secret_key' => 'sk_test_2'])
            ->assertSessionHasErrors(['secret_key' => __('stripe.connection_duplicate')]);

        $this->assertSame('rk_test_1', $unknown->refresh()->secret_key);
    }

    public function test_connection_without_a_key_takes_its_mode_from_the_first_one(): void
    {
        $this->accounts(['sk_test_1' => 'acct_1']);
        $connection = $this->connection(['secret_key' => null, 'livemode' => true]);

        $this->change($connection, ['secret_key' => 'sk_test_1'])->assertSessionHasNoErrors();

        $this->assertFalse($connection->refresh()->livemode);
    }

    public function test_key_that_cannot_be_read_can_be_replaced(): void
    {
        $this->accounts(['sk_test_2' => 'acct_1']);
        $connection = $this->connection();
        $this->breakKeyOf($connection);

        $this->change($connection, ['secret_key' => 'sk_test_2'])->assertSessionHasNoErrors();

        $this->assertSame('sk_test_2', $connection->fresh()->secret_key);
    }

    public function test_keys_of_a_signed_in_connection_cannot_be_typed_in(): void
    {
        $connection = $this->connection(['mode' => 'oauth', 'stripe_account_id' => 'acct_1']);

        $this->change($connection, ['secret_key' => 'sk_test_2'])->assertSessionHasErrors('secret_key');
        $this->change($connection, ['name' => 'Renamed', 'webhook_secret' => 'whsec_2'])->assertSessionHasNoErrors();

        $connection->refresh();
        $this->assertSame(['Renamed', 'whsec_2', 'sk_test_1'], [$connection->name, $connection->webhook_secret, $connection->secret_key]);
    }

    // --- Handing over ---

    public function test_owner_hands_a_connection_over_to_another_main_account(): void
    {
        $connection = $this->connection();
        $transaction = $this->transaction($connection);
        $other = User::factory()->create();

        $this->handOver($connection, $other->email)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.stripe.index'));

        $this->assertSame($other->id, $connection->refresh()->user_id);
        $this->change($connection)->assertForbidden();
        $this->assertSame($this->owner->id, $transaction->refresh()->user_id);
    }

    public function test_handover_to_a_team_member_or_an_unknown_address_is_refused(): void
    {
        $connection = $this->connection();
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        foreach ([$member->email, 'nobody@example.com'] as $email) {
            $this->handOver($connection, $email)->assertSessionHasErrors(['email' => __('stripe.owner_not_found')]);
        }
        $this->handOver($connection, $this->owner->email)->assertSessionHasErrors(['email' => __('stripe.owner_same')]);

        $this->assertSame($this->owner->id, $connection->refresh()->user_id);
    }

    // --- Checking ---

    public function test_check_reports_a_working_connection_and_learns_its_account(): void
    {
        $this->accounts(['sk_test_1' => 'acct_1']);
        $connection = $this->connection();

        $this->check($connection)->assertOk()->assertExactJson(['success' => true, 'message' => __('stripe.connection_success')]);

        $this->assertSame('acct_1', $connection->refresh()->stripe_account_id);
    }

    public function test_check_does_not_claim_the_account_of_another_connection(): void
    {
        $this->accounts(['sk_test_1' => 'acct_1']);
        $this->connection(['stripe_account_id' => 'acct_1']);
        $connection = $this->connection();

        $this->check($connection)->assertUnprocessable()
            ->assertExactJson(['success' => false, 'message' => __('stripe.connection_twice')]);

        $this->assertNull($connection->refresh()->stripe_account_id);
    }

    public function test_check_reports_what_is_wrong(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(401));
        $this->check($this->connection())->assertUnprocessable()
            ->assertExactJson(['success' => false, 'message' => __('stripe.invalid_api_key')]);

        $this->noStripeCalls();
        $this->check($this->connection(['secret_key' => null]))->assertUnprocessable()
            ->assertExactJson(['success' => false, 'message' => __('stripe.api_key_missing')]);
    }

    public function test_check_of_a_signed_in_connection_asks_to_sign_in_again(): void
    {
        $signInAgain = ['success' => false, 'message' => __('stripe.sign_in_again')];

        $this->check($this->connection(['mode' => 'oauth', 'secret_key' => null]))->assertUnprocessable()->assertExactJson($signInAgain);

        foreach ([401, 403] as $status) {
            $this->stripeAnswers(fn () => $this->stripeError($status));
            $this->check($this->connection(['mode' => 'oauth']))->assertUnprocessable()->assertExactJson($signInAgain);
        }
    }

    // --- Disconnecting ---

    public function test_disconnecting_wipes_the_keys_and_keeps_the_payments(): void
    {
        $this->stripeAnswers(fn () => $this->stripeError(403));
        $connection = $this->connection(['refresh_token' => 'rt_1', 'legacy_webhook_secret' => 'whsec_old']);
        $transaction = $this->transaction($connection);
        $entry = RevenueEvent::create([
            'user_id' => $this->owner->id,
            'kind' => RevenueEvent::KIND_SALE,
            'source' => 'stripe',
            'source_id' => (string) $transaction->id,
            'amount' => 1000,
            'currency' => 'PLN',
            'occurred_at' => now(),
        ]);

        $this->disconnect($connection)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.stripe.index'));

        $row = DB::table('stripe_connections')->find($connection->id);
        $this->assertSame([null, null, null, null], [$row->secret_key, $row->refresh_token, $row->webhook_secret, $row->legacy_webhook_secret]);
        $this->assertNotNull($row->disconnected_at);
        $this->assertModelExists($transaction);
        $this->assertModelExists($entry);
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page->has('connections', 0));
        $this->deliver($this->event('evt_1', 'customer.created', ['id' => 'cus_1', 'object' => 'customer']), $connection)
            ->assertNotFound();
    }

    public function test_disconnected_connection_cannot_be_changed(): void
    {
        $connection = $this->connection(['disconnected_at' => now()]);

        $this->change($connection)->assertNotFound();
        $this->handOver($connection, User::factory()->create()->email)->assertNotFound();
        $this->check($connection)->assertNotFound();
        $this->disconnect($connection)->assertNotFound();
    }

    public function test_disconnecting_a_signed_in_connection_withdraws_the_consent(): void
    {
        $this->platform();
        $this->stripeAnswers(fn () => [json_encode(['stripe_user_id' => 'acct_1']), 200, []]);
        $connection = $this->connection(['mode' => 'oauth', 'stripe_account_id' => 'acct_1']);

        $this->disconnect($connection)->assertSessionHasNoErrors();

        $request = $this->stripeRequests[0];
        $this->assertSame('https://connect.stripe.com/oauth/deauthorize', $request['url']);
        $this->assertSame(['stripe_user_id' => 'acct_1', 'client_id' => 'ca_1'], $request['params']);
        $this->assertContains('Authorization: Bearer sk_test_platform', $request['headers']);
        $this->assertFalse($connection->refresh()->isActive());
    }

    public function test_connection_is_disconnected_even_when_stripe_keeps_the_consent(): void
    {
        $this->platform();
        $this->stripeAnswers(fn () => [json_encode(['error' => 'invalid_client', 'error_description' => 'Refused']), 401, []]);
        $connection = $this->connection(['mode' => 'oauth', 'stripe_account_id' => 'acct_1']);
        Log::spy();

        $this->disconnect($connection)->assertSessionHasNoErrors();

        $this->assertFalse($connection->refresh()->isActive());
        Log::shouldHaveReceived('warning')->once();
    }

    // --- The platform of "Sign in with Stripe" ---

    public function test_platform_key_is_stored_encrypted_and_never_shown(): void
    {
        $this->savePlatform(['client_id' => 'ca_1', 'platform_secret_key' => 'sk_test_platform'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.stripe.index'));

        $stored = Setting::where('key', 'stripe_platform_secret_key')->value('value');
        $this->assertSame('sk_test_platform', Crypt::decryptString($stored));
        $this->assertSame('sk_test_platform', app(StripeConnections::class)->platformSecret());

        $response = $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('platform', [
                'client_id' => 'ca_1',
                'has_platform_secret' => true,
                'redirect_uri' => route('settings.stripe.oauth.callback'),
                'can_manage' => true,
                'used_by_others' => false,
            ]));
        $this->assertStringNotContainsString('sk_test_', json_encode($response->viewData('page')));
    }

    public function test_empty_platform_key_keeps_the_stored_one(): void
    {
        $this->platform();

        $this->savePlatform(['client_id' => 'ca_2', 'platform_secret_key' => ''])->assertSessionHasNoErrors();
        $this->savePlatform(['client_id' => 'acct_1', 'platform_secret_key' => 'pk_test_1'])
            ->assertSessionHasErrors(['client_id', 'platform_secret_key']);

        $connections = app(StripeConnections::class);
        $this->assertSame(['ca_2', 'sk_test_platform'], [$connections->platformClientId(), $connections->platformSecret()]);
    }

    public function test_platform_another_account_is_signed_in_through_cannot_be_changed(): void
    {
        $this->platform();
        $this->connection(['user_id' => User::factory()->create()->id, 'mode' => 'oauth', 'stripe_account_id' => 'acct_1']);
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->savePlatform(['client_id' => 'ca_2', 'platform_secret_key' => 'sk_test_other'])
            ->assertSessionHasErrors(['client_id' => __('stripe.platform_in_use')]);

        $connections = app(StripeConnections::class);
        $this->assertSame(['ca_1', 'sk_test_platform'], [$connections->platformClientId(), $connections->platformSecret()]);
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('platform.can_manage', false)
            ->where('platform.used_by_others', true)
            ->where('can_create', true));
        $this->page($member)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('platform.can_manage', false)
            ->where('platform.used_by_others', false));
    }

    public function test_platform_can_be_changed_while_no_other_account_is_signed_in_through_it(): void
    {
        $this->platform();
        $other = User::factory()->create()->id;
        $this->connection(['mode' => 'oauth', 'stripe_account_id' => 'acct_1']);
        $this->connection(['user_id' => $other, 'mode' => 'oauth', 'stripe_account_id' => 'acct_2', 'disconnected_at' => now()]);
        $this->connection(['user_id' => $other, 'stripe_account_id' => 'acct_3']);

        $this->savePlatform(['client_id' => 'ca_2'])->assertSessionHasNoErrors();

        $this->assertSame('ca_2', app(StripeConnections::class)->platformClientId());
        $this->page()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('platform.can_manage', true)
            ->where('platform.used_by_others', false));
    }

    // --- A restricted key has to read what the ledger needs ---

    public static function neededByTheLedger(): array
    {
        return [
            'invoice payments' => [['/v1/invoice_payments'], 'read_invoice_payments'],
            'customers' => [['/v1/customers'], 'read_customers'],
        ];
    }

    #[DataProvider('neededByTheLedger')]
    public function test_restricted_key_lacking_a_permission_is_refused(array $forbidden, string $named): void
    {
        $this->restrictedKeys($forbidden);
        $refusal = ['secret_key' => __('stripe.key_cannot_read', ['what' => __("stripe.{$named}")])];

        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasErrors($refusal);
        $connection = $this->connection(['secret_key' => 'rk_test_old', 'stripe_account_id' => 'acct_1']);
        $this->change($connection, ['secret_key' => 'rk_test_2'])->assertSessionHasErrors($refusal);
        $this->check($connection)->assertStatus(422)->assertJson(['success' => false, 'message' => $refusal['secret_key']]);

        $this->assertSame(1, StripeConnection::count());
        $this->assertSame('rk_test_old', $connection->refresh()->secret_key);
        $this->assertSame('Stripe', $connection->name);
    }

    public function test_both_missing_permissions_are_named(): void
    {
        $this->restrictedKeys(['/v1/invoice_payments', '/v1/customers']);

        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasErrors(['secret_key' => __('stripe.key_cannot_read', [
            'what' => __('stripe.read_invoice_payments') . ', ' . __('stripe.read_customers'),
        ])]);
    }

    public function test_restricted_key_that_reads_both_is_saved(): void
    {
        $this->restrictedKeys([]);

        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasNoErrors();

        $connection = StripeConnection::sole();
        $this->change($connection, ['secret_key' => 'rk_test_2'])->assertSessionHasNoErrors();
        $this->check($connection)->assertOk();
        $this->assertSame('rk_test_2', $connection->refresh()->secret_key);
        $this->assertContains('/v1/invoice_payments', $this->pathsAsked());
        $this->assertContains('/v1/customers', $this->pathsAsked());
    }

    public function test_question_about_a_permission_that_fails_otherwise_does_not_block(): void
    {
        $this->restrictedKeys([], failing: ['/v1/invoice_payments', '/v1/customers']);

        $this->add(['secret_key' => 'rk_test_1'])->assertSessionHasNoErrors();

        $this->assertSame(1, StripeConnection::count());
    }

    public function test_standard_key_is_not_asked_about_permissions(): void
    {
        $this->accounts(['sk_test_A' => 'acct_1', 'sk_test_B' => 'acct_1']);

        $this->add()->assertSessionHasNoErrors();
        $connection = StripeConnection::sole();
        $this->change($connection, ['secret_key' => 'sk_test_B'])->assertSessionHasNoErrors();
        $this->check($connection)->assertOk();

        $this->assertSame(['/v1/account'], array_values(array_unique($this->pathsAsked())));
    }

    // --- Refused forms ---

    public function test_a_refused_form_leaves_no_secret_in_the_session(): void
    {
        $connection = $this->connection();
        $secrets = ['secret_key' => 'sk_test_bad key', 'webhook_secret' => 'whsec_typed'];

        $refused = [
            fn () => $this->add($secrets),
            fn () => $this->change($connection, $secrets),
            fn () => $this->savePlatform(['client_id' => 'wrong', 'platform_secret_key' => 'sk_test_typed']),
        ];

        foreach ($refused as $send) {
            $send()->assertSessionHasErrors();

            $old = session()->getOldInput();
            $this->assertNotEmpty($old);
            $this->assertSame([], array_intersect_key($old, array_flip(['secret_key', 'webhook_secret', 'platform_secret_key'])));
        }
    }

    // --- Helpers ---

    private function page(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->get(route('settings.stripe.index'));
    }

    private function add(array $values = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->post(route('settings.stripe.connections.store'), $values + ['name' => 'Stripe', 'secret_key' => 'sk_test_A']);
    }

    private function change(StripeConnection $connection, array $values = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->put(route('settings.stripe.connections.update', $connection), $values + ['name' => 'Changed']);
    }

    private function handOver(StripeConnection $connection, string $email, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)
            ->post(route('settings.stripe.connections.owner', $connection), ['email' => $email]);
    }

    private function check(StripeConnection $connection): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(route('settings.stripe.connections.test', $connection));
    }

    private function disconnect(StripeConnection $connection, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->delete(route('settings.stripe.connections.destroy', $connection));
    }

    private function savePlatform(array $values): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('settings.stripe.platform.update'), $values);
    }

    private function platform(): void
    {
        Setting::create(['key' => 'stripe_client_id', 'value' => 'ca_1']);
        Setting::create(['key' => 'stripe_platform_secret_key', 'value' => Crypt::encryptString('sk_test_platform')]);
    }

    private function connection(array $attributes = []): StripeConnection
    {
        return $this->stripeConnection($attributes + ['user_id' => $this->owner->id]);
    }

    private function transaction(StripeConnection $connection): StripeTransaction
    {
        return StripeTransaction::create([
            'user_id' => $this->owner->id,
            'stripe_connection_id' => $connection->id,
            'stripe_session_id' => 'cs_1',
            'customer_email' => 'buyer@example.com',
            'amount' => 1000,
            'currency' => 'PLN',
            'status' => 'completed',
        ])->fresh();
    }

    private function breakKeyOf(StripeConnection $connection): void
    {
        DB::table('stripe_connections')->where('id', $connection->id)->update(['secret_key' => 'not encrypted']);
    }

    /**
     * Stripe knows these keys; null stands for a restricted key that may read the
     * balance only.
     *
     * @param array<string, ?string> $accounts the account of each key
     */
    private function accounts(array $accounts): void
    {
        $this->stripeAnswers(function (string $method, string $url, array $params, array $headers) use ($accounts) {
            $key = str_replace('Authorization: Bearer ', '', current(preg_grep('/^Authorization:/', $headers)));

            return match (true) {
                !array_key_exists($key, $accounts) => $this->stripeError(401),
                str_ends_with($url, '/v1/balance') => [json_encode(['object' => 'balance']), 200, []],
                // What a restricted key is asked about besides its account
                in_array(parse_url($url, PHP_URL_PATH), ['/v1/invoice_payments', '/v1/customers'], true) => $this->stripeList([]),
                $accounts[$key] === null => $this->stripeError(403),
                default => [json_encode(['id' => $accounts[$key], 'object' => 'account']), 200, []],
            };
        });
    }

    /**
     * Restricted keys of one account that may not read some paths, or that Stripe
     * fails to answer about.
     */
    private function restrictedKeys(array $forbidden, array $failing = []): void
    {
        $this->stripeAnswers(function (string $method, string $url) use ($forbidden, $failing) {
            $path = parse_url($url, PHP_URL_PATH);

            return match (true) {
                in_array($path, $forbidden, true) => $this->stripeError(403),
                in_array($path, $failing, true) => $this->stripeError(500),
                $path === '/v1/account' => [json_encode(['id' => 'acct_1', 'object' => 'account']), 200, []],
                default => $this->stripeList([]),
            };
        });
    }

    private function pathsAsked(): array
    {
        return array_map(fn (array $request) => parse_url($request['url'], PHP_URL_PATH), $this->stripeRequests);
    }
}
