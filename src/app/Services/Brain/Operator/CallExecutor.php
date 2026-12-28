<?php

namespace App\Services\Brain\Operator;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\TaskStatus;
use App\Services\Brain\Operator\Internal\InternalTools;
use App\Services\Brain\Tools\ConnectionClient;
use App\Services\Brain\Tools\Data\ToolCallResult;
use App\Services\Brain\Tools\Enums\ToolLevel;
use App\Services\Brain\Tools\Exceptions\ConnectionUnavailable;
use App\Services\Brain\Tools\Exceptions\LoginRequired;
use App\Services\Brain\Tools\Exceptions\ServerRefused;
use App\Services\Brain\Tools\Exceptions\ServerUnreachable;
use App\Services\Brain\Tools\Exceptions\ToolNotPermitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes one call that CallGate let through, with the arguments stored in its record, and stores what
 * came of it. A failure is a result too: the model reads a fixed sentence, never the exception.
 */
final class CallExecutor
{
    /** An erasure can lock the same rows; the one of the two that loses is run again */
    private const ATTEMPTS = 3;

    private const STOPPED = 'task stopped before the result was stored';

    public function __construct(
        private ConnectionClient $client,
        private InternalTools $internalTools,
        private CallGate $gate,
    ) {}

    /** The record must be saved already: it is read again before the call and before the result goes in. */
    public function run(BrainToolCall $record, ResolvedTool $tool): ToolCallResult
    {
        $executedAt = now();
        $started = hrtime(true);
        $attempts = 0;
        $refusal = null;

        try {
            do {
                $refusal = $this->refusal($record, $tool);
                $result = $refusal === null
                    ? $this->attempt($record, $tool, ++$attempts)
                    : new ToolCallResult($refusal->message, isError: true);
            } while ($result === null);
        } catch (Throwable $e) {
            $result = new ToolCallResult($this->explain($e, $record), isError: true);
        }

        // Without executed_at the call counts nowhere as made
        return $this->store($record, $this->fitted($result), $attempts === 0 ? [] : [
            'executed_at' => $executedAt,
            'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
        ], $attempts === 0 ? $refusal : null);
    }

    /**
     * Why the call may not be made, or made again, at this moment: time has passed since the
     * decision. Leaves the record as it is stored now, so that only stored arguments are used.
     */
    private function refusal(BrainToolCall $record, ResolvedTool $tool): ?Decision
    {
        $row = BrainToolCall::find($record->id);
        $record->setRawAttributes($row?->getAttributes() ?? $record->getAttributes(), true);

        if ($row === null || ! $this->goesOn(BrainOperatorTask::find($record->brain_operator_task_id), $record)) {
            return new Decision(Decision::REFUSE, 'task_ended', self::STOPPED);
        }

        // Emptied by an erasure or by its age, so nobody can say any more what was to be done
        if ($record->arguments === null) {
            return new Decision(Decision::REFUSE, 'arguments_gone', 'The arguments of this call are no longer stored.');
        }

        return $this->gate->toolRefusal($record->user_id, $tool);
    }

    /** @return ?ToolCallResult null when the call is to be made again */
    private function attempt(BrainToolCall $record, ResolvedTool $tool, int $attempt): ?ToolCallResult
    {
        if ($tool->kind === ResolvedTool::INTERNAL) {
            return new ToolCallResult($this->internalTools->find($tool->internalKey)->run($record->user, $record->arguments));
        }

        try {
            return $this->callServer($record, $tool);
        } catch (ServerUnreachable $e) {
            // Only a read is repeated: anything else may have taken effect without an answer
            if ($tool->level === ToolLevel::Read && $attempt === 1) {
                return null;
            }

            throw $e;
        }
    }

