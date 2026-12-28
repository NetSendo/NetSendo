<?php

namespace App\Services\AI\Tools;

/** Anthropic Messages. Tool results are blocks of a user message, never its text. */
final class AnthropicToolFormat extends ToolFormat
{
    private const PROVIDER = 'anthropic';

    /**
     * @param  ToolSpec[]  $tools
     */
    public static function request(string $model, string $system, array $messages, array $tools, int $maxTokens): string
    {
        $request = ['model' => $model, 'max_tokens' => $maxTokens, 'messages' => self::messages($messages)];

        if ($system !== '') {
            $request['system'] = $system;
        }

        if ($tools !== []) {
            $request['tools'] = array_map(fn (ToolSpec $tool) => [
                'name' => $tool->name,
                'description' => $tool->description,
                'input_schema' => ToolSchema::forArguments($tool->schema),
            ], array_values($tools));
        }

        return self::encode($request);
    }

    public static function read(array $response, string $model, string $label): ToolTurn
    {
        $body = self::body($response, $label);
        $stopReason = $body->stop_reason ?? null;

        // Whatever a refused turn holds is unfinished: its calls must not run
        if ($stopReason === 'refusal') {
            throw new \RuntimeException("{$label} Error: the model declined to answer (refusal)");
        }

        $blocks = $body->content ?? throw self::unreadable($label);
        $cutOff = in_array($stopReason, ['max_tokens', 'model_context_window_exceeded'], true);
        $text = '';
        $calls = [];
        foreach ($blocks as $i => $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            } elseif ($block->type === 'tool_use') {
                $calls[] = self::call($block->id, $block->name, $block->input ?? null, $cutOff && $i === count($blocks) - 1);
            }
        }

        self::refuseBlocked($text, $calls, $stopReason, ['end_turn', 'stop_sequence', 'tool_use', 'max_tokens', 'model_context_window_exceeded'], $label);

        return self::turn(
            $text,
            $calls,
            $body->usage->input_tokens ?? 0,
            $body->usage->output_tokens ?? 0,
            $model,
            self::PROVIDER,
            self::keep($response, fn (\stdClass $body) => $body->content),
            $cutOff,
        );
    }

    private static function messages(array $messages): array
    {
        $sent = [];
        $previous = null;

        foreach ($messages as $message) {
            if ($message['role'] === 'assistant' && self::isEmpty($message)) {
                continue;
            }

            if ($message['role'] === 'tool') {
                $block = ['type' => 'tool_result', 'tool_use_id' => $message['call_id'], 'content' => $message['text']]
                    + (($message['is_error'] ?? false) ? ['is_error' => true] : []);

                // The results of one turn belong in one message
                if ($previous === 'tool') {
                    $sent[array_key_last($sent)]['content'][] = $block;
                } else {
                    $sent[] = ['role' => 'user', 'content' => [$block]];
                }
            } elseif ($message['role'] === 'assistant') {
                $kept = self::kept($message, self::PROVIDER);
                $sent[] = ['role' => 'assistant', 'content' => $kept !== null ? self::verbatim($kept) : self::assistant($message)];
            } else {
                $sent[] = ['role' => 'user', 'content' => $message['text']];
            }

            $previous = $message['role'];
        }

        return $sent;
    }

    private static function assistant(array $message): array
    {
        // An empty text block is an error
        $blocks = trim($message['text'] ?? '') === '' ? [] : [['type' => 'text', 'text' => $message['text']]];

        foreach ($message['calls'] ?? [] as $call) {
            $blocks[] = ['type' => 'tool_use', 'id' => $call['id'], 'name' => $call['name'], 'input' => ToolSchema::object($call['arguments'])];
        }

        return $blocks;
    }
}
