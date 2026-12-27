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

    /** A request to an address that has passed requireFetchable(), sent to what was checked. */
    public function guardedRequest(): PendingRequest
    {
        return $this->pin($this->oAuthRequest());
    }

    /**
     * The metadata of an authorization server as it sent them, for the fields the package
     * does not keep.
     *
     * @return array<string, mixed>
     */
    public function serverDocument(string $issuer, string $resourceUrl): array
    {
        foreach ($this->metadataUrls($issuer) as $url) {
            $this->requireFetchable($url, $resourceUrl);

            $response = $this->guardedRequest()->get($url);
            $document = $response->successful() ? $response->json() : null;

            if (is_array($document)) {
                return ($document['issuer'] ?? null) === $issuer ? $document : [];
            }
        }

        return [];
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

    /** Whether the login side answered one of the requests for its metadata that way. */
    public function sawOutage(): bool
    {
        return $this->sawOutage;
    }

    protected function oAuthRequest(): PendingRequest
    {
        return self::limitSize(parent::oAuthRequest())
            ->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
                $this->sawOutage = $this->sawOutage || self::isOutage($response->getStatusCode());

                return $response;
            });
    }

    protected function fetchResourceMetadata(string $metadataUrl, bool $explicit = false): array
    {
        $metadata = parent::fetchResourceMetadata($metadataUrl, $explicit);

        return ['scopes_supported' => self::scopes($metadata['scopes_supported'] ?? null)] + $metadata;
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
