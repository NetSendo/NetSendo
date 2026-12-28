<?php

namespace App\Services\Brain\Tools;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Mcp\Client\Transport\HttpTransport;
use Laravel\Mcp\Exceptions\ClientException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * The package's HTTP transport with the address checked before every request, its own
 * handshake requests included, and the request sent to the address that was checked,
 * whatever DNS says a moment later. Redirects are not followed (the package's default).
 *
 * One transport serves one call of the gateway. All its requests share one time budget,
 * which starts when the transport is created, and all its responses one size budget.
 */
class GuardedHttpTransport extends HttpTransport
{
    /** For all responses together. Decoded JSON can take over fifty times its size in memory. */
    public const MAX_TOTAL_RESPONSE_BYTES = 2 * 1024 * 1024;

    private readonly float $deadline;

    private ?CurlHandler $curl = null;

    /** Bytes of the responses that have arrived in full. */
    private int $receivedBytes = 0;

    private bool $tooLarge = false;

    private ?int $lastStatus = null;

    public function __construct(string $url, private readonly int $budgetSeconds = 30)
    {
        parent::__construct($url);

        $this->deadline = $this->now() + $budgetSeconds;
    }

    /** @param  array<string, string>  $headers */
    public function send(string $message, array $headers = []): void
    {
        try {
            parent::send($message, $headers);
        } catch (Throwable $e) {
            // Guzzle and Laravel wrap the exception that stops a transfer in different ways.
            if ($this->tooLarge) {
                $this->failWith("The response from [{$this->url}] was too large.");
            }

            // An answer with an error status that breaks off; the package does not expect it.
            if ($e instanceof HttpClientException) {
                $this->failWith("The response from [{$this->url}] broke off.");
            }

            throw $e;
        }
    }

    /** @param  array<string, string>  $headers */
    protected function request(array $headers = []): PendingRequest
    {
        $this->remainingSeconds();
        $addresses = app(ServerAddressGuard::class)->check($this->url);
        $remaining = $this->remainingSeconds(); // the DNS lookup took its share

        // The package asks for a streamed answer, and Guzzle gives such a request to PHP
        // streams, which know no pinning and refuse curl options. curl has to be named.
        return parent::request($headers)
            ->setHandler($this->curl ??= new CurlHandler)
            ->timeout(min($this->timeoutSeconds, $remaining))
            // Not compressed: the size is counted as it is sent, not as it unpacks.
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions([
                'decode_content' => false,
                'on_headers' => fn (ResponseInterface $response) => $this->limitSize((int) $response->getHeaderLine('Content-Length')),
                'progress' => function (int $total, int $downloaded): void {
                    $this->limitSize($downloaded);
                },
            ])
            ->withOptions(self::pinOptions($this->url, $addresses))
            ->withResponseMiddleware(function (ResponseInterface $response): ResponseInterface {
                $size = (int) $response->getBody()->getSize();
                $this->limitSize($size);
                $this->receivedBytes += $size;
                $this->lastStatus = $response->getStatusCode();

                return $response;
            });
    }

    /** The HTTP status of the last answer that came whole; the package's exceptions do not carry it. */
    public function lastStatus(): ?int
    {
        return $this->lastStatus;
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

    /** Stops a response that does not fit in what is left of the size budget; send() turns this into the package's exception. */
    private function limitSize(int $bytes): void
    {
        if ($this->receivedBytes + $bytes > self::MAX_TOTAL_RESPONSE_BYTES) {
            $this->tooLarge = true;

            throw new RuntimeException('Response too large');
        }
    }

    /** @throws ClientException when the budget is used up */
    private function remainingSeconds(): float
    {
        $remaining = $this->deadline - $this->now();

        // curl counts in milliseconds and takes 0 for "no limit".
        if ($remaining < 0.001) {
            $this->failWith("The call to [{$this->url}] took longer than {$this->budgetSeconds} seconds.");
        }

        return $remaining;
    }

    private function now(): float
    {
        return now()->getPreciseTimestamp(3) / 1000;
    }
}
