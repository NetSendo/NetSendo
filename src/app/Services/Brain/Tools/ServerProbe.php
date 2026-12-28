<?php

namespace App\Services\Brain\Tools;

use App\Services\Brain\Tools\Contracts\McpGateway;
use App\Services\Brain\Tools\Data\ProbeResult;
use App\Services\Brain\Tools\Enums\ConnectionAuth;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use Laravel\Mcp\Client\Exceptions\OAuthException;

/** Finds out how a tool server wants NetSendo to sign in, before anything is saved. */
final class ServerProbe
{
    /** The scope the laravel/mcp package asks for on its own; NetSendo never sends it. */
    private const NEVER_ASKED_FOR = 'mcp:use';

    public function __construct(
        private readonly ServerAddressGuard $guard,
        private readonly McpGateway $gateway,
    ) {
    }

    /** @throws ServerRefused|ServerUnreachable */
    public function probe(string $url): ProbeResult
    {
        $this->guard->check($url);

        try {
            $server = $this->gateway->hello($url, null);
        } catch (LoginRequired $challenge) {
            return $this->probeLogin($url, $challenge);
        }

        return new ProbeResult($url, ConnectionAuth::None->value, serverName: $server->title ?: $server->name);
    }

    /** @throws ServerUnreachable */
    private function probeLogin(string $url, LoginRequired $challenge): ProbeResult
    {
        $discovery = new GuardedAuthServerDiscovery;

        try {
            return $discovery->attempt(function () use ($discovery, $url, $challenge): ProbeResult {
                $discovered = $discovery->discover($url, $challenge->resourceMetadataUrl);
                $issuer = $discovered->server->issuer;
                $document = $discovery->serverDocument();
                $revocation = $document['revocation_endpoint'] ?? null;
                $grantTypes = $document['grant_types_supported'] ?? null;

                $announced = $discovered->scopesSupported ?: $discovery::scopes($document['scopes_supported'] ?? null);

                return new ProbeResult(
                    url: $url,
                    auth: ConnectionAuth::OAuth->value,
                    scopes: array_values(array_diff(
                        array_unique([...$announced, ...$discovery::scopes($challenge->scope)]),
                        [self::NEVER_ASKED_FOR],
                    )),
                    canRegister: $discovered->server->registrationEndpoint !== null,
                    resourceMetadataUrl: $challenge->resourceMetadataUrl,
                    authServer: [
                        'issuer' => $issuer,
                        'revocation_endpoint' => is_string($revocation) ? $revocation : null,
                        'grant_types_supported' => is_array($grantTypes) ? array_values(array_filter($grantTypes, is_string(...))) : [],
                        'resource_metadata_url' => $challenge->resourceMetadataUrl,
                    ],
                );
            });
        } catch (OAuthException) {
            // A server that only takes tokens may answer a guessed address with any error.
            if ($discovery->sawOutage() && ($challenge->resourceMetadataUrl !== null || $discovery->loginServerNamed())) {
                throw GuardedAuthServerDiscovery::outage();
            }

            return new ProbeResult($url, ConnectionAuth::Token->value);
        }
    }
}
