<?php

namespace App\Services\Brain\Tools;

use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use ErrorException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\AuthServerDiscovery;
use Laravel\Mcp\Client\OAuth\AuthServerMetadata;
use Laravel\Mcp\Client\OAuth\DiscoveryResult;
use Psr\Http\Message\ResponseInterface;
use TypeError;

/**
 * The package's discovery, with the login side of a tool server held to the same rules as
 * the server itself: no internal addresses unless the instance allows them
 * (netsendo.brain_tools.allow_private_hosts), and no response over 1 MiB.
 *
 * An instance looks each host up once and pins its requests to the answer, so it serves
 * one operation; take a new one for the next.
 */
class GuardedAuthServerDiscovery extends AuthServerDiscovery
{
    private const MAX_RESPONSE_BYTES = 1024 * 1024;

    /** RFC 6749: what a scope may consist of. */
    private const SCOPE = '/^[\x21\x23-\x5B\x5D-\x7E]+$/D';

    private bool $sawOutage = false;

    private bool $loginServerNamed = false;

    private ?ResponseInterface $lastResponse = null;

    /** @var array<string, mixed> */
    private array $serverDocument = [];

    private ?string $namedDocument = null;

    private bool $describesAnotherAddress = false;

    /** Set while the document at the standard place is read in place of a named one. */
    private bool $mustNameResource = false;

