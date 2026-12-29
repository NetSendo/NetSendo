<?php

namespace App\Services\AI;

use App\Models\AiIntegration;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

abstract class BaseProvider implements AiProviderInterface
{
    /** How much of the body of a failed stream is read: enough for the message in it */
    private const STREAM_ERROR_BYTES = 4096;

    protected AiIntegration $integration;

    public function setIntegration(AiIntegration $integration): self
    {
        $this->integration = $integration;
        return $this;
    }

    /**
     * Get the API key from integration.
     */
    protected function getApiKey(): ?string
    {
        return $this->integration->api_key;
    }

    /**
     * Get the base URL for API requests.
     */
    protected function getBaseUrl(): string
    {
        return $this->integration->getEffectiveBaseUrl();
    }

    /**
     * Get the default model or the specified one.
     */
    protected function getModel(?string $model): string
    {
        return $model ?? $this->integration->default_model ?? $this->getDefaultModel();
    }

    /**
     * Get the default model for this provider.
     */
    abstract protected function getDefaultModel(): string;

    /**
     * Make an HTTP request to the provider API.
     *
     * @param  int  $timeout  seconds
     */
    protected function makeRequest(string $method, string $endpoint, array $data = [], array $headers = [], int $timeout = 30): array
    {
        $url = rtrim($this->getBaseUrl(), '/') . '/' . ltrim($endpoint, '/');

        $defaultHeaders = $this->getDefaultHeaders();
        $allHeaders = array_merge($defaultHeaders, $headers);

        try {
            $response = Http::withHeaders($allHeaders)
                ->timeout($timeout)
                ->$method($url, $data);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'data' => $response->json(),
                ];
            }

