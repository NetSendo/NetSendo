<?php

namespace App\Services\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\User;
use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Enums\ConnectionAuth;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\Tools\Exceptions\LoginFailed;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\OAuthConfig;
use Laravel\Mcp\Client\OAuth\TokenSet;
use Throwable;

/** Signs NetSendo in to a tool server and keeps the token of a connection valid. */
final class ConnectionAuthorizer
{
    /**
     * Session key: the connection whose login is under way and the scopes it asks for. The
     * package keeps state and PKCE itself.
     */
    private const PENDING = 'brain_tools.oauth_pending';

    private const MAX_TOKEN_CHARS = 4096;

    /** The states in which a login through the browser may be under way. */
    private const AWAITING_LOGIN = [ConnectionStatus::Pending, ConnectionStatus::NeedsReauth];

    /** A token that runs out sooner is refreshed before use. */
    private const REFRESH_SECONDS_AHEAD = 60;

    /** A refresh takes at most five requests of 5 seconds each. */
    private const REFRESH_LOCK_SECONDS = 30;

    private const REFRESH_WAIT_SECONDS = 5;

    /** The last moment a TIMESTAMP column can hold. */
    private const MAX_TIMESTAMP = 2147483647;

    public function __construct(private readonly McpGateway $gateway)
    {
    }

    /**
     * The address of the server's login page. Changes to $connection that are not saved yet are
     * stored once that address is known, so a login that cannot start leaves the row as it was.
     * Only a connection that still waits for a login gets one.
     *
     * @param  ?list<string>  $scopes  what to ask for, when that is less than the connection's scopes
     *
     * @throws LoginFailed
     */
    public function start(BrainConnection $connection, string $redirectUri, ?array $scopes = null): string
    {
        $scopes ??= $connection->scopes ?? [];
        $address = $this->login(
            $connection,
            fn (BrainOAuthClient $client) => $client->redirect()->getTargetUrl(),
            $redirectUri,
            $scopes,
        );

        try {
            $this->store($connection, onlyWhile: self::AWAITING_LOGIN);
        } catch (LoginFailed $e) {
            // The package has just noted the login that is not going to happen.
            session()->forget(self::PENDING);
            BrainOAuthClient::forgetLogins();

            throw $e;
        }

        session()->put(self::PENDING, ['id' => $connection->id, 'scopes' => $scopes]);

        return $address;
    }

    /**
     * Completes the login from the current request, the return from the login page.
     *
     * @throws LoginFailed
     */
    public function finish(User $owner): BrainConnection
    {
        try {
            return $this->finishPending($owner, session()->pull(self::PENDING));
        } finally {
            BrainOAuthClient::forgetLogins();
        }
    }

    /**
     * @param  ?array{id: int, scopes: list<string>}  $pending
     *
     * @throws LoginFailed
     */
    private function finishPending(User $owner, ?array $pending): BrainConnection
    {
        $connection = $pending === null ? null : BrainConnection::forOwner($owner->id)
            ->whereIn('status', self::AWAITING_LOGIN)
            ->find($pending['id']);

        if ($connection === null) {
            throw new LoginFailed('no_pending_login');
        }

        $token = $this->login($connection, fn (BrainOAuthClient $client) => $client->exchangeCallback());

        // A server that names no scopes granted what was asked for (RFC 6749, section 5.1). That is
        // noted when it was less than the owner ticked.
        $askedForLess = array_diff($connection->scopes ?? [], $pending['scopes']) !== [];

        $this->storeConnected($connection, [
            'access_token' => $token->accessToken,
            'refresh_token' => $token->refreshToken,
            'token_expires_at' => $this->expiry($token),
            // What the owner ticked stays in scopes: it is all that a later login may ask for.
            'granted_scopes' => GuardedAuthServerDiscovery::scopes($token->scope) ?: ($askedForLess ? $pending['scopes'] : null),
            'oauth_client_source' => $this->hasManualClient($connection) ? 'manual' : 'registered',
            'oauth_client_id' => $token->clientId,
            'oauth_client_secret' => $token->clientSecret,
        ]);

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

        $this->storeConnected($connection, [
            'access_token' => $token,
            'refresh_token' => null,
            'token_expires_at' => null,
            'granted_scopes' => null,
        ]);
    }

