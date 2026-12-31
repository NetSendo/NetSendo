<?php

namespace App\Services\AI\Providers;

use App\Services\AI\BaseProvider;
use App\Services\AI\ChatGptPlan\PlanClient;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanModels;
use App\Services\AI\ChatGptPlan\PlanRefused;
use App\Services\AI\Contracts\CallsTools;
use App\Services\AI\PromptImages;
use App\Services\AI\Tools\ResponsesToolFormat;
use App\Services\AI\Tools\ToolRequestTimedOut;
use App\Services\AI\Tools\ToolSpec;
use App\Services\AI\Tools\ToolTurn;
use Illuminate\Support\Facades\Log;

/**
 * OpenAI's models on a ChatGPT plan. What goes wrong comes out as a PlanException, whose message
 * is meant for the user. The plan takes no token limit and no sampling, so those options are
 * left aside.
 */
final class OpenAiChatGptProvider extends BaseProvider implements CallsTools
{
    /** Seconds; the default CallsTools promises. Plain text has request_timeout from the configuration. */
    private const TOOL_TIMEOUT = 120;

    protected function getDefaultModel(): string
    {
        return config('netsendo.ai.chatgpt_plan.models.0.model_id');
    }

    /**
     * Only a model known for the plan: Brain can ask for one that was chosen for another provider.
     */
    protected function getModel(?string $model): string
    {
        $default = $this->integration->default_model ?: $this->getDefaultModel();
        $known = [$default, ...array_column($this->integration->availableModels(), 'model_id')];

        if (in_array($model, $known, true)) {
            return $model;
        }

        if ($model !== null) {
            Log::debug('ChatGPT plan: a model it does not have was replaced.', ['asked' => $model, 'used' => $default]);
        }

        return $default;
    }

    public function supportsFetchModels(): bool
    {
        return true;
    }

    /** Reads the account's model list again and keeps it; that uses nothing of the plan's limit. */
    public function testConnection(): array
    {
        $default = $this->integration->default_model;
        $works = app(PlanModels::class)->sync($this->integration);

        return [
            'success' => $works,
            'message' => match (true) {
                ! $works => __('ai.chatgpt_plan.test.failed'),
                blank($default) || $default === $this->integration->default_model => __('ai.chatgpt_plan.test.ok'),
                default => __('ai.chatgpt_plan.test.model_replaced', ['model' => $this->integration->default_model]),
            },
        ];
    }

    public function fetchAvailableModels(): array
    {
        return $this->client()->models($this->integration);
    }

    /** @throws PlanException */
    public function generateText(string $prompt, ?string $model = null, array $options = []): string
    {
        return $this->generateTextWithUsage($prompt, $model, $options)['text'];
    }

    /**
     * @return array{text: string, tokens_input: int, tokens_output: int, model: string} the model as usage records name it
     *
     * @throws PlanException
     */
    public function generateTextWithUsage(string $prompt, ?string $model = null, array $options = []): array
    {
        $model = $this->getModel($model);
        $events = iterator_to_array($this->events($model, self::instructions(), self::prompt($prompt, $options), session: $options['session'] ?? null), false);
        $this->ensureWhole($events[array_key_last($events)]);
        $turn = ResponsesToolFormat::read($events, $this->integration->usageModel($model));

        return [
            'text' => $turn->text ?? '',
            'tokens_input' => $turn->tokensInput,
            'tokens_output' => $turn->tokensOutput,
            'model' => $turn->model,
        ];
    }

    /**
     * Yields the text as it arrives. An answer that fails or is cut off ends with an exception,
     * after the pieces that came before it.
     *
     * @return \Generator<string>
     *
     * @throws PlanException
     */
    public function generateTextStream(string $prompt, ?string $model = null, array $options = []): \Generator
    {
        $events = $this->events(
            $this->getModel($model),
            self::instructions(),
            self::prompt($prompt, $options),
            total: (int) config('netsendo.ai.chatgpt_plan.stream_deadline'),
            session: $options['session'] ?? null,
        );

        foreach ($events as $event) {
            $this->ensureWhole($event);

            // A refusal in words is the answer too
            if (in_array($event['type'], ['response.output_text.delta', 'response.refusal.delta'], true) && ($event['delta'] ?? '') !== '') {
                yield $event['delta'];
            }
        }
    }

    /** @throws PlanException */
    public function generateWithTools(string $system, array $messages, array $tools, array $options = []): ToolTurn
    {
        $model = $this->getModel($options['model'] ?? null);
        $timeout = (int) ($options['timeout'] ?? self::TOOL_TIMEOUT);
        $deadline = now()->addSeconds($timeout);

        try {
            $events = iterator_to_array($this->events($model, $system, $messages, $tools, $timeout, $timeout), false);
        } catch (PlanRefused $e) {
            // No status: there was no answer at all. Incomplete and late: the time was up.
            $timedOut = ($e->reason === 'temporary' && $e->status === 0) || ($e->reason === 'incomplete' && now()->gte($deadline));

            throw $timedOut ? new ToolRequestTimedOut($e->getMessage(), previous: $e) : $e;
        }

        return ResponsesToolFormat::read($events, $this->integration->usageModel($model));
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages  as generateWithTools() takes them
     * @param  ToolSpec[]  $tools
     * @param  ?int  $silence  see PlanClient::events(), like $total
     * @param  ?string  $session  the caller's name for the conversation
     * @return \Generator<int, array<string, mixed>>
     *
     * @throws PlanRefused when the request cannot be written down
     */
    private function events(
        string $model,
        string $instructions,
        array $messages,
        array $tools = [],
        ?int $silence = null,
        ?int $total = null,
        ?string $session = null,
    ): \Generator {
        try {
            $input = ResponsesToolFormat::input($messages);
            $session = ResponsesToolFormat::session($this->integration, $instructions, $input, $session);
        } catch (\JsonException) {
            throw PlanClient::logged(new PlanRefused('refused'));
        }

        $body = ResponsesToolFormat::request($model, $instructions, $input, $tools) + ['prompt_cache_key' => $session];

        return $this->client()->events($this->integration, $body, $session, $silence, $total);
    }

    private static function instructions(): string
    {
        return (string) config('netsendo.ai.chatgpt_plan.instructions');
    }

    /** @return list<array{role: string, text: string, images: list<array{mime: string, data: string}>}> */
    private static function prompt(string $prompt, array $options): array
    {
        return [['role' => 'user', 'text' => $prompt, 'images' => PromptImages::from($options)]];
    }

    /** Plain text has no way to say that it was cut off, so it must not pass for a whole answer. */
    private function ensureWhole(array $event): void
    {
        if ($event['type'] === 'response.incomplete') {
            throw PlanClient::logged(new PlanRefused('incomplete', 200));
        }
    }

    private function client(): PlanClient
    {
        return app(PlanClient::class);
    }
}
