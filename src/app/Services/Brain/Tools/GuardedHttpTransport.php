<?php

namespace App\Services\Brain\Tools;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\Transport\HttpTransport;

/**
 * The package's HTTP transport with the address checked before every request, its own
 * handshake requests included, and the request sent to the address that was checked,
 * whatever DNS says a moment later. Redirects are not followed (the package's default).
 */
class GuardedHttpTransport extends HttpTransport
{
    private ?CurlHandler $curl = null;

    /** @param  array<string, string>  $headers */
    protected function request(array $headers = []): PendingRequest
    {
        $addresses = app(ServerAddressGuard::class)->check($this->url);

        // The package asks for a streamed answer, and Guzzle gives such a request to PHP
        // streams, which know no pinning and refuse curl options. curl has to be named.
        return parent::request($headers)
            ->setHandler($this->curl ??= new CurlHandler)
            ->withOptions(self::pinOptions($this->url, $addresses));
    }

    /**
     * Guzzle options that make curl connect to the given addresses instead of asking DNS.
     *
     * @param  list<string>  $addresses
     * @return array<string, mixed>
     */
    public static function pinOptions(string $url, array $addresses): array
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        // An address in the URL itself is not looked up, so there is nothing to pin.
        if ($addresses === [] || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return [];
        }

        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'http' ? 80 : 443);

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $addresses)]]];
    }
}
