<?php

namespace Tests\Feature\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\User;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\ToolCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesLoginServer;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

/**
 * Connecting a service the panel knows (Aderlo Cloud, Telofia, Voxiora, Stripe) with one button: the
 * owner never sees or types the address of its tool server.
 */
class KnownServiceConnectTest extends TestCase
{
    use ActivatesGold;
    use FakesLoginServer;
    use FakesToolServer;
    use RefreshDatabase;

    private const CONNECT = '/brain/tools/services/telofia/connect';

    private User $owner;

    private FakeMcpGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'netsendo.brain_tools.enabled' => true,
            'netsendo.brain_tools.allow_private_hosts' => false,
            // The fake tool server stands in for the service
            'netsendo.brain_tools.services' => [
                'telofia' => ['name' => 'Telofia', 'url' => self::URL],
                'voxiora' => ['name' => 'Voxiora', 'url' => 'https://voxiora.example.com/api/mcp'],
            ],
        ]);
        $this->activateGold();
        $this->gateway = $this->fakeGateway()->withTools([
            ['name' => 'list_calls', 'annotations' => ['readOnlyHint' => true]],
            ['name' => 'start_outbound_call'],
        ]);
        $this->gateway->requireToken('new-access', self::RESOURCE_METADATA);
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34']]);
        $this->resolveLoginHosts();
        $this->fakeLoginServer();
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        AuthServerDiscovery::resolveHostsUsing(null);

        parent::tearDown();
    }

    private function connection(array $attributes = []): BrainConnection
    {
        return BrainConnection::create($attributes + [
            'user_id' => $this->owner->id,
            'name' => 'Telofia',
            'url' => self::URL,
            'auth' => 'oauth',
            'status' => 'connected',
            'access_token' => 'stored-access',
        ]);
    }

    /** Presses the button and returns the query of the login page it leads to. */
    private function press(string $path = self::CONNECT): array
    {
        $url = $this->postJson($path)->assertOk()->json('authorize_url');
        $this->assertStringStartsWith(self::LOGIN.'/authorize?', (string) $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    // One press

    public function test_one_press_leads_to_the_sign_in_page_of_the_service(): void
    {
        $query = $this->press();

        $this->assertSame(route('brain.tools.callback'), $query['redirect_uri']);

        $connection = BrainConnection::sole();
        $this->assertSame($this->owner->id, $connection->user_id);
        $this->assertSame('Telofia', $connection->name);
        $this->assertSame(self::URL, $connection->url);
        $this->assertSame('oauth', $connection->auth->value);
        $this->assertSame('pending', $connection->status->value);
        // NetSendo registered itself: the owner typed no client details.
        $this->assertContains(self::LOGIN.'/register', $this->requestedUrls());
    }

    public function test_the_request_carries_no_address(): void
    {
        // An address in the request is not what gets connected: only the key in the path counts.
        $this->postJson(self::CONNECT, ['url' => 'https://elsewhere.example.com/mcp', 'name' => 'Mine'])->assertOk();

        $connection = BrainConnection::sole();
        $this->assertSame(self::URL, $connection->url);
        $this->assertSame('Telofia', $connection->name);
    }

    public function test_the_service_is_asked_for_everything_it_announces(): void
    {
        // Its own page is where the owner chooses, so it has to be offered all of it there.
        $this->assertSame('mail mail_read', $this->press()['scope']);

        // Nothing was ticked in NetSendo, so nothing limits a later sign-in.
        $this->assertSame([], BrainConnection::sole()->scopes);
    }

    public function test_the_return_from_the_sign_in_page_connects_and_opens_the_tools(): void
    {
        $query = $this->press();

        $connection = BrainConnection::sole();

        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertRedirect(route('brain.tools.index', ['review' => $connection->id]))
            ->assertSessionHas('success', __('brain.tools.messages.connected'));

        $connection->refresh();
        $this->assertSame('connected', $connection->status->value);
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('registered', $connection->oauth_client_source);
        // Every tool starts switched off: the owner gives the levels.
        $this->assertSame(2, $connection->tools()->where('level', 'off')->count());
    }

    public function test_an_unknown_service_is_not_found(): void
    {
        $this->postJson('/brain/tools/services/somewhere/connect')->assertNotFound();
        $this->postJson('/brain/tools/services/'.rawurlencode(self::URL).'/connect')->assertNotFound();

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(0, BrainConnection::count());
    }

    // A service that is connected already, or half-way

    #[DataProvider('workingStates')]
    public function test_a_connected_service_is_not_connected_a_second_time(string $status): void
    {
        $connection = $this->connection(['status' => $status, 'url' => self::URL.'?key=in-the-query']);

        $this->postJson(self::CONNECT)
            ->assertOk()
            ->assertJsonPath('connection.id', $connection->id)
            ->assertJsonPath('connection.status', $status)
            ->assertJsonMissingPath('authorize_url');

        $this->assertSame(1, BrainConnection::count());
        $this->assertSame([], $this->gateway->calls);
        $this->assertSame([], $this->requestedUrls());
    }

    /** @return array<string, array{string}> */
    public static function workingStates(): array
    {
        return ['connected' => ['connected'], 'not answering at the moment' => ['error']];
    }

    #[DataProvider('waitingStates')]
    public function test_a_sign_in_that_was_not_finished_goes_on_with_the_same_connection(string $status): void
    {
        $connection = $this->connection(['status' => $status, 'access_token' => null]);
        app(ToolCatalogue::class)->sync($connection, [new ToolDefinition(name: 'list_calls')]);
        $connection->tools()->update(['level' => 'read']);

        $query = $this->press();

        $this->assertSame('mail mail_read', $query['scope']);
        $this->assertSame($connection->id, BrainConnection::sole()->id);

        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertSessionHas('success');

        $connection->refresh();
        $this->assertSame('connected', $connection->status->value);
        // What the owner chose before stays.
        $this->assertSame('read', $connection->tools()->where('name', 'list_calls')->value('level')->value);
    }

    /** @return array<string, array{string}> */
    public static function waitingStates(): array
    {
        return ['never finished' => ['pending'], 'sign-in no longer accepted' => ['needs_reauth']];
    }

    public function test_a_disconnected_service_is_connected_anew(): void
    {
        $old = $this->connection(['status' => 'disconnected', 'access_token' => null]);

        $this->press();

        $this->assertSame(2, BrainConnection::count());
        $this->assertSame('disconnected', $old->fresh()->status->value);
    }

    public function test_another_accounts_connection_does_not_count(): void
    {
        $this->connection(['user_id' => User::factory()->create()->id]);

        $this->press();

        $this->assertSame('pending', BrainConnection::forOwner($this->owner->id)->sole()->status->value);
    }

    public function test_the_button_of_the_list_asks_such_a_connection_for_everything_too(): void
    {
        $connection = $this->connection(['status' => 'pending', 'access_token' => null, 'scopes' => []]);

        $this->assertSame('mail mail_read', $this->press("/brain/tools/connections/{$connection->id}/reconnect")['scope']);
    }

    public function test_fewer_permissions_ticked_by_the_owner_stay_fewer(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth', 'access_token' => null, 'scopes' => ['mail_read']]);

        $this->assertSame('mail_read', $this->press()['scope']);
        $this->assertSame(['mail_read'], $connection->fresh()->scopes);
    }

    public function test_the_address_typed_by_hand_is_treated_as_the_service(): void
    {
        // "Add connection" with the service's address and nothing ticked
        $url = $this->postJson('/brain/tools/connections', ['url' => self::URL])->assertOk()->json('authorize_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('mail mail_read', $query['scope']);
    }

    // What can go wrong

    public function test_a_service_that_cannot_be_reached_leaves_no_connection(): void
    {
        $this->gateway->fail(new ServerUnreachable('connection refused'));

        // The owner typed no address, so the text does not ask to check one
        $this->postJson(self::CONNECT)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.service_unavailable', ['name' => 'Telofia'])]);

        $this->assertSame(0, BrainConnection::count());
    }

    public function test_a_service_whose_address_is_not_found_is_not_blamed_on_typing(): void
    {
        $this->fakeHosts([]);

        $this->postJson(self::CONNECT)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.service_unavailable', ['name' => 'Telofia'])]);

        $this->assertSame(0, BrainConnection::count());
    }

    public function test_a_service_that_does_not_register_netsendo_says_where_to_connect_it(): void
    {
        $this->fakeLoginServer(server: ['registration_endpoint' => null]);

        $this->postJson(self::CONNECT)
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => __('brain.tools.errors.service_registration', ['name' => 'Telofia']),
                'reason' => 'manual_registration_required',
            ]);

        $this->assertSame(0, BrainConnection::count());
    }

    public function test_a_sign_in_that_goes_on_names_the_service_when_it_does_not_answer(): void
    {
        $this->connection(['status' => 'pending', 'access_token' => null]);
        $this->gateway->fail(new ServerUnreachable('connection refused'));

        $this->postJson(self::CONNECT)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.service_unavailable', ['name' => 'Telofia'])]);
    }

    public function test_the_texts_of_a_service_exist_in_four_languages(): void
    {
        foreach (['en', 'pl', 'de', 'es'] as $language) {
            foreach (['service_sign_in', 'service_unavailable', 'service_registration'] as $key) {
                $text = __("brain.tools.errors.{$key}", ['name' => 'Telofia'], $language);

                $this->assertStringContainsString('Telofia', $text, "{$key} in {$language}");
                $this->assertStringNotContainsString(':name', $text, "{$key} in {$language}");
            }
        }
    }

    public function test_a_service_that_does_not_show_its_sign_in_page_is_not_asked_for_a_token(): void
    {
        // Its login metadata is gone, which looks like a server that takes pasted tokens.
        $this->fakeLoginServer(answers: [self::RESOURCE_METADATA => Http::response('', 404)]);

        $this->postJson(self::CONNECT)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.service_sign_in', ['name' => 'Telofia'])]);

        $this->assertSame(0, BrainConnection::count());
    }

    // Who may press

    public function test_the_button_needs_the_switch_the_owner_and_gold(): void
    {
        $member = User::factory()->create(['admin_user_id' => $this->owner->id]);

        $this->actingAs($member)->postJson(self::CONNECT)->assertForbidden();

        $this->actingAs($this->owner);
        $this->activateGold(now()->subDay()->toDateString());
        $this->postJson(self::CONNECT)->assertStatus(402);

        config(['netsendo.brain_tools.enabled' => false]);
        $this->postJson(self::CONNECT)->assertNotFound();

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(0, BrainConnection::count());
    }

    // What the pages are told

    public function test_the_tools_page_lists_the_services_with_their_state_and_no_address(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth']);
        $this->withoutVite();

        $this->get('/brain/tools')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('services', [
                ['key' => 'telofia', 'name' => 'Telofia', 'connection' => ['id' => $connection->id, 'status' => 'needs_reauth']],
                ['key' => 'voxiora', 'name' => 'Voxiora', 'connection' => null],
            ]));
    }

    public function test_the_working_connection_of_a_service_comes_before_an_unfinished_one(): void
    {
        $this->connection(['status' => 'pending', 'access_token' => null]);
        $working = $this->connection();
        $this->withoutVite();

        $this->get('/brain/tools')->assertInertia(fn (Assert $page) => $page
            ->where('services.0.connection', ['id' => $working->id, 'status' => 'connected']));
    }
}