    /**
     * Runs an exchange with the login side and sorts its failures in two. The original
     * exceptions are not attached: their messages may hold what was sent or answered.
     *
     * @template T
     *
     * @param  callable(): T  $exchange
     * @return T
     *
     * @throws ServerUnreachable when no complete answer came
     * @throws OAuthException when the answer is a refusal, or of no use
     */
    public function attempt(callable $exchange): mixed
    {
        try {
            return $exchange();
        } catch (OAuthException|HttpClientException|TransferException $e) {
            // The package wraps some failed connections in its own exception.
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof HttpClientException || $cause instanceof TransferException) {
                    throw new ServerUnreachable('The login server could not be reached.');
                }
            }
        } catch (ErrorException|TypeError|InvalidArgumentException) {
            // The package casts the fields of an answer without looking at their type, and
            // builds addresses from them.
        }

        throw new OAuthException('The login server refused, or its answer was not usable.');
    }

    /**
     * Some servers name, in their refusal, the document of their whole site, and keep the one
     * of the tool server at the standard place for its address. That one is then read instead,
     * and counts only when it names this address itself: nothing of the other one is followed.
     */
    public function discover(string $resourceUrl, ?string $resourceMetadataUrl = null): DiscoveryResult
    {
        $this->namedDocument = $resourceMetadataUrl;
        $this->describesAnotherAddress = false;

        try {
            return parent::discover($resourceUrl, $resourceMetadataUrl);
        } catch (OAuthException $e) {
            $elsewhere = $this->describesAnotherAddress
                && $resourceMetadataUrl !== null
                && $resourceMetadataUrl !== $this->wellKnown($resourceUrl, 'oauth-protected-resource');

            if (! $elsewhere) {
                throw $e;
            }
        }

        $this->namedDocument = null;
        $this->mustNameResource = true;

        try {
            return parent::discover($resourceUrl);
        } finally {
            $this->mustNameResource = false;
        }
    }

    /**
     * The address the tool server named for its document, when discover() used it; null when
     * the document came from the standard place. Later steps must read the same one.
     */
    public function namedDocument(): ?string
    {
        return $this->namedDocument;
    }

    /** A request to an address that has passed requireFetchable(), sent to what was checked. */
    public function guardedRequest(): PendingRequest
    {
        return $this->pin($this->oAuthRequest());
    }

    /**
     * The metadata of the authorization server that discover() found, as the server sent
     * them, for the fields the package does not keep.
     *
     * @return array<string, mixed>
     */
    public function serverDocument(): array
    {
        return $this->serverDocument;
    }

    /** Whether the resource metadata named the login server; without that its address is a guess. */
    public function loginServerNamed(): bool
    {
        return $this->loginServerNamed;
    }

    /** @throws ServerUnreachable when the tool server cannot confirm the address right now */
    public function requireAdvertised(string $resourceUrl, string $resourceMetadataUrl, array $headers = []): void
    {
        try {
            parent::requireAdvertised($resourceUrl, $resourceMetadataUrl, $headers);
        } catch (OAuthException $e) {
            throw $this->sawOutage ? self::outage() : $e;
        }
    }

    /**
     * The usable scopes among what a server sent, as a list or in one string.
     *
     * @return list<string>
     */
    public static function scopes(mixed $value): array
    {
        $scopes = is_string($value) ? explode(' ', $value) : (is_array($value) ? $value : []);

        return array_values(array_unique(array_filter(
            $scopes,
            fn (mixed $scope) => is_string($scope) && preg_match(self::SCOPE, $scope),
        )));
    }

    /**
     * Completes the package's own limit, which counts what arrives: a compressed answer is
     * neither asked for nor unpacked, and one that came whole is measured again.
     */
    public static function limitSize(PendingRequest $request): PendingRequest
    {
        return $request
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions(['decode_content' => false])
            ->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
                if ((int) $response->getBody()->getSize() > self::MAX_RESPONSE_BYTES) {
                    throw new ConnectionException('The response of the login server was too large.');
                }

                return $response;
            });
    }

    /** Whether an answer with this status says "not now" rather than "no". */
    public static function isOutage(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }

    public static function outage(): ServerUnreachable
    {
        return new ServerUnreachable('The login server cannot be used right now.');
    }

    /** Whether the login side answered one of the requests of this instance that way. */
    public function sawOutage(): bool
    {
        return $this->sawOutage;
    }

    protected function oAuthRequest(): PendingRequest
    {
        return self::limitSize(parent::oAuthRequest())
            ->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
                $this->lastResponse = $response;
                $this->sawOutage = $this->sawOutage || self::isOutage($response->getStatusCode());

                return $response;
            });
    }

    protected function fetchResourceMetadata(string $metadataUrl, bool $explicit = false): array
    {
        $metadata = parent::fetchResourceMetadata($metadataUrl, $explicit);

        return ['scopes_supported' => self::scopes($metadata['scopes_supported'] ?? null)] + $metadata;
    }

    protected function requireResourceMatches(array $resourceMetadata, string $resourceUrl): void
    {
        if ($this->mustNameResource && ($resourceMetadata['resource'] ?? null) !== $resourceUrl) {
            throw new OAuthException('The document at the standard place does not describe this address.');
        }

        try {
            parent::requireResourceMatches($resourceMetadata, $resourceUrl);
        } catch (OAuthException $e) {
            $this->describesAnotherAddress = true;

            throw $e;
        }
    }

    protected function issuerFrom(array $resourceMetadata): ?string
    {
        $issuer = parent::issuerFrom($resourceMetadata);
        $this->loginServerNamed = $issuer !== null;

        return $issuer;
    }

    protected function fetchMetadata(string $issuer): AuthServerMetadata
    {
        $metadata = parent::fetchMetadata($issuer);

        // The package stops at the document it uses. Reading it again could fail, or give another one.
        $this->serverDocument = (array) json_decode((string) $this->lastResponse?->getBody(), true);

        return $metadata;
    }

    /**
     * Every address of the login side passes here, the login page's too. The package looks
     * up and pins a host as it is written, but curl turns other letters into punycode and
     * odd numbers into addresses first, and would then connect to what nobody checked.
     */
    protected function requireNotInternal(string $url, string $resourceUrl, bool $resolve = true): void
    {
        $host = $this->normalizedHost($this->parse($url)['host']);

        if (! $this->isIpAddress($host) && ! ServerAddressGuard::isHostName($host)) {
            throw new OAuthException('The host of a login address is not a plain host name.');
        }

        parent::requireNotInternal($url, $resourceUrl, $resolve);
    }

    /** The package lets a private tool server send NetSendo to any private address. */
    protected function isPrivateHost(string $host): bool
    {
        return $this->privateHostsAllowed() && parent::isPrivateHost($host);
    }

    /** With a proxy the package leaves the address check to it. */
    protected function usesProxy(): bool
    {
        return $this->privateHostsAllowed() && parent::usesProxy();
    }

    /** A host that does not resolve may do so in a minute: that is a failed connection, not a refusal. */
    protected function resolve(string $host): array
    {
        return parent::resolve($host) ?: throw new ConnectionException('The host of the login server could not be resolved.');
    }

    private function privateHostsAllowed(): bool
    {
        return (bool) config('netsendo.brain_tools.allow_private_hosts');
    }
}
