<?php

namespace App\Services\AI\Tools;

/** OpenAI chat completions, spoken by OpenAI, Grok (xAI) and OpenRouter. */
final class OpenAiToolFormat extends ToolFormat
{
    /**
     * @param  ToolSpec[]  $tools
     * @param  array<string, mixed>  $parameters  token limit and sampling, which differ between providers
     */
    public static function request(string $model, string $provider, string $system, array $messages, array $tools, array $parameters): string
    {
        $request = ['model' => $model, 'messages' => self::messages($provider, $system, $messages)] + $parameters;

        // An empty list is an error
        return self::encode($tools === [] ? $request : $request + ['tools' => self::tools($tools)]);
    }

    /**
     * @param  ToolSpec[]  $tools
     */
    public static function tools(array $tools): array
    {
        return array_map(fn (ToolSpec $tool) => [
            'type' => 'function',
            'function' => [
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => ToolSchema::forArguments($tool->schema),
            ],
        ], array_values($tools));
    }

    public static function read(array $response, string $model, string $provider, string $label): ToolTurn
    {
        $body = self::body($response, $label);
        $choice = $body->choices[0] ?? null;

        // OpenRouter reports errors that happen while the model answers in a 200 response
        if ($error = $body->error ?? $choice->error ?? null) {
            throw new \RuntimeException("{$label} Error: ".($error->message ?? json_encode($error)));
        }

        $message = $choice->message ?? throw self::unreadable($label);
        $stopReason = $choice->finish_reason ?? null;
        $native = $message->tool_calls ?? [];
        $cutOff = $stopReason === 'length';

        $calls = [];
        $named = true;
        foreach ($native as $i => $call) {
            $id = (string) ($call->id ?? '');
            $named = $named && $id !== '';
            $arguments = $call->function->arguments ?? '';

            $calls[] = self::call(
                $id !== '' ? $id : 'call_'.($i + 1),
                (string) ($call->function->name ?? ''),
                // Some models leave the arguments empty when a tool takes none
                $arguments === '' ? new \stdClass : self::decode($arguments),
                $cutOff && $i === count($native) - 1,
            );
        }

        $text = $message->content ?? $message->refusal ?? '';
        self::refuseBlocked($text, $calls, $stopReason, ['stop', 'length', 'tool_calls'], $label);

        return self::turn(
            $text,
            $calls,
            $body->usage->prompt_tokens ?? 0,
            $body->usage->completion_tokens ?? 0,
            $model,
            $provider,
            // Without ids of its own the turn has to be rebuilt with ours, or the results match nothing
            $named ? self::keep($response, function (\stdClass $body) {
                $message = $body->choices[0]->message;
                $message->role ??= 'assistant';

                return $message;
            }) : [],
            $cutOff,
        );
    }

    private static function messages(string $provider, string $system, array $messages): array
    {
        $sent = $system === '' ? [] : [['role' => 'system', 'content' => $system]];

        foreach ($messages as $message) {
            if ($message['role'] === 'assistant' && self::isEmpty($message)) {
                continue;
            }

            $kept = self::kept($message, $provider);
            $sent[] = match ($message['role']) {
                'user' => ['role' => 'user', 'content' => $message['text']],
                'assistant' => $kept !== null ? self::verbatim($kept) : self::assistant($message),
                'tool' => ['role' => 'tool', 'tool_call_id' => $message['call_id'], 'content' => self::resultText($message)],
            };
        }

        return $sent;
    }

    private static function assistant(array $message): array
    {
        $calls = array_map(fn (array $call) => [
            'id' => $call['id'],
            'type' => 'function',
            'function' => [
                'name' => $call['name'],
                'arguments' => json_encode(ToolSchema::object($call['arguments']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
        ], $message['calls'] ?? []);

        return ['role' => 'assistant', 'content' => $message['text'] ?? null] + ($calls === [] ? [] : ['tool_calls' => $calls]);
    }
}
