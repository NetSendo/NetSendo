<?php

namespace App\Services\AI\Tools;

/** Gemini generateContent. */
final class GeminiToolFormat extends ToolFormat
{
    private const PROVIDER = 'gemini';

    /**
     * Gemini 3 and later answer 400 when the first call of a turn comes back without its
     * signature. Google documents this value for turns that another model made.
     */
    private const NO_SIGNATURE = 'skip_thought_signature_validator';

    /**
     * @param  ToolSpec[]  $tools
     */
    public static function request(string $model, string $system, array $messages, array $tools, array $generationConfig): string
    {
        $request = ['contents' => self::contents($model, $messages), 'generationConfig' => $generationConfig];

        if ($system !== '') {
            $request['systemInstruction'] = ['parts' => [['text' => $system]]];
        }

        if ($tools !== []) {
            $request['tools'] = [['functionDeclarations' => array_map(fn (ToolSpec $tool) => [
                'name' => $tool->name,
                'description' => $tool->description,
                // `parameters` takes an OpenAPI subset, this field takes JSON Schema
                'parametersJsonSchema' => ToolSchema::forArguments($tool->schema),
            ], array_values($tools))]];
        }

        return self::encode($request);
    }

    public static function read(array $response, string $model, string $label): ToolTurn
    {
        $body = self::body($response, $label);
        $candidate = $body->candidates[0] ?? null;
        $parts = $candidate->content->parts ?? [];
        $stopReason = $candidate->finishReason ?? $body->promptFeedback->blockReason ?? null;
        $cutOff = $stopReason === 'MAX_TOKENS';

        if ($candidate === null && $stopReason === null) {
            throw self::unreadable($label);
        }

        $text = '';
        $calls = [];
        foreach ($parts as $i => $part) {
            if (isset($part->functionCall)) {
                $calls[] = self::call(
                    $part->functionCall->id ?? 'call_'.(count($calls) + 1),
                    $part->functionCall->name,
                    $part->functionCall->args ?? new \stdClass,
                    $cutOff && $i === count($parts) - 1,
                );
            } elseif (! ($part->thought ?? false)) {
                $text .= $part->text ?? '';
            }
        }

        self::refuseBlocked($text, $calls, $stopReason, ['STOP', 'MAX_TOKENS'], $label);

        $usage = $body->usageMetadata ?? null;

        return self::turn(
            $text,
            $calls,
            $usage->promptTokenCount ?? 0,
            // Thinking tokens are billed as output too
            ($usage->candidatesTokenCount ?? 0) + ($usage->thoughtsTokenCount ?? 0),
            $model,
            self::PROVIDER,
            self::keep($response, function (\stdClass $body) {
                $content = $body->candidates[0]->content ?? new \stdClass;
                $content->role ??= 'model';

                return $content;
            }),
            $cutOff,
        );
    }

    private static function contents(string $model, array $messages): array
    {
        $sent = [];
        $previous = null;
        $ids = []; // ids of the calls in the latest model turn, as Gemini will see them

        foreach ($messages as $message) {
            if ($message['role'] === 'assistant' && self::isEmpty($message)) {
                continue;
            }

            if ($message['role'] === 'tool') {
                $part = ['functionResponse' => (in_array($message['call_id'], $ids, true) ? ['id' => $message['call_id']] : []) + [
                    'name' => $message['name'],
                    'response' => [($message['is_error'] ?? false) ? 'error' : 'result' => $message['text']],
                ]];

                // The results of parallel calls belong in one message
                if ($previous === 'tool') {
                    $sent[array_key_last($sent)]['parts'][] = $part;
                } else {
                    $sent[] = ['role' => 'user', 'parts' => [$part]];
                }
            } elseif ($message['role'] === 'assistant') {
                if (($kept = self::kept($message, self::PROVIDER)) !== null) {
                    $ids = array_filter(array_map(fn ($part) => $part->functionCall->id ?? null, json_decode($kept)->parts ?? []));
                    $content = self::verbatim($kept);
                } else {
                    $content = ['role' => 'model', 'parts' => self::parts($model, $message)];
                    $ids = array_column($message['calls'] ?? [], 'id');
                }
                $sent[] = $content;
            } else {
                $sent[] = ['role' => 'user', 'parts' => [['text' => $message['text']]]];
            }

            $previous = $message['role'];
        }

        return $sent;
    }

    private static function parts(string $model, array $message): array
    {
        $parts = ($message['text'] ?? '') === '' ? [] : [['text' => $message['text']]];

        foreach (array_values($message['calls'] ?? []) as $i => $call) {
            $part = ['functionCall' => ['id' => $call['id'], 'name' => $call['name'], 'args' => ToolSchema::object($call['arguments'])]];

            if ($i === 0 && ! preg_match('/^gemini-[12]\b/i', $model)) {
                $part['thoughtSignature'] = self::NO_SIGNATURE;
            }

            $parts[] = $part;
        }

        return $parts;
    }
}
