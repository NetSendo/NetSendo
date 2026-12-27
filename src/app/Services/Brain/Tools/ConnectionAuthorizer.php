<?php

namespace App\Services\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\User;
use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Enums\ConnectionAuth;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Exceptions\LoginFailed;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\OAuthConfig;
use Laravel\Mcp\Client\OAuth\TokenSet;
use Throwable;

/** Signs NetSendo in to a tool server and keeps the token of a connection valid. */
final class ConnectionAuthorizer
{
    /** Session key: the connection whose login is under way. The package keeps state and PKCE itself. */
    private const PENDING = 'brain_tools.oauth_pending';

    private const MAX_TOKEN_CHARS = 4096;

    /** A token that runs out sooner is refreshed before use. */
    private const REFRESH_SECONDS_AHEAD = 60;

    /** The last moment a TIMESTAMP column can hold. */
    private const MAX_TIMESTAMP = 2147483647;

    public function __construct(private readonly McpGateway $gateway)
    {
    }

    /**
     * The address of the server's login page.
     *
     * @throws LoginFailed
     */
    public function start(BrainConnection $connection, string $redirectUri): string
    {
        $address = $this->login($connection, fn (BrainOAuthClient $client) => $client->redirect()->getTargetUrl(), $redirectUri);

        session()->put(self::PENDING, $connection->id);

        return $address;
    }

    /**
     * Completes the login from the current request, the return from the login page.
     *
     * @throws LoginFailed
     */
    public function finish(User $owner): BrainConnection
    {
        $id = session()->pull(self::PENDING);

        $connection = $id === null ? null : BrainConnection::forOwner($owner->id)
            ->whereIn('status', [ConnectionStatus::Pending, ConnectionStatus::NeedsReauth])
            ->find($id);

        if ($connection === null) {
            throw new LoginFailed('no_pending_login');
        }

        $token = $this->login($connection, fn (BrainOAuthClient $client) => $client->exchangeCallback());

        $connection->fill([
            'access_token' => $token->accessToken,
            'refresh_token' => $token->refreshToken,
            'token_expires_at' => $this->expiry($token),
            'scopes' => GuardedAuthServerDiscovery::scopes($token->scope) ?: $connection->scopes,
            // Without a client of its own the connection was given one by registration.
            'oauth_client_source' => $connection->oauth_client_id === null ? 'registered' : $connection->oauth_client_source,
            'oauth_client_id' => $token->clientId,
            'oauth_client_secret' => $token->clientSecret,
        ]);
        $this->markConnected($connection);

        return $connection;
    }

