<?php

namespace App\Services\Brain\Operator;

use App\Jobs\ContinueOperatorTask;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\User;
use App\Services\AI\Tools\ToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Projects\CurrentProject;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What becomes of a call that waits for the owner. The first decision counts; a later one throws
 * OperatorRefused('already_decided') and does nothing. The task goes on in the queue once none of
 * its calls waits.
 */
final class OperatorDecisions
{
    /** An erasure can lock the same rows; the one of the two that loses is run again */
    private const ATTEMPTS = 3;

    private const EXPIRED = 'The owner did not decide in time. The call was not made.';

    public function __construct(
        private CallGate $gate,
        private CallExecutor $executor,
        private OperatorRunner $runner,
        private OperatorAvailability $availability,
    ) {}

    /**
     * Makes the call with the arguments the owner saw, if the rules still allow it. While the owner
     * keeps all tools stopped, the request stays as it is and can be approved later.
     *
     * @throws OperatorRefused
     */
    public function approve(BrainToolCall $call, User $owner): BrainToolCall
    {
        return $this->inProjectOf($call->brain_operator_task_id, fn () => $this->makeApproved($call, $owner));
    }

    private function makeApproved(BrainToolCall $call, User $owner): BrainToolCall
    {
        $this->ensureOwner($call, $owner);
        $this->ensureAvailable($owner);

        $claimed = $this->claim($call, function (BrainOperatorTask $task, BrainToolCall $row) use ($owner, &$tool) {
            $tool = null;

            if ($row->expires_at?->isPast() || $row->arguments === null) {
                return $this->expired();
            }

            $tool = Toolbox::fromArray($task->tool_scope)->resolve($row->model_name);
            $decision = $this->gate->decide($task, $tool, new ToolCall($row->provider_call_id, $row->model_name, $row->arguments));

            // Stopped since ensureAvailable() has looked
            if ($decision->reason === 'stopped') {
                throw new OperatorRefused('stopped');
            }

            return ['decided_by' => $owner->id, 'decided_at' => now()] + match ($decision->kind) {
                Decision::REFUSE => [
                    'outcome' => CallOutcome::Refused,
                    'refusal_reason' => $decision->reason,
                    'result' => $decision->message,
                    'is_error' => true,
                ],
                Decision::DRY_RUN => ['outcome' => CallOutcome::DryRun, 'result' => OperatorRunner::DRY_RUN],
                // The owner has just answered what ASK stands for
                Decision::EXECUTE, Decision::ASK => ['outcome' => CallOutcome::Approved, 'outside_base' => $decision->outsideBase],
            };
        });

        if ($claimed->outcome === CallOutcome::Approved) {
            $this->execute($claimed, $tool);
        }

        return $this->decided($claimed);
    }

    /** @throws OperatorRefused */
    public function reject(BrainToolCall $call, User $owner, ?string $note = null): BrainToolCall
    {
        $this->ensureOwner($call, $owner);
        $note = trim((string) $note);

        return $this->inProjectOf($call->brain_operator_task_id, fn () => $this->decided($this->claim($call, fn () => [
            'outcome' => CallOutcome::Rejected,
            'decided_by' => $owner->id,
            'decided_at' => now(),
            'note' => $note === '' ? null : $note,
            'result' => 'rejected by the owner'.($note === '' ? '' : ": {$note}"),
            'is_error' => true,
        ])));
    }

    /** @throws OperatorRefused */
    public function expire(BrainToolCall $call): BrainToolCall
    {
        return $this->decided($this->claim($call, fn () => $this->expired()));
    }

    /** Lets a task go on that waits for nothing any more. Does nothing to any other task. */
    public function resume(int $taskId): void
    {
        $this->inProjectOf($taskId, fn () => $this->wake($taskId));
    }

