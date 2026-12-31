<?php

namespace App\Services\AI\Providers;

use App\Services\AI\BaseProvider;
use App\Services\AI\Contracts\CallsTools;
use App\Services\AI\PromptImages;
use App\Services\AI\ProviderError;
use App\Services\AI\Tools\AnthropicToolFormat;
use App\Services\AI\Tools\ToolTurn;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AnthropicProvider extends BaseProvider implements CallsTools
{
    protected function getDefaultModel(): string
    {
        return 'claude-opus-4-8';
    }

    public function supportsFetchModels(): bool
    {
        return true; // Anthropic exposes GET /v1/models
    }

    protected function getDefaultHeaders(): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-api-key' => $this->getApiKey(),
            'anthropic-version' => '2023-06-01',
        ];
    }

    /**
     * Override makeRequest for Anthropic-specific handling.
     * Waits 120 seconds by default as Claude can take longer for complex/large requests.
     */
    protected function makeRequest(string $method, string $endpoint, array $data = [], array $headers = [], int $timeout = 120): array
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

            // Anthropic uses error.message format
            $errorBody = $response->json();
            $errorMessage = $this->errorText($response);
            $errorType = $errorBody['error']['type'] ?? 'unknown_error';

            Log::warning("Anthropic API error", [
                'status' => $response->status(),
                'type' => $errorType,
                'message' => $errorMessage,
                'endpoint' => $endpoint,
            ]);

            return [
                'success' => false,
                'error' => $errorMessage,
                'error_type' => $errorType,
                'status' => $response->status(),
            ];
        } catch (\Exception $e) {
            Log::error("Anthropic API Exception: " . $e->getMessage(), [
                'endpoint' => $endpoint,
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * The pictures go before the text, as Anthropic advises.
     *
     * @return string|list<array<string, mixed>>
     */
    private static function content(string $prompt, array $options): string|array
    {
        $images = PromptImages::from($options);

        return $images === [] ? $prompt : [
            ...array_map(fn (array $image) => [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $image['mime'], 'data' => $image['data']],
            ], $images),
            ['type' => 'text', 'text' => $prompt],
        ];
    }

    public function testConnection(): array
    {
        // Try the configured model first, then fall back to default
        $model = $this->getModel(null);
        $apiKey = $this->getApiKey();

        // Log debug info (only first 10 chars of API key for security)
        $keyPreview = $apiKey ? substr($apiKey, 0, 10) . '...' : 'NULL';
        Log::info("Testing Anthropic: model={$model}, api_key_prefix={$keyPreview}");

        // Anthropic doesn't have a simple test endpoint, so we send a minimal request
        $response = $this->makeRequest('post', 'v1/messages', [
            'model' => $model,
            'max_tokens' => 1,
            'messages' => [
                ['role' => 'user', 'content' => 'Hi'],
            ],
        ]);

        if ($response['success']) {
            return [
                'success' => true,
                'message' => 'Połączenie z Anthropic działa poprawnie.',
            ];
        }

        Log::error("Anthropic testConnection failed for model [{$model}]: " . json_encode($response));

        // Check for specific error types
        $error = $response['error'] ?? 'Nieznany błąd';

        // Handle 401 - Invalid API key
        if (str_contains($error, 'invalid') && str_contains($error, 'api-key')) {
            return [
                'success' => false,
                'message' => 'Nieprawidłowy klucz API. Sprawdź czy klucz jest poprawny.',
            ];
        }

        // Handle 404 - Model not found
        if (isset($response['status']) && $response['status'] === 404) {
            return [
                'success' => false,
                'message' => 'Model "' . $model . '" nie istnieje. Wybierz inny model.',
            ];
        }

        return [
            'success' => false,
            'message' => 'Błąd połączenia (model ' . $model . '): ' . $error,
        ];
    }

    public function fetchAvailableModels(): array
    {
        // Anthropic returns models newest-first from GET /v1/models.
        $response = $this->makeRequest('get', 'v1/models', ['limit' => 1000]);

        if (!$response['success']) {
            return [];
        }

        $models = [];
        $data = $response['data']['data'] ?? [];

        foreach ($data as $model) {
            $id = $model['id'] ?? '';
            if ($id === '' || !str_starts_with($id, 'claude')) {
                continue;
            }

            $models[] = [
                'model_id' => $id,
                'display_name' => $model['display_name'] ?? $id,
            ];
        }

        return $models;
    }

    public function generateText(string $prompt, ?string $model = null, array $options = []): string
    {
        $response = $this->makeRequest('post', 'v1/messages', [
            'model' => $this->getModel($model),
            'max_tokens' => $options['max_tokens'] ?? 128000,
            'messages' => [
                ['role' => 'user', 'content' => self::content($prompt, $options)],
            ],
        ], timeout: PromptImages::timeout($options, 120, 'plain'));

        if (!$response['success']) {
            throw new ProviderError('Anthropic Error: ' . ($response['error'] ?? 'Unknown error'), $response['status'] ?? null);
        }

        $content = $response['data']['content'] ?? [];
        $text = '';
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }

        return $text;
    }

    public function generateTextWithUsage(string $prompt, ?string $model = null, array $options = []): array
    {
        $response = $this->makeRequest('post', 'v1/messages', [
            'model' => $this->getModel($model),
            'max_tokens' => $options['max_tokens'] ?? 128000,
            'messages' => [
                ['role' => 'user', 'content' => self::content($prompt, $options)],
            ],
        ], timeout: PromptImages::timeout($options, 120, 'plain'));

        if (!$response['success']) {
            throw new ProviderError('Anthropic Error: ' . ($response['error'] ?? 'Unknown error'), $response['status'] ?? null);
        }

        $content = $response['data']['content'] ?? [];
        $text = '';
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }

        $usage = $response['data']['usage'] ?? [];

        return [
            'text' => $text,
            'tokens_input' => (int) ($usage['input_tokens'] ?? 0),
            'tokens_output' => (int) ($usage['output_tokens'] ?? 0),
            'cut' => ($response['data']['stop_reason'] ?? null) === 'max_tokens',
        ];
    }

    /**
     * The temperature option is not sent, as in the text methods: Claude 4.7 and later accept
     * only the default.
     */
    public function generateWithTools(string $system, array $messages, array $tools, array $options = []): ToolTurn
    {
        $model = $this->getModel($options['model'] ?? null);
        $request = AnthropicToolFormat::request($model, $system, $messages, $tools, (int) ($options['max_tokens'] ?? 4000));

        return AnthropicToolFormat::read($this->makeToolRequest('v1/messages', $request, $options), $model, 'Anthropic');
    }

    /**
     * Stream text generation via Anthropic SSE.
     * Anthropic uses event: content_block_delta with delta.text.
     *
     * @return \Generator<string>
     */
    public function generateTextStream(string $prompt, ?string $model = null, array $options = []): \Generator
    {
        $url = rtrim($this->getBaseUrl(), '/') . '/v1/messages';

        $data = [
            'model' => $this->getModel($model),
            'max_tokens' => $options['max_tokens'] ?? 128000,
            'messages' => [
                ['role' => 'user', 'content' => self::content($prompt, $options)],
            ],
            'stream' => true,
        ];

        foreach ($this->makeStreamingRequest($url, $data, timeout: PromptImages::timeout($options, 120, 'stream')) as $line) {
            // Anthropic SSE format: "event: content_block_delta" followed by "data: {...}"
            if (!str_starts_with($line, 'data: ')) {
                continue;
            }

            $payload = substr($line, 6);
            $json = json_decode($payload, true);

            if (!$json) {
                continue;
            }

            $type = $json['type'] ?? '';

            if ($type === 'content_block_delta') {
                $delta = $json['delta']['text'] ?? '';
                if ($delta !== '') {
                    yield $delta;
                }
            } elseif ($type === 'message_stop') {
                break;
            }
        }
    }
}