    /**
     * Connects a server that takes a token made by hand, or one that needs no login.
     * Nothing is saved until the server has answered.
     *
     * @throws LoginFailed|LoginRequired|ServerRefused|ServerUnreachable
     */
    public function connectWithToken(BrainConnection $connection, #[\SensitiveParameter] ?string $token): void
    {
        $token = $connection->auth === ConnectionAuth::None ? null : $this->cleanToken((string) $token);

        $this->gateway->hello($connection->url, $token);

        $connection->fill(['access_token' => $token, 'refresh_token' => null, 'token_expires_at' => null]);
        $this->markConnected($connection);
    }

    /**
     * A token that can be used now, refreshed if need be; null for a server without a login.
     * When the login server cannot be reached the stored tokens stay as they are.
     *
     * @throws LoginRequired|ServerUnreachable
     */
    public function validToken(BrainConnection $connection): ?string
    {
        if ($connection->auth === ConnectionAuth::None) {
            return null;
        }

        if (blank($connection->access_token)) {
            throw new LoginRequired;
        }

        $expiry = $connection->token_expires_at;

        if ($expiry === null || $expiry->gt(now()->addSeconds(self::REFRESH_SECONDS_AHEAD))) {
            return $connection->access_token;
        }

        if (blank($connection->refresh_token)) {
            throw new LoginRequired;
        }

        $discovery = new GuardedAuthServerDiscovery;

        try {
            $token = $discovery->attempt(
                fn () => $this->client($connection, $discovery)->refreshCredentials($connection->refresh_token),
            );
        } catch (OAuthException) {
            throw new LoginRequired;
        }

        $connection->update([
            'access_token' => $token->accessToken,
            // A server that sends no new one lets the old one be used again.
            'refresh_token' => $token->refreshToken ?? $connection->refresh_token,
            'token_expires_at' => $this->expiry($token),
        ]);

        return $token->accessToken;
    }

    /** Tells the server that the token is no longer used. Never throws: a failure is only logged. */
    public function revoke(BrainConnection $connection): void
    {
        try {
            $endpoint = $connection->auth_server['revocation_endpoint'] ?? null;

            if (blank($endpoint) || blank($connection->access_token)) {
                return;
            }

            $discovery = new GuardedAuthServerDiscovery;
            $discovery->requireFetchable($endpoint, $connection->url);

            $response = $discovery->guardedRequest()->asForm()->post($endpoint, array_filter([
                'token' => $connection->access_token,
                'token_type_hint' => 'access_token',
                'client_id' => $connection->oauth_client_id,
                'client_secret' => $connection->oauth_client_secret,
            ], filled(...)));

            $problem = $response->successful() ? null : "status {$response->status()}";
        } catch (Throwable $e) {
            // Its message may repeat what was sent or answered.
            $problem = $e::class;
        }

        if ($problem !== null) {
            Log::warning('Brain tools: the token of a connection could not be revoked.', [
                'connection_id' => $connection->id,
                'problem' => $problem,
            ]);
        }
    }

    /**
     * @template T
     *
     * @param  callable(BrainOAuthClient): T  $step
     * @return T
     *
     * @throws LoginFailed
     */
    private function login(BrainConnection $connection, callable $step, ?string $redirectUri = null): mixed
    {
        $discovery = new GuardedAuthServerDiscovery;

        try {
            return $discovery->attempt(fn () => $step($this->client($connection, $discovery, $redirectUri)));
        } catch (ServerUnreachable) {
            throw new LoginFailed('server_unreachable');
        } catch (OAuthException) {
            throw new LoginFailed('server_refused');
        }
    }

    private function client(BrainConnection $connection, GuardedAuthServerDiscovery $discovery, ?string $redirectUri = null): BrainOAuthClient
    {
        return new BrainOAuthClient(
            new OAuthConfig(
                clientId: $connection->oauth_client_id,
                clientSecret: $connection->oauth_client_secret,
                // Always a string: for null the package asks for a scope of its own.
                scope: implode(' ', $connection->scopes ?? []),
                redirectUri: $redirectUri,
            ),
            $connection->url,
            $connection->auth_server['resource_metadata_url'] ?? null,
            $discovery,
            'NetSendo ('.parse_url((string) config('app.url'), PHP_URL_HOST).')',
            $connection->auth_server['grant_types_supported'] ?? [],
        );
    }

    /** @throws LoginFailed */
    private function cleanToken(#[\SensitiveParameter] string $token): string
    {
        $token = (string) preg_replace('/^bearer(?:\s+|$)/i', '', trim($token));

        // Printable ASCII only: nothing else belongs in a token, however it got there.
        if (strlen($token) > self::MAX_TOKEN_CHARS || ! preg_match('/^[\x21-\x7E]+$/D', $token)) {
            throw new LoginFailed('bad_token');
        }

        return $token;
    }

    private function expiry(TokenSet $token): ?Carbon
    {
        return $token->expiresAt === null || $token->expiresAt > self::MAX_TIMESTAMP
            ? null
            : Carbon::createFromTimestamp(max($token->expiresAt, now()->timestamp), config('app.timezone'));
    }

    private function markConnected(BrainConnection $connection): void
    {
        $connection->fill([
            'status' => ConnectionStatus::Connected,
            'consecutive_failures' => 0,
            'last_error' => null,
        ])->save();
    }
}
