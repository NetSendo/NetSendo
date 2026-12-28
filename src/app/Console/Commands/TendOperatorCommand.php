<?php

namespace App\Console\Commands;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorDecisions;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use Illuminate\Console\Command;

/** Sees to it that no operator task waits or runs forever, whatever happened to its process. */
class TendOperatorCommand extends Command
{
    protected $signature = 'brain:operator-tend';

    protected $description = 'Expire unanswered tool calls and end interrupted operator tasks';

    public function handle(OperatorDecisions $decisions, OperatorRunner $runner): int
    {
        $staleSince = now()->subMinutes((int) config('netsendo.brain_tools.operator.stale_minutes'));
        $expired = $interrupted = 0;

        BrainToolCall::where('outcome', CallOutcome::Pending)->where('expires_at', '<=', now())
            ->eachById(function (BrainToolCall $call) use ($decisions, &$expired) {
                try {
                    $decisions->expire($call);
                    $expired++;
                } catch (OperatorRefused) {
                    // Decided a moment ago
                }
            });

        // Approved, but the request that was to make the call broke off
        BrainToolCall::where('outcome', CallOutcome::Approved)->whereNull('executed_at')->whereNull('result')
            ->where('decided_at', '<', $staleSince)
            ->whereHas('task', fn ($task) => $task->where('status', TaskStatus::Waiting))
            ->eachById(fn (BrainToolCall $call) => $runner->closeCall($call, OperatorRunner::INTERRUPTED));

        // A decision that broke off before it woke its task
        BrainOperatorTask::where('status', TaskStatus::Waiting)->select('id')
            ->eachById(fn (BrainOperatorTask $task) => $decisions->resume($task->id));

        BrainOperatorTask::where('status', TaskStatus::Running)->where('last_progress_at', '<', $staleSince)
            ->select('id')
            ->eachById(function (BrainOperatorTask $task) use ($runner, &$interrupted) {
                $runner->end($task, TaskStatus::Failed, 'interrupted');
                $interrupted++;
            });

        $this->info("Operator: expired {$expired} calls, ended {$interrupted} interrupted tasks.");

        return self::SUCCESS;
    }
}
