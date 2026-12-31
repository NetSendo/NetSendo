<?php

namespace Tests\Feature\Brain\Tools;

use App\Services\Brain\Tools\Data\ProbeResult;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\ServerProbe;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Brain\Tools\Concerns\FakeMcpGateway;
use Tests\Feature\Brain\Tools\Concerns\FakesLoginServer;
use Tests\Feature\Brain\Tools\Concerns\FakesToolServer;
use Tests\TestCase;

class ServerProbeTest extends TestCase
{
    use FakesLoginServer;
    use FakesToolServer;

    private FakeMcpGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config(['netsendo.brain_tools.allow_private_hosts' => false]);
        $this->resolveLoginHosts();
        $this->fakeHosts(['tools.example.com' => ['93.184.216.34']]);
        $this->fakeLoginServer();
        $this->gateway = $this->fakeGateway()->requireLogin(self::RESOURCE_METADATA);
    }

    protected function tearDown(): void
    {
        AuthServerDiscovery::resolveHostsUsing(null);

        parent::tearDown();
    }

    private function probe(string $url = self::URL): ProbeResult
    {
        return $this->app->make(ServerProbe::class)->probe($url);
    }

    public function test_a_server_that_asks_for_login_is_recognised_with_its_scopes(): void
    {
        $result = $this->probe();

        $this->assertSame(self::URL, $result->url);
        $this->assertSame('oauth', $result->auth);
        $this->assertNull($result->serverName);
        $this->assertSame(['mail', 'mail_read'], $result->scopes);
        $this->assertTrue($result->canRegister);
        $this->assertSame(self::RESOURCE_METADATA, $result->resourceMetadataUrl);
        $this->assertSame(self::LOGIN, $result->authServer['issuer']);
        $this->assertSame(self::LOGIN.'/revoke', $result->authServer['revocation_endpoint']);
        $this->assertSame(['authorization_code'], $result->authServer['grant_types_supported']);
        $this->assertSame(self::RESOURCE_METADATA, $result->authServer['resource_metadata_url']);
        $this->assertNull($this->gateway->calls[0]['token']);
    }

    public function test_a_server_without_registration_is_reported(): void
    {
        $this->fakeLoginServer(server: ['registration_endpoint' => null]);

        $this->assertFalse($this->probe()->canRegister);
    }

    public function test_scopes_fall_back_to_the_authorization_server_list(): void
    {
        $this->fakeLoginServer(['scopes_supported' => null], ['scopes_supported' => ['calendar']]);

        $this->assertSame(['calendar'], $this->probe()->scopes);
    }

    public function test_a_server_that_announces_no_scopes_gives_an_empty_list(): void
    {
        $this->fakeLoginServer(['scopes_supported' => null]);

        $result = $this->probe();

        $this->assertSame('oauth', $result->auth);
        $this->assertSame([], $result->scopes);
    }

    public function test_a_scope_from_the_challenge_is_added_to_the_list(): void
    {
        $this->gateway->allowAccess()->fail(new LoginRequired(self::RESOURCE_METADATA, 'mail contacts'));

        $this->assertSame(['mail', 'mail_read', 'contacts'], $this->probe()->scopes);
    }

    /**
     * Some servers name, in their refusal, the document of their whole site, while the document
     * of the tool server itself lies at the standard place for its address.
     */
    public function test_a_named_document_of_another_address_gives_way_to_the_one_at_the_standard_place(): void
    {
        $site = 'https://tools.example.com/.well-known/oauth-protected-resource';
        $this->fakeLoginServer(answers: [
            $site => Http::response([
                'resource' => 'https://tools.example.com',
                'authorization_servers' => ['https://elsewhere.example.com'],
            ]),
        ]);
        $this->gateway->allowAccess()->fail(new LoginRequired($site));

        $result = $this->probe();

        $this->assertSame('oauth', $result->auth);
        $this->assertTrue($result->canRegister);
        $this->assertSame(['mail', 'mail_read'], $result->scopes);
        $this->assertSame(self::LOGIN, $result->authServer['issuer']);
        // What is kept is what was used: no named address, so later steps read the standard place too
        $this->assertNull($result->resourceMetadataUrl);
        $this->assertNull($result->authServer['resource_metadata_url']);
        // Nothing of the document that describes another address is followed
        $this->assertSame([], array_filter(
            $this->requestedUrls(),
            fn (string $url) => str_starts_with($url, 'https://elsewhere.example.com'),
        ));
    }

    public function test_the_standard_place_counts_only_when_its_document_names_this_address(): void
    {
        $site = 'https://tools.example.com/.well-known/oauth-protected-resource';
        $this->gateway->allowAccess()->fail(new LoginRequired($site));

        $standard = [
            'no document' => Http::response('', 404),
            'no address in it' => Http::response(['authorization_servers' => [self::LOGIN]]),
            'another address' => Http::response([
                'resource' => 'https://tools.example.com/other',
                'authorization_servers' => [self::LOGIN],
            ]),
        ];

        foreach ($standard as $case => $answer) {
            $this->fakeLoginServer(answers: [
                $site => Http::response(['resource' => 'https://tools.example.com', 'authorization_servers' => [self::LOGIN]]),
                self::RESOURCE_METADATA => $answer,
            ]);

            $this->assertSame('token', $this->probe()->auth, $case);
            $this->assertNotContains(self::SERVER_METADATA, $this->requestedUrls(), $case);
        }
    }

    public function test_a_document_at_the_standard_place_that_names_another_address_is_read_once(): void
    {
        $this->fakeLoginServer(['resource' => 'https://tools.example.com/other']);

        $this->assertSame('token', $this->probe()->auth);
        $this->assertSame([self::RESOURCE_METADATA], $this->requestedUrls());
    }

    public function test_a_server_without_login_metadata_takes_a_token(): void
    {
        $this->fakeLoginServer(answers: [
            self::RESOURCE_METADATA => Http::response('', 404),
            self::SERVER_METADATA => Http::response('', 404),
        ]);
        $this->gateway->allowAccess()->fail(new LoginRequired);

        $result = $this->probe();

        $this->assertSame('token', $result->auth);
        $this->assertSame([], $result->scopes);
        $this->assertSame([], $result->authServer);
        $this->assertFalse($result->canRegister);
    }

    public function test_an_open_server_needs_no_login(): void
    {
        $this->gateway->allowAccess()->withServer('mail', 'Mail server');

        $result = $this->probe();

        $this->assertSame('none', $result->auth);
        $this->assertSame('Mail server', $result->serverName);
        Http::assertNothingSent();

        $this->gateway->withServer('mail');

        $this->assertSame('mail', $this->probe()->serverName);
    }

    public function test_a_refused_address_is_not_contacted(): void
    {
        $this->fakeHosts(['tools.example.com' => ['10.0.0.5']]);

        try {
            $this->probe();
            $this->fail('The address was accepted.');
        } catch (ServerRefused $e) {
            $this->assertSame('private_address', $e->reason);
        }

        $this->assertSame([], $this->gateway->calls);
        Http::assertNothingSent();
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, string, list<string>}> */
    public static function malformedMetadata(): array
    {
        return [
            'scopes that are not strings' => [['scopes_supported' => ['mail', ['x'], 7, null, 'two words', '']], [], 'oauth', ['mail']],
            'scopes in one string' => [['scopes_supported' => 'mail mail_read'], [], 'oauth', ['mail', 'mail_read']],
            'servers in an object' => [['authorization_servers' => ['a' => 'b']], [], 'token', []],
            'a server that is a list' => [['authorization_servers' => [['b']]], [], 'token', []],
            'an endpoint that is a list' => [[], ['token_endpoint' => ['b']], 'token', []],
            'another issuer' => [[], ['issuer' => 'https://other.example.com'], 'token', []],
        ];
    }

    #[DataProvider('malformedMetadata')]
    public function test_malformed_metadata_does_not_break_the_probe(array $resource, array $server, string $auth, array $scopes): void
    {
        $this->fakeLoginServer($resource, $server);

        $result = $this->probe();

        $this->assertSame($auth, $result->auth);
        $this->assertSame($scopes, $result->scopes);
    }

    public function test_malformed_extra_fields_of_the_login_server_are_dropped(): void
    {
        $this->fakeLoginServer(server: ['revocation_endpoint' => ['x'], 'grant_types_supported' => ['authorization_code', ['x'], 5]]);

        $result = $this->probe();

        $this->assertNull($result->authServer['revocation_endpoint']);
        $this->assertSame(['authorization_code'], $result->authServer['grant_types_supported']);
    }

    /** @return array<string, array{string, string}> */
    public static function internalEndpoints(): array
    {
        return [
            'resource metadata' => ['tools.example.com', self::RESOURCE_METADATA],
            'server metadata' => ['login.example.com', self::SERVER_METADATA],
        ];
    }

    #[DataProvider('internalEndpoints')]
    public function test_metadata_on_an_internal_address_is_fetched_only_when_allowed(string $internalHost, string $endpoint): void
    {
        // The tool server itself is private too: the package alone would then allow the rest.
        $this->resolveLoginHosts(['tools.example.com' => ['10.0.0.5'], $internalHost => ['10.0.0.5']]);

        $this->assertSame('token', $this->probe()->auth);
        $this->assertNotContains($endpoint, $this->requestedUrls());

        config(['netsendo.brain_tools.allow_private_hosts' => true]);

        $this->assertSame('oauth', $this->probe()->auth);
        $this->assertContains($endpoint, $this->requestedUrls());
    }

    public function test_an_internal_token_endpoint_is_accepted_only_when_allowed(): void
    {
        $this->fakeLoginServer(server: ['token_endpoint' => 'https://token.example.com/token']);
        $this->resolveLoginHosts(['token.example.com' => ['10.0.0.6']]);

        $this->assertSame('token', $this->probe()->auth);

        $this->resolveLoginHosts(['tools.example.com' => ['10.0.0.5'], 'token.example.com' => ['10.0.0.6']]);
        config(['netsendo.brain_tools.allow_private_hosts' => true]);

        $this->assertSame('oauth', $this->probe()->auth);
    }

    public function test_a_proxy_does_not_switch_the_address_check_off(): void
    {
        $this->resolveLoginHosts(['login.example.com' => ['10.0.0.5']]);
        putenv('HTTPS_PROXY=http://proxy.example.com:3128');

        try {
            $this->assertSame('token', $this->probe()->auth);
        } finally {
            putenv('HTTPS_PROXY');
        }

        $this->assertNotContains(self::SERVER_METADATA, $this->requestedUrls());
    }

    /** @return array<string, array{string}> */
    public static function metadataUrls(): array
    {
        return ['resource metadata' => [self::RESOURCE_METADATA], 'server metadata' => [self::SERVER_METADATA]];
    }

    private function assertUnreachable(): void
    {
        try {
            $this->probe();
            $this->fail('The probe gave a result.');
        } catch (ServerUnreachable $e) {
            $this->assertNull($e->getPrevious());
        }
    }

    #[DataProvider('metadataUrls')]
    public function test_a_login_side_that_does_not_answer_is_unreachable(string $url): void
    {
        $this->fakeLoginServer(answers: [$url => Http::failedConnection('timed out')]);

        $this->assertUnreachable();
    }

    public function test_a_login_host_that_does_not_resolve_is_unreachable(): void
    {
        $this->resolveLoginHosts(['login.example.com' => []]);

        $this->assertUnreachable();
    }

    #[DataProvider('metadataUrls')]
    public function test_metadata_that_is_too_large_is_refused(string $url): void
    {
        $this->fakeLoginServer(answers: [$url => $this->oversizedTransfer()]);
        $this->assertUnreachable();

        $this->fakeLoginServer(answers: [$url => Http::response(str_repeat(' ', 1024 * 1024).'{}')]);
        $this->assertUnreachable();
    }

    public function test_the_server_document_is_read_once(): void
    {
        // A second read could fail and lose the revocation address.
        $this->probe();

        $this->assertSame([self::RESOURCE_METADATA, self::SERVER_METADATA], $this->requestedUrls());
    }

    #[DataProvider('metadataUrls')]
    public function test_an_outage_of_an_advertised_login_is_not_a_token_server(string $url): void
    {
        foreach ([500, 503, 429] as $status) {
            $this->fakeLoginServer(answers: [$url => Http::response('', $status)]);

            $this->assertUnreachable();
        }
    }

    public function test_a_guessed_address_that_answers_with_an_error_means_a_token_server(): void
    {
        $this->gateway->allowAccess()->fail(new LoginRequired);

        foreach ([500, 503, 429] as $status) {
            $this->fakeLoginServer(answers: array_fill_keys([
                self::RESOURCE_METADATA,
                'https://tools.example.com/.well-known/oauth-authorization-server',
                'https://tools.example.com/.well-known/openid-configuration',
            ], Http::response('', $status)));

            $this->assertSame('token', $this->probe()->auth);
        }
    }

    public function test_an_outage_of_a_login_server_named_by_a_found_document_is_an_outage(): void
    {
        // Only the first address is a guess here; the login server is named in what was found there.
        $this->gateway->allowAccess()->fail(new LoginRequired);
        $this->fakeLoginServer(answers: [self::SERVER_METADATA => Http::response('', 503)]);

        $this->assertUnreachable();
    }

    public function test_fields_come_from_the_document_that_was_used(): void
    {
        $this->fakeLoginServer(answers: [
            self::SERVER_METADATA => Http::response(['error' => 'x'], 503),
            self::LOGIN.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::LOGIN,
                'authorization_endpoint' => self::LOGIN.'/authorize',
                'token_endpoint' => self::LOGIN.'/token',
                'revocation_endpoint' => self::LOGIN.'/revoke-here',
            ]),
        ]);

        $this->assertSame(self::LOGIN.'/revoke-here', $this->probe()->authServer['revocation_endpoint']);
    }

    public function test_a_login_server_with_other_letters_in_its_name_is_refused_but_punycode_works(): void
    {
        foreach (['https://lögin.example.com', 'https://xn--lgin-5qa.example.com'] as $issuer) {
            $metadata = $issuer.'/.well-known/oauth-authorization-server';
            $this->fakeLoginServer(['authorization_servers' => [$issuer]], answers: [$metadata => Http::response([
                'issuer' => $issuer,
                'authorization_endpoint' => $issuer.'/authorize',
                'token_endpoint' => $issuer.'/token',
            ])]);

            $plain = str_contains($issuer, 'xn--');
            $this->assertSame($plain ? 'oauth' : 'token', $this->probe()->auth);
            $this->assertSame($plain ? [self::RESOURCE_METADATA, $metadata] : [self::RESOURCE_METADATA], $this->requestedUrls());
        }

        $this->gateway->allowAccess()->fail(new LoginRequired('https://töols.example.com/login.json'));
        $this->fakeLoginServer();
        $this->assertSame('token', $this->probe()->auth);
        Http::assertNothingSent();
    }

    public function test_login_side_requests_are_pinned_uncompressed_and_do_not_follow_redirects(): void
    {
        $seen = [];
        $check = function (Request $request, array $options) use (&$seen) {
            $seen[$request->url()] = true;
            $this->assertFalse($options['decode_content']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(['identity'], $request->header('Accept-Encoding'));
            $this->assertSame(
                [parse_url($request->url(), PHP_URL_HOST).':443:93.184.216.34'],
                $options['curl'][CURLOPT_RESOLVE],
            );

            return Http::response('', 404);
        };
        $this->gateway->allowAccess()->fail(new LoginRequired);
        $this->fakeLoginServer(answers: [
            self::RESOURCE_METADATA => $check,
            'https://tools.example.com/.well-known/oauth-authorization-server' => $check,
            'https://tools.example.com/.well-known/openid-configuration' => $check,
        ]);

        $this->assertSame('token', $this->probe()->auth);
        $this->assertCount(3, $seen);
    }
}
