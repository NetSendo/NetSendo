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
    private const STOPPED = 'task stopped before the result was stored';

    public function __construct(
        private ConnectionClient $client,
        private InternalTools $internalTools,
    ) {}

    /** The record must be saved already: it is read again before the result goes in. */
    public function run(BrainToolCall $record, ResolvedTool $tool): ToolCallResult
    {
        // Emptied by an erasure or by its age, so nobody can say any more what was to be done
        if ($record->arguments === null) {
            return new ToolCallResult('The arguments of this call are no longer stored. The call was not made.', isError: true);
        }

        $executedAt = now();
        $started = hrtime(true);

        try {
            $result = $tool->kind === ResolvedTool::INTERNAL
                ? $this->runInternal($record, $tool)
                : $this->runExternal($record, $tool);
        } catch (Throwable $e) {
            $result = new ToolCallResult($this->explain($e, $record), isError: true);
        }

        return $this->store($record, $this->fitted($result), [
            'executed_at' => $executedAt,
            'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
        ]);
    }

    private function runInternal(BrainToolCall $record, ResolvedTool $tool): ToolCallResult
    {
        $internal = $this->internalTools->find((string) $tool->internalKey)
            ?? throw new ConnectionUnavailable('There is no such built-in tool.');

        return new ToolCallResult($internal->run($record->user, $record->arguments));
    }

    private function runExternal(BrainToolCall $record, ResolvedTool $tool): ToolCallResult
    {
        $stored = BrainConnectionTool::with('brainConnection')->find($tool->connectionToolId);
        $connection = $stored?->brainConnection;

        if ($connection === null || $connection->user_id !== $record->user_id) {
            throw new ConnectionUnavailable('The tool does not belong to this account.');
        }

        // The daily limits count by this level, and the owner may have changed it since the task started
        $record->update(['level' => $stored->level]);

        $secrets = $this->secrets($connection);

        // Only a read is repeated: anything else may have taken effect without an answer
        $result = retry(
            $stored->level === ToolLevel::Read ? 2 : 1,
            fn () => $this->client->call($connection, $stored, $record->arguments, 'operator'),
            0,
            fn (Throwable $e) => $e instanceof ServerUnreachable,
        );

        // A server can repeat the login it was given, and the call may have renewed it
        $text = str_replace([...$secrets, ...$this->secrets($connection)], '[token]', $result->text);

        return new ToolCallResult($text, $result->truncated, $result->isError);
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
     * Stores the result if the task still goes on. When it was stopped meanwhile, only the fact that
     * the call was made is stored: an erasure may have emptied the record, and the result must not
     * bring back what was erased.
     *
     * @param  array<string, mixed>  $trace
     */
    private function store(BrainToolCall $record, ToolCallResult $result, array $trace): ToolCallResult
    {
        return DB::transaction(function () use ($record, $result, $trace) {
            $task = BrainOperatorTask::whereKey($record->brain_operator_task_id)->lockForUpdate()->first();
            $row = BrainToolCall::find($record->id);

            if ($row === null) {
                return new ToolCallResult(self::STOPPED, isError: true);
            }

            // The hashes are made of the whole record, so it has to be as it is stored now
            $record->setRawAttributes($row->getAttributes(), true);

            // A call the owner approved is made while its task still waits
            $goesOn = $task?->status === TaskStatus::Running
                || ($task?->status === TaskStatus::Waiting && $record->outcome === CallOutcome::Approved);

            if (! $goesOn) {
                $record->fill($trace + ['is_error' => true, 'result' => null, 'note' => self::STOPPED])->save();

                return new ToolCallResult(self::STOPPED, isError: true);
            }

            $record->fill($trace + [
                'is_error' => $result->isError,
                'result' => $result->text,
                'result_truncated' => $result->truncated,
            ])->save();

            return $result;
        });
    }
}
