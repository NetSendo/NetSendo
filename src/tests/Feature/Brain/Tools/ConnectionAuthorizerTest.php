<?php

namespace Tests\Feature\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\User;
use App\Services\Brain\Tools\ConnectionAuthorizer;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Exceptions\LoginFailed;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as IncomingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesLoginServer;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\TestCase;

class ConnectionAuthorizerTest extends TestCase
{
    use FakesLoginServer;
    use FakesToolServer;
    use RefreshDatabase;

    private const RETURN_URL = 'https://panel.example.com/brain/tools/callback';

    private User $owner;

    private FakeMcpGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config(['netsendo.brain_tools.allow_private_hosts' => false]);
        $this->resolveLoginHosts();
        $this->fakeLoginServer();
        $this->gateway = $this->fakeGateway();
        $this->owner = User::factory()->create();
    }

    protected function tearDown(): void
    {
        AuthServerDiscovery::resolveHostsUsing(null);

        parent::tearDown();
    }

    private function authorizer(): ConnectionAuthorizer
    {
        return $this->app->make(ConnectionAuthorizer::class);
    }

    private function connection(array $attributes = []): BrainConnection
    {
        return BrainConnection::create($attributes + [
            'user_id' => $this->owner->id,
            'name' => 'Mail server',
            'url' => self::URL,
            'auth' => 'oauth',
            'scopes' => ['mail_read'],
            'auth_server' => [
                'issuer' => self::LOGIN,
                'revocation_endpoint' => self::LOGIN.'/revoke',
                'grant_types_supported' => ['authorization_code'],
                'resource_metadata_url' => self::RESOURCE_METADATA,
            ],
        ]);
    }

    /** A connection whose token has run out and can be refreshed. */
    private function expiredConnection(array $attributes = []): BrainConnection
    {
        return $this->connection($attributes + [
            'status' => 'connected',
            'access_token' => 'old-access',
            'refresh_token' => 'old-refresh',
            'token_expires_at' => now()->addSeconds(30),
            'oauth_client_id' => 'my-client',
            'oauth_client_source' => 'registered',
        ]);
    }

    /** @return array<string, string> the query of the login page's address */
    private function start(BrainConnection $connection): array
    {
        $url = $this->authorizer()->start($connection, self::RETURN_URL);
        $this->assertStringStartsWith(self::LOGIN.'/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /** The browser comes back from the login page with these parameters. */
    private function comeBack(array $query): void
    {
        $this->app->instance('request', IncomingRequest::create(self::RETURN_URL, 'GET', $query));
        Facade::clearResolvedInstance('request');
    }

    private function finish(?User $owner = null): BrainConnection
    {
        return $this->authorizer()->finish($owner ?? $this->owner);
    }

    private function assertLoginFails(string $reason, callable $login): void
    {
        try {
            $login();
        } catch (LoginFailed $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNull($e->getPrevious());

            return;
        }

        $this->fail('The login did not fail.');
    }

    /** @return array<string, mixed> the body sent to this address */
    private function sentTo(string $url): array
    {
        $request = Http::recorded(fn (Request $request) => $request->url() === $url)->last()[0] ?? null;
        $this->assertNotNull($request, "Nothing was sent to {$url}.");

        return $request->data();
    }

    // Start

    public function test_start_registers_a_client_named_after_the_instance(): void
    {
        config(['app.url' => 'http://localhost']);

        $query = $this->start($this->connection());

        $this->assertEquals([
            'client_name' => 'NetSendo (localhost)',
            'redirect_uris' => [self::RETURN_URL],
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'application_type' => 'web',
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mail_read',
        ], $this->sentTo(self::LOGIN.'/register'));
        $this->assertSame('registered-client', $query['client_id']);
    }

    /** @return array<string, array{?list<string>, string}> */
    public static function authMethods(): array
    {
        return [
            'none announced' => [null, 'client_secret_post'],
            'post and basic' => [['client_secret_basic', 'client_secret_post'], 'client_secret_post'],
            'basic only' => [['client_secret_basic', 'none'], 'client_secret_basic'],
            'something else' => [['private_key_jwt'], 'none'],
        ];
    }

    #[DataProvider('authMethods')]
    public function test_registration_picks_an_auth_method_the_server_announces(?array $announced, string $expected): void
    {
        $this->fakeLoginServer(server: ['token_endpoint_auth_methods_supported' => $announced]);

        $this->start($this->connection());

        $this->assertSame($expected, $this->sentTo(self::LOGIN.'/register')['token_endpoint_auth_method']);
    }

    public function test_registration_asks_for_refresh_when_the_server_allows_it(): void
    {
        foreach ([['authorization_code', 'refresh_token'], [], null] as $announced) {
            $this->start($this->connection(['auth_server' => [
                'resource_metadata_url' => self::RESOURCE_METADATA,
                'grant_types_supported' => $announced,
            ]]));

            $this->assertSame(['authorization_code', 'refresh_token'], $this->sentTo(self::LOGIN.'/register')['grant_types']);
        }
    }

    public function test_start_asks_only_for_the_chosen_scopes(): void
    {
        $query = $this->start($this->connection());

        $this->assertSame('mail_read', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(self::URL, $query['resource']);
        $this->assertSame(self::RETURN_URL, $query['redirect_uri']);
        $this->assertStringNotContainsString('mcp:use', json_encode([$query, $this->sentTo(self::LOGIN.'/register')]));
    }

    public function test_no_scope_parameter_when_nothing_is_chosen(): void
    {
        foreach ([[], null] as $scopes) {
            $query = $this->start($this->connection(['scopes' => $scopes]));

            $this->assertArrayNotHasKey('scope', $query);
            $this->assertArrayNotHasKey('scope', $this->sentTo(self::LOGIN.'/register'));
        }
    }

    public function test_manual_client_credentials_skip_registration(): void
    {
        $query = $this->start($this->connection([
            'oauth_client_id' => 'my-client',
            'oauth_client_secret' => 'my-secret',
            'oauth_client_source' => 'manual',
        ]));

        $this->assertSame('my-client', $query['client_id']);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::LOGIN.'/register');
    }

    public function test_a_new_login_registers_again_when_the_client_was_registered(): void
    {
        $connection = $this->connection([
            'status' => 'needs_reauth',
            'access_token' => 'old-access',
            'oauth_client_id' => 'forgotten-client',
            'oauth_client_secret' => 'forgotten-secret',
            'oauth_client_source' => 'registered',
        ]);

        $query = $this->start($connection);

        $this->assertSame('registered-client', $query['client_id']);
        $this->assertSame([self::RETURN_URL], $this->sentTo(self::LOGIN.'/register')['redirect_uris']);
        $this->assertSame('forgotten-client', $connection->fresh()->oauth_client_id);
        $this->assertSame('forgotten-secret', $connection->fresh()->oauth_client_secret);
        $this->assertSame('old-access', $connection->fresh()->access_token);

        $this->comeBack(['code' => 'c', 'state' => $query['state']]);
        $connection = $this->finish()->fresh();

        $this->assertSame('registered-client', $this->sentTo(self::LOGIN.'/token')['client_id']);
        $this->assertSame('registered-client', $connection->oauth_client_id);
        $this->assertNull($connection->oauth_client_secret);
        $this->assertSame('registered', $connection->oauth_client_source);
    }

    public function test_a_server_without_registration_needs_manual_credentials(): void
    {
        $this->fakeLoginServer(server: ['registration_endpoint' => null]);

        $this->assertLoginFails('manual_registration_required', fn () => $this->start($this->connection()));
        $this->assertNull(session('brain_tools.oauth_pending'));
    }

    /** @return array<string, array{array<string, mixed>, int}> */
    public static function badRegistrations(): array
    {
        return [
            'an error' => [['error' => 'invalid_redirect_uri'], 400],
            'no client id' => [['client_name' => 'x'], 201],
            'a client id that is a list' => [['client_id' => ['x']], 201],
            'a client id that does not fit' => [['client_id' => str_repeat('x', 256)], 201],
            'a secret that is a list' => [['client_id' => 'x', 'client_secret' => ['x']], 201],
        ];
    }

    #[DataProvider('badRegistrations')]
    public function test_a_registration_without_a_usable_client_fails_the_login(array $body, int $status): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/register' => Http::response($body, $status)]);

        $this->assertLoginFails('server_refused', fn () => $this->start($this->connection()));
    }

    public function test_start_does_not_go_to_an_internal_address(): void
    {
        $this->fakeLoginServer(server: ['registration_endpoint' => 'https://register.example.com/register']);
        $this->resolveLoginHosts(['tools.example.com' => ['93.184.216.34'], 'register.example.com' => ['10.0.0.5']]);

        $this->assertLoginFails('server_refused', fn () => $this->start($this->connection()));
        $this->assertNotContains('https://register.example.com/register', $this->requestedUrls());
    }

    /** @return array<string, array{string, string}> */
    public static function loginEndpoints(): array
    {
        return [
            'authorization' => ['authorization_endpoint', '/authorize'],
            'token' => ['token_endpoint', '/token'],
            'registration' => ['registration_endpoint', '/register'],
        ];
    }

    #[DataProvider('loginEndpoints')]
    public function test_start_refuses_an_endpoint_whose_host_curl_would_read_differently(string $field, string $path): void
    {
        foreach (['https://lögin.example.com', 'https://127.1', 'https://login%2eexample.com'] as $origin) {
            $this->fakeLoginServer(server: [$field => $origin.$path]);

            $this->assertLoginFails('server_refused', fn () => $this->start($this->connection()));
            $this->assertSame([self::RESOURCE_METADATA, self::SERVER_METADATA], $this->requestedUrls());
        }
    }

    public function test_a_token_or_a_code_is_not_sent_to_a_host_with_other_letters(): void
    {
        $this->fakeLoginServer(server: ['token_endpoint' => 'https://lögin.example.com/token']);

        try {
            $this->authorizer()->validToken($this->expiredConnection());
            $this->fail('A token was returned.');
        } catch (LoginRequired) {
            $this->assertSame([self::RESOURCE_METADATA, self::SERVER_METADATA], $this->requestedUrls());
        }
    }

    public function test_the_check_for_an_advertised_metadata_address_refuses_a_redirect_to_other_letters(): void
    {
        $this->fakeLoginServer(answers: [self::URL => Http::response('', 307, ['Location' => 'https://töols.example.com/'])]);

        $this->assertLoginFails('server_refused', fn () => $this->start(
            $this->connection(['auth_server' => ['resource_metadata_url' => 'https://tools.example.com/login.json']]),
        ));
        $this->assertSame([self::URL], $this->requestedUrls());
    }

    public function test_the_check_for_an_advertised_metadata_address_does_not_follow_a_redirect_inside(): void
    {
        $metadata = 'https://tools.example.com/login.json';
        $this->fakeLoginServer(answers: [
            self::URL => Http::response('', 307, ['Location' => 'https://inside.example.com/']),
        ]);
        $this->resolveLoginHosts(['inside.example.com' => ['10.0.0.5']]);

        $this->assertLoginFails('server_refused', fn () => $this->start(
            $this->connection(['auth_server' => ['resource_metadata_url' => $metadata]]),
        ));
        $this->assertNotContains('https://inside.example.com/', $this->requestedUrls());
    }

    public function test_start_reports_a_login_side_that_does_not_answer(): void
    {
        foreach ([self::RESOURCE_METADATA, self::SERVER_METADATA, self::LOGIN.'/register'] as $url) {
            $this->fakeLoginServer(answers: [$url => Http::failedConnection('timed out')]);
            $this->assertLoginFails('server_unreachable', fn () => $this->start($this->connection()));

            $this->fakeLoginServer(answers: [$url => $this->oversizedTransfer()]);
            $this->assertLoginFails('server_unreachable', fn () => $this->start($this->connection()));
        }

        // The package wraps a failure of its own check of the metadata address.
        $this->fakeLoginServer(answers: [self::URL => Http::failedConnection('timed out')]);
        $this->assertLoginFails('server_unreachable', fn () => $this->start(
            $this->connection(['auth_server' => ['resource_metadata_url' => 'https://tools.example.com/login.json']]),
        ));
    }

    public function test_start_reports_a_login_side_that_is_down(): void
    {
        foreach ([self::RESOURCE_METADATA, self::SERVER_METADATA, self::LOGIN.'/register'] as $url) {
            foreach ([500, 503, 429] as $status) {
                $this->fakeLoginServer(answers: [$url => Http::response('', $status)]);

                $this->assertLoginFails('server_unreachable', fn () => $this->start($this->connection()));
            }
        }

        $this->fakeLoginServer(answers: [self::URL => Http::response('', 503)]);
        $this->assertLoginFails('server_unreachable', fn () => $this->start(
            $this->connection(['auth_server' => ['resource_metadata_url' => 'https://tools.example.com/login.json']]),
        ));
    }

    // Finish

    public function test_finish_saves_the_token_and_marks_the_connection_connected(): void
    {
        $connection = $this->connection(['consecutive_failures' => 3, 'last_error' => 'x', 'status' => 'needs_reauth']);
        $this->comeBack(['code' => 'the-code', 'state' => $this->start($connection)['state']]);

        $finished = $this->finish();

        $this->assertTrue($finished->is($connection));
        $connection->refresh();
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('new-refresh', $connection->refresh_token);
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, $connection->token_expires_at->timestamp, 5);
        $this->assertSame(['mail_read'], $connection->scopes);
        $this->assertNull($connection->granted_scopes);
        $this->assertSame('registered-client', $connection->oauth_client_id);
        $this->assertSame('registered', $connection->oauth_client_source);
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        $this->assertSame(0, $connection->consecutive_failures);
        $this->assertNull($connection->last_error);
        $this->assertSame('the-code', $this->sentTo(self::LOGIN.'/token')['code']);
        $this->assertNull(session('brain_tools.oauth_pending'));
    }

    public function test_finish_keeps_manual_credentials_and_the_chosen_scopes(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'a', 'scope' => 'mail contacts'])]);
        $connection = $this->connection([
            'oauth_client_id' => 'my-client',
            'oauth_client_secret' => 'my-secret',
            'oauth_client_source' => 'manual',
        ]);
        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);

        $connection = $this->finish()->fresh();

        $this->assertSame('my-client', $connection->oauth_client_id);
        $this->assertSame('my-secret', $connection->oauth_client_secret);
        $this->assertSame('manual', $connection->oauth_client_source);
        $this->assertSame(['mail_read'], $connection->scopes);
        $this->assertSame(['mail', 'contacts'], $connection->granted_scopes);
        // No expires_in: the token does not run out as far as anyone knows.
        $this->assertNull($connection->token_expires_at);
        $this->assertNull($connection->refresh_token);
        $this->assertSame('a', $this->authorizer()->validToken($connection));
    }

    public function test_a_grant_does_not_change_what_the_next_login_asks_for(): void
    {
        foreach (['mail_read mail contacts admin', 'mail_read'] as $granted) {
            $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'a', 'scope' => $granted])]);
            $connection = $this->connection(['scopes' => ['mail', 'mail_read']]);
            $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);
            $connection = $this->finish()->fresh();

            $this->assertSame(['mail', 'mail_read'], $connection->scopes);
            $this->assertSame(explode(' ', $granted), $connection->granted_scopes);

            // A next login is for a connection that asks for one.
            $connection->update(['status' => ConnectionStatus::NeedsReauth]);
            $this->assertSame('mail mail_read', $this->start($connection)['scope']);
        }
    }

    public function test_a_failed_return_forgets_the_client_secret(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/register' => Http::response(['client_id' => 'c', 'client_secret' => 'the-secret'], 201)]);
        $returns = [
            ['server_refused', ['error' => 'access_denied'], null],
            ['server_refused', ['code' => 'c', 'state' => 'other'], null],
            ['no_pending_login', ['code' => 'c'], User::factory()->create()],
        ];

        foreach ($returns as [$reason, $query, $owner]) {
            $this->start($this->connection());
            $this->assertStringContainsString('the-secret', json_encode(session()->all()));
            $this->comeBack($query);

            $this->assertLoginFails($reason, fn () => $this->finish($owner));

            $this->assertStringNotContainsString('the-secret', json_encode(session()->all()));
        }
    }

    public function test_finish_rejects_a_wrong_state(): void
    {
        $connection = $this->connection();
        $this->start($connection);
        $this->comeBack(['code' => 'c', 'state' => 'other']);

        $this->assertLoginFails('server_refused', fn () => $this->finish());

        $this->assertNull($connection->fresh()->access_token);
        $this->assertSame(ConnectionStatus::Pending, $connection->fresh()->status);
        $this->assertNotContains(self::LOGIN.'/token', $this->requestedUrls());
    }

    public function test_finish_rejects_another_issuer_and_a_refused_login(): void
    {
        $connection = $this->connection(['status' => 'needs_reauth']);

        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state'], 'iss' => 'https://other.example.com']);
        $this->assertLoginFails('server_refused', fn () => $this->finish());

        $this->comeBack(['error' => 'access_denied', 'state' => $this->start($connection)['state']]);
        $this->assertLoginFails('server_refused', fn () => $this->finish());

        $this->assertNull($connection->fresh()->access_token);
        $this->assertSame(ConnectionStatus::NeedsReauth, $connection->fresh()->status);
    }

    public function test_finish_without_a_pending_login_is_refused(): void
    {
        $this->connection();
        $this->comeBack(['code' => 'c', 'state' => 's']);

        $this->assertLoginFails('no_pending_login', fn () => $this->finish());
    }

    public function test_finish_of_a_connection_that_is_not_waiting_for_a_login_is_refused(): void
    {
        $connection = $this->connection();
        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);
        $connection->update(['status' => 'disconnected']);

        $this->assertLoginFails('no_pending_login', fn () => $this->finish());
        $this->assertNull($connection->fresh()->access_token);
    }

    public function test_finish_for_another_owner_is_refused(): void
    {
        $connection = $this->connection();
        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);

        $this->assertLoginFails('no_pending_login', fn () => $this->finish(User::factory()->create()));

        $this->assertNull($connection->fresh()->access_token);
        $this->assertNotContains(self::LOGIN.'/token', $this->requestedUrls());
    }

    public function test_a_second_return_with_the_same_code_is_refused(): void
    {
        $connection = $this->connection();
        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);
        $this->finish();

        $this->assertLoginFails('no_pending_login', fn () => $this->finish());

        $this->assertSame('new-access', $connection->fresh()->access_token);
        $this->assertCount(1, array_keys($this->requestedUrls(), self::LOGIN.'/token'));
    }

    public function test_finish_reports_a_login_side_that_does_not_answer(): void
    {
        $answers = [
            Http::failedConnection('timed out'),
            $this->oversizedTransfer(),
            Http::response('', 503),
            Http::response('', 429),
        ];

        foreach ($answers as $answer) {
            $this->fakeLoginServer(answers: [self::LOGIN.'/token' => $answer]);
            $connection = $this->connection();
            $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);

            $this->assertLoginFails('server_unreachable', fn () => $this->finish());
            $this->assertSame(ConnectionStatus::Pending, $connection->fresh()->status);
        }
    }

    public function test_finish_does_not_send_the_code_to_an_address_that_became_internal(): void
    {
        $connection = $this->connection();
        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);
        $this->resolveLoginHosts(['tools.example.com' => ['10.0.0.5'], 'login.example.com' => ['10.0.0.5']]);

        $this->assertLoginFails('server_refused', fn () => $this->finish());
        $this->assertNotContains(self::LOGIN.'/token', $this->requestedUrls());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badTokenAnswers(): array
    {
        return [
            'a token that is a list' => [['access_token' => ['x']]],
            'a token with a line break' => [['access_token' => "a\nb"]],
            'a token that does not fit' => [['access_token' => str_repeat('a', 20000)]],
            'a lifetime that is no number of seconds' => [['access_token' => 'a', 'expires_in' => PHP_INT_MAX]],
            'a refresh token that does not fit' => [['access_token' => 'a', 'refresh_token' => str_repeat('a', 20000)]],
        ];
    }

    #[DataProvider('badTokenAnswers')]
    public function test_a_token_that_cannot_be_used_fails_the_login(array $answer): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response($answer)]);
        $connection = $this->connection();
        $this->comeBack(['code' => 'c', 'state' => $this->start($connection)['state']]);

        $this->assertLoginFails('server_refused', fn () => $this->finish());
        $this->assertNull($connection->fresh()->access_token);
    }

    public function test_a_lifetime_beyond_what_can_be_stored_means_no_expiry(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'a', 'expires_in' => 99_999_999_999])]);
        $this->comeBack(['code' => 'c', 'state' => $this->start($this->connection())['state']]);

        $this->assertNull($this->finish()->fresh()->token_expires_at);
    }

    // Pasted token, or none

    public function test_a_pasted_token_is_trimmed_and_loses_its_bearer_prefix(): void
    {
        $connection = $this->connection(['auth' => 'token', 'consecutive_failures' => 2]);

        $this->authorizer()->connectWithToken($connection, "  Bearer abc\n");

        $connection = $connection->fresh();
        $this->assertSame('abc', $connection->access_token);
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
        $this->assertSame(0, $connection->consecutive_failures);
        $this->assertSame('abc', $this->gateway->calls[0]['token']);

        $this->authorizer()->connectWithToken($connection, 'bearer  def');
        $this->assertSame('def', $connection->fresh()->access_token);
    }

    public function test_a_token_with_a_space_inside_is_refused(): void
    {
        $connection = $this->connection(['auth' => 'token']);

        foreach (['a b', "a\nb", "a\u{A0}b", '', null, 'Bearer ', 'Bearer', str_repeat('a', 4097)] as $token) {
            $this->assertLoginFails('bad_token', fn () => $this->authorizer()->connectWithToken($connection, $token));
        }

        $this->assertNull($connection->fresh()->access_token);
        $this->assertSame(ConnectionStatus::Pending, $connection->fresh()->status);
        $this->assertSame([], $this->gateway->calls);

        $this->authorizer()->connectWithToken($connection, str_repeat('a', 4096));
        $this->assertSame(4096, strlen($connection->fresh()->access_token));
    }

    public function test_a_token_the_server_does_not_accept_is_not_saved(): void
    {
        $connection = $this->connection(['auth' => 'token']);
        $this->gateway->requireLogin(self::RESOURCE_METADATA);

        try {
            $this->authorizer()->connectWithToken($connection, 'abc');
            $this->fail('The token was accepted.');
        } catch (LoginRequired) {
            $this->assertNull($connection->fresh()->access_token);
            $this->assertSame(ConnectionStatus::Pending, $connection->fresh()->status);
        }
    }

    public function test_an_open_server_is_connected_without_a_token(): void
    {
        $connection = $this->connection(['auth' => 'none', 'consecutive_failures' => 2]);

        $this->authorizer()->connectWithToken($connection, null);

        $this->assertSame(ConnectionStatus::Connected, $connection->fresh()->status);
        $this->assertSame(0, $connection->fresh()->consecutive_failures);
        $this->assertSame(['hello', null], [$this->gateway->calls[0]['method'], $this->gateway->calls[0]['token']]);
        $this->assertNull($this->authorizer()->validToken($connection));
    }

    // Valid token

    public function test_a_token_that_is_still_valid_is_returned_as_it_is(): void
    {
        $this->assertSame('old-access', $this->authorizer()->validToken($this->expiredConnection(['token_expires_at' => null])));
        $this->assertSame('old-access', $this->authorizer()->validToken($this->expiredConnection(['token_expires_at' => now()->addMinutes(2)])));
        Http::assertNothingSent();
    }

    public function test_an_expiring_token_is_refreshed_when_a_refresh_token_exists(): void
    {
        $connection = $this->expiredConnection();

        $this->assertSame('new-access', $this->authorizer()->validToken($connection));

        $sent = $this->sentTo(self::LOGIN.'/token');
        $this->assertSame('refresh_token', $sent['grant_type']);
        $this->assertSame('old-refresh', $sent['refresh_token']);
        $this->assertSame('my-client', $sent['client_id']);
        // Left out it means "as granted"; the ticked ones may be more than that.
        $this->assertArrayNotHasKey('scope', $sent);
        $connection = $connection->fresh();
        $this->assertSame('new-access', $connection->access_token);
        $this->assertSame('new-refresh', $connection->refresh_token);
        $this->assertTrue($connection->token_expires_at->gt(now()->addMinutes(50)));
    }

    public function test_a_refresh_without_scopes_and_without_a_new_refresh_token(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'b'])]);
        $connection = $this->expiredConnection(['scopes' => []]);

        $this->assertSame('b', $this->authorizer()->validToken($connection));

        $this->assertArrayNotHasKey('scope', $this->sentTo(self::LOGIN.'/token'));
        $this->assertSame('old-refresh', $connection->fresh()->refresh_token);
        $this->assertNull($connection->fresh()->token_expires_at);
    }

    public function test_a_refresh_updates_the_granted_scopes_only_when_they_are_reported(): void
    {
        $connection = $this->expiredConnection(['granted_scopes' => ['mail_read']]);
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'b', 'expires_in' => 1])]);
        $this->authorizer()->validToken($connection);
        $this->assertSame(['mail_read'], $connection->fresh()->granted_scopes);

        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'b', 'scope' => 'mail'])]);
        $this->authorizer()->validToken($connection);
        $this->assertSame(['mail'], $connection->fresh()->granted_scopes);
        $this->assertSame(['mail_read'], $connection->fresh()->scopes);
    }

    public function test_an_empty_refresh_token_does_not_replace_a_working_one(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['access_token' => 'b', 'refresh_token' => ''])]);
        $connection = $this->expiredConnection();

        $this->assertSame('b', $this->authorizer()->validToken($connection));
        $this->assertSame('old-refresh', $connection->fresh()->refresh_token);
    }

    /** Changes the row while the refresh waits for the server; the refresh must then need a login. */
    private function changeDuringRefresh(BrainConnection $connection, array $change): BrainConnection
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => function () use ($connection, $change) {
            BrainConnection::find($connection->id)->update($change);

            return Http::response(['access_token' => 'late-access', 'refresh_token' => 'late-refresh', 'expires_in' => 3600]);
        }]);

        try {
            $this->authorizer()->validToken($connection);
            $this->fail('A token was returned.');
        } catch (LoginRequired) {
            $this->assertRefreshLockIsFree($connection);

            return $connection->fresh();
        }
    }

    public function test_a_disconnect_during_a_refresh_leaves_no_tokens(): void
    {
        $connection = $this->changeDuringRefresh($this->expiredConnection(), [
            'status' => 'disconnected', 'access_token' => null, 'refresh_token' => null, 'token_expires_at' => null,
        ]);

        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
        $this->assertSame(ConnectionStatus::Disconnected, $connection->status);

        // Also when only the status says so.
        $connection = $this->changeDuringRefresh($this->expiredConnection(), ['status' => 'disconnected']);
        $this->assertSame('old-refresh', $connection->refresh_token);
    }

    public function test_a_new_login_during_a_refresh_keeps_its_tokens(): void
    {
        $connection = $this->changeDuringRefresh($this->expiredConnection(), [
            'access_token' => 'login-access', 'refresh_token' => 'login-refresh', 'token_expires_at' => now()->addHour(),
        ]);

        $this->assertSame('login-access', $connection->access_token);
        $this->assertSame('login-refresh', $connection->refresh_token);
    }

    public function test_only_a_connection_in_use_is_refreshed(): void
    {
        $this->assertSame('new-access', $this->authorizer()->validToken($this->expiredConnection(['status' => 'error'])));

        $this->fakeLoginServer();

        foreach (['pending', 'needs_reauth', 'disconnected'] as $status) {
            try {
                $this->authorizer()->validToken($this->expiredConnection(['status' => $status]));
                $this->fail('A token was returned.');
            } catch (LoginRequired) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_an_expired_token_without_a_refresh_token_needs_login(): void
    {
        $this->expectException(LoginRequired::class);

        $this->authorizer()->validToken($this->expiredConnection(['refresh_token' => null]));
    }

    public function test_a_refused_refresh_needs_login(): void
    {
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->expectException(LoginRequired::class);

        $this->authorizer()->validToken($this->expiredConnection());
    }

    public function test_a_login_server_that_is_down_does_not_ask_for_a_login(): void
    {
        $connection = $this->expiredConnection();

        foreach ([self::LOGIN.'/token', self::SERVER_METADATA, self::RESOURCE_METADATA] as $url) {
            foreach ([500, 503, 429] as $status) {
                $this->fakeLoginServer(answers: [$url => Http::response(['error' => 'old-refresh'], $status)]);

                $this->assertRefreshUnreachable($connection);
            }
        }
    }

    public function test_an_outage_seen_on_the_way_does_not_hide_a_refusal(): void
    {
        // The second place for the server's metadata works, so the refresh reaches the token endpoint.
        $this->fakeLoginServer(answers: [
            self::SERVER_METADATA => Http::response('', 503),
            self::LOGIN.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::LOGIN,
                'authorization_endpoint' => self::LOGIN.'/authorize',
                'token_endpoint' => self::LOGIN.'/token',
            ]),
            self::LOGIN.'/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->expectException(LoginRequired::class);

        $this->authorizer()->validToken($this->expiredConnection());
    }

    private function assertRefreshUnreachable(BrainConnection $connection): void
    {
        try {
            $this->authorizer()->validToken($connection);
            $this->fail('A token was returned.');
        } catch (ServerUnreachable $e) {
            $this->assertStringNotContainsString('old-', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame('old-access', $connection->fresh()->access_token);
        $this->assertSame('old-refresh', $connection->fresh()->refresh_token);
    }

    private function assertRefreshLockIsFree(BrainConnection $connection): void
    {
        $lock = Cache::lock("brain-connection-refresh:{$connection->id}", 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_a_token_another_process_has_refreshed_is_used(): void
    {
        $connection = $this->expiredConnection();
        BrainConnection::find($connection->id)->update(['access_token' => 'other-access', 'token_expires_at' => now()->addHour()]);

        $this->assertSame('other-access', $this->authorizer()->validToken($connection));

        Http::assertNothingSent();
        $this->assertSame('other-access', $connection->access_token);
        $this->assertRefreshLockIsFree($connection);
    }

    public function test_two_calls_at_once_send_one_refresh(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $connection = $this->expiredConnection();
        $second = BrainConnection::find($connection->id);
        $third = BrainConnection::find($connection->id);

        // The second call comes in while the first waits for the server's answer.
        $requests = 0;
        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => function () use ($second, &$requests) {
            $this->assertSame(1, ++$requests, 'A second refresh was sent.');
            $this->assertRefreshUnreachable($second);

            return Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600]);
        }]);

        $this->assertSame('new-access', $this->authorizer()->validToken($connection));
        $this->assertSame('new-access', $this->authorizer()->validToken($third));
        $this->assertCount(1, array_keys($this->requestedUrls(), self::LOGIN.'/token'));
    }

    public function test_the_refresh_lock_is_released_whatever_happens(): void
    {
        $answers = [
            Http::response(['access_token' => 'b', 'expires_in' => 1]),
            Http::response(['error' => 'invalid_grant'], 400),
            Http::response('', 503),
            Http::failedConnection('timed out'),
        ];
        $connection = $this->expiredConnection();

        foreach ($answers as $answer) {
            $this->fakeLoginServer(answers: [self::LOGIN.'/token' => $answer]);

            try {
                $this->authorizer()->validToken($connection);
            } catch (LoginRequired|ServerUnreachable) {
            }

            $this->assertContains(self::LOGIN.'/token', $this->requestedUrls());
            $this->assertRefreshLockIsFree($connection);
        }
    }

    public function test_a_connection_deleted_in_the_meantime_needs_login(): void
    {
        $connection = $this->expiredConnection();
        BrainConnection::find($connection->id)->delete();

        $this->expectException(LoginRequired::class);

        $this->authorizer()->validToken($connection);
    }

    public function test_a_failed_connection_during_refresh_keeps_the_tokens(): void
    {
        $connection = $this->expiredConnection();
        $failures = [
            fn () => $this->fakeLoginServer(answers: [self::LOGIN.'/token' => Http::failedConnection('timed out')]),
            fn () => $this->fakeLoginServer(answers: [self::LOGIN.'/token' => $this->oversizedTransfer()]),
            fn () => $this->fakeLoginServer(answers: [self::SERVER_METADATA => Http::failedConnection('timed out')]),
            fn () => $this->resolveLoginHosts(['login.example.com' => []]),
        ];

        foreach ($failures as $fail) {
            $fail();

            $this->assertRefreshUnreachable($connection);
        }
    }

    public function test_a_refresh_token_is_not_sent_to_an_internal_address_unless_allowed(): void
    {
        $this->resolveLoginHosts(['tools.example.com' => ['10.0.0.5'], 'login.example.com' => ['10.0.0.5']]);
        $connection = $this->expiredConnection();

        try {
            $this->authorizer()->validToken($connection);
            $this->fail('A token was returned.');
        } catch (LoginRequired) {
            Http::assertNothingSent();
        }

        config(['netsendo.brain_tools.allow_private_hosts' => true]);

        $this->assertSame('new-access', $this->authorizer()->validToken($connection));
    }

    // Revocation

    /** @return list<array<string, mixed>> the bodies sent to the revocation address, in order */
    private function revocations(): array
    {
        return Http::recorded(fn (Request $request) => $request->url() === self::LOGIN.'/revoke')
            ->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    public function test_revoke_posts_both_tokens_and_survives_a_failing_server(): void
    {
        Log::spy();
        $connection = $this->expiredConnection(['oauth_client_secret' => 'my-secret']);
        $client = ['client_id' => 'my-client', 'client_secret' => 'my-secret'];
        $failures = [
            Http::response('old-access', 500),
            Http::failedConnection('old-access'),
            $this->oversizedTransfer(),
        ];

        foreach ($failures as $answer) {
            $this->fakeLoginServer(answers: [self::LOGIN.'/revoke' => $answer]);

            $this->authorizer()->revoke($connection);

            // The second goes out although the first failed.
            $this->assertEquals([
                ['token' => 'old-refresh', 'token_type_hint' => 'refresh_token', ...$client],
                ['token' => 'old-access', 'token_type_hint' => 'access_token', ...$client],
            ], $this->revocations());
        }

        Log::shouldHaveReceived('warning')->times(6)->withArgs(
            fn (string $message, array $context) => ! preg_match('/old-|my-secret/', $message.json_encode($context)),
        );
    }

    public function test_revoke_without_a_refresh_token_sends_one_request(): void
    {
        $this->authorizer()->revoke($this->expiredConnection(['refresh_token' => null]));

        $this->assertSame(['old-access'], array_column($this->revocations(), 'token'));
    }

    public function test_a_revocation_address_with_other_letters_gets_nothing(): void
    {
        $this->authorizer()->revoke($this->expiredConnection(['auth_server' => ['revocation_endpoint' => 'https://lögin.example.com/revoke']]));

        Http::assertNothingSent();
    }

    public function test_a_public_client_revokes_without_a_secret(): void
    {
        $this->authorizer()->revoke($this->expiredConnection());

        $this->assertArrayNotHasKey('client_secret', $this->sentTo(self::LOGIN.'/revoke'));
    }

    public function test_a_refused_revocation_address_gets_nothing(): void
    {
        Log::spy();
        $this->resolveLoginHosts(['tools.example.com' => ['10.0.0.5'], 'login.example.com' => ['10.0.0.5']]);

        $this->authorizer()->revoke($this->expiredConnection());
        $this->authorizer()->revoke($this->expiredConnection(['auth_server' => ['revocation_endpoint' => 'http://login.example.com/revoke']]));

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->times(4);

        config(['netsendo.brain_tools.allow_private_hosts' => true]);
        $this->authorizer()->revoke($this->expiredConnection());

        $this->assertSame([self::LOGIN.'/revoke', self::LOGIN.'/revoke'], $this->requestedUrls());
    }

    public function test_revoke_without_an_address_or_a_token_does_nothing(): void
    {
        $this->authorizer()->revoke($this->expiredConnection(['auth_server' => null]));
        $this->authorizer()->revoke($this->connection());

        Http::assertNothingSent();
    }

    // Disconnecting: first the row, then the server

    public function test_disconnect_revokes_only_after_the_row_is_cleared(): void
    {
        $connection = $this->expiredConnection(['oauth_client_secret' => 'my-secret']);
        $level = DB::transactionLevel();
        $seen = [];
        $this->fakeLoginServer(answers: [self::LOGIN.'/revoke' => function () use ($connection, &$seen) {
            $row = $connection->fresh();
            $seen[] = [$row->status, $row->access_token, $row->refresh_token, DB::transactionLevel()];

            return Http::response();
        }]);

        $this->authorizer()->disconnect($connection);

        $this->assertSame(array_fill(0, 2, [ConnectionStatus::Disconnected, null, null, $level]), $seen);
        $client = ['client_id' => 'my-client', 'client_secret' => 'my-secret'];
        $this->assertEquals([
            ['token' => 'old-refresh', 'token_type_hint' => 'refresh_token', ...$client],
            ['token' => 'old-access', 'token_type_hint' => 'access_token', ...$client],
        ], $this->revocations());
    }

    public function test_disconnect_revokes_the_tokens_that_are_stored_now(): void
    {
        $connection = $this->expiredConnection();
        BrainConnection::find($connection->id)->update(['access_token' => 'newer-access', 'refresh_token' => 'newer-refresh']);

        $this->authorizer()->disconnect($connection);

        $this->assertSame(['newer-refresh', 'newer-access'], array_column($this->revocations(), 'token'));
        $this->assertStaysDisconnected($connection);

        // Once more, from another tab that still shows it: nothing is left to revoke.
        $this->authorizer()->disconnect($connection);
        $this->assertCount(2, $this->revocations());
    }

    // Storing the result of a login: the row may have changed while the server was answering

    private function disconnect(BrainConnection $connection): void
    {
        BrainConnection::whereKey($connection->id)->update(['status' => ConnectionStatus::Disconnected->value]);
    }

    private function assertStaysDisconnected(BrainConnection $connection): void
    {
        $stored = $connection->fresh();

        $this->assertSame(ConnectionStatus::Disconnected, $stored->status);
        $this->assertNull($stored->access_token);
        $this->assertNull($stored->refresh_token);
    }

    public function test_a_disconnect_during_the_code_exchange_is_not_undone(): void
    {
        $connection = $this->connection();
        $query = $this->start($connection);

        $this->fakeLoginServer(answers: [self::LOGIN.'/token' => function () use ($connection) {
            $this->disconnect($connection);

            return Http::response(['access_token' => 'late-access', 'refresh_token' => 'late-refresh']);
        }]);
        $this->comeBack(['code' => 'abc', 'state' => $query['state']]);

        $this->assertLoginFails('no_pending_login', fn () => $this->finish());
        $this->assertStaysDisconnected($connection);
    }

    public function test_a_disconnect_while_a_token_is_checked_is_not_undone(): void
    {
        $connection = $this->connection(['auth' => 'token']);
        $this->gateway->during(fn () => $this->disconnect($connection));

        $this->assertLoginFails('no_pending_login', fn () => $this->authorizer()->connectWithToken($connection, 'abc-token'));
        $this->assertStaysDisconnected($connection);
    }

    public function test_a_connection_deleted_while_a_token_is_checked_stays_deleted(): void
    {
        $connection = $this->connection(['auth' => 'token']);
        $this->gateway->during(fn () => BrainConnection::whereKey($connection->id)->delete());

        $this->assertLoginFails('no_pending_login', fn () => $this->authorizer()->connectWithToken($connection, 'abc-token'));
        $this->assertSame(0, BrainConnection::count());
    }

    public function test_a_new_token_wins_over_a_login_requirement_noted_in_the_meantime(): void
    {
        $connection = $this->connection(['auth' => 'token', 'status' => 'connected', 'access_token' => 'old-access']);
        $this->gateway->during(fn () => BrainConnection::whereKey($connection->id)
            ->update(['status' => ConnectionStatus::NeedsReauth->value, 'last_error' => 'Sign in again.']));

        $this->authorizer()->connectWithToken($connection, 'abc-token');

        $stored = $connection->fresh();
        $this->assertSame(ConnectionStatus::Connected, $stored->status);
        $this->assertNull($stored->last_error);
        $this->assertSame('abc-token', $stored->access_token);
        $this->assertSame(ConnectionStatus::Connected, $connection->status);
    }

    // Starting a login stores it only for a connection that still waits for one

    /** @return array<string, array{string}> */
    public static function statusesThatWaitForNoLogin(): array
    {
        return ['disconnected meanwhile' => ['disconnected'], 'connected meanwhile' => ['connected']];
    }

    #[DataProvider('statusesThatWaitForNoLogin')]
    public function test_a_start_does_not_overwrite_a_row_that_no_longer_waits(string $status): void
    {
        $connection = $this->connection();
        $this->start($connection);
        $connection->fill(['scopes' => ['mail'], 'oauth_client_id' => 'typed-client', 'oauth_client_source' => 'manual']);
        BrainConnection::whereKey($connection->id)->update(['status' => $status]);
        $before = BrainConnection::find($connection->id)->getAttributes();

        $this->assertLoginFails('no_pending_login', fn () => $this->authorizer()->start($connection, self::RETURN_URL));

        $this->assertSame($before, BrainConnection::find($connection->id)->getAttributes());
        $this->assertNull(session('brain_tools.oauth_pending'));
        $this->assertEmpty(session('brain_tools.oauth_login'));
    }

    #[DataProvider('statusesThatWaitForNoLogin')]
    public function test_a_start_with_nothing_to_save_is_refused_too(string $status): void
    {
        $connection = $this->connection();
        BrainConnection::whereKey($connection->id)->update(['status' => $status]);

        $this->assertLoginFails('no_pending_login', fn () => $this->authorizer()->start($connection, self::RETURN_URL));

        $this->assertNull(session('brain_tools.oauth_pending'));
        $this->assertEmpty(session('brain_tools.oauth_login'));
    }
}
