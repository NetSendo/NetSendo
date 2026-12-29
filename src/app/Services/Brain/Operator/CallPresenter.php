<?php

namespace App\Services\Brain\Operator;

use App\Models\BrainOperatorTask;
use App\Models\BrainToolCall;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the panel is given of the operator's tasks and calls. Every field is named here: a task also
 * holds what the model was told, and a connection its tokens.
 */
final class CallPresenter
{
    /** What card() reads besides the call itself, for queries of several calls */
    public const RELATIONS = ['connection', 'connectionTool'];

    /** Of a result, where several calls are shown: the page asks for a task every few seconds */
    private const PREVIEW_CHARS = 2000;

    /** @return array<string, mixed> with the arguments and the whole result, so for the account owner only */
    public function card(BrainToolCall $call): array
    {
        $arguments = $this->readable($call, 'arguments');

        return [
            'id' => $call->id,
            'task_id' => $call->brain_operator_task_id,
            'label' => $call->tool_name,
            // Null for a tool of NetSendo itself, and once the connection is deleted
            'connection' => $call->connection?->name,
            'tool' => $call->connectionTool->name ?? $call->model_name,
            'level' => $call->level->value,
            'outcome' => $call->outcome->value,
            'refusal_reason' => $call->refusal_reason,
            // An object also when it is empty
            'arguments' => $arguments === null ? null : (object) $arguments,
            'result' => $this->readable($call, 'result'),
            'result_truncated' => $call->result_truncated,
            'is_error' => $call->is_error,
            'outside_base' => $call->outside_base,
            'note' => $call->note,
            'created_at' => $call->created_at?->toIso8601String(),
            'executed_at' => $call->executed_at?->toIso8601String(),
            'expires_at' => $call->expires_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> the card with the beginning of the result; the arguments stay whole */
    public function preview(BrainToolCall $call): array
    {
        $card = $this->card($call);
        $result = (string) $card['result'];

        if (mb_strlen($result) > self::PREVIEW_CHARS) {
            $card['result'] = mb_substr($result, 0, self::PREVIEW_CHARS);
            $card['result_truncated'] = true;
        }

        return $card;
    }

    /** @return array<string, mixed> without any content, so that it can be kept with a chat message */
    public function row(BrainToolCall $call): array
    {
        return [
            'id' => $call->id,
            'label' => $call->tool_name,
            'level' => $call->level->value,
            'outcome' => $call->outcome->value,
            'is_error' => $call->is_error,
        ];
    }

    /** @return array<string, mixed> a task with previews of its calls, for the account owner */
    public function task(BrainOperatorTask $task): array
    {
        return [
            'id' => $task->id,
            'status' => $task->status->value,
            'stop_reason' => $task->stop_reason,
            'calls' => $this->previews($task->calls()),
            'reply' => $task->summary,
        ];
    }

    /** @return list<array<string, mixed>> oldest first */
    public function previews(Builder|HasMany $calls): array
    {
        return $calls->with(self::RELATIONS)->orderBy('id')->get()->map($this->preview(...))->all();
    }

    /** Null as well when the stored text cannot be decrypted: one such call must not hide the others. */
    private function readable(BrainToolCall $call, string $column): mixed
    {
        try {
            return $call->{$column};
        } catch (DecryptException) {
            return null;
        }
    }
}
