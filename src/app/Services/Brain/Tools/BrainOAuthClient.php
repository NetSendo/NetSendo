<?php

namespace App\Services\Brain\Tools;

use App\Services\Brain\Tools\Exceptions\LoginFailed;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\AuthServerMetadata;
use Laravel\Mcp\Client\OAuth\ClientRegistration;
use Laravel\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod;
use Laravel\Mcp\Client\OAuth\OAuthClient;
use Laravel\Mcp\Client\OAuth\OAuthConfig;
use Laravel\Mcp\Client\OAuth\TokenSet;
use Psr\Http\Message\ResponseInterface;

/**
 * The package's OAuth client, registering under the name of this instance and only for what
 * the server offers. It asks for the scopes in the config and never for one the server
 * names in a challenge: the owner chooses.
 */
class BrainOAuthClient extends OAuthClient
{
    /** The columns are TEXT and hold the value encrypted, which nearly doubles it. */
    private const MAX_SECRET_CHARS = 16384;

    private const MAX_CLIENT_ID_CHARS = 255;

    private ?int $lastStatus = null;

    /** @param  list<string>  $grantTypes  what the authorization server announces; none when it says nothing */
    public function __construct(
        OAuthConfig $config,
        string $resourceUrl,
        ?string $resourceMetadataUrl,
        GuardedAuthServerDiscovery $discovery,
        private readonly string $clientName,
        private readonly array $grantTypes = [],
    ) {
        parent::__construct($config, $resourceUrl, $resourceMetadataUrl, discovery: $discovery);
    }

    protected function oAuthRequest(): PendingRequest
    {
        return GuardedAuthServerDiscovery::limitSize(parent::oAuthRequest())
            ->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
                $this->lastStatus = $response->getStatusCode();

                return $response;
            });
    }

    /** @throws ServerUnreachable when the login server cannot be used right now, which is no reason for a new login */
    public function refreshCredentials(
        #[\SensitiveParameter] string $refreshToken,
        ?string $clientId = null,
        #[\SensitiveParameter] ?string $clientSecret = null,
    ): TokenSet {
        try {
            $this->discover(); // kept by the package for the refresh itself
        } catch (OAuthException $e) {
            throw $this->discovery->sawOutage() ? $this->outage() : $e;
        }

        return parent::refreshCredentials($refreshToken, $clientId, $clientSecret);
    }

    /** The package's own registration has a fixed name and grant types, and always wants a secret. */
    protected function register(AuthServerMetadata $metadata, string $redirectUri): ClientRegistration
    {
        if ($metadata->registrationEndpoint === null) {
            throw new LoginFailed('manual_registration_required');
        }

        $refresh = $this->grantTypes === [] || in_array('refresh_token', $this->grantTypes, true);
        $scope = $this->resolveScope();

        $response = $this->discovery->pin($this->oAuthRequest())->asJson()->post($metadata->registrationEndpoint, [
            'client_name' => $this->clientName,
            'redirect_uris' => [$redirectUri],
            'grant_types' => $refresh ? ['authorization_code', 'refresh_token'] : ['authorization_code'],
            'response_types' => ['code'],
            'application_type' => $this->applicationType($redirectUri),
            'token_endpoint_auth_method' => $this->registeredAuthMethod($metadata)->value,
            ...(filled($scope) ? ['scope' => $scope] : []),
        ]);

        $id = $response->successful() ? $response->json('client_id') : null;
        $secret = $response->successful() ? $response->json('client_secret') : null;

        if (! is_string($id) || $id === '' || mb_strlen($id) > self::MAX_CLIENT_ID_CHARS
            || ($secret !== null && (! is_string($secret) || strlen($secret) > self::MAX_SECRET_CHARS))) {
            throw new OAuthException('The registration did not give a usable client.');
        }

        return new ClientRegistration($id, $secret);
    }

    protected function requestToken(
        string $tokenEndpoint,
        #[\SensitiveParameter] array $params,
        ?string $clientId,
        #[\SensitiveParameter] ?string $clientSecret,
        TokenEndpointAuthMethod $authMethod,
    ): TokenSet {
        // On a refresh the package sends an empty scope along.
        if (($params['scope'] ?? null) === '') {
            unset($params['scope']);
        }

        $this->lastStatus = null;

        try {
            $token = parent::requestToken($tokenEndpoint, $params, $clientId, $clientSecret, $authMethod);
        } catch (OAuthException $e) {
            // The package tells the status only in the text of its exception.
            throw GuardedAuthServerDiscovery::isOutage((int) $this->lastStatus) ? $this->outage() : $e;
        }

        // The access token goes into a header, and both have to fit in their columns.
        if (! preg_match('/^[\x21-\x7E]+$/D', $token->accessToken)
            || max(strlen($token->accessToken), strlen((string) $token->refreshToken)) > self::MAX_SECRET_CHARS) {
            throw new OAuthException('The token cannot be used.');
        }

        return $token;
    }

    private function outage(): ServerUnreachable
    {
        return new ServerUnreachable('The login server cannot be used right now.');
    }

    private function registeredAuthMethod(AuthServerMetadata $metadata): TokenEndpointAuthMethod
    {
        $supported = $metadata->tokenEndpointAuthMethodsSupported;

        return match (true) {
            $supported === [], in_array('client_secret_post', $supported, true) => TokenEndpointAuthMethod::ClientSecretPost,
            in_array('client_secret_basic', $supported, true) => TokenEndpointAuthMethod::ClientSecretBasic,
            default => TokenEndpointAuthMethod::None,
        };
    }
}
