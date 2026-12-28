<?php

namespace App\Services\Brain\Tools;

use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Connector\ClientMetadataFetcher;
use App\Services\Net\HostResolver;

/**
 * Decides whether a request may go to the address of a tool server.
 *
 * The owner types the address, so it must not be usable to reach the server's own
 * network: https only, and the host may point to public addresses only. An instance can
 * opt out for tool servers in its own network (netsendo.brain_tools.allow_private_hosts).
 */
final class ServerAddressGuard
{
    /** A host name in plain ASCII, without a trailing dot, that curl and the resolver read alike. */
    private const HOST_NAME = '/^(?=.{1,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/D';

    /** curl reads a name that ends in a number as an IPv4 address: 2130706433, 127.1, 0x7f.1. */
    private const ENDS_IN_A_NUMBER = '/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/D';

    public function __construct(private readonly HostResolver $resolver)
    {
    }

    /**
     * @return list<string> the addresses to pin the request to; [] for an allowed private host
     *
     * @throws ServerRefused
     */
    public function check(string $url): array
    {
        [$scheme, $host] = $this->parse($url);

        $privateAllowed = (bool) config('netsendo.brain_tools.allow_private_hosts');

        if ($scheme !== 'https' && ! ($scheme === 'http' && $privateAllowed)) {
            throw new ServerRefused('not_https');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolver->addresses($host);

        if ($addresses === []) {
            throw new ServerRefused('unresolvable');
        }

        $public = array_values(array_filter($addresses, $this->isPublic(...)));

        if ($public !== $addresses && ! $privateAllowed) {
            throw new ServerRefused('private_address');
        }

        // Without encryption only to a host that is private as a whole.
        if ($scheme === 'http' && $public !== []) {
            throw new ServerRefused('not_https');
        }

        return $public === $addresses ? $addresses : [];
    }

    /** @return array{string, string} the scheme and the host (an IPv6 address without brackets), in lower case */
    private function parse(string $url): array
    {
        $parts = preg_match('/[\x00-\x20\x7f]/', $url) ? false : parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || ($parts['port'] ?? null) === 0) {
            throw new ServerRefused('invalid_url');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ServerRefused('credentials');
        }

        if (isset($parts['fragment'])) {
            throw new ServerRefused('fragment');
        }

        $host = strtolower($parts['host']);

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
            $valid = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        } else {
            $valid = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                || self::isHostName($host);
        }

        if (! $valid) {
            throw new ServerRefused('invalid_url');
        }

        return [strtolower($parts['scheme']), $host];
    }

    /** Whether this lower-case text is a host name that curl looks up exactly as it is written. */
    public static function isHostName(string $host): bool
    {
        return preg_match(self::HOST_NAME, $host) === 1 && ! preg_match(self::ENDS_IN_A_NUMBER, $host);
    }

    private function isPublic(string $address): bool
    {
        if (! ClientMetadataFetcher::isPublicAddress($address)
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $packed = (string) inet_pton($address);
        $first = $packed === '' ? 0xFF : ord($packed[0]);

        // PHP's flags let multicast through, and IPv6 forms that carry an IPv4 address
        // (64:ff9b::/96). Public IPv6 addresses are all in 2000::/3.
        return str_contains($address, ':') ? ($first & 0xE0) === 0x20 : $first < 224;
    }
}