    private function callServer(BrainToolCall $record, ResolvedTool $tool): ToolCallResult
    {
        $stored = BrainConnectionTool::with('brainConnection')->find($tool->connectionToolId);
        $connection = $stored->brainConnection ?? throw new ConnectionUnavailable('The tool has just been removed.');
        $secrets = $this->secrets($connection);
        $result = $this->client->call($connection, $stored, $record->arguments, 'operator');

        // A server can repeat the login it was given, and the call may have renewed it
        $text = str_replace([...$secrets, ...$this->secrets($connection)], '[token]', $result->text);

        return new ToolCallResult($text, $result->truncated, $result->isError);
    }

    /** A call the owner approved is made while its task still waits. */
    private function goesOn(?BrainOperatorTask $task, BrainToolCall $record): bool
    {
        return $task?->status === TaskStatus::Running
            || ($task?->status === TaskStatus::Waiting && $record->outcome === CallOutcome::Approved);
    }

    /** @return string[] */
    private function secrets(BrainConnection $connection): array
    {
        return array_values(array_filter([
            $connection->access_token, $connection->refresh_token, $connection->oauth_client_secret,
        ]));
    }

    private function explain(Throwable $e, BrainToolCall $record): string
    {
        return match (true) {
            $e instanceof LoginRequired => 'The tool server requires a new login by the account owner.',
            $e instanceof ServerRefused => 'NetSendo does not connect to the address of this tool server.',
            $e instanceof ServerUnreachable => 'The tool server did not give a usable answer. The call may still have taken effect.',
            $e instanceof ConnectionUnavailable => 'This tool cannot be used now.',
            $e instanceof ToolNotPermitted => 'The tool server does not allow this tool with the current login.',
            default => $this->unexpected($e, $record),
        };
    }

    private function unexpected(Throwable $e, BrainToolCall $record): string
    {
        // Without the message, which can repeat the arguments
        Log::error('Brain operator: a tool call failed', [
            'call_id' => $record->id,
            'exception' => $e::class,
            'at' => basename($e->getFile()).':'.$e->getLine(),
        ]);

        return 'The tool failed because of an internal error.';
    }

    /** Readable text of at most the allowed length, with a mark where it was cut. */
    private function fitted(ToolCallResult $result): ToolCallResult
    {
        $limit = (int) config('netsendo.brain_tools.max_result_chars');
        $text = mb_scrub($result->text, 'UTF-8');
        $truncated = $result->truncated || mb_strlen($text) > $limit;

        if ($truncated) {
            $text = mb_substr($text, 0, $limit)."\n[result cut at {$limit} characters]";
        }

        return new ToolCallResult($text, $truncated, $result->isError);
    }

    /**
     * Stores the result if the task still goes on. When it was stopped meanwhile, only what $trace
     * says about the call is stored: an erasure may have emptied the record, and the result must not
     * bring back what was erased. A record that was emptied while the task goes on gets no result
     * either: it would take away the mark by which the task finds out that it has to stop.
     *
     * @param  array<string, mixed>  $trace  when the call was made, empty when it was not
     * @param  ?Decision  $refusal  why it was not made
     */
    private function store(BrainToolCall $record, ToolCallResult $result, array $trace, ?Decision $refusal): ToolCallResult
    {
        return DB::transaction(function () use ($record, $result, $trace, $refusal) {
            $task = BrainOperatorTask::whereKey($record->brain_operator_task_id)->lockForUpdate()->first();
            $row = BrainToolCall::find($record->id);

            if ($row === null) {
                return new ToolCallResult(self::STOPPED, isError: true);
            }

            // The hashes are made of the whole record, so it has to be as it is stored now
            $record->setRawAttributes($row->getAttributes(), true);

            if (! $this->goesOn($task, $record)) {
                $record->fill($trace + ['is_error' => true, 'result' => null, 'note' => self::STOPPED])->save();

                return new ToolCallResult(self::STOPPED, isError: true);
            }

            $record->fill($trace + [
                'is_error' => $result->isError,
                'result' => $record->content_pruned_at === null ? $result->text : null,
                'result_truncated' => $result->truncated,
                ...$refusal ? ['outcome' => CallOutcome::Refused, 'refusal_reason' => $refusal->reason] : [],
            ])->save();

            return $result;
        }, self::ATTEMPTS);
    }
}
