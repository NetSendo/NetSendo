<?php

namespace App\Services\AI;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\Contracts\CallsTools;
use App\Services\AI\Providers\AnthropicProvider;
use App\Services\AI\Providers\GeminiProvider;
use App\Services\AI\Providers\GrokProvider;
use App\Services\AI\Providers\OllamaProvider;
use App\Services\AI\Providers\OpenAiChatGptProvider;
use App\Services\AI\Providers\OpenAiProvider;
use App\Services\AI\Providers\OpenrouterProvider;
use App\Services\AI\Tools\ToolCallingUnsupported;
use App\Services\AI\Tools\ToolSpec;
use App\Services\AI\Tools\ToolTurn;

class AiService
{
    private const PROVIDERS = [
        'openai' => OpenAiProvider::class,
        AiIntegration::CHATGPT_PLAN => OpenAiChatGptProvider::class,
        'anthropic' => AnthropicProvider::class,
        'grok' => GrokProvider::class,
        'openrouter' => OpenrouterProvider::class,
        'ollama' => OllamaProvider::class,
        'gemini' => GeminiProvider::class,
    ];

    /**
     * Get a provider instance for the given integration.
     */
    public function getProvider(AiIntegration $integration): AiProviderInterface
    {
        // OpenRouter and Ollama are GOLD: refused without the licence, whoever calls
        if ($feature = AiIntegration::featureForProvider($integration->provider)) {
            app(\App\Services\LicenseService::class)->ensureAllows($feature);
        }

        $class = self::PROVIDERS[(string) $integration->provider]
            ?? throw new \InvalidArgumentException("Unknown provider: {$integration->provider}");

        return (new $class())->setIntegration($integration);
    }

