<?php

namespace Tests\Feature\Brain\Tools\Concerns;

use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;

/** The login side of a tool server, faked at the HTTP level: metadata, registration, token, revocation. */
trait FakesLoginServer
{
    protected const URL = 'https://tools.example.com/mcp';

    /** The place where the package looks by itself, so it needs no proof that the server names it. */
    protected const RESOURCE_METADATA = 'https://tools.example.com/.well-known/oauth-protected-resource/mcp';

    protected const LOGIN = 'https://login.example.com';

    protected const SERVER_METADATA = self::LOGIN.'/.well-known/oauth-authorization-server';

    /** @param  array<string, list<string>>  $hosts  others point to a public address */
    protected function resolveLoginHosts(array $hosts = []): void
    {
        AuthServerDiscovery::resolveHostsUsing(fn (string $host) => $hosts[$host] ?? ['93.184.216.34']);
    }

    /**
     * Replaces everything faked and recorded before. A null in $resource or $server removes the field.
     *
     * @param  array<string, mixed>  $resource  fields of the resource metadata
     * @param  array<string, mixed>  $server  fields of the authorization server metadata
     * @param  array<string, mixed>  $answers  by URL: a response, or a closure given the request and its options
     */
    protected function fakeLoginServer(array $resource = [], array $server = [], array $answers = []): void
    {
        $present = fn (mixed $value): bool => $value !== null;

        $answers += [
            self::RESOURCE_METADATA => Http::response(array_filter($resource + [
                'resource' => self::URL,
                'authorization_servers' => [self::LOGIN],
                'scopes_supported' => ['mail', 'mail_read'],
            ], $present)),
            self::SERVER_METADATA => Http::response(array_filter($server + [
                'issuer' => self::LOGIN,
                'authorization_endpoint' => self::LOGIN.'/authorize',
                'token_endpoint' => self::LOGIN.'/token',
                'registration_endpoint' => self::LOGIN.'/register',
                'revocation_endpoint' => self::LOGIN.'/revoke',
                'grant_types_supported' => ['authorization_code'],
                'token_endpoint_auth_methods_supported' => ['none'],
                'code_challenge_methods_supported' => ['S256'],
            ], $present)),
            self::LOGIN.'/register' => Http::response(['client_id' => 'registered-client'], 201),
            self::LOGIN.'/token' => Http::response([
                'access_token' => 'new-access',
                'refresh_token' => 'new-refresh',
                'expires_in' => 3600,
            ]),
            self::LOGIN.'/revoke' => Http::response(),
        ];

        Http::swap(new Factory);
        Http::fake(function (Request $request, array $options) use ($answers) {
            $answer = $answers[$request->url()] ?? Http::response('', 404);

            return $answer instanceof \Closure ? $answer($request, $options) : $answer;
        });
    }

    /** What Guzzle makes of a transfer that a size callback stopped; fails the test when none does. */
    protected function oversizedTransfer(): \Closure
    {
        return function (Request $request, array $options) {
            $limit = 1024 * 1024;

            $this->assertFalse($options['progress']($limit, $limit, 0, 0));
            $this->assertTrue($options['progress']($limit + 1, 0, 0, 0));
            $this->assertTrue($options['progress'](0, $limit + 1, 0, 0));

            throw new ResponseException('Aborted', $request->toPsrRequest(), new PsrResponse(200));
        };
    }

    /** @return list<string> */
    protected function requestedUrls(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->url())->values()->all();
    }
}
