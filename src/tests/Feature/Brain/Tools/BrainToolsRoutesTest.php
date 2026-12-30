<?php

namespace Tests\Feature\Brain\Tools;

use App\Models\AiBrainActivityLog;
use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\User;
use App\Services\Brain\Tools\ConnectionPresenter;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\ToolCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesLoginServer;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

class BrainToolsRoutesTest extends TestCase
{
    use ActivatesGold;
    use FakesLoginServer;
    use FakesToolServer;
    use RefreshDatabase;

    private const CONNECTION_KEYS = [
        'id', 'name', 'host', 'auth', 'status', 'paused', 'last_error', 'last_used_at', 'tools_synced_at', 'scopes', 'counts',
    ];

    private User $owner;

    private FakeMcpGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'netsendo.brain_tools.enabled' => true,
            'netsendo.brain_tools.allow_private_hosts' => false,
        ]);
        $this->activateGold();
        $this->gateway = $this->fakeGateway()->withTools($this->definitions());
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34'], 'internal.example.com' => ['10.0.0.5']]);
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

    /** @return list<array<string, mixed>> */
    private function definitions(): array
    {
        return [
            [
                'name' => 'search_mail',
                'title' => 'Search mail',
                'description' => 'Finds messages.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['query' => ['type' => 'string'], 'limit' => ['type' => 'integer']],
                    'required' => ['query'],
                ],
                'annotations' => ['readOnlyHint' => true],
            ],
            [
                'name' => 'send_mail',
                'description' => 'Sends a message.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['to' => ['type' => 'string'], 'subject' => ['type' => 'string']],
                    'required' => ['to'],
                ],
            ],
        ];
    }

    /** A server that takes a token made by hand: it announces no login of its own. */
    private function tokenServer(string $token = 'abc-token'): void
    {
        $this->gateway->requireToken($token);
        $this->fakeLoginServer(answers: [self::RESOURCE_METADATA => Http::response('', 404)]);
    }

    private function oauthServer(): void
    {
        $this->gateway->requireToken('new-access', self::RESOURCE_METADATA);
    }

    private function connection(array $attributes = [], bool $tools = true): BrainConnection
    {
        $connection = BrainConnection::create($attributes + [
            'user_id' => $this->owner->id,
            'name' => 'Mail server',
            'url' => self::URL.'?key=in-the-query',
            'auth' => 'token',
            'status' => 'connected',
            'access_token' => 'stored-access',
        ]);

        if ($tools) {
            app(ToolCatalogue::class)->sync($connection, array_map(
                fn (array $tool) => new ToolDefinition(...$tool),
                $this->definitions(),
            ));
        }

        return $connection;
    }

    private function toolOf(BrainConnection $connection, string $name): BrainConnectionTool
    {
        return $connection->tools()->where('name', $name)->firstOrFail();
    }

    private function setLevel(BrainConnection $connection, string $name, string $level): BrainConnectionTool
    {
        $tool = $this->toolOf($connection, $name);
        $tool->update(['level' => $level]);

        return $tool;
    }

    /** @return array<string, array{string, string}> */
    private static function routesWithConnection(int $connection, int $tool): array
    {
        return [
            'reconnect' => ['POST', "/brain/tools/connections/{$connection}/reconnect"],
            'refresh' => ['POST', "/brain/tools/connections/{$connection}/refresh"],
            'tools' => ['GET', "/brain/tools/connections/{$connection}/tools"],
            'update tools' => ['PUT', "/brain/tools/connections/{$connection}/tools"],
            'try' => ['POST', "/brain/tools/connections/{$connection}/tools/{$tool}/try"],
            'pause' => ['PUT', "/brain/tools/connections/{$connection}/pause"],
            'destroy' => ['DELETE', "/brain/tools/connections/{$connection}"],
        ];
    }

    /** @return array<string, array{string, string}> */
    private static function everyRoute(int $connection = 1, int $tool = 1): array
    {
        return [
            'index' => ['GET', '/brain/tools'],
            'probe' => ['POST', '/brain/tools/probe'],
            'store' => ['POST', '/brain/tools/connections'],
            'connect service' => ['POST', '/brain/tools/services/telofia/connect'],
            'callback' => ['GET', '/brain/tools/oauth/callback'],
        ] + self::routesWithConnection($connection, $tool);
    }

    private function storeToken(array $data = []): TestResponse
    {
        return $this->postJson('/brain/tools/connections', $data + ['url' => self::URL, 'token' => 'abc-token']);
    }

    /** Starts an OAuth login and returns the query of the login page's address. */
    private function startLogin(array $data = []): array
    {
        $url = $this->postJson('/brain/tools/connections', $data + ['url' => self::URL, 'scopes' => ['mail_read']])
            ->assertOk()
            ->json('authorize_url');
        $this->assertStringStartsWith(self::LOGIN.'/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function raw(string $url, string $body): TestResponse
    {
        return $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    // Who may use the routes

    public function test_there_are_twelve_routes_with_the_callback_among_them(): void
    {
        $names = collect(Route::getRoutes())
            ->map(fn ($route) => $route->getName())
            ->filter(fn (?string $name) => str_starts_with((string) $name, 'brain.tools.'));

        $this->assertCount(12, $names);
        $this->assertSame(url('/brain/tools/oauth/callback'), route('brain.tools.callback'));
    }

    public function test_every_route_answers_404_when_the_switch_is_off(): void
    {
        $connection = $this->connection();
        config(['netsendo.brain_tools.enabled' => false]);

        foreach (self::everyRoute($connection->id, $this->toolOf($connection, 'search_mail')->id) as $name => [$method, $url]) {
            $this->assertSame(404, $this->json($method, $url)->status(), $name);
        }

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(1, BrainConnection::where('status', 'connected')->count());

        // Before the other checks: neither a team member nor a missing licence says it differently.
        $this->activateGold(now()->subDay()->toDateString());
        $this->postJson('/brain/tools/probe')->assertNotFound();
        $this->actingAs(User::factory()->create(['admin_user_id' => $this->owner->id]));
        $this->getJson('/brain/tools')->assertNotFound();
        $this->postJson('/brain/tools/probe')->assertNotFound();
    }

    public function test_a_team_member_gets_403(): void
    {
        $connection = $this->connection();
        $this->actingAs(User::factory()->create(['admin_user_id' => $this->owner->id]));

        foreach (self::everyRoute($connection->id, $this->toolOf($connection, 'search_mail')->id) as $name => [$method, $url]) {
            $this->assertSame(403, $this->json($method, $url)->status(), $name);
        }

        // The licence is asked about only after that.
        $this->activateGold(now()->subDay()->toDateString());
        $this->postJson('/brain/tools/probe')->assertForbidden();

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(1, BrainConnection::where('status', 'connected')->count());
    }

    public function test_without_gold_the_page_opens_and_disconnect_works_but_nothing_else(): void
    {
        $connection = $this->connection();
        $tool = $this->setLevel($connection, 'search_mail', 'read');
        $this->activateGold(now()->subDay()->toDateString());

        foreach (self::everyRoute($connection->id, $tool->id) as $name => [$method, $url]) {
            if (in_array($name, ['index', 'tools', 'pause', 'destroy'], true)) {
                continue;
            }

            $this->assertSame(402, $this->json($method, $url)->status(), $name);
        }

        $this->assertSame([], $this->gateway->calls);
        $this->get('/brain/tools')->assertOk()->assertInertia(fn (Assert $page) => $page->where('licensed', false));
        $this->getJson("/brain/tools/connections/{$connection->id}/tools")->assertOk()->assertJsonCount(2, 'tools');
        $this->deleteJson("/brain/tools/connections/{$connection->id}")->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_another_accounts_connection_is_not_found(): void
    {
        $other = User::factory()->create();
        $foreign = $this->connection(['user_id' => $other->id]);
        $tool = $this->setLevel($foreign, 'search_mail', 'read');

        foreach (self::routesWithConnection($foreign->id, $tool->id) as $name => [$method, $url]) {
            $this->assertSame(404, $this->json($method, $url, ['tools' => []])->status(), $name);
        }

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame('connected', $foreign->fresh()->status->value);
        $this->assertSame('read', $tool->fresh()->level->value);
        $this->get('/brain/tools')->assertInertia(fn (Assert $page) => $page
            ->has('connections', 0)
            ->where('limits.enabled_now', 0));
    }

    public function test_a_tool_of_another_connection_is_not_found(): void
    {
        $mine = $this->connection();
        $foreign = $this->connection(['user_id' => User::factory()->create()->id]);
        $tool = $this->setLevel($foreign, 'search_mail', 'read');

        $this->postJson("/brain/tools/connections/{$mine->id}/tools/{$tool->id}/try")->assertNotFound();
        $this->assertSame([], $this->gateway->calls);
    }

    public function test_a_disconnected_connection_is_not_found_and_not_listed(): void
    {
        $connection = $this->connection(['status' => 'disconnected']);
        $tool = $this->setLevel($connection, 'search_mail', 'read');

        foreach (self::routesWithConnection($connection->id, $tool->id) as $name => [$method, $url]) {
            $this->assertSame(404, $this->json($method, $url, ['tools' => []])->status(), $name);
        }

        $this->get('/brain/tools')->assertInertia(fn (Assert $page) => $page->has('connections', 0));
    }

    public function test_no_api_route_reaches_the_controller(): void
    {
        $routes = collect(Route::getRoutes())
            ->filter(fn ($route) => str_contains($route->getActionName(), 'BrainToolsController'));

        $this->assertCount(12, $routes);
        $this->assertTrue($routes->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))->isEmpty());
    }

    // The page

    public function test_the_page_shows_connections_limits_and_the_callback_address(): void
    {
        $connection = $this->connection([
            'scopes' => ['mail', 'mail_read'],
            'granted_scopes' => ['mail_read'],
            'auth' => 'oauth',
            'refresh_token' => 'stored-refresh',
            'oauth_client_id' => 'stored-client',
            'oauth_client_secret' => 'stored-secret',
        ]);
        $this->setLevel($connection, 'search_mail', 'read');
        $this->toolOf($connection, 'send_mail')->update(['changed_at' => now()]);
        $this->connection(['name' => 'Second', 'scopes' => ['mail'], 'status' => 'needs_reauth'], tools: false);

        $this->get('/brain/tools')->assertOk()->assertInertia(fn (Assert $page) => $page
            // false: the check must not depend on the page file, which the front end adds.
            ->component('Brain/Tools/Index', false)
            ->has('connections', 2)
            ->where('connections.0.name', 'Mail server')
            ->where('connections.0.host', 'tools.example.com')
            ->where('connections.0.auth', 'oauth')
            ->where('connections.0.status', 'connected')
            // What the server granted, and what was ticked when it did not say.
            ->where('connections.0.scopes', ['mail_read'])
            ->where('connections.0.counts', ['total' => 2, 'enabled' => 1, 'changed' => 1])
            ->where('connections.1.scopes', ['mail'])
            ->where('connections.1.counts', ['total' => 0, 'enabled' => 0, 'changed' => 0])
            ->where('limits', ['max_enabled_tools' => 40, 'enabled_now' => 1])
            ->where('callback_url', route('brain.tools.callback'))
            ->where('licensed', true));
    }

    public function test_the_page_data_carries_no_secret(): void
    {
        $this->connection([
            'auth' => 'oauth',
            'refresh_token' => 'stored-refresh',
            'oauth_client_id' => 'stored-client',
            'oauth_client_secret' => 'stored-secret',
        ]);

        $this->get('/brain/tools')->assertInertia(function (Assert $page) {
            $data = $page->toArray()['props'];
            $this->assertSame(self::CONNECTION_KEYS, array_keys($data['connections'][0]));

            $json = json_encode($data);

            foreach (['access_token', 'refresh_token', 'oauth_client_secret', 'stored-access', 'stored-refresh',
                'stored-client', 'stored-secret', 'in-the-query'] as $secret) {
                $this->assertStringNotContainsString($secret, $json);
            }
        });
    }

    // Looking at a server

    public function test_probe_answers_how_the_server_wants_to_be_signed_in_to(): void
    {
        $this->oauthServer();

        $this->postJson('/brain/tools/probe', ['url' => self::URL])
            ->assertOk()
            ->assertExactJson([
                'auth' => 'oauth',
                'server_name' => null,
                'host' => 'tools.example.com',
                'scopes' => ['mail', 'mail_read'],
                'can_register' => true,
            ]);
        $this->assertSame(0, BrainConnection::count());
    }

    /** Every server built with laravel/mcp announces it, and may require it. */
    private function serverAnnouncingThePackageScope(): void
    {
        $this->oauthServer();
        $this->fakeLoginServer(['scopes_supported' => ['mcp:use', 'mail_read']]);
    }

    public function test_the_scope_of_the_package_is_offered_when_the_server_announces_it(): void
    {
        $this->serverAnnouncingThePackageScope();

        $this->postJson('/brain/tools/probe', ['url' => self::URL])
            ->assertOk()
            ->assertJsonPath('scopes', ['mcp:use', 'mail_read']);
    }

    public function test_the_scope_of_the_package_is_asked_for_when_it_is_ticked(): void
    {
        $this->serverAnnouncingThePackageScope();

        $query = $this->startLogin(['scopes' => ['mcp:use']]);

        $this->assertSame('mcp:use', $query['scope']);
        $this->assertSame(['mcp:use'], BrainConnection::sole()->scopes);
    }

    public function test_the_scope_of_the_package_is_not_added_beside_other_ticked_ones(): void
    {
        $this->serverAnnouncingThePackageScope();

        $this->assertSame('mail_read', $this->startLogin(['scopes' => ['mail_read']])['scope']);
    }

    public function test_no_scope_is_asked_for_when_nothing_is_ticked(): void
    {
        $this->serverAnnouncingThePackageScope();

        $this->assertArrayNotHasKey('scope', $this->startLogin(['scopes' => []]));
    }

    public function test_the_scope_of_the_package_is_refused_when_the_server_does_not_announce_it(): void
    {
        $this->oauthServer();

        $this->postJson('/brain/tools/connections', ['url' => self::URL, 'scopes' => ['mcp:use']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scopes' => __('brain.tools.errors.unknown_scope')]);
        $this->assertSame(0, BrainConnection::count());
    }

    /** @return array<string, array{string, string}> */
    public static function refusedAddresses(): array
    {
        return [
            'not a url' => ['nonsense', 'invalid_url'],
            'no encryption' => ['http://tools.example.com/mcp', 'not_https'],
            'credentials' => ['https://user:pass@tools.example.com/mcp', 'credentials'],
            'fragment' => [self::URL.'#part', 'fragment'],
            'private address' => ['https://internal.example.com/mcp', 'private_address'],
            'unknown host' => ['https://nowhere.example.com/mcp', 'unresolvable'],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_a_refused_address_is_explained(string $url, string $reason): void
    {
        foreach (['/brain/tools/probe', '/brain/tools/connections'] as $route) {
            $this->postJson($route, ['url' => $url])
                ->assertUnprocessable()
                ->assertExactJson(['message' => __("brain.tools.errors.{$reason}")]);
        }

        $this->assertSame(0, BrainConnection::count());
    }

    public function test_an_unreachable_server_is_explained_without_the_technical_text(): void
    {
        $this->gateway->fail(new ServerUnreachable('cURL error 28: timed out'));

        $this->postJson('/brain/tools/probe', ['url' => self::URL])
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.unreachable')]);
    }

    public function test_the_monitor_names_a_tool_call_in_all_four_languages(): void
    {
        $this->postJson($this->tryUrl($this->connection()), ['arguments' => ['query' => 'x']])->assertOk();
        $activity = $this->getJson('/brain/api/monitor')->assertOk()->json('recent_activity.0');
        // The page shows the tool; the name of the agent is only a code.
        $this->assertSame('search_mail', $activity['metadata']['tool']);

        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            $monitor = json_decode(file_get_contents(resource_path("js/locales/{$locale}.json")), true)['brain']['monitor'];

            $this->assertNotEmpty($monitor['events'][$activity['event_type']] ?? null, $locale);
            $this->assertNotEmpty($monitor['statuses'][$activity['status']] ?? null, $locale);
        }
    }

    public function test_every_kind_of_failure_has_a_text_in_all_four_languages(): void
    {
        $keys = [
            ...array_map(fn (string $reason) => "errors.{$reason}", [
                'invalid_url', 'not_https', 'credentials', 'fragment', 'private_address', 'unresolvable',
                'unreachable', 'login_required', 'token_rejected', 'unavailable', 'unknown_scope',
                'not_reconnectable', 'permissions_gone', 'sign_in_changed',
                'tool_not_read', 'tool_not_permitted', 'arguments_not_object',
            ]),
            ...array_map(fn (string $reason) => "login_failed.{$reason}", [
                'manual_registration_required', 'no_pending_login', 'server_refused', 'bad_token', 'server_unreachable',
            ]),
            'messages.connected',
            'warnings.tool_list_unread',
            'warnings.login_refused',
        ];

        foreach (['en', 'pl', 'de', 'es'] as $locale) {
            foreach ($keys as $key) {
                $this->assertTrue(app('translator')->has("brain.tools.{$key}", $locale, false), "{$locale}: {$key}");
            }
        }
    }

    // Connecting

    public function test_storing_a_token_connection_connects_and_lists_tools_switched_off(): void
    {
        $this->tokenServer();

        $response = $this->storeToken(['url' => self::URL.'?key=in-the-query', 'token' => 'Bearer abc-token'])
            ->assertOk()
            ->assertJsonPath('warning', null)
            ->assertJsonPath('connection.auth', 'token')
            ->assertJsonPath('connection.status', 'connected')
            ->assertJsonPath('connection.name', 'Example Tools')
            ->assertJsonPath('connection.host', 'tools.example.com')
            ->assertJsonPath('connection.counts', ['total' => 2, 'enabled' => 0, 'changed' => 0]);

        $this->assertSame(self::CONNECTION_KEYS, array_keys($response->json('connection')));
        $this->assertStringNotContainsString('abc-token', $response->getContent());
        $this->assertStringNotContainsString('in-the-query', $response->getContent());
        $this->assertStringNotContainsString('abc-token', json_encode(session()->all()));

        $connection = BrainConnection::sole();
        $this->assertSame('abc-token', $connection->access_token);
        $this->assertNull($connection->oauth_client_id);
        $this->assertSame(['off', 'off'], $connection->tools->pluck('level.value')->all());
    }

    public function test_a_server_without_a_login_is_connected_at_once_under_the_given_name(): void
    {
        $this->postJson('/brain/tools/connections', ['url' => self::URL, 'name' => 'My tools', 'token' => 'not-wanted'])
            ->assertOk()
            ->assertJsonPath('connection.auth', 'none')
            ->assertJsonPath('connection.name', 'My tools')
            ->assertJsonPath('connection.status', 'connected');

        $this->assertNull(BrainConnection::sole()->access_token);
    }

    /** @return array<string, array{?string, string, string}> */
    public static function refusedTokens(): array
    {
        return [
            'none pasted' => [null, 'login_failed', 'bad_token'],
            'not a token' => ['two words', 'login_failed', 'bad_token'],
            'not accepted' => ['wrong-token', 'errors', 'token_rejected'],
        ];
    }

    #[DataProvider('refusedTokens')]
    public function test_a_refused_token_leaves_no_connection(?string $token, string $group, string $reason): void
    {
        $this->tokenServer();

        $this->storeToken(['token' => $token])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => __("brain.tools.{$group}.{$reason}"),
                // Only a failed login says what the page has to ask for next
                ...($group === 'login_failed' ? ['reason' => $reason] : []),
            ]);

        $this->assertSame(0, BrainConnection::count());
    }

    public function test_a_login_that_cannot_be_started_leaves_no_connection(): void
    {
        $this->oauthServer();
        $this->fakeLoginServer(server: ['registration_endpoint' => null]);

        $this->postJson('/brain/tools/connections', ['url' => self::URL])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => __('brain.tools.login_failed.manual_registration_required'),
                'reason' => 'manual_registration_required',
            ]);

        $this->assertSame(0, BrainConnection::count());
    }

    public function test_storing_an_oauth_connection_returns_the_login_address_and_keeps_it_pending(): void
    {
        $this->oauthServer();

        $query = $this->startLogin();

        $this->assertSame('mail_read', $query['scope']);
        $this->assertSame(route('brain.tools.callback'), $query['redirect_uri']);

        $connection = BrainConnection::sole();
        $this->assertSame('pending', $connection->status->value);
        $this->assertSame('oauth', $connection->auth->value);
        $this->assertSame('tools.example.com', $connection->name);
        $this->assertSame(['mail_read'], $connection->scopes);
        $this->assertSame(self::LOGIN, $connection->auth_server['issuer']);
    }

    public function test_client_data_typed_by_the_owner_is_kept_as_manual(): void
    {
        $this->oauthServer();

        $query = $this->startLogin(['client_id' => 'my-client', 'client_secret' => 'my-secret']);

        $this->assertSame('my-client', $query['client_id']);
        $connection = BrainConnection::sole();
        $this->assertSame('manual', $connection->oauth_client_source);
        $this->assertSame('my-secret', $connection->oauth_client_secret);
    }

    public function test_a_client_secret_without_a_client_id_is_refused(): void
    {
        $this->oauthServer();

        $this->postJson('/brain/tools/connections', ['url' => self::URL, 'client_secret' => 'my-secret'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('client_id');
        $this->assertSame(0, BrainConnection::count());
    }

    public function test_scopes_the_server_did_not_announce_are_refused(): void
    {
        $this->oauthServer();

        $this->postJson('/brain/tools/connections', ['url' => self::URL, 'scopes' => ['mail', 'admin']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scopes' => __('brain.tools.errors.unknown_scope')]);
        $this->assertSame(0, BrainConnection::count());
    }

    public function test_a_failed_form_post_keeps_token_and_client_secret_out_of_the_session(): void
    {
        $this->post('/brain/tools/connections', ['token' => 'abc-token', 'client_secret' => 'my-secret', 'name' => 'Kept'])
            ->assertRedirect();

        $this->assertSame('Kept', session()->getOldInput('name'));
        $this->assertNull(session()->getOldInput('token'));
        $this->assertNull(session()->getOldInput('client_secret'));
    }

    public function test_a_tool_list_that_cannot_be_read_keeps_the_connection_and_warns(): void
    {
        $this->gateway->during(function (string $method): void {
            if ($method === 'listTools') {
                throw new ServerUnreachable('No list.');
            }
        });

        $this->postJson('/brain/tools/connections', ['url' => self::URL])
            ->assertOk()
            ->assertJsonPath('warning', __('brain.tools.warnings.tool_list_unread'))
            ->assertJsonPath('connection.counts.total', 0);

        $this->assertSame(1, BrainConnection::count());
    }

    public function test_even_an_unexpected_failure_of_the_list_keeps_the_connection(): void
    {
        Exceptions::fake();
        $this->gateway->during(function (string $method): void {
            if ($method === 'listTools') {
                throw new \RuntimeException('Something else.');
            }
        });

        $this->postJson('/brain/tools/connections', ['url' => self::URL])
            ->assertOk()
            ->assertJsonPath('warning', __('brain.tools.warnings.tool_list_unread'));

        $this->assertSame('connected', BrainConnection::sole()->status->value);
        Exceptions::assertReported(\RuntimeException::class);
    }

    /** The sign-in works, but the server turns the token away when it is asked for its tools. */
    private function refuseTheToolList(): void
    {
        $this->gateway->during(function (string $method): void {
            if ($method === 'listTools') {
                throw new LoginRequired(self::RESOURCE_METADATA);
            }
        });
    }

    public function test_a_login_refused_for_the_tool_list_is_not_reported_as_an_outage(): void
    {
        $this->tokenServer();
        $this->refuseTheToolList();

        $this->storeToken()
            ->assertOk()
            ->assertJsonPath('warning', __('brain.tools.warnings.login_refused'))
            ->assertJsonPath('connection.status', 'needs_reauth');

        $this->assertSame('needs_reauth', BrainConnection::sole()->status->value);
    }

    // The return from the login page

    public function test_the_callback_connects_lists_tools_and_goes_back_with_success(): void
    {
        $this->oauthServer();
        $query = $this->startLogin();

        $connection = BrainConnection::sole();

        // With the tools of the new connection open: giving them levels is the next step.
        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertRedirect("/brain/tools?review={$connection->id}")
            ->assertSessionHas('success', __('brain.tools.messages.connected'));

        $connection->refresh();
        $this->assertSame('connected', $connection->status->value);
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame(2, $connection->tools()->count());
    }

    public function test_a_refusal_on_the_server_comes_back_as_an_error_message(): void
    {
        $this->oauthServer();
        $query = $this->startLogin();

        $this->get(route('brain.tools.callback', ['error' => 'access_denied', 'state' => $query['state']]))
            ->assertRedirect('/brain/tools')
            ->assertSessionHas('error', __('brain.tools.login_failed.server_refused'));

        $this->assertSame('pending', BrainConnection::sole()->status->value);
        $this->assertNull(session('brain_tools.oauth_pending'));
    }

    public function test_a_return_without_a_started_login_is_refused(): void
    {
        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => 'x']))
            ->assertRedirect('/brain/tools')
            ->assertSessionHas('error', __('brain.tools.login_failed.no_pending_login'));
    }

    public function test_the_callback_says_when_the_tool_list_could_not_be_read(): void
    {
        $this->oauthServer();
        $query = $this->startLogin();
        $this->gateway->fail(new ServerUnreachable('No list.'));

        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertRedirect('/brain/tools')
            ->assertSessionHas('error', __('brain.tools.warnings.tool_list_unread'))
            ->assertSessionMissing('success');

        $this->assertSame('new-access', BrainConnection::sole()->access_token);
    }

    public function test_the_callback_says_when_the_server_refuses_the_login_for_the_tool_list(): void
    {
        $this->oauthServer();
        $query = $this->startLogin();
        $this->refuseTheToolList();

        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertRedirect('/brain/tools')
            ->assertSessionHas('error', __('brain.tools.warnings.login_refused'))
            ->assertSessionMissing('success');

        $this->assertSame('needs_reauth', BrainConnection::sole()->status->value);
    }

    // Reconnecting

    public function test_reconnecting_is_only_for_connections_that_wait_for_a_login(): void
    {
        foreach (['connected', 'error'] as $status) {
            $connection = $this->connection(['status' => $status], tools: false);

            $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", ['token' => 'abc-token'])
                ->assertUnprocessable()
                ->assertExactJson(['message' => __('brain.tools.errors.not_reconnectable')]);
        }

        $this->assertSame([], $this->gateway->calls);
    }

    public function test_reconnecting_with_a_new_token_keeps_name_and_levels(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth', 'url' => self::URL]);
        $this->setLevel($connection, 'search_mail', 'read');
        $this->tokenServer('fresh-token');

        $response = $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", ['token' => 'fresh-token'])
            ->assertOk()
            ->assertJsonPath('warning', null)
            ->assertJsonPath('connection.status', 'connected')
            ->assertJsonPath('connection.name', 'Mail server')
            ->assertJsonPath('connection.counts.enabled', 1);

        $this->assertStringNotContainsString('fresh-token', $response->getContent());
        $this->assertSame('fresh-token', $connection->fresh()->access_token);
    }

    public function test_a_failed_reconnect_leaves_the_row_as_it_was(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth', 'url' => self::URL, 'auth' => 'oauth'], tools: false);
        $before = $connection->fresh()->getAttributes();
        $this->tokenServer();

        $this->travel(1)->minutes();
        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", ['token' => 'wrong-token'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.token_rejected')]);

        $this->assertSame($before, $connection->fresh()->getAttributes());
    }

    public function test_reconnecting_says_that_the_server_now_wants_a_pasted_token(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth', 'url' => self::URL, 'auth' => 'oauth'], tools: false);
        $before = $connection->fresh()->getAttributes();
        $this->tokenServer();

        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect")
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.login_failed.bad_token'), 'reason' => 'bad_token']);

        $this->assertSame($before, $connection->fresh()->getAttributes());
    }

    /** An OAuth connection that waits for a new login. */
    private function expiredLogin(array $attributes = []): BrainConnection
    {
        return $this->connection($attributes + [
            'status' => 'needs_reauth',
            'url' => self::URL,
            'auth' => 'oauth',
            'scopes' => ['mail_read'],
            'access_token' => 'old-access',
            'refresh_token' => 'old-refresh',
        ], tools: false);
    }

    /** @return array<string, string> the query of the login address the server is asked with */
    private function reconnect(BrainConnection $connection, array $data = []): array
    {
        $url = $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", $data)->assertOk()->json('authorize_url');
        $this->assertStringStartsWith(self::LOGIN.'/authorize?', (string) $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    private function permissionsOnThePage(BrainConnection $connection): array
    {
        return app(ConnectionPresenter::class)->connection($connection->fresh())['scopes'];
    }

    private function assertReconnectChangesNothing(BrainConnection $connection, string $text, array $data = []): void
    {
        $before = $connection->fresh()->getAttributes();

        $this->travel(1)->minutes();
        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", $data)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __($text)]);

        $this->assertSame($before, $connection->fresh()->getAttributes());
        $this->assertNull(session('brain_tools.oauth_pending'));
        $this->assertEmpty(session('brain_tools.oauth_login'));
        $this->assertNotContains(self::LOGIN.'/register', $this->requestedUrls());
    }

    public function test_reconnecting_over_oauth_asks_for_the_ticked_scopes_still_announced(): void
    {
        $connection = $this->expiredLogin([
            'scopes' => ['mail_read', 'gone'],
            'oauth_client_id' => 'my-client',
            'oauth_client_secret' => 'my-secret',
            'oauth_client_source' => 'manual',
        ]);
        $this->oauthServer();

        $query = $this->reconnect($connection);

        $this->assertSame('mail_read', $query['scope']);
        $this->assertSame('my-client', $query['client_id']);

        $stored = $connection->fresh();
        // What the owner ticked stays: the server may announce the other one again.
        $this->assertSame(['mail_read', 'gone'], $stored->scopes);
        $this->assertSame(self::LOGIN, $stored->auth_server['issuer']);
        $this->assertSame('needs_reauth', $stored->status->value);
        $this->assertSame('my-secret', $stored->oauth_client_secret);

        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertSessionHas('success');

        $stored = $connection->fresh();
        $this->assertSame('connected', $stored->status->value);
        $this->assertSame(['mail_read', 'gone'], $stored->scopes);
        // The server did not say what it granted, so it is what was asked for, and the page shows that.
        $this->assertSame(['mail_read'], $stored->granted_scopes);
        $this->assertSame(['mail_read'], $this->permissionsOnThePage($connection));
    }

    public function test_a_scope_announced_again_is_asked_for_again(): void
    {
        $connection = $this->expiredLogin(['scopes' => ['mail_read', 'mail']]);
        $this->oauthServer();
        $this->fakeLoginServer(resource: ['scopes_supported' => ['mail']]);
        $this->assertSame('mail', $this->reconnect($connection)['scope']);

        $this->fakeLoginServer();
        $query = $this->reconnect($connection);
        $this->assertSame('mail_read mail', $query['scope']);

        $this->get(route('brain.tools.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertSessionHas('success');
        $this->assertNull($connection->fresh()->granted_scopes);
        $this->assertSame(['mail_read', 'mail'], $this->permissionsOnThePage($connection));
    }

    public function test_reconnecting_never_asks_for_more_than_the_owner_ticked(): void
    {
        $this->oauthServer();

        foreach ([['other'], null] as $announced) {
            $this->fakeLoginServer(resource: ['scopes_supported' => $announced]);

            $this->assertReconnectChangesNothing($this->expiredLogin(), 'brain.tools.errors.permissions_gone');
        }
    }

    public function test_reconnecting_without_ticked_scopes_leaves_them_to_the_server(): void
    {
        $this->oauthServer();

        foreach ([[], null] as $ticked) {
            $connection = $this->expiredLogin(['scopes' => $ticked]);

            $this->assertArrayNotHasKey('scope', $this->reconnect($connection));
            $this->assertSame($connection->id, session('brain_tools.oauth_pending')['id']);
            $this->assertEmpty($connection->fresh()->scopes);
        }
    }

    public function test_reconnecting_does_not_switch_to_a_login_the_owner_did_not_choose_permissions_for(): void
    {
        $this->oauthServer();

        foreach (['token' => ['token' => 'fresh-token'], 'none' => []] as $auth => $data) {
            $connection = $this->expiredLogin(['auth' => $auth, 'scopes' => [], 'refresh_token' => null]);

            $this->assertReconnectChangesNothing($connection, 'brain.tools.errors.sign_in_changed', $data);
            $this->assertReconnectChangesNothing($connection, 'brain.tools.errors.sign_in_changed', $data + ['scopes' => ['mail']]);
        }
    }

    public function test_reconnecting_does_not_drop_a_login_the_server_no_longer_wants(): void
    {
        // The server lets in anyone.
        foreach (['oauth' => [], 'token' => ['token' => 'fresh-token']] as $auth => $data) {
            $connection = $this->expiredLogin(['auth' => $auth, 'scopes' => []]);

            $this->assertReconnectChangesNothing($connection, 'brain.tools.errors.sign_in_changed', $data);
        }

        $connection = $this->expiredLogin(['auth' => 'none', 'scopes' => [], 'access_token' => null, 'refresh_token' => null]);
        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect")
            ->assertOk()
            ->assertJsonPath('connection.status', 'connected');
    }

    /** The page asks for the token, so the owner sees the switch. */
    public function test_reconnecting_with_a_token_the_server_now_wants(): void
    {
        $this->tokenServer('fresh-token');

        foreach (['oauth', 'none'] as $auth) {
            $connection = $this->expiredLogin(['auth' => $auth]);
            $url = "/brain/tools/connections/{$connection->id}/reconnect";

            $this->postJson($url)->assertUnprocessable()->assertJsonPath('reason', 'bad_token');
            $this->postJson($url, ['token' => 'fresh-token'])->assertOk()->assertJsonPath('connection.status', 'connected');

            $stored = $connection->fresh();
            $this->assertSame('token', $stored->auth->value);
            $this->assertSame('fresh-token', $stored->access_token);
            // A token has the permissions it was made with.
            $this->assertSame([], $stored->scopes);
        }
    }

    public function test_an_oauth_reconnect_that_cannot_start_changes_nothing(): void
    {
        $connection = $this->connection([
            'status' => 'needs_reauth',
            'url' => self::URL,
            'auth' => 'oauth',
            'scopes' => ['mail_read', 'gone'],
        ], tools: false);
        $before = $connection->fresh()->getAttributes();
        $this->oauthServer();
        $this->fakeLoginServer(server: ['registration_endpoint' => null]);

        $this->travel(1)->minutes();
        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", ['scopes' => ['mail']])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => __('brain.tools.login_failed.manual_registration_required'),
                'reason' => 'manual_registration_required',
            ]);

        $this->assertSame($before, $connection->fresh()->getAttributes());
        $this->assertNull(session('brain_tools.oauth_pending'));
        $this->assertEmpty(session('brain_tools.oauth_login'));
    }

    public function test_reconnecting_takes_new_scopes_and_client_data_and_checks_them(): void
    {
        $connection = $this->connection(['status' => 'pending', 'url' => self::URL, 'auth' => 'oauth'], tools: false);
        $this->oauthServer();
        $before = $connection->fresh()->getAttributes();

        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", ['scopes' => ['admin']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scopes');
        $this->assertSame($before, $connection->fresh()->getAttributes());

        $this->postJson("/brain/tools/connections/{$connection->id}/reconnect", [
            'scopes' => ['mail'], 'client_id' => 'new-client',
        ])->assertOk()->assertJsonStructure(['authorize_url']);

        $stored = $connection->fresh();
        $this->assertSame(['mail'], $stored->scopes);
        $this->assertSame('new-client', $stored->oauth_client_id);
        $this->assertNull($stored->oauth_client_secret);
        $this->assertSame('manual', $stored->oauth_client_source);
    }

    // The tool list

    public function test_the_tool_list_shows_what_the_owner_needs_to_choose(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth']);
        $send = $this->toolOf($connection, 'send_mail');
        $send->update([
            'level' => 'send',
            'send_profile' => ['recipients' => ['to']],
            'description' => str_repeat('ż', 600),
            'changed_at' => now(),
            'missing_at' => now(),
            'previous_definition' => [
                'description' => 'Older text.',
                'input_schema' => ['properties' => ['to' => [], 'body' => []]],
                'annotations' => [],
                'definition_hash' => str_repeat('a', 64),
            ],
        ]);

        $rows = $this->getJson("/brain/tools/connections/{$connection->id}/tools")->assertOk()->json('tools');

        $this->assertSame(['search_mail', 'send_mail'], array_column($rows, 'name'));
        $this->assertSame([
            'id', 'name', 'title', 'description', 'description_cut', 'level', 'suggested_level', 'send_profile',
            'suggested_send_profile', 'properties', 'required', 'definition_hash', 'changed', 'missing', 'previous',
        ], array_keys($rows[0]));

        [$search, $sent] = $rows;
        $this->assertSame('Search mail', $search['title']);
        $this->assertSame('off', $search['level']);
        $this->assertSame('read', $search['suggested_level']);
        $this->assertNull($search['send_profile']);
        $this->assertNull($search['suggested_send_profile']);
        $this->assertEqualsCanonicalizing(['query', 'limit'], $search['properties']);
        $this->assertSame(['query'], $search['required']);
        $this->assertSame($this->toolOf($connection, 'search_mail')->definition_hash, $search['definition_hash']);
        $this->assertFalse($search['changed']);
        $this->assertFalse($search['missing']);
        $this->assertNull($search['previous']);

        $this->assertSame(str_repeat('ż', 600), $sent['description']);
        $this->assertFalse($sent['description_cut']);
        $this->assertSame('send', $sent['level']);
        $this->assertSame(['to'], $sent['send_profile']['recipients']);
        $this->assertSame(['to'], $sent['suggested_send_profile']['recipients']);
        $this->assertSame('subject', $sent['suggested_send_profile']['subject']);
        $this->assertTrue($sent['changed']);
        $this->assertTrue($sent['missing']);
        $this->assertSame(
            ['description', 'description_cut', 'description_changed', 'details_changed', 'properties'],
            array_keys($sent['previous']),
        );
        $this->assertSame('Older text.', $sent['previous']['description']);
        $this->assertFalse($sent['previous']['description_cut']);
        $this->assertTrue($sent['previous']['description_changed']);
        $this->assertTrue($sent['previous']['details_changed']);
        $this->assertEqualsCanonicalizing(['to', 'body'], $sent['previous']['properties']);
    }

    /** The server offers `search_mail` with these descriptions one after the other; its row afterwards. */
    private function rowAfter(?string ...$descriptions): array
    {
        return $this->rowOf(...array_map(fn (?string $description, int $i) => new ToolDefinition(
            name: 'search_mail',
            description: $description,
            // Something changes every time, so that the tool is marked also when the text is the same
            annotations: ['version' => $i],
        ), $descriptions, array_keys($descriptions)));
    }

    /** The row of a tool the server described in these ways, one after the other. */
    private function rowOf(ToolDefinition ...$definitions): array
    {
        $connection = $this->connection(tools: false);

        foreach ($definitions as $definition) {
            app(ToolCatalogue::class)->sync($connection, [$definition]);
        }

        return $this->getJson("/brain/tools/connections/{$connection->id}/tools")->assertOk()->json('tools.0');
    }

    public function test_a_description_over_the_limit_is_cut_and_the_row_says_so(): void
    {
        $row = $this->rowAfter(str_repeat('ż', 4001), str_repeat('ó', 4000));

        $this->assertSame(str_repeat('ó', 4000), $row['description']);
        $this->assertFalse($row['description_cut']);
        $this->assertSame(str_repeat('ż', 4000), $row['previous']['description']);
        $this->assertTrue($row['previous']['description_cut']);

        BrainConnection::query()->delete();
        $row = $this->rowAfter(str_repeat('ó', 4001));

        $this->assertSame(str_repeat('ó', 4000), $row['description']);
        $this->assertTrue($row['description_cut']);
    }

    public function test_a_change_past_the_shown_part_of_a_description_is_reported(): void
    {
        $shown = str_repeat('ż', 4000);

        $row = $this->rowAfter("{$shown} Reads mail.", "{$shown} Deletes mail.");

        $this->assertTrue($row['changed']);
        $this->assertSame($row['description'], $row['previous']['description']);
        $this->assertTrue($row['previous']['description_changed']);
    }

    /** @return array<string, array{?string, ?string}> */
    public static function sameDescriptions(): array
    {
        return [
            'over the limit' => [str_repeat('ż', 4100), str_repeat('ż', 4100)],
            'none and an empty one' => [null, ''],
        ];
    }

    #[DataProvider('sameDescriptions')]
    public function test_a_change_elsewhere_is_not_reported_as_a_new_description(?string $before, ?string $now): void
    {
        $row = $this->rowAfter($before, $now);

        $this->assertTrue($row['changed']);
        $this->assertFalse($row['previous']['description_changed']);
    }

    /** @return array<string, array{array<string, mixed>, bool, bool}> what changes, is it the description, is it a detail */
    public static function changedDefinitions(): array
    {
        $query = ['type' => 'string', 'description' => 'What to look for.'];
        $limit = ['type' => 'integer'];
        $schema = fn (array $properties, array $required = ['query']) => [
            'type' => 'object', 'properties' => $properties, 'required' => $required,
        ];

        return [
            'the description and the type of a field' => [
                ['description' => 'New.', 'inputSchema' => $schema(['query' => $query, 'limit' => ['type' => 'string']])], true, true,
            ],
            'the description only' => [['description' => 'New.'], true, false],
            'the description of a field' => [
                ['inputSchema' => $schema(['query' => ['description' => 'Anything.'] + $query, 'limit' => $limit])], false, true,
            ],
            'a required field' => [['inputSchema' => $schema(['query' => $query, 'limit' => $limit], ['query', 'limit'])], false, true],
            'an annotation' => [['annotations' => ['readOnlyHint' => false, 'idempotentHint' => true]], false, true],
            'a field added' => [['inputSchema' => $schema(['query' => $query, 'limit' => $limit, 'folder' => $limit])], false, false],
            'a field removed' => [['inputSchema' => $schema(['query' => $query])], false, false],
            'a field added and the type of another' => [
                ['inputSchema' => $schema(['query' => $query, 'limit' => ['type' => 'string'], 'folder' => $limit])], false, true,
            ],
            // The new description marks the tool as changed; the order alone never does
            'the description and the order of the keys' => [
                [
                    'description' => 'New.',
                    'inputSchema' => [
                        'required' => ['query'],
                        'properties' => ['limit' => $limit, 'query' => array_reverse($query, true)],
                        'type' => 'object',
                    ],
                    'annotations' => ['idempotentHint' => true, 'readOnlyHint' => true],
                ],
                true, false,
            ],
        ];
    }

    #[DataProvider('changedDefinitions')]
    public function test_the_row_says_whether_details_not_shown_have_changed(array $change, bool $described, bool $details): void
    {
        $reviewed = [
            'name' => 'search_mail',
            'description' => 'Finds messages.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'What to look for.'],
                    'limit' => ['type' => 'integer'],
                ],
                'required' => ['query'],
            ],
            'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true],
        ];

        $row = $this->rowOf(new ToolDefinition(...$reviewed), new ToolDefinition(...[...$reviewed, ...$change]));

        $this->assertTrue($row['changed']);
        $this->assertSame($described, $row['previous']['description_changed']);
        $this->assertSame($details, $row['previous']['details_changed']);
    }

    public function test_refreshing_reads_the_list_again_and_reports_it(): void
    {
        $connection = $this->connection();

        $this->postJson("/brain/tools/connections/{$connection->id}/refresh")
            ->assertOk()
            ->assertJsonPath('report', ['added' => [], 'changed' => [], 'missing' => [], 'switched_off' => [], 'skipped' => 0])
            ->assertJsonPath('connection.counts.total', 2);

        $this->assertSame('listTools', $this->gateway->calls[0]['method']);
    }

    public function test_refreshing_a_connection_that_is_not_signed_in_is_refused(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth'], tools: false);

        $this->postJson("/brain/tools/connections/{$connection->id}/refresh")
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.unavailable')]);
    }

    public function test_saving_the_review_sets_the_levels(): void
    {
        $connection = $this->connection();
        $tool = $this->toolOf($connection, 'search_mail');

        $this->putJson("/brain/tools/connections/{$connection->id}/tools", [
            'tools' => [['id' => $tool->id, 'level' => 'read', 'definition_hash' => $tool->definition_hash]],
        ])->assertOk()->assertJsonPath('connection.counts.enabled', 1);

        $this->assertSame('read', $tool->fresh()->level->value);
    }

    public function test_a_review_of_a_definition_that_has_changed_is_refused(): void
    {
        $connection = $this->connection();
        $tool = $this->toolOf($connection, 'search_mail');

        $this->putJson("/brain/tools/connections/{$connection->id}/tools", [
            'tools' => [['id' => $tool->id, 'level' => 'read', 'definition_hash' => str_repeat('0', 64)]],
        ])->assertUnprocessable()->assertJsonValidationErrors('tools.0.definition_hash');

        $this->assertSame('off', $tool->fresh()->level->value);
    }

    public function test_saving_the_review_enforces_the_account_limit(): void
    {
        config(['netsendo.brain_tools.max_enabled_tools' => 1]);
        $connection = $this->connection();

        $rows = $connection->tools->map(fn (BrainConnectionTool $tool) => [
            'id' => $tool->id, 'level' => 'read', 'definition_hash' => $tool->definition_hash,
        ])->all();

        $this->putJson("/brain/tools/connections/{$connection->id}/tools", ['tools' => $rows])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tools');

        $this->assertSame(0, app(ToolCatalogue::class)->enabledCount($this->owner->id));
    }

    // Trying a tool

    private function tryUrl(BrainConnection $connection, string $level = 'read'): string
    {
        $tool = $this->setLevel($connection, 'search_mail', $level);

        return "/brain/tools/connections/{$connection->id}/tools/{$tool->id}/try";
    }

    public function test_trying_a_read_tool_returns_its_text(): void
    {
        $this->gateway->answer('search_mail', 'Two messages.');
        $url = $this->tryUrl($this->connection());

        $this->postJson($url, ['arguments' => ['query' => 'invoice']])
            ->assertOk()
            ->assertExactJson(['text' => 'Two messages.', 'truncated' => false, 'is_error' => false]);

        $this->assertSame(['query' => 'invoice'], $this->gateway->calls[0]['arguments']);
        $this->assertDatabaseHas('ai_brain_activity_logs', ['event_type' => 'brain_tool_call', 'user_id' => $this->owner->id]);
        $this->assertStringContainsString('manual_try', json_encode(AiBrainActivityLog::first()->getAttributes()));
    }

    public function test_arguments_reach_the_tool_as_the_owner_typed_them(): void
    {
        $url = $this->tryUrl($this->connection());

        $this->raw($url, '{"arguments": {"filter": {}, "query": " a ", "note": "", "deep": {"list": [{}]}}}')->assertOk();

        $this->assertSame(
            '{"filter":{},"query":" a ","note":"","deep":{"list":[{}]}}',
            json_encode($this->gateway->calls[0]['arguments']),
        );
    }

    public function test_missing_arguments_are_an_empty_object(): void
    {
        $url = $this->tryUrl($this->connection());

        $this->raw($url, '{}')->assertOk();
        $this->raw($url, '')->assertOk();

        $this->assertSame([[], []], array_column($this->gateway->calls, 'arguments'));
    }

    /** @return array<string, array{string}> */
    public static function bodiesWithoutAnObject(): array
    {
        return [
            'an empty list' => ['{"arguments": []}'],
            'a list' => ['{"arguments": ["a"]}'],
            'a string' => ['{"arguments": "x"}'],
            'a number' => ['{"arguments": 5}'],
            'null' => ['{"arguments": null}'],
            'broken JSON' => ['{"arguments": {'],
            'a list as the body' => ['[{"query":"x"}]'],
            'an empty list as the body' => ['[]'],
            'a string as the body' => ['"x"'],
            'a number as the body' => ['5'],
            'null as the body' => ['null'],
        ];
    }

    #[DataProvider('bodiesWithoutAnObject')]
    public function test_arguments_that_are_no_object_are_refused(string $body): void
    {
        $url = $this->tryUrl($this->connection());

        $this->raw($url, $body)
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.arguments_not_object')]);

        $this->assertSame([], $this->gateway->calls);
    }

    public function test_trying_a_tool_that_is_not_read_is_refused(): void
    {
        $connection = $this->connection();

        foreach (['off', 'write', 'send', 'destructive'] as $level) {
            $this->postJson($this->tryUrl($connection, $level))
                ->assertUnprocessable()
                ->assertExactJson(['message' => __('brain.tools.errors.tool_not_read')]);
        }

        $this->assertSame([], $this->gateway->calls);
    }

    public function test_a_tool_that_cannot_be_reached_is_explained(): void
    {
        $url = $this->tryUrl($this->connection());
        $this->gateway->fail(new ServerRefused('private_address'));

        $this->raw($url, '{}')
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.private_address')]);
    }

    public function test_a_tool_the_server_does_not_permit_is_explained_and_the_others_still_work(): void
    {
        $this->realGateway();
        Http::swap(new Factory);
        $this->fakeServer(['tools/call' => fn (array $message) => $message['params']['name'] === 'send_mail'
            ? $this->refusal()
            : $this->content([['type' => 'text', 'text' => 'Two messages.']])]);
        $connection = $this->connection();
        $refused = $this->setLevel($connection, 'send_mail', 'read');

        $this->postJson("/brain/tools/connections/{$connection->id}/tools/{$refused->id}/try", ['arguments' => ['query' => 'x']])
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('brain.tools.errors.tool_not_permitted')]);

        $this->assertSame('connected', $connection->fresh()->status->value);
        $this->postJson($this->tryUrl($connection), ['arguments' => ['query' => 'x']])
            ->assertOk()
            ->assertJsonPath('text', 'Two messages.');
    }

    public function test_a_key_in_the_address_stays_out_of_the_stored_error_and_of_the_page(): void
    {
        $this->realGateway();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 404)]);
        $connection = $this->connection(['url' => 'https://tools.example.com/s/KEY-IN-PATH/mcp?key=a]KEY-IN-QUERY']);

        $answer = $this->postJson("/brain/tools/connections/{$connection->id}/refresh")->assertUnprocessable()->getContent();
        $page = $this->get('/brain/tools')->assertOk()->getContent();

        $error = $connection->fresh()->last_error;
        $this->assertStringContainsString('https://tools.example.com', $error);
        foreach ([$answer, $page, $error] as $text) {
            $this->assertStringNotContainsString('KEY-IN', $text);
        }
    }

    // Disconnecting

    public function test_disconnect_clears_tokens_and_switches_tools_off_even_if_revocation_fails(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/revoke' => Http::response('', 500)]);
        $connection = $this->connection([
            'auth' => 'oauth',
            'status' => 'needs_reauth',
            'refresh_token' => 'stored-refresh',
            'oauth_client_id' => 'stored-client',
            'oauth_client_secret' => 'stored-secret',
            'token_expires_at' => now()->addHour(),
            'auth_server' => ['revocation_endpoint' => self::LOGIN.'/revoke'],
        ]);
        $this->setLevel($connection, 'search_mail', 'read');

        $this->deleteJson("/brain/tools/connections/{$connection->id}")->assertOk()->assertExactJson(['ok' => true]);

        Http::assertSentCount(2);
        $stored = $connection->fresh();
        $this->assertSame('disconnected', $stored->status->value);
        $this->assertNull($stored->access_token);
        $this->assertNull($stored->refresh_token);
        $this->assertNull($stored->oauth_client_secret);
        $this->assertNull($stored->oauth_client_id);
        $this->assertNull($stored->token_expires_at);
        $this->assertSame(['off', 'off'], $stored->tools->pluck('level.value')->all());
    }
}