    /**
     * Test the connection for an integration.
     *
     * @return array{success: bool, message: string}
     */
    public function testConnection(AiIntegration $integration): array
    {
        try {
            $provider = $this->getProvider($integration);
            $result = $provider->testConnection();

            // Update integration with test result
            $integration->update([
                'last_tested_at' => now(),
                'last_test_status' => $result['success'] ? 'success' : 'error',
                'last_test_message' => $result['message'],
            ]);

            return $result;
        } catch (\Exception $e) {
            $integration->update([
                'last_tested_at' => now(),
                'last_test_status' => 'error',
                'last_test_message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Błąd: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch available models for an integration.
     */
    public function fetchModels(AiIntegration $integration): array
    {
        try {
            $provider = $this->getProvider($integration);

            if (!$provider->supportsFetchModels()) {
                return AiIntegration::getDefaultModels($integration->provider);
            }

            $models = $provider->fetchAvailableModels();

            if (empty($models)) {
                return AiIntegration::getDefaultModels($integration->provider);
            }

            return $models;
        } catch (\Exception $e) {
            return AiIntegration::getDefaultModels($integration->provider);
        }
    }

    /**
     * Generate a title for the given content.
     */
    public function generateTitle(string $content, AiIntegration $integration): string
    {
        $provider = $this->getProvider($integration);

        $prompt = "Wygeneruj krótki, chwytliwy tytuł dla poniższej treści. Odpowiedz TYLKO tytułem, bez żadnych dodatkowych wyjaśnień:\n\n{$content}";

        return trim($provider->generateText($prompt, null, [
            'max_tokens' => 100,
            'temperature' => 0.7,
        ]));
    }

    /**
     * Who answers a request the ChatGPT plan has just refused because it cannot answer for now: the
     * Brain model of the user the work belongs to, or without one the default integration. Null
     * when no other provider can, and after any other refusal.
     *
     * @return ?array{AiIntegration, ?string} the integration and the model (null = its default)
     */
    public function standIn(PlanException $refusal, ?AiBrainSettings $brain = null): ?array
    {
        if (!$refusal->rests()) {
            return null;
        }

        $next = $brain ? $brain->fallbackAi(null, null) : [$this->getDefaultIntegration(), null];

        return isset($next[0]) && !$next[0]->isChatGptPlan() ? $next : null;
    }

    /**
     * Generate content based on a prompt. A request the ChatGPT plan cannot answer for now is
     * answered by the next provider (see standIn()).
     */
    public function generateContent(string $prompt, AiIntegration $integration, array $options = []): string
    {
        try {
            return $this->getProvider($integration)->generateText($prompt, $options['model'] ?? null, $options);
        } catch (PlanException $e) {
            [$next, $model] = $this->standIn($e) ?? throw $e;

            return $this->generateContent($prompt, $next, ['model' => $model] + $options);
        }
    }

    /**
     * Generate content and return real token usage alongside the text. A request the ChatGPT plan
     * cannot answer for now is answered by the next provider (see standIn()), whose model is
     * then the one returned.
     *
     * @param  bool  $standIn  false when the caller goes to another provider by itself
     * @return array{text: string, tokens_input: int, tokens_output: int, model: ?string}
     */
    public function generateContentWithUsage(string $prompt, AiIntegration $integration, array $options = [], bool $standIn = true): array
    {
        $model = $options['model'] ?? $integration->default_model;

        try {
            $result = $this->getProvider($integration)->generateTextWithUsage($prompt, $options['model'] ?? null, $options);
        } catch (PlanException $e) {
            [$next, $model] = ($standIn ? $this->standIn($e) : null) ?? throw $e;

            return $this->generateContentWithUsage($prompt, $next, ['model' => $model] + $options);
        }

        return [
            'text' => $result['text'] ?? '',
            'tokens_input' => (int) ($result['tokens_input'] ?? 0),
            'tokens_output' => (int) ($result['tokens_output'] ?? 0),
            // A provider may have used another model, or name it differently in usage records
            'model' => $result['model'] ?? $model,
        ];
    }

    /**
     * One turn of a conversation in which the model may call tools. The shape of the messages and
     * the options are described in {@see CallsTools::generateWithTools()}.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  ToolSpec[]  $tools
     *
     * @throws ToolCallingUnsupported when the provider or the chosen model takes no tools
     */
    public function generateWithTools(string $system, array $messages, array $tools, AiIntegration $integration, array $options = []): ToolTurn
    {
        $provider = $this->getProvider($integration);

        if (!$provider instanceof CallsTools) {
            throw new ToolCallingUnsupported("Provider {$integration->provider} does not support tools");
        }

        return $provider->generateWithTools($system, $messages, $tools, $options);
    }

    /**
     * Whether the provider can call tools at all. A single model may still refuse them, which
     * only its answer shows ({@see ToolCallingUnsupported}).
     */
    public function supportsTools(AiIntegration $integration): bool
    {
        return is_a(self::PROVIDERS[(string) $integration->provider] ?? '', CallsTools::class, true);
    }

    /**
     * Get current date context for AI prompts.
     * This ensures AI models know the current date when generating content.
     *
     * @param string|null $timezone User's timezone (e.g. 'Europe/Warsaw'). Defaults to app timezone.
     */
    public static function getDateContext(?string $timezone = null): string
    {
        $now = $timezone ? now()->timezone($timezone) : now();
        return sprintf(
            "CURRENT DATE & TIME: %s %s (%s, %s) | Timezone: %s. Use this when creating time-sensitive content.",
            $now->format('Y-m-d H:i:s'),
            $timezone ?? config('app.timezone', 'UTC'),
            $now->format('l'),
            $now->translatedFormat('l, j F Y, H:i'),
            $timezone ?? config('app.timezone', 'UTC')
        );
    }

    /**
     * Prepend date context to a prompt.
     *
     * @param string|null $timezone User's timezone.
     */
    public static function prependDateContext(string $prompt, ?string $timezone = null): string
    {
        return self::getDateContext($timezone) . "\n\n" . $prompt;
    }

    /**
     * Get the first active integration (for quick access).
     */
    public function getDefaultIntegration(): ?AiIntegration
    {
        // Usable = active, covered by the licence (no OpenRouter/Ollama without GOLD) and,
        // for the ChatGPT plan, working. A working plan goes before the API keys.
        return AiIntegration::usable()
            ->configured()
            ->planFirst()
            ->first();
    }
}