    private function wake(int $taskId): void
    {
        $goesOn = DB::transaction(function () use ($taskId) {
            $task = BrainOperatorTask::whereKey($taskId)->lockForUpdate()->first();

            if ($task?->status !== TaskStatus::Waiting || $task->calls()->where(
                fn ($open) => $open->where('outcome', CallOutcome::Pending)->orWhere(
                    // Approved a moment ago, and its result is still to come
                    fn ($made) => $made->where('outcome', CallOutcome::Approved)->whereNull('executed_at')->whereNull('result'),
                ),
            )->exists()) {
                return false;
            }

            return $task->update(['status' => TaskStatus::Running, 'last_progress_at' => now()]);
        }, self::ATTEMPTS);

        if ($goesOn) {
            ContinueOperatorTask::dispatch($taskId)->afterCommit();
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inProjectOf(int $taskId, Closure $work): mixed
    {
        // Only the one column: the content of a task is long and encrypted
        return CurrentProject::runId(BrainOperatorTask::whereKey($taskId)->value('brain_project_id'), $work);
    }

    private function ensureOwner(BrainToolCall $call, User $owner): void
    {
        if ($call->user_id !== $owner->id || ! $owner->isAdmin()) {
            throw new OperatorRefused('not_owner');
        }
    }

    /** Tools switched off are left to the gate, which refuses the call itself. */
    private function ensureAvailable(User $owner): void
    {
        $reason = $this->availability->reason($owner, OperatorAvailability::PANEL_CHANNEL);

        if (! in_array($reason, [null, 'no_tools'], true)) {
            throw new OperatorRefused($reason);
        }
    }

    /** @return array<string, mixed> */
    private function expired(): array
    {
        return ['outcome' => CallOutcome::Expired, 'result' => self::EXPIRED, 'is_error' => true];
    }

    /**
     * Takes a pending call for one decision.
     *
     * @param  Closure(BrainOperatorTask, BrainToolCall): array<string, mixed>  $decide  can run more than once; gives the
     *                                                                                   columns to write, the outcome among them
     */
    private function claim(BrainToolCall $call, Closure $decide): BrainToolCall
    {
        return DB::transaction(function () use ($call, $decide) {
            $task = BrainOperatorTask::whereKey($call->brain_operator_task_id)->lockForUpdate()->first();
            $row = BrainToolCall::find($call->id);

            if ($row?->outcome !== CallOutcome::Pending
                || ! in_array($task?->status, [TaskStatus::Running, TaskStatus::Waiting], true)) {
                throw new OperatorRefused('already_decided');
            }

            $columns = $decide($task, $row);

            $taken = BrainToolCall::whereKey($row->id)
                ->where('outcome', CallOutcome::Pending)
                ->update(['outcome' => $columns['outcome']]);

            if ($taken !== 1) {
                throw new OperatorRefused('already_decided');
            }

            $row->refresh();

            // Content would take away the mark by which the task finds out that it has to stop
            if ($row->content_pruned_at !== null) {
                $columns = array_diff_key($columns, array_flip(BrainToolCall::CONTENT));
            }

            $row->fill($columns)->save();

            if (in_array($row->outcome, [CallOutcome::Approved, CallOutcome::DryRun], true)) {
                $task->calls_count++;
            }

            $task->last_progress_at = now();
            $task->save();

            return $row;
        }, self::ATTEMPTS);
    }

    private function execute(BrainToolCall $call, ResolvedTool $tool): void
    {
        try {
            $result = $this->executor->run($call, $tool);
            // Does nothing when the result is stored, which is the rule
            $this->runner->closeCall($call, $result->text);
        } catch (Throwable $e) {
            // The call may have been made. Its message can repeat the content
            Log::error('Brain operator: the result of an approved call could not be saved', [
                'call_id' => $call->id, 'exception' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            $this->runner->end($call->task, TaskStatus::Failed, 'save_failed');
        }
    }

    private function decided(BrainToolCall $call): BrainToolCall
    {
        $this->resume($call->brain_operator_task_id);

        return $call->fresh() ?? $call;
    }
}
