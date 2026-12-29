<?php

namespace Tests\Feature\Brain\Operator\Concerns;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\User;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;

/** Operator tasks and tool calls as the operator stores them. */
trait MakesOperatorRecords
{
    protected function operatorTask(User $owner, array $attributes = []): BrainOperatorTask
    {
        return BrainOperatorTask::forceCreate([
            'user_id' => $owner->id,
            'mode' => OperatorMode::Approval,
            'status' => TaskStatus::Completed,
            'system_prompt' => 'You are the operator.',
            'instruction' => 'Check the mailbox',
            'transcript' => [['role' => 'user', 'content' => 'Check the mailbox']],
            'tool_scope' => [['name' => 'c1_list']],
            'summary' => 'Two messages',
            ...$attributes,
        ]);
    }

    protected function toolCall(BrainOperatorTask $task, array $attributes = []): BrainToolCall
    {
        return BrainToolCall::forceCreate([
            'brain_operator_task_id' => $task->id,
            'user_id' => $task->user_id,
            'tool_name' => 'Mail · list',
            'model_name' => 'c1_list',
            'level' => ToolLevel::Read,
            'provider_call_id' => 'call_1',
            'round' => 1,
            'arguments' => ['folder' => 'inbox'],
            'result' => 'Two messages',
            'outcome' => CallOutcome::Auto,
            ...$attributes,
        ]);
    }
}