    /**
     * Ends a connection: drops the tokens and the client data and switches every tool off, then
     * tells the server. Works when the server cannot be told.
     */
    public function disconnect(BrainConnection $connection): void
    {
        $ended = DB::transaction(function () use ($connection): ?BrainConnection {
            $row = BrainConnection::whereKey($connection->id)->lockForUpdate()->first();

            if ($row === null) {
                return null;
            }

            // With the tokens stored now: a refresh may have replaced those of $connection.
            $ended = clone $row;

            $row->fill([
                'status' => ConnectionStatus::Disconnected,
                'access_token' => null,
                'refresh_token' => null,
                'oauth_client_secret' => null,
                'oauth_client_id' => null,
                'token_expires_at' => null,
            ])->save();
            $row->tools()->update(['level' => ToolLevel::Off]);

            return $ended;
        });

        // Last, because it asks another server. No new tokens can be stored any more.
        if ($ended !== null) {
            $this->revoke($ended);
        }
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

        return $this->currentToken($connection) ?? $this->refreshedToken($connection);
    }

    /**
     * The stored token, or null when it runs out within a minute.
     *
     * @throws LoginRequired
     */
    private function currentToken(BrainConnection $connection): ?string
    {
        if (blank($connection->access_token)) {
            throw new LoginRequired;
        }

        $expiry = $connection->token_expires_at;

        return $expiry === null || $expiry->gt(now()->addSeconds(self::REFRESH_SECONDS_AHEAD))
            ? $connection->access_token
            : null;
    }

    /**
     * One process refreshes at a time: many servers accept a refresh token only once.
     *
     * @throws LoginRequired|ServerUnreachable
     */
    private function refreshedToken(BrainConnection $connection): string
    {
        try {
            return Cache::lock("brain-connection-refresh:{$connection->id}", self::REFRESH_LOCK_SECONDS)
                ->block(self::REFRESH_WAIT_SECONDS, function () use ($connection): string {
                    // Another process may have refreshed while this one waited.
                    $connection->refresh();

                    return $this->currentToken($connection) ?? $this->refreshToken($connection);
                });
        } catch (LockTimeoutException) {
            throw new ServerUnreachable('Another refresh of the token is still waiting for the login server.');
        } catch (ModelNotFoundException) {
            throw new LoginRequired;
        }
    }

    /** @throws LoginRequired|ServerUnreachable */
    private function refreshToken(BrainConnection $connection): string
    {
        $refreshToken = $connection->refresh_token;

        if (blank($refreshToken) || ! $this->isInUse($connection)) {
            throw new LoginRequired;
        }

        $discovery = new GuardedAuthServerDiscovery;

        try {
            $token = $discovery->attempt(
                fn () => $this->client($connection, $discovery)->refreshCredentials($refreshToken),
            );
        } catch (OAuthException) {
            throw new LoginRequired;
        }

        if (! $this->storeRefreshed($connection, $refreshToken, $token)) {
            throw new LoginRequired;
        }

        $connection->refresh();

        return $token->accessToken;
    }

