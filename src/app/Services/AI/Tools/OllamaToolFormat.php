<?php

namespace App\Services\AI\Tools;

/** Ollama /api/chat: tools as at OpenAI, but arguments are an object and a result names its tool instead of the call. */
final class OllamaToolFormat extends ToolFormat
{
    private const PROVIDER = 'ollama';

    /**
     * @param  ToolSpec[]  $tools
     */
    public static function request(string $model, string $system, array $messages, array $tools, array $modelOptions): array
    {
        $request = [
            'model' => $model,
            'messages' => self::messages($system, $messages),
            'stream' => false,
            'options' => $modelOptions,
        ];

        return $tools === [] ? $request : $request + ['tools' => OpenAiToolFormat::tools($tools)];
    }

    public static function read(array $response, string $model, string $label): ToolTurn
    {
        $body = self::body($response, $label);
        $message = $body->message ?? new \stdClass;
        $stopReason = $body->done_reason ?? null;
        $native = $message->tool_calls ?? [];

        $calls = [];
        foreach ($native as $i => $call) {
            $calls[] = self::call(
                ($call->id ?? '') !== '' ? $call->id : 'call_'.($i + 1),
                $call->function->name,
                $call->function->arguments ?? new \stdClass,
                $stopReason === 'length' && $i === count($native) - 1,
            );
        }

        return self::turn(
            $message->content ?? '',
            $calls,
            $body->prompt_eval_count ?? 0,
            $body->eval_count ?? 0,
            $model,
            self::PROVIDER,
            self::keep($message),
            $label,
            $stopReason,
        );
    }

    private static function messages(string $system, array $messages): array
    {
        $sent = $system === '' ? [] : [['role' => 'system', 'content' => $system]];

        foreach ($messages as $message) {
            $sent[] = match ($message['role']) {
                'user' => ['role' => 'user', 'content' => $message['text']],
                'assistant' => self::kept($message, self::PROVIDER) ?? self::assistant($message),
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