            return [
                'success' => false,
                'error' => $this->errorText($response),
                'status' => $response->status(),
            ];
        } catch (\Exception $e) {
            Log::error("AI Provider Request Error: " . $e->getMessage(), [
                'provider' => $this->integration->provider,
                'endpoint' => $endpoint,
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * What a failed response says. A server may repeat the request in it, pictures included, and
     * this text goes to logs and exceptions: a body without a message of its own is cut short, and
     * what looks like base64 is left out.
     */
    protected function errorText(Response $response): string
    {
        return self::cleanErrorText($response->body(), 500);
    }

    private static function cleanErrorText(string $body, int $limit): string
    {
        $message = data_get(json_decode($body, true), 'error.message');
        $text = is_string($message) ? $message : mb_substr($body, 0, $limit);

        // JSON may escape the slashes
        return preg_replace('~[A-Za-z0-9+/=\\\\]{100,}~', '[...]', $text) ?? '';
    }

    /** The same for a failed stream, of whose body only the beginning was read. */
    private static function streamErrorText(string $body): string
    {
        // Base64 cut where the reading stopped can be too short to be known as such
        if (strlen($body) >= self::STREAM_ERROR_BYTES) {
            $body = preg_replace('~[A-Za-z0-9+/=\\\\]{20,}$~', '', $body) ?? '';
        }

        // The bytes may end in the middle of a character
        return mb_substr(self::cleanErrorText(trim(mb_scrub($body, 'UTF-8')), self::STREAM_ERROR_BYTES), 0, 300);
    }

    /**
     * Send a tool request built by a ToolFormat. The JSON goes out as it is: encoding it again
     * would change numbers in the stored turns.
     *
     * @param  array{timeout?: int}  $options  seconds; tool turns take longer than plain text, so 120 by default
     * @param  array<string, string>|null  $headers  instead of the default ones
     */
    protected function makeToolRequest(string $endpoint, string $json, array $options, ?array $headers = null): array
    {
        try {
            $response = Http::withHeaders($headers ?? $this->getDefaultHeaders())
                ->timeout((int) ($options['timeout'] ?? 120))
                ->withBody($json, 'application/json')
                ->post(rtrim($this->getBaseUrl(), '/') . '/' . $endpoint);
        } catch (\Exception $e) {
            Log::error("AI Provider Request Error: " . $e->getMessage(), [
                'provider' => $this->integration->provider,
                'endpoint' => $endpoint,
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
                'timed_out' => $e instanceof \Illuminate\Http\Client\ConnectionException,
            ];
        }

        if ($response->successful()) {
            return ['success' => true, 'body' => $response->body()];
        }

        return [
            'success' => false,
            'error' => $this->errorText($response),
            'status' => $response->status(),
        ];
    }

    /**
     * Get default headers for API requests.
     */
    protected function getDefaultHeaders(): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if ($apiKey = $this->getApiKey()) {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        return $headers;
    }

    /**
     * Make a streaming HTTP request, yielding raw SSE data lines.
     *
     * Uses cURL directly because Laravel's Http facade buffers the entire response.
     *
     * @param  int  $timeout  seconds for the whole answer
     * @return \Generator<string> Yields raw data lines from SSE stream
     *
     * @throws ProviderError
     */
    protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): \Generator
    {
        // Http::fake() does not reach cURL, so a test has to replace this method
        if (app()->runningUnitTests()) {
            throw new \RuntimeException('Attempted a streaming request to [' . parse_url($url, PHP_URL_HOST) . '] in a test. Replace makeStreamingRequest() of the provider.');
        }

        $defaultHeaders = $this->getDefaultHeaders();
        $allHeaders = array_merge($defaultHeaders, $headers);

        // Format headers for cURL
        $curlHeaders = [];
        foreach ($allHeaders as $key => $value) {
            $curlHeaders[] = "{$key}: {$value}";
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        // Buffer for partial lines
        $buffer = '';
        $lines = [];
        $refusal = '';

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$buffer, &$lines, &$refusal) {
            // Nothing in a failed answer is a line of the stream
            if (curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 400) {
                $refusal .= substr($chunk, 0, self::STREAM_ERROR_BYTES - strlen($refusal));

                return strlen($chunk);
            }

            $buffer .= $chunk;

            // Split by newlines, keeping incomplete last line in buffer
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);

                if ($line !== '') {
                    $lines[] = $line;
                }
            }

            return strlen($chunk);
        });

        // Execute in a non-blocking way by processing accumulated lines
        // We need to use curl_multi for true streaming with generators
        $mh = curl_multi_init();
        curl_multi_add_handle($mh, $ch);

        $active = null;

        do {
            $status = curl_multi_exec($mh, $active);

            // Yield any accumulated lines
            while (!empty($lines)) {
                yield array_shift($lines);
            }

            if ($active) {
                // Wait briefly for more data
                curl_multi_select($mh, 0.1);
            }
        } while ($active && $status === CURLM_OK);

        // Yield any remaining buffered content
        if (trim($buffer) !== '') {
            yield trim($buffer);
        }
        while (!empty($lines)) {
            yield array_shift($lines);
        }

        $error = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        curl_multi_close($mh);

        if ($error) {
            throw new ProviderError("Streaming request failed: {$error}");
        }

        if ($httpCode >= 400) {
            $text = self::streamErrorText($refusal);

            throw new ProviderError("Streaming request failed with HTTP {$httpCode}" . ($text === '' ? '' : ": {$text}"), $httpCode);
        }
    }

    /**
     * Default implementation: calls generateText() and returns zero usage.
     * Providers should override this with real usage data extraction.
     *
     * @return array{text: string, tokens_input: int, tokens_output: int}
     */
    public function generateTextWithUsage(string $prompt, ?string $model = null, array $options = []): array
    {
        $text = $this->generateText($prompt, $model, $options);

        return [
            'text' => $text,
            'tokens_input' => 0,
            'tokens_output' => 0,
        ];
    }

    /**
     * Default streaming implementation: falls back to non-streaming generateText().
     * Providers should override this with real streaming support.
     *
     * @return \Generator<string>
     */
    public function generateTextStream(string $prompt, ?string $model = null, array $options = []): \Generator
    {
        $response = $this->generateText($prompt, $model, $options);
        yield $response;
    }
}

