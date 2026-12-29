<?php

namespace App\Services\AI\Providers;

use App\Services\AI\BaseProvider;
use App\Services\AI\Contracts\CallsTools;
use App\Services\AI\EmbeddingProviderInterface;
use App\Services\AI\PromptImages;
use App\Services\AI\ProviderError;
use App\Services\AI\Tools\GeminiToolFormat;
use App\Services\AI\Tools\ToolTurn;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiProvider extends BaseProvider implements CallsTools, EmbeddingProviderInterface
{
    public function embeddingModels(): array
    {
        return ['gemini-embedding-001'];
    }

    public function embed(array $texts, ?string $model = null, array $options = []): array
    {
        if ($texts === []) {
            return [];
        }

        $model = $model ?: $this->embeddingModels()[0];
        $taskType = ($options['purpose'] ?? 'document') === 'query' ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT';

        $requests = [];
        foreach (array_values($texts) as $text) {
            $request = [
                'model' => "models/{$model}",
                'content' => ['parts' => [['text' => $text]]],
                'taskType' => $taskType,
            ];
            if (!empty($options['dimensions'])) {
                $request['outputDimensionality'] = (int) $options['dimensions'];
            }
            $requests[] = $request;
        }

        // The key goes in a header, so it never lands in a logged URL
        $response = Http::withHeaders(['x-goog-api-key' => (string) $this->getApiKey()])
            ->timeout($options['timeout'] ?? 60)
            ->post($this->getBaseUrl() . "/models/{$model}:batchEmbedContents", ['requests' => $requests]);

        if (!$response->successful()) {
            $error = $response->json('error.message') ?? mb_substr($response->body(), 0, 300);
            throw new \RuntimeException("Embedding request failed ({$response->status()}): {$error}");
        }

        $embeddings = $response->json('embeddings');
        if (!is_array($embeddings) || count($embeddings) !== count($texts)) {
            throw new \RuntimeException('Embedding response has no vectors for every text.');
        }

        return array_map(fn ($item) => array_map('floatval', $item['values'] ?? []), $embeddings);
    }

    protected function getDefaultModel(): string
    {
        return 'gemini-2.5-pro';
    }

    public function supportsFetchModels(): bool
    {
        return true;
    }

    protected function getBaseUrl(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta';
    }

    public function testConnection(): array
    {
        $url = $this->getBaseUrl() . '/models?key=' . $this->getApiKey();

        try {
            $response = Http::timeout(30)->get($url);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => 'Połączenie z Google Gemini działa poprawnie.',
                ];
            }

            $error = $this->errorText($response);
            return [
                'success' => false,
                'message' => 'Błąd połączenia: ' . $error,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Błąd połączenia: ' . self::withoutKey($e->getMessage()),
            ];
        }
    }

    public function fetchAvailableModels(): array
    {
        $url = $this->getBaseUrl() . '/models?key=' . $this->getApiKey();

        try {
            $response = Http::timeout(30)->get($url);

            if (!$response->successful()) {
                return [];
            }

            $models = [];
            $data = $response->json('models') ?? [];

            foreach ($data as $model) {
                $name = $model['name'] ?? '';
                // Extract model ID from "models/gemini-1.5-flash" format
                $modelId = str_replace('models/', '', $name);

                // Only include generative models
                if (str_starts_with($modelId, 'gemini')) {
                    $models[] = [
                        'model_id' => $modelId,
                        'display_name' => $model['displayName'] ?? $this->formatModelName($modelId),
                    ];
                }
            }

            return $models;
        } catch (\Exception $e) {
            Log::error('Gemini fetchModels error: ' . self::withoutKey($e->getMessage()));
            return [];
        }
    }

    public function generateText(string $prompt, ?string $model = null, array $options = []): string
    {
        $modelId = $this->getModel($model);
        $url = $this->getBaseUrl() . "/models/{$modelId}:generateContent?key=" . $this->getApiKey();

        try {
            $response = Http::timeout(PromptImages::timeout($options, 60, 'plain'))
                ->post($url, [
                    'contents' => [
                        ['parts' => self::parts($prompt, $options)],
                    ],
                    'generationConfig' => $this->generationConfig($modelId, $options, 65536),
                ]);

            if (!$response->successful()) {
                $error = $this->errorText($response);
                throw new ProviderError('Gemini Error: ' . $error, $response->status());
            }

            $candidates = $response->json('candidates') ?? [];
            if (empty($candidates)) {
                return '';
            }

            $content = $candidates[0]['content']['parts'] ?? [];
            $text = '';
            foreach ($content as $part) {
                $text .= $part['text'] ?? '';
            }

            return $text;
        } catch (\Exception $e) {
            throw new ProviderError('Gemini Error: ' . self::withoutKey($e->getMessage()), $e instanceof ProviderError ? $e->status : null);
        }
    }

    public function generateTextWithUsage(string $prompt, ?string $model = null, array $options = []): array
    {
        $modelId = $this->getModel($model);
        $url = $this->getBaseUrl() . "/models/{$modelId}:generateContent?key=" . $this->getApiKey();

        try {
            $response = Http::timeout(PromptImages::timeout($options, 60, 'plain'))
                ->post($url, [
                    'contents' => [
                        ['parts' => self::parts($prompt, $options)],
                    ],
                    'generationConfig' => $this->generationConfig($modelId, $options, 65536),
                ]);

            if (!$response->successful()) {
                $error = $this->errorText($response);
                throw new ProviderError('Gemini Error: ' . $error, $response->status());
            }

            $data = $response->json();
            $candidates = $data['candidates'] ?? [];
            $text = '';
            if (!empty($candidates)) {
                $content = $candidates[0]['content']['parts'] ?? [];
                foreach ($content as $part) {
                    $text .= $part['text'] ?? '';
                }
            }

            $usage = $data['usageMetadata'] ?? [];

            return [
                'text' => $text,
                'tokens_input' => (int) ($usage['promptTokenCount'] ?? 0),
                // Thinking tokens are billed as output too
                'tokens_output' => (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
                'cut' => ($candidates[0]['finishReason'] ?? null) === 'MAX_TOKENS',
            ];
        } catch (\Exception $e) {
            throw new ProviderError('Gemini Error: ' . self::withoutKey($e->getMessage()), $e instanceof ProviderError ? $e->status : null);
        }
    }

    /**
     * The pictures go before the text, as Google advises.
     *
     * @return list<array<string, mixed>>
     */
    private static function parts(string $prompt, array $options): array
    {
        return [
            ...array_map(fn (array $image) => [
                'inline_data' => ['mime_type' => $image['mime'], 'data' => $image['data']],
            ], PromptImages::from($options)),
            ['text' => $prompt],
        ];
    }

    /**
     * Generation settings for the model. Gemini 2.5 and later think before answering, and the
     * thinking counts against maxOutputTokens: with a small limit the answer came back empty.
     * Flash models skip thinking for short answers; the others get room for it on top of the limit.
     */
    protected function generationConfig(string $modelId, array $options, int $defaultMaxTokens, float $defaultTemperature = 0.7): array
    {
        $maxTokens = (int) ($options['max_tokens'] ?? $defaultMaxTokens);
        $config = [
            'maxOutputTokens' => $maxTokens,
            'temperature' => $options['temperature'] ?? $defaultTemperature,
        ];

        $id = strtolower($modelId);
        if (str_starts_with($id, 'gemini-2.5-flash')) {
            if ($maxTokens <= 4096) {
                $config['thinkingConfig'] = ['thinkingBudget' => 0];
            }
        } elseif (str_starts_with($id, 'gemini-2.5') || preg_match('/^gemini-[3-9]/', $id)) {
            if ($maxTokens < 8192) {
                $config['maxOutputTokens'] = $maxTokens + 8192;
            }
        }

        return $config;
    }

    private function formatModelName(string $modelId): string
    {
        $names = [
            'gemini-2.5-pro' => 'Gemini 2.5 Pro',
            'gemini-2.5-flash' => 'Gemini 2.5 Flash',
            'gemini-2.5-flash-lite' => 'Gemini 2.5 Flash-Lite',
            'gemini-2.0-pro' => 'Gemini 2.0 Pro',
            'gemini-2.0-flash' => 'Gemini 2.0 Flash',
            'gemini-1.5-pro' => 'Gemini 1.5 Pro',
            'gemini-1.5-flash' => 'Gemini 1.5 Flash',
        ];

        return $names[$modelId] ?? ucfirst(str_replace('-', ' ', $modelId));
    }

    /**
     * Check if this provider supports vision/image analysis.
     */
    public function supportsVision(): bool
    {
        return true; // All Gemini models support vision
    }

    /**
     * Generate text from a prompt with an image.
     */
    public function generateWithImage(
        string $prompt,
        string $base64Image,
        string $mimeType,
        array $options = []
    ): string {
        $modelId = $this->getModel($options['model'] ?? null);
        $url = $this->getBaseUrl() . "/models/{$modelId}:generateContent?key=" . $this->getApiKey();

        try {
            $response = Http::timeout(60)
                ->post($url, [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                                [
                                    'inline_data' => [
                                        'mime_type' => $mimeType,
                                        'data' => $base64Image,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => $this->generationConfig($modelId, $options, 2000, 0.3),
                ]);

            if (!$response->successful()) {
                $error = $this->errorText($response);
                throw new \Exception('Gemini Vision Error: ' . $error);
            }

            $candidates = $response->json('candidates') ?? [];
            if (empty($candidates)) {
                return '';
            }

            $content = $candidates[0]['content']['parts'] ?? [];
            $text = '';
            foreach ($content as $part) {
                $text .= $part['text'] ?? '';
            }

            return $text;
        } catch (\Exception $e) {
            throw new \Exception('Gemini Vision Error: ' . self::withoutKey($e->getMessage()));
        }
    }

    public function generateWithTools(string $system, array $messages, array $tools, array $options = []): ToolTurn
    {
        $modelId = $this->getModel($options['model'] ?? null);
        $request = GeminiToolFormat::request($modelId, $system, $messages, $tools, $this->generationConfig($modelId, $options, 4000));

        // The key goes in a header, so it never lands in a logged URL
        $headers = ['Accept' => 'application/json', 'x-goog-api-key' => (string) $this->getApiKey()];
        $response = $this->makeToolRequest("models/{$modelId}:generateContent", $request, $options, $headers);

        return GeminiToolFormat::read($response, $modelId, 'Gemini');
    }

    /**
     * Stream text generation via Gemini SSE.
     * Uses streamGenerateContent endpoint with alt=sse.
     *
     * @return \Generator<string>
     */
    public function generateTextStream(string $prompt, ?string $model = null, array $options = []): \Generator
    {
        $modelId = $this->getModel($model);
        $url = $this->getBaseUrl() . "/models/{$modelId}:streamGenerateContent?alt=sse&key=" . $this->getApiKey();

        $data = [
            'contents' => [
                ['parts' => self::parts($prompt, $options)],
            ],
            'generationConfig' => $this->generationConfig($modelId, $options, 65536),
        ];

        // Gemini uses API key in URL, no Bearer auth needed
        $headers = [
            'Content-Type' => 'application/json',
        ];

        foreach ($this->streamedLines($url, $data, $headers, PromptImages::timeout($options, 120, 'stream')) as $line) {
            if (!str_starts_with($line, 'data: ')) {
                continue;
            }

            $payload = substr($line, 6);
            $json = json_decode($payload, true);

            if (!$json) {
                continue;
            }

            $parts = $json['candidates'][0]['content']['parts'] ?? [];
            foreach ($parts as $part) {
                $text = $part['text'] ?? '';
                if ($text !== '') {
                    yield $text;
                }
            }
        }
    }

    /**
     * @return \Generator<string>
     *
     * @throws ProviderError
     */
    private function streamedLines(string $url, array $data, array $headers, int $timeout): \Generator
    {
        try {
            yield from $this->makeStreamingRequest($url, $data, $headers, $timeout);
        } catch (ProviderError $e) {
            throw new ProviderError(self::withoutKey($e->getMessage()), $e->status);
        }
    }

    /** The key is a part of the address, and what the HTTP client says about a broken connection holds the address. */
    private static function withoutKey(string $text): string
    {
        return preg_replace('~([?&]key=)[^&\s"\']+~', '$1***', $text) ?? '';
    }
}
