<?php

namespace App\Services\Brain\Operator;

use App\Jobs\ContinueOperatorTask;
use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorSettings;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Models\User;
use App\Services\AI\ChatGptPlan\PlanException;
use App\Services\AI\ChatGptPlan\PlanState;
use App\Services\AI\Tools\ToolCall;
use App\Services\AI\Tools\ToolCallingUnsupported;
use App\Services\AI\Tools\ToolRequestTimedOut;
use App\Services\AI\Tools\ToolTurn;
use App\Services\Brain\ConversationManager;
use App\Services\Brain\Operator\Contracts\ToolModel;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Projects\CurrentProject;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One request of the owner, from the first question to the model to the final answer.
 *
 * Only the run that holds the lock of the task writes its transcript. Results of calls are kept in
 * the call records and enter the transcript together, once every call of the model's turn has one:
 * that way an interrupted run can be taken up again, and a decision of the owner that comes while
 * the task works is not lost.
 *
 * Nothing is saved once the task is over: save() locks the row and looks first.
 */
final class OperatorRunner
{
    /** What the model reads for a call that may have been made before a run broke off */
    public const INTERRUPTED = 'interrupted, outcome unknown';

    public const DRY_RUN = 'dry run, not executed';

    /** A run longer than this goes on in another job, well before the timeout of ContinueOperatorTask */
    private const RUN_SECONDS = 420;

    /** Longer than any run, so that a lock never ends under one; a killed run leaves it for this long */
    private const LOCK_SECONDS = 900;

    /** An erasure or a decision can lock the same rows; the one that loses is run again */
    private const ATTEMPTS = 3;

    private const HISTORY_MESSAGES = 6;

    private const HISTORY_CHARS = 1000;

    /** Bytes the summary column holds, with some room */
    private const SUMMARY_BYTES = 60_000;

    private const LIMITS = [
        'rounds' => 'the number of steps',
        'calls' => 'the number of tool calls',
        'time' => 'the working time',
        'tokens' => 'the number of tokens',
    ];

    // How a run leaves a task
    private const OVER = 'over';

    private const WAITS = 'waits';

    private const HAND_OVER = 'hand_over';

    /** Since when the work has not been added to work_ms */
    private int $countedUntil = 0;

    public function __construct(
        private ToolModel $model,
        private ToolboxBuilder $toolboxes,
        private CallGate $gate,
        private CallExecutor $executor,
        private OperatorAvailability $availability,
        private DailyCounters $counters,
        private ConversationManager $conversations,
        private CallPresenter $presenter,
    ) {}

    /**
     * Stores a new task; advance() works on it.
     *
     * @param  list<array{role: string, content: string}>  $history  of the conversation, oldest first,
     *                                                               without the request itself
     *
     * @throws OperatorRefused
     */
    public function start(User $owner, ?AiConversation $conversation, string $instruction, array $history = []): BrainOperatorTask
    {
        $reason = $this->availability->reason($owner, OperatorAvailability::PANEL_CHANNEL);

        if ($reason !== null) {
            throw new OperatorRefused($reason);
        }

        $settings = BrainOperatorSettings::forOwner($owner->id);

        if ($this->counters->used($owner->id, 'tasks') >= $settings->limit('daily_tasks')) {
            throw new OperatorRefused('daily_limit');
        }

        $brain = AiBrainSettings::getForUser($owner->id);
        [$integration, $model] = $brain->aiFor('tools');

        if ($integration === null) {
            throw new OperatorRefused('no_model', PlanState::obstacle());
        }

        $task = new BrainOperatorTask([
            'user_id' => $owner->id,
            'ai_conversation_id' => $conversation?->id,
            // Set here and not on saving: the system text below is written from it
            'brain_project_id' => CurrentProject::liveId(),
            'mode' => $settings->mode(),
            'dry_run' => $brain->isDryRun(),
            'status' => TaskStatus::Running,
            'instruction' => $instruction,
            'transcript' => [['role' => 'user', 'text' => $this->request($instruction, $history)]],
            'tool_scope' => $this->toolboxes->forChat($owner)->toArray(),
            'ai_integration_id' => $integration->id,
            // Written down, so that a new default model does not come in halfway
            'model' => $model ?? $integration->default_model,
            'last_progress_at' => now(),
        ]);
        $task->system_prompt = OperatorPrompt::system($owner, $task);
        $task->save();

        return $task;
    }

