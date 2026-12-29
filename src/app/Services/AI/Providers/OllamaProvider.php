<?php

namespace App\Services\AI\Providers;

use App\Services\AI\BaseProvider;
use App\Services\AI\Contracts\CallsTools;
use App\Services\AI\EmbeddingProviderInterface;
use App\Services\AI\PromptImages;
use App\Services\AI\ProviderError;
use App\Services\AI\Tools\OllamaToolFormat;
use App\Services\AI\Tools\ToolTurn;
use Illuminate\Support\Facades\Http;

class OllamaProvider extends BaseProvider implements CallsTools, EmbeddingProviderInterface
{
    /** Multilingual models first: knowledge bases are often not in English. */
    public function embeddingModels(): array
    {
        return ['bge-m3', 'embeddinggemma', 'qwen3-embedding', 'nomic-embed-text'];
    }

    public function embed(array $texts, ?string $model = null, array $options = []): array
    {
        if ($texts === []) {
            return [];
        }

        $url = rtrim($this->getBaseUrl(), '/') . '/api/embed';
        $response = Http::withHeaders($this->getDefaultHeaders())
            // A local model on a CPU can take a while for a batch of chunks
            ->timeout($options['timeout'] ?? 80)
            ->post($url, [
                'model' => $model ?: $this->embeddingModels()[0],
                'input' => array_values($texts),
            ]);

        if (!$response->successful()) {
            $error = $response->json('error') ?? mb_substr($response->body(), 0, 300);
            throw new \RuntimeException("Embedding request failed ({$response->status()}): " . (is_string($error) ? $error : json_encode($error)));
        }

        $embeddings = $response->json('embeddings');
        if (!is_array($embeddings) || count($embeddings) !== count($texts)) {
            throw new \RuntimeException('Embedding response has no vectors for every text.');
        }

        return array_map(fn ($vector) => array_map('floatval', $vector), $embeddings);
    }

    protected function getDefaultModel(): string
    {
        return 'llama4.1';
    }

    public function supportsFetchModels(): bool
    {
        return true;
    }

    protected function getDefaultHeaders(): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        // Optional: Add Authorization header if API key is configured
        // Useful for Ollama servers behind reverse proxy with auth
        if (!empty($apiKey = $this->getApiKey())) {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        return $headers;
    }

    public function testConnection(): array
    {
        $response = $this->makeRequest('get', 'api/tags');

        if ($response['success']) {
            $models = $response['data']['models'] ?? [];
            $count = count($models);
            return [
                'success' => true,
                'message' => "Połączenie z Ollama działa poprawnie. Znaleziono {$count} modeli.",
            ];
        }

        return [
            'success' => false,
            'message' => 'Błąd połączenia: ' . ($response['error'] ?? 'Sprawdź czy Ollama jest uruchomiona.'),
        ];
    }

    public function fetchAvailableModels(): array
    {
        $response = $this->makeRequest('get', 'api/tags');

        if (!$response['success']) {
            return [];
        }

        $models = [];
        $data = $response['data']['models'] ?? [];

        foreach ($data as $model) {
            $name = $model['name'] ?? '';
            $models[] = [
                'model_id' => $name,
                'display_name' => $this->formatModelName($name),
            ];
        }

        return $models;
    }

    public function generateText(string $prompt, ?string $model = null, array $options = []): string
    {
        $response = $this->makeRequest('post', 'api/generate', [
            'model' => $this->getModel($model),
            'prompt' => $prompt,
            'stream' => false,
            'options' => [
                'num_predict' => $options['max_tokens'] ?? 65536,
                'temperature' => $options['temperature'] ?? 0.7,
            ],
        ] + self::images($options), timeout: PromptImages::timeout($options, 30, 'plain'));

        if (!$response['success']) {
            throw new ProviderError('Ollama Error: ' . ($response['error'] ?? 'Unknown error'), $response['status'] ?? null);
        }

        return $response['data']['response'] ?? '';
    }

