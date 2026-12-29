<?php

namespace App\Services\AI\Tools;

/** Ollama /api/chat: tools as at OpenAI, but arguments are an object and a result names its tool instead of the call. */
final class OllamaToolFormat extends ToolFormat
{
    private const PROVIDER = 'ollama';

    /**
     * @param  ToolSpec[]  $tools
     */
    public static function request(string $model, string $system, array $messages, array $tools, array $modelOptions): string
    {
        $request = [
            'model' => $model,
            'messages' => self::messages($system, $messages),
            'stream' => false,
            'options' => $modelOptions,
        ];

        return self::encode($tools === [] ? $request : $request + ['tools' => OpenAiToolFormat::tools($tools)]);
    }

    public static function read(array $response, string $model, string $label): ToolTurn
    {
        $body = self::body($response, $label);
        $message = $body->message ?? throw self::unreadable($label);
        $stopReason = $body->done_reason ?? null;
        $native = $message->tool_calls ?? [];
        $cutOff = $stopReason === 'length';

        $calls = [];
        foreach ($native as $i => $call) {
            $calls[] = self::call(
                ($call->id ?? '') !== '' ? $call->id : 'call_'.($i + 1),
                $call->function->name,
                $call->function->arguments ?? new \stdClass,
                $cutOff && $i === count($native) - 1,
            );
        }

        self::refuseBlocked($message->content ?? '', $calls, $stopReason, ['stop', 'length'], $label);

        return self::turn(
            $message->content ?? '',
            $calls,
            $body->prompt_eval_count ?? 0,
            $body->eval_count ?? 0,
            $model,
            self::PROVIDER,
            self::keep($response, fn (\stdClass $body) => $body->message),
            $cutOff,
        );
    }

    private static function messages(string $system, array $messages): array
    {
        $sent = $system === '' ? [] : [['role' => 'system', 'content' => $system]];

        foreach ($messages as $message) {
            if ($message['role'] === 'assistant' && self::isEmpty($message)) {
                continue;
            }

            $kept = self::kept($message, self::PROVIDER);
            $sent[] = match ($message['role']) {
                'user' => ['role' => 'user', 'content' => $message['text']],
                'assistant' => $kept !== null ? self::verbatim($kept) : self::assistant($message),
                'tool' => ['role' => 'tool', 'tool_name' => $message['name'], 'content' => self::resultText($message)],
            };
        }

        return $sent;
    }

    private static function assistant(array $message): array
    {
        $calls = array_map(fn (array $call) => [
            'function' => ['name' => $call['name'], 'arguments' => ToolSchema::object($call['arguments'])],
        ], $message['calls'] ?? []);

        return ['role' => 'assistant', 'content' => $message['text'] ?? ''] + ($calls === [] ? [] : ['tool_calls' => $calls]);
    }
}