    /**
     * Works until the task is over, waits for the owner or the time is up; then it goes on in the
     * queue. Does nothing when the task does not run or another run works on it.
     *
     * @param  ?int  $seconds  that a request can give; null in the queue
     */
    public function advance(BrainOperatorTask $task, ?int $seconds = null): BrainOperatorTask
    {
        return CurrentProject::runId($task->brain_project_id, fn () => $this->workOn($task, $seconds));
    }

    /** The work of advance(), in the project of the task. */
    private function workOn(BrainOperatorTask $task, ?int $seconds): BrainOperatorTask
    {
        $deadline = hrtime(true) + min($seconds ?? self::RUN_SECONDS, self::RUN_SECONDS) * 1_000_000_000;
        $timeout = $seconds === null ? null : $seconds + 15;

        do {
            $lock = Cache::lock("operator-task:{$task->id}", self::LOCK_SECONDS);

            if (! $lock->get()) {
                break;
            }

            try {
                $end = $this->run($task, $deadline, $timeout);
            } finally {
                $lock->release();
            }

            $stored = $task->fresh();

            // The lock is free by now, or the job could find it taken and give up
            if ($end === self::HAND_OVER) {
                ContinueOperatorTask::dispatch($task->id)->afterCommit();
            }

            // The last decision can come between the save and the release. Its job found the lock
            // taken, so this run goes on in its place
        } while ($end === self::WAITS && $stored?->status === TaskStatus::Running);

        return $task->fresh() ?? $task;
    }

    /**
     * Ends a task that runs or waits, without an answer, and says so in the conversation. A task
     * that is over stays as it is.
     *
     * @param  CallOutcome  $pending  what becomes of the calls that wait: Expired, or Rejected when
     *                                the owner stopped the task
     * @param  ?string  $summary  what to say instead of the usual text of the reason, in the owner's language
     */
    public function end(
        BrainOperatorTask $task,
        TaskStatus $status,
        string $reason,
        CallOutcome $pending = CallOutcome::Expired,
        ?string $summary = null,
    ): BrainOperatorTask {
        $this->finish($task, $status, $reason, $pending, summary: $summary);

        return $task->fresh() ?? $task;
    }

    /** Ends a running task as interrupted, unless it has made progress since that moment. */
    public function endStale(BrainOperatorTask $task, CarbonInterface $since): bool
    {
        return $this->finish($task, TaskStatus::Failed, 'interrupted', CallOutcome::Expired, $since);
    }