    public function generateTextWithUsage(string $prompt, ?string $model = null, array $options = []): array
    {
        $response = $this->makeRequest('post', 'api/generate', [
            'model' => $this->getModel($model),
            'prompt' => $prompt,
            'stream' => false,
            'options' => [
                'num_predict' => $options['max_tokens'] ?? 65536,
                'temperature' => $options['temperature'] ?? 0.7,
            ],
        ] + self::images($options), timeout: PromptImages::timeout($options, 30, 'plain'));

        if (!$response['success']) {
            throw new ProviderError('Ollama Error: ' . ($response['error'] ?? 'Unknown error'), $response['status'] ?? null);
        }

        return [
            'text' => $response['data']['response'] ?? '',
            'tokens_input' => (int) ($response['data']['prompt_eval_count'] ?? 0),
            'tokens_output' => (int) ($response['data']['eval_count'] ?? 0),
            'cut' => ($response['data']['done_reason'] ?? null) === 'length',
        ];
    }

    /** @return array{images?: list<string>} /api/generate takes the bare base64 of each picture */
    private static function images(array $options): array
    {
        $images = PromptImages::from($options);

        return $images === [] ? [] : ['images' => array_column($images, 'data')];
    }

    private function formatModelName(string $modelId): string
    {
        // Remove version tags like :latest
        $name = explode(':', $modelId)[0];

        $names = [
            'llama4.1' => 'Llama 4.1',
            'llama4' => 'Llama 4',
            'llama3.3' => 'Llama 3.3',
            'llama3.2' => 'Llama 3.2',
            'mistral4' => 'Mistral 4',
            'phi5' => 'Phi-5',
            'qwen3' => 'Qwen 3',
            'kimi-k2.5' => 'Kimi K2.5 (Multimodal Agentic)',
        ];

        return $names[$name] ?? ucfirst(str_replace(['-', '_'], ' ', $name));
    }

    /**
     * Tools work in /api/chat only, not in /api/generate used by the text methods. The `num_ctx`
     * option sets the context length, which a server may keep too short for tools and history.
     */
    public function generateWithTools(string $system, array $messages, array $tools, array $options = []): ToolTurn
    {
        $model = $this->getModel($options['model'] ?? null);
        $modelOptions = [
            'num_predict' => (int) ($options['max_tokens'] ?? 4000),
            'temperature' => $options['temperature'] ?? 0.7,
        ];
        if (is_int($options['num_ctx'] ?? null) && $options['num_ctx'] > 0) {
            $modelOptions['num_ctx'] = $options['num_ctx'];
        }

        $request = OllamaToolFormat::request($model, $system, $messages, $tools, $modelOptions);

        return OllamaToolFormat::read($this->makeToolRequest('api/chat', $request, $options), $model, 'Ollama');
    }

    /**
     * Stream text generation via Ollama.
     * Ollama uses newline-delimited JSON (not SSE): each line is {"response": "chunk"}.
     *
     * @return \Generator<string>
     */
    public function generateTextStream(string $prompt, ?string $model = null, array $options = []): \Generator
    {
        $url = rtrim($this->getBaseUrl(), '/') . '/api/generate';

        $data = [
            'model' => $this->getModel($model),
            'prompt' => $prompt,
            'stream' => true,
            'options' => [
                'num_predict' => $options['max_tokens'] ?? 65536,
                'temperature' => $options['temperature'] ?? 0.7,
            ],
        ] + self::images($options);

        foreach ($this->makeStreamingRequest($url, $data, timeout: PromptImages::timeout($options, 120, 'stream')) as $line) {
            // Ollama sends newline-delimited JSON (no "data: " prefix)
            $json = json_decode($line, true);

            if (!$json) {
                continue;
            }

            $chunk = $json['response'] ?? '';
            if ($chunk !== '') {
                yield $chunk;
            }

            // Stop if done
            if ($json['done'] ?? false) {
                break;
            }
        }
    }
}
