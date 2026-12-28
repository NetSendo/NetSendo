<?php

namespace App\Console\Commands;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\OperatorDecisions;
use App\Services\Brain\Operator\OperatorRefused;
use App\Services\Brain\Operator\OperatorRunner;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sees to it that no operator task waits or runs forever, whatever happened to its process. */
class TendOperatorCommand extends Command
{
    protected $signature = 'brain:operator-tend';

    protected $description = 'Expire unanswered tool calls and end interrupted operator tasks';

    public function handle(OperatorDecisions $decisions, OperatorRunner $runner): int
    {
        $staleSince = now()->subMinutes((int) config('netsendo.brain_tools.operator.stale_minutes'));
        $expired = $interrupted = 0;

        // A call that cannot be read or saved would wait forever, so its task ends
        $giveUp = fn (BrainToolCall $call) => $call->task && $runner->end($call->task, TaskStatus::Failed, 'save_failed');

        $this->eachRow(
            BrainToolCall::where('outcome', CallOutcome::Pending)->where('expires_at', '<=', now()),
            function (BrainToolCall $call) use ($decisions, &$expired) {
                try {
                    $decisions->expire($call);
                    $expired++;
                } catch (OperatorRefused) {
                    // Decided a moment ago
                }
            },
            $giveUp,
        );

        // Approved, but the request that was to make the call broke off
        $this->eachRow(
            BrainToolCall::where('outcome', CallOutcome::Approved)->whereNull('executed_at')->whereNull('result')
                ->where('decided_at', '<', $staleSince)
                ->whereHas('task', fn ($task) => $task->where('status', TaskStatus::Waiting)),
            fn (BrainToolCall $call) => $runner->closeCall($call, OperatorRunner::INTERRUPTED),
            $giveUp,
        );

        // A decision that broke off before it woke its task
        $this->eachRow(
            BrainOperatorTask::where('status', TaskStatus::Waiting)->select('id'),
            fn (BrainOperatorTask $task) => $decisions->resume($task->id),
        );

        $this->eachRow(
            BrainOperatorTask::where('status', TaskStatus::Running)->where('last_progress_at', '<', $staleSince)->select('id'),
            function (BrainOperatorTask $task) use ($runner, $staleSince, &$interrupted) {
                $interrupted += (int) $runner->endStale($task, $staleSince);
            },
        );

        $this->info("Operator: expired {$expired} calls, ended {$interrupted} interrupted tasks.");

        return self::SUCCESS;
    }

    /**
     * One bad row must not hold up the others: this command is the only thing that ends them.
     *
     * @param  Closure(BrainToolCall|BrainOperatorTask): mixed  $do
     * @param  ?Closure(BrainToolCall): mixed  $giveUp  when $do fails
     */
    private function eachRow(Builder $rows, Closure $do, ?Closure $giveUp = null): void
    {
        $rows->eachById(function (Model $row) use ($do, $giveUp) {
            try {
                $do($row);
            } catch (Throwable $e) {
                $this->logFailure($row, $e);

                try {
                    $giveUp && $giveUp($row);
                } catch (Throwable $e) {
                    $this->logFailure($row, $e);
                }
            }
        });
    }

    /** Without the message, which can repeat the content */
    private function logFailure(Model $row, Throwable $e): void
    {
        Log::error('Brain operator: a row could not be tended', [
            'table' => $row->getTable(), 'id' => $row->getKey(), 'exception' => $e::class,
        ]);
    }
}