    private function finish(
        BrainOperatorTask $task,
        TaskStatus $status,
        string $reason,
        CallOutcome $pending,
        ?CarbonInterface $staleSince = null,
        ?string $summary = null,
    ): bool {
        return DB::transaction(function () use ($task, $status, $reason, $pending, $staleSince, $summary) {
            $row = BrainOperatorTask::whereKey($task->id)->lockForUpdate()->first();

            if (! in_array($row?->status, [TaskStatus::Running, TaskStatus::Waiting], true)
                || ($staleSince !== null && ($row->status !== TaskStatus::Running || $row->last_progress_at >= $staleSince))) {
                return false;
            }

            $row->update([
                'status' => $status, 'stop_reason' => $reason, 'finished_at' => now(),
                ...($summary !== null ? ['summary' => $summary] : []),
            ]);

            // Locked, and asked for again in the update: an erasure ends tasks inside its own
            // transaction, whose snapshot can still show a call as pending that has been approved.
            // The outcome is looked at here and not in the locking read: by the index on it MySQL
            // would lock calls of other tasks, in the opposite order to a decision about them
            $waiting = $row->calls()->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (BrainToolCall $call) => $call->outcome === CallOutcome::Pending);
            BrainToolCall::whereKey($waiting->modelKeys())
                ->where('outcome', CallOutcome::Pending)
                ->update(['outcome' => $pending]);

            if ($pending === CallOutcome::Rejected) {
                $this->note($waiting, 'task stopped by the owner');
            }

            // Afterwards, so that a message that cannot be stored does not keep the task open
            DB::afterCommit(fn () => $this->sayItEnded($row, $reason));

            return true;
        }, self::ATTEMPTS);
    }

    /** @param  Collection<int, BrainToolCall>  $calls */
    private function note(Collection $calls, string $text): void
    {
        foreach ($calls as $call) {
            try {
                // Through the model, which keeps the hashes of the content
                $call->update(['note' => $text]);
            } catch (DecryptException) {
                // An unreadable call is closed without a note
            }
        }
    }

    /** One sentence for the owner, without anything of the task. */
    private function sayItEnded(BrainOperatorTask $task, string $reason): void
    {
        try {
            $conversation = $task->conversation()->first();

            if ($conversation === null) {
                return;
            }

            $language = AiBrainSettings::getForUser($task->user_id)->resolveLanguage($task->user);
            $key = "brain.operator.ended.{$reason}";

            $this->conversations->addAssistantMessage(
                $conversation,
                $task->summary ?? __(Lang::has($key, $language) ? $key : 'brain.operator.ended.other', [], $language),
                ['operator_task_id' => $task->id],
            )->update(['tool_calls' => $this->rows($task)]);
        } catch (Throwable $e) {
            Log::error('Brain operator: the end of a task could not be told', ['task_id' => $task->id, 'exception' => $e::class]);
        }
    }

    /**
     * Gives a call that was let through, but has no result, an error as its result. Without one
     * the model could not go on.
     */
    public function closeCall(BrainToolCall $call, string $text): void
    {
        DB::transaction(function () use ($call, $text) {
            $task = BrainOperatorTask::whereKey($call->brain_operator_task_id)->lockForUpdate()->first();
            $row = BrainToolCall::whereKey($call->id)->lockForUpdate()->first();

            if (in_array($task?->status, [TaskStatus::Running, TaskStatus::Waiting], true)
                && $row !== null
                && $row->outcome !== CallOutcome::Pending
                && $row->content_pruned_at === null
                && ! self::hasResult($row)) {
                $row->fill(['result' => $text, 'is_error' => true])->save();
            }
        }, self::ATTEMPTS);
    }

    /** @param  list<array{role: string, content: string}>  $history */
    private function request(string $instruction, array $history): string
    {
        $said = array_filter($history, fn (array $message) => in_array($message['role'], ['user', 'assistant'], true));

        if ($said === []) {
            return $instruction;
        }

        $lines = array_map(
            fn (array $message) => ucfirst($message['role']).': '.mb_substr((string) $message['content'], 0, self::HISTORY_CHARS),
            array_slice($said, -self::HISTORY_MESSAGES),
        );

        return "Conversation so far:\n".implode("\n", $lines)."\n\nRequest:\n{$instruction}";
    }

    /** Whatever goes wrong, the task gets a status. */
    private function run(BrainOperatorTask $task, int $deadline, ?int $timeout): string
    {
        $this->countedUntil = hrtime(true);

        try {
            return $this->work($task, $deadline, $timeout);
        } catch (Throwable $e) {
            // Errors of the model and of the tools are handled where they happen. What is left is
            // the storage, and its message can repeat the content
            Log::error('Brain operator: a task could not be saved', [
                'task_id' => $task->id, 'exception' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);
        }

        try {
            $this->end($task, TaskStatus::Failed, 'save_failed');
        } catch (Throwable $e) {
            // brain:operator-tend ends it later
            Log::error('Brain operator: a failed task could not be ended', ['task_id' => $task->id, 'exception' => $e::class]);
        }

        return self::OVER;
    }

    private function work(BrainOperatorTask $task, int $deadline, ?int $timeout): string
    {
        while ($this->save($task, fn () => null)) {
            $obstacle = $this->availability->reason($task->user, OperatorAvailability::PANEL_CHANNEL);

            // Tools switched off since the start are refused one by one, and the model can say so
            if ($obstacle !== null && $obstacle !== 'no_tools') {
                $this->end($task, TaskStatus::Stopped, $obstacle);

                return self::OVER;
            }

            $toolbox = Toolbox::fromArray($task->tool_scope);
            $last = $task->transcript[array_key_last($task->transcript)];

            if ($last['role'] === 'assistant') {
                $end = $this->finishTurn($task, $toolbox, $last['calls'], $deadline);

                if ($end !== null) {
                    return $end;
                }

                continue;
            }

            if (hrtime(true) >= $deadline) {
                return self::HAND_OVER;
            }

            $limit = $this->reachedLimit($task);

            if ($limit !== null) {
                return $this->summarise($task, $toolbox, $limit, $timeout);
            }

            try {
                $turn = $this->model->turn($task, $task->transcript, $toolbox->specs(), $timeout);
            } catch (Throwable $e) {
                if ($this->canWaitLonger($e, $timeout)) {
                    return $this->handOver($task);
                }

                $this->logModelError($task, $e);
                $this->end(
                    $task,
                    TaskStatus::Failed,
                    $e instanceof ToolCallingUnsupported ? 'model_without_tools' : 'model_error',
                    summary: $this->planSentence($task, $e),
                );

                return self::OVER;
            }

            if ($turn->calls === []) {
                $this->complete($task, $turn, match (true) {
                    $turn->text === null => 'empty_answer',
                    $turn->cutOff => 'answer_cut',
                    default => null,
                });

                return self::OVER;
            }

            $this->save($task, fn () => $this->addTurn($task, $turn));
        }

        return self::OVER;
    }

    /**
     * Makes the calls of the model's last turn that have no result yet and puts the results into
     * the transcript. The nth record of the round belongs to the nth call: ids of calls repeat.
     *
     * @param  list<array<string, mixed>>  $calls
     * @return ?string how the run ends, or null when it goes on
     */
    private function finishTurn(BrainOperatorTask $task, Toolbox $toolbox, array $calls, int $deadline): ?string
    {
        $records = $this->recordsOfRound($task)->get()->all();
        $settings = BrainOperatorSettings::forOwner($task->user_id);
        $limit = $settings->limit('task_calls');

        foreach ($calls as $i => $call) {
            $record = $records[$i] ?? null;

            if ($record === null && $i >= $limit) {
                break;
            }

            // An approved call is made by whoever approved it
            if ($record !== null && ($record->outcome !== CallOutcome::Auto || self::hasResult($record))) {
                continue;
            }

            // Only a read can be made a second time without harm
            if ($record !== null && $record->level !== ToolLevel::Read) {
                $this->closeCall($record, self::INTERRUPTED);

                continue;
            }

            // The calls left get no record, only a result that says why
            if ($this->workingTimeIsUp($task, $settings)) {
                break;
            }

            if (hrtime(true) >= $deadline) {
                return self::HAND_OVER;
            }

            if (! $this->makeCall($task, $toolbox, $call, $record)) {
                return self::OVER;
            }
        }

        $waits = false;

        $saved = $this->save($task, function () use ($task, $calls, $limit, &$waits) {
            // Locked, so that an erasure does not empty a result while it is being copied
            $records = $this->recordsOfRound($task)->lockForUpdate()->get()->all();

            foreach ($records as $record) {
                if ($record->outcome === CallOutcome::Pending
                    || ($record->outcome === CallOutcome::Approved && ! self::hasResult($record))) {
                    $waits = true;
                    $task->status = TaskStatus::Waiting;

                    return;
                }
            }

            $results = array_map(fn (array $call, ?BrainToolCall $record, int $i) => [
                'role' => 'tool',
                'call_id' => $call['id'],
                'name' => $call['name'],
                'text' => match (true) {
                    $record !== null => $record->result ?? self::INTERRUPTED,
                    $i >= $limit => 'too many calls in one turn',
                    default => 'the working time of this task is used up, the call was not made',
                },
                'is_error' => $record === null || $record->result === null || $record->is_error,
            ], $calls, array_pad($records, count($calls), null), array_keys($calls));

            $task->transcript = [...$task->transcript, ...$results];
        });

        return match (true) {
            ! $saved => self::OVER,
            $waits => self::WAITS,
            default => null,
        };
    }

    /**
     * Decides about one call, writes it down and, if it may be made, makes it.
     *
     * @param  array<string, mixed>  $call
     * @param  ?BrainToolCall  $record  of a read that was interrupted
     * @return bool false when the task is over
     */
    private function makeCall(BrainOperatorTask $task, Toolbox $toolbox, array $call, ?BrainToolCall $record): bool
    {
        $asked = new ToolCall($call['id'], $call['name'], $call['arguments'], $call['invalid'] ?? null);
        $tool = $toolbox->resolve($asked->name);
        $record ??= new BrainToolCall;

        // The record is there before the call is made, so that no interruption leads to a second one
        $saved = $this->save($task, function () use ($task, $asked, $tool, $record) {
            $decision = $this->gate->decide($task, $tool, $asked);
            $stored = $tool?->connectionToolId ? BrainConnectionTool::find($tool->connectionToolId) : null;

            $record->fill([
                'brain_operator_task_id' => $task->id,
                'user_id' => $task->user_id,
                'brain_connection_id' => $stored?->brain_connection_id,
                'brain_connection_tool_id' => $stored?->id,
                'tool_name' => mb_substr($tool->label ?? $asked->name, 0, 191),
                'model_name' => mb_substr($asked->name, 0, 64),
                'internal' => $tool?->kind === ResolvedTool::INTERNAL,
                'level' => $stored->level ?? $tool->level ?? ToolLevel::Off,
                'provider_call_id' => mb_substr($asked->id, 0, 191),
                'round' => $task->rounds,
                'arguments' => $asked->arguments,
                'outside_base' => $decision->outsideBase,
                ...match ($decision->kind) {
                    Decision::EXECUTE => ['outcome' => CallOutcome::Auto],
                    Decision::DRY_RUN => ['outcome' => CallOutcome::DryRun, 'result' => self::DRY_RUN],
                    Decision::ASK => [
                        'outcome' => CallOutcome::Pending,
                        'expires_at' => now()->addHours(BrainOperatorSettings::forOwner($task->user_id)->limit('approval_hours')),
                    ],
                    Decision::REFUSE => [
                        'outcome' => CallOutcome::Refused,
                        'refusal_reason' => $decision->reason,
                        'result' => $decision->message,
                        'is_error' => true,
                    ],
                },
            ])->save();

            if (in_array($record->outcome, [CallOutcome::Auto, CallOutcome::DryRun], true)) {
                $task->calls_count++;
            }
        });

        if ($saved && $record->outcome === CallOutcome::Auto) {
            $result = $this->executor->run($record, $tool);
            // Does nothing when the result is stored, which is the rule
            $this->closeCall($record, $result->text);
        }

        return $saved;
    }

    /** @return ?string which limit of a task is used up */
    private function reachedLimit(BrainOperatorTask $task): ?string
    {
        $settings = BrainOperatorSettings::forOwner($task->user_id);

        return match (true) {
            $task->rounds >= $settings->limit('task_rounds') => 'rounds',
            // Only when it stood in the way: a task may use its last call and then answer
            $this->recordsOfRound($task)->where('refusal_reason', 'task_limit')->exists() => 'calls',
            $this->workingTimeIsUp($task, $settings) => 'time',
            $task->tokens_input + $task->tokens_output >= $settings->limit('task_tokens') => 'tokens',
            default => null,
        };
    }

    /** With the work of this run that is not in work_ms yet */
    private function workingTimeIsUp(BrainOperatorTask $task, BrainOperatorSettings $settings): bool
    {
        $worked = $task->work_ms + intdiv(hrtime(true) - $this->countedUntil, 1_000_000);

        return $worked >= $settings->limit('task_minutes') * 60_000;
    }

    /** A request has less time for the model than the queue. Nothing was executed, so it can be asked again. */
    private function canWaitLonger(Throwable $e, ?int $timeout): bool
    {
        return $e instanceof ToolRequestTimedOut && $timeout !== null;
    }

    private function handOver(BrainOperatorTask $task): string
    {
        // Counts the time the model took
        return $this->save($task, fn () => null) ? self::HAND_OVER : self::OVER;
    }

    /**
     * One last request. It keeps the system text and the tools, which some models insist on. When it
     * brings no summary, the records of the calls say what was done; calls it asks for are not made.
     */
    private function summarise(BrainOperatorTask $task, Toolbox $toolbox, string $limit, ?int $timeout): string
    {
        $question = ['role' => 'user', 'text' => 'This task has reached its limit of '.self::LIMITS[$limit].'. Do not call any tool. '
            .'In the language of my request, tell me briefly what was done and what was not.'];

        try {
            $turn = $this->model->turn($task, [...$task->transcript, $question], $toolbox->specs(), $timeout);
        } catch (Throwable $e) {
            if ($this->canWaitLonger($e, $timeout)) {
                return $this->handOver($task);
            }

            $this->logModelError($task, $e);
            $turn = null;
        }

        $this->complete($task, $turn, $limit, $question);

        return self::OVER;
    }

    /**
     * Ends the task with its answer, which goes into the conversation in the same transaction:
     * neither is there without the other.
     *
     * @param  ?ToolTurn  $turn  one with calls is no answer: only its tokens count
     * @param  ?array<string, mixed>  $question  that the turn answers, if it is not in the transcript
     */
    private function complete(BrainOperatorTask $task, ?ToolTurn $turn, ?string $reason, ?array $question = null): void
    {
        $this->save($task, function () use ($task, $turn, $reason, $question) {
            $answers = $turn?->calls === [];

            if ($turn !== null) {
                $this->addTokens($task, $turn);
            }

            if ($answers) {
                $task->transcript = [...$task->transcript, ...($question ? [$question] : []), $this->message($turn)];
            }

            $answer = ($answers ? $turn->text : null) ?? $this->fromRecords($task);

            $task->fill([
                'status' => TaskStatus::Completed,
                'stop_reason' => $reason,
                'summary' => mb_strcut($answer, 0, self::SUMMARY_BYTES, 'UTF-8'),
                'finished_at' => now(),
            ]);

            $conversation = $task->conversation()->first();

            if ($conversation !== null) {
                $this->conversations->addAssistantMessage(
                    $conversation, $answer, ['operator_task_id' => $task->id],
                    $task->tokens_input, $task->tokens_output, $task->usageModel(),
                )->update(['tool_calls' => $this->rows($task)]);
            }
        });
    }

    /** @return list<array<string, mixed>> the calls of a task, for the message that ends it */
    private function rows(BrainOperatorTask $task): array
    {
        return $task->calls()->orderBy('id')->get()->map($this->presenter->row(...))->all();
    }

    /** What was done, in the language of the owner, when the model has not said it. */
    private function fromRecords(BrainOperatorTask $task): string
    {
        $language = AiBrainSettings::getForUser($task->user_id)->resolveLanguage($task->user);
        $say = fn (string $key) => __("brain.operator.log.{$key}", [], $language);

        $lines = $task->calls()->orderBy('id')->get()->map(fn (BrainToolCall $call) => "- {$call->tool_name}: ".$say(match (true) {
            ! in_array($call->outcome, [CallOutcome::Auto, CallOutcome::Approved], true) => $call->outcome->value,
            $call->executed_at === null => 'unknown',
            $call->is_error => 'error',
            default => 'done',
        }));

        return $lines->isEmpty() ? $say('nothing') : $say('intro')."\n".$lines->implode("\n");
    }

    private function addTurn(BrainOperatorTask $task, ToolTurn $turn): void
    {
        $task->transcript = [...$task->transcript, $this->message($turn)];
        $task->rounds++;
        $this->addTokens($task, $turn);
    }

    private function addTokens(BrainOperatorTask $task, ToolTurn $turn): void
    {
        $task->tokens_input += $turn->tokensInput;
        $task->tokens_output += $turn->tokensOutput;
    }

    /** @return array<string, mixed> */
    private function message(ToolTurn $turn): array
    {
        return [
            'role' => 'assistant',
            'text' => $turn->text,
            'calls' => array_map(fn (ToolCall $call) => [
                'id' => $call->id, 'name' => $call->name, 'arguments' => $call->arguments,
            ] + ($call->invalid === null ? [] : ['invalid' => $call->invalid]), $turn->calls),
            'provider' => $turn->provider,
            'raw' => $turn->raw,
        ];
    }

    private function recordsOfRound(BrainOperatorTask $task): HasMany
    {
        return $task->calls()->where('round', $task->rounds)->orderBy('id');
    }

    private static function hasResult(BrainToolCall $record): bool
    {
        return $record->executed_at !== null || $record->result !== null;
    }

    /**
     * Changes the task as it is stored now, if it still runs and its content is all there.
     *
     * @param  Closure(): void  $change  to $task, which holds the stored row by then
     * @return bool false when the task is over; nothing was changed
     */
    private function save(BrainOperatorTask $task, Closure $change): bool
    {
        return DB::transaction(function () use ($task, $change) {
            $row = BrainOperatorTask::whereKey($task->id)->lockForUpdate()->first();

            if ($row?->status !== TaskStatus::Running) {
                return false;
            }

            // A result was erased after the transcript took it over: the transcript has to go too
            if ($row->transcript === null || $row->calls()->whereNotNull('content_pruned_at')->exists()) {
                $this->end($row, TaskStatus::Stopped, $row->transcript === null ? 'content_removed' : 'person_erased');
                BrainOperatorTask::whereKey($row->id)->update(BrainOperatorTask::withoutContent());

                return false;
            }

            $task->setRawAttributes($row->getAttributes(), true);
            $change();

            $now = hrtime(true);
            $task->work_ms += intdiv($now - $this->countedUntil, 1_000_000);
            $this->countedUntil = $now;
            $task->last_progress_at = now();
            $task->save();

            return true;
        });
    }

    /** What the ChatGPT plan says about itself, for the owner of the task; null when another thing went wrong. */
    private function planSentence(BrainOperatorTask $task, Throwable $e): ?string
    {
        $refusal = $e instanceof PlanException ? $e : $e->getPrevious();

        return $refusal instanceof PlanException
            ? $refusal->speakTo($task->user, AiBrainSettings::getForUser($task->user_id)->resolveLanguage($task->user))->getMessage()
            : null;
    }

    private function logModelError(BrainOperatorTask $task, Throwable $e): void
    {
        // A provider can quote what it was sent
        $message = preg_replace('/[^\s"\'<>]+@[^\s"\'<>]+/u', '[address]', mb_scrub($e->getMessage(), 'UTF-8'));

        Log::warning('Brain operator: the model gave no answer', [
            'task_id' => $task->id,
            'integration_id' => $task->ai_integration_id,
            'model' => $task->model,
            'exception' => $e::class,
            'error' => mb_substr((string) $message, 0, 300),
        ]);
    }
}
