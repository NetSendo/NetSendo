<?php

namespace App\Services\Brain\Operator;

use App\Models\AiBrainSettings;
use App\Models\AiExecutionLog;
use App\Models\AiIntegration;
use App\Models\BrainOperatorTask;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanState;
use App\Services\AI\Tools\ToolTurn;
use App\Services\Brain\Operator\Contracts\ToolModel;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** The integration and model chosen when the task started, with the usage counted like any Brain call. */
final class RoutedToolModel implements ToolModel
{
    public function __construct(private AiService $ai) {}

    public function turn(BrainOperatorTask $task, array $messages, array $tools, ?int $timeout = null): ToolTurn
    {
        $integration = AiIntegration::find($task->ai_integration_id);

        if (! $integration?->isUsable()) {
            // The plan can say why
            throw ($integration?->isChatGptPlan() ? PlanState::obstacle() : null)
                ?? new RuntimeException('The AI integration of this task cannot be used.');
        }

        $started = hrtime(true);

        $turn = $this->ai->generateWithTools((string) $task->system_prompt, $messages, $tools, $integration, array_filter([
            'model' => $task->model,
            'timeout' => $timeout,
            'num_ctx' => (int) config('netsendo.brain_tools.operator.ollama_num_ctx'),
        ]));

        $this->count($task, $turn, intdiv(hrtime(true) - $started, 1_000_000));

        return $turn;
    }

    /** The answer is paid for already, so a failed count must not lose it. */
    private function count(BrainOperatorTask $task, ToolTurn $turn, int $milliseconds): void
    {
        $tokens = $turn->tokensInput + $turn->tokensOutput;

        if ($tokens <= 0) {
            return;
        }

        try {
            // Only for the day: the operator has its own limit, task_tokens
            AiBrainSettings::getForUser($task->user_id)->countTokensUsed($tokens);

            AiExecutionLog::logSuccess(
                $task->user_id, 'operator', 'operator_turn', ['task_id' => $task->id], [],
                $turn->tokensInput, $turn->tokensOutput, $turn->model, $milliseconds,
            );
        } catch (Throwable $e) {
            Log::warning('Brain operator: the usage of a model turn was not counted', [
                'task_id' => $task->id, 'exception' => $e::class,
            ]);
        }
    }
}