    /**
     * Saves refreshed tokens unless the connection was disconnected or signed in anew while
     * the server was answering; those do not wait for the refresh.
     */
    private function storeRefreshed(BrainConnection $connection, #[\SensitiveParameter] string $usedRefreshToken, TokenSet $token): bool
    {
        return DB::transaction(function () use ($connection, $usedRefreshToken, $token): bool {
            $stored = BrainConnection::whereKey($connection->id)->lockForUpdate()->first();

            if ($stored === null || $stored->refresh_token !== $usedRefreshToken || ! $this->isInUse($stored)) {
                return false;
            }

            return $stored->update([
                'access_token' => $token->accessToken,
                // A server that sends no new one lets the old one be used again.
                'refresh_token' => $token->refreshToken ?? $usedRefreshToken,
                'token_expires_at' => $this->expiry($token),
                'granted_scopes' => GuardedAuthServerDiscovery::scopes($token->scope) ?: $stored->granted_scopes,
            ]);
        });
    }

    private function isInUse(BrainConnection $connection): bool
    {
        return in_array($connection->status, [ConnectionStatus::Connected, ConnectionStatus::Error], true);
    }

    /** Tells the server that the tokens are no longer used. Never throws: a failure is only logged. */
    public function revoke(BrainConnection $connection): void
    {
        // The refresh token first: with it the server could be asked for new access tokens.
        $this->revokeToken($connection, 'refresh_token');
        $this->revokeToken($connection, 'access_token');
    }

    /** @param  'refresh_token'|'access_token'  $kind */
    private function revokeToken(BrainConnection $connection, string $kind): void
    {
        try {
            $endpoint = $connection->auth_server['revocation_endpoint'] ?? null;

            $token = $connection->getAttribute($kind);

            if (blank($endpoint) || blank($token)) {
                return;
            }

            $discovery = new GuardedAuthServerDiscovery;
            $discovery->requireFetchable($endpoint, $connection->url);

            $response = $discovery->guardedRequest()->asForm()->post($endpoint, array_filter([
                'token' => $token,
                'token_type_hint' => $kind,
                'client_id' => $connection->oauth_client_id,
                'client_secret' => $connection->oauth_client_secret,
            ], filled(...)));

            $problem = $response->successful() ? null : "status {$response->status()}";
        } catch (Throwable $e) {
            // Its message may repeat what was sent or answered.
            $problem = $e::class;
        }

        if ($problem !== null) {
            Log::warning('Brain tools: a token of a connection could not be revoked.', [
                'connection_id' => $connection->id,
                'kind' => $kind,
                'problem' => $problem,
            ]);
        }
    }

    /**
     * @template T
     *
     * @param  callable(BrainOAuthClient): T  $step
     * @param  list<string>  $scopes  what a new login asks for; nothing else sends them
     * @return T
     *
     * @throws LoginFailed
     */
    private function login(BrainConnection $connection, callable $step, ?string $redirectUri = null, array $scopes = []): mixed
    {
        $discovery = new GuardedAuthServerDiscovery;

        try {
            return $discovery->attempt(fn () => $step($this->client($connection, $discovery, $redirectUri, $scopes)));
        } catch (ServerUnreachable) {
            throw new LoginFailed('server_unreachable');
        } catch (OAuthException) {
            throw new LoginFailed('server_refused');
        }
    }

    /** @param  list<string>  $scopes */
    private function client(
        BrainConnection $connection,
        GuardedAuthServerDiscovery $discovery,
        ?string $redirectUri = null,
        array $scopes = [],
    ): BrainOAuthClient {
        // A new login takes a new client unless the owner gave one: servers forget those they
        // registered, and the address to return to may have changed.
        $newLogin = $redirectUri !== null;
        $useStored = ! $newLogin || $this->hasManualClient($connection);

        return new BrainOAuthClient(
            new OAuthConfig(
                clientId: $useStored ? $connection->oauth_client_id : null,
                clientSecret: $useStored ? $connection->oauth_client_secret : null,
                // Always a string: for null the package asks for a scope of its own.
                scope: implode(' ', $scopes),
                redirectUri: $redirectUri,
            ),
            $connection->url,
            $connection->auth_server['resource_metadata_url'] ?? null,
            $discovery,
            'NetSendo ('.parse_url((string) config('app.url'), PHP_URL_HOST).')',
            $connection->auth_server['grant_types_supported'] ?? [],
        );
    }

    private function hasManualClient(BrainConnection $connection): bool
    {
        return $connection->oauth_client_source === 'manual' && $connection->oauth_client_id !== null;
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

    /**
     * @param  array<string, mixed>  $login  what the sign-in gave
     *
     * @throws LoginFailed
     */
    private function storeConnected(BrainConnection $connection, #[\SensitiveParameter] array $login): void
    {
        $this->store($connection, $login + [
            'status' => ConnectionStatus::Connected,
            'consecutive_failures' => 0,
            'last_error' => null,
        ]);
    }

    /**
     * Saves $attributes, and what else was changed on $connection, to the row as it is now: the
     * owner may have disconnected it while the server was answering.
     *
     * @param  array<string, mixed>  $attributes
     * @param  ?list<ConnectionStatus>  $onlyWhile  the states of the row that allow it; null for
     *     any but disconnected
     *
     * @throws LoginFailed when the connection is gone, disconnected or in another state
     */
    private function store(BrainConnection $connection, #[\SensitiveParameter] array $attributes = [], ?array $onlyWhile = null): void
    {
        $attributes += $connection->only(array_keys($connection->getDirty()));

        $row = DB::transaction(function () use ($connection, $attributes, $onlyWhile): BrainConnection {
            $row = BrainConnection::whereKey($connection->id)->lockForUpdate()->first();

            if ($row === null
                || $row->status === ConnectionStatus::Disconnected
                || ($onlyWhile !== null && ! in_array($row->status, $onlyWhile, true))) {
                throw new LoginFailed('no_pending_login');
            }

            // Compared with the stored row, so the status is written whatever it has become.
            $row->fill($attributes)->save();

            return $row;
        });

        $connection->setRawAttributes($row->getAttributes(), true);
    }
}
