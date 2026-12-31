<?php

namespace App\Services\AI\Tools;

use App\Models\AiIntegration;
use App\Services\AI\PromptImages;

/**
 * OpenAI Responses, as the ChatGPT plan speaks it. The server keeps nothing between requests, so
 * every request carries the whole conversation as a flat list of items, and the items of an
 * answer go back without the ids the server gave them.
 */
final class ResponsesToolFormat extends ToolFormat
{
    public const PROVIDER = 'openai_chatgpt';

    private const LABEL = 'ChatGPT plan';

    private const JSON = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * The body of a request. A token limit and sampling have no place in it: the plan takes neither.
     *
     * @param  list<array<string, mixed>|\stdClass>  $input  from input()
     * @param  ToolSpec[]  $tools
     * @return array<string, mixed>
     */
    public static function request(string $model, string $instructions, array $input, array $tools = []): array
    {
        $effort = config('netsendo.ai.chatgpt_plan.reasoning_effort');

        $request = [
            'model' => $model,
            // Must not be empty
            'instructions' => trim($instructions) === '' ? 'You are a helpful assistant.' : $instructions,
            'input' => $input,
            'store' => false,
            'stream' => true,
            'include' => ['reasoning.encrypted_content'],
            'reasoning' => (filled($effort) ? ['effort' => $effort] : []) + ['summary' => 'auto'],
        ];

        return $tools === [] ? $request : $request + [
            'tools' => self::tools($tools),
            'tool_choice' => 'auto',
            'parallel_tool_calls' => true,
        ];
    }

    /**
     * The conversation as input items.
     *
     * @param  array<int, array<string, mixed>>  $messages  as CallsTools::generateWithTools() takes them
     * @return list<array<string, mixed>|\stdClass>
     */
    public static function input(array $messages): array
    {
        $input = [];

        foreach ($messages as $message) {
            if ($message['role'] === 'assistant' && self::isEmpty($message)) {
                continue;
            }

            array_push($input, ...match ($message['role']) {
                'user' => [self::message('user', 'input_text', $message['text'], self::images($message))],
                'assistant' => self::keptItems($message) ?? self::assistant($message),
                'tool' => [[
                    'type' => 'function_call_output',
                    'call_id' => $message['call_id'],
                    'output' => self::resultText($message),
                ]],
            });
        }

        return $input;
    }

    /**
     * @param  ToolSpec[]  $tools
     */
    public static function tools(array $tools): array
    {
        return array_map(fn (ToolSpec $tool) => [
            'type' => 'function',
            'name' => $tool->name,
            'description' => $tool->description,
            'strict' => false,
            'parameters' => ToolSchema::forArguments($tool->schema),
        ], array_values($tools));
    }

    /**
     * The turn in the events of a whole answer. Its text comes from the finished items; the
     * deltas carry the same text and are not read.
     *
     * @param  list<array<string, mixed>>  $events  from PlanClient::events()
     * @param  string  $model  the name to record usage under
     */
    public static function read(array $events, string $model): ToolTurn
    {
        $end = $events === [] ? [] : $events[array_key_last($events)];
        $cutOff = ($end['type'] ?? null) === 'response.incomplete';

        if (! $cutOff && ($end['type'] ?? null) !== 'response.completed') {
            throw self::unreadable(self::LABEL);
        }

        $items = [];
        foreach ($events as $event) {
            if ($event['type'] === 'response.output_item.done' && is_array($event['item'] ?? null)) {
                $items[] = $event['item'];
            }
        }

        $text = $refusal = '';
        $calls = [];
        $named = true;
        foreach ($items as $i => $item) {
            if (($item['type'] ?? null) === 'message') {
                $text .= self::parts($item, 'output_text', 'text');
                $refusal .= self::parts($item, 'refusal', 'refusal');
            } elseif (($item['type'] ?? null) === 'function_call') {
                $id = (string) ($item['call_id'] ?? '');
                $named = $named && $id !== '';
                $arguments = $item['arguments'] ?? '';

                $calls[] = self::call(
                    $id !== '' ? $id : 'call_'.(count($calls) + 1),
                    (string) ($item['name'] ?? ''),
                    $arguments === '' ? new \stdClass : self::decode($arguments),
                    $cutOff && $i === count($items) - 1,
                );
            }
        }

        $text = $text !== '' ? $text : $refusal;
        $reason = $cutOff ? ($end['response']['incomplete_details']['reason'] ?? 'incomplete') : null;
        self::refuseBlocked($text, $calls, $reason, ['max_output_tokens'], self::LABEL);

        return self::turn(
            $text,
            $calls,
            $end['response']['usage']['input_tokens'] ?? 0,
            $end['response']['usage']['output_tokens'] ?? 0,
            $model,
            self::PROVIDER,
            // Without ids of its own the turn has to be rebuilt with ours, or the results match nothing
            $named ? ['json' => json_encode(self::replayable($items), self::JSON | JSON_THROW_ON_ERROR)] : [],
            // Also when something other than the token limit ended it: the text is not whole
            $cutOff,
        );
    }

    /**
     * A UUID that names the conversation, the same in each of its turns. Without a name from the
     * caller it comes from what all the turns begin with: the system text and the first item.
     *
     * @param  list<array<string, mixed>|\stdClass>  $input
     * @param  ?string  $conversation  the caller's own name for it
     */
    public static function session(AiIntegration $plan, string $instructions, array $input, ?string $conversation = null): string
    {
        $named = $conversation !== null ? [$plan->id, $conversation] : [$plan->id, $instructions, $input[0] ?? null];
        $hash = hash('sha256', json_encode($named, self::JSON | JSON_THROW_ON_ERROR));

        // Version 8 is the one for ids made in a way of one's own
        return sprintf(
            '%s-%s-8%s-a%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 12, 3),
            substr($hash, 15, 3),
            substr($hash, 18, 12),
        );
    }

    /**
     * The items of an answer as they may be sent again: the server does not know their ids, and
     * reasoning means something to it only in its sealed form.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function replayable(array $items): array
    {
        $items = array_filter($items, fn (array $item) => ($item['type'] ?? null) !== 'reasoning' || ! empty($item['encrypted_content']));

        return array_values(array_map(fn (array $item) => array_diff_key($item, ['id' => true, 'status' => true]), $items));
    }

    /** @return ?list<\stdClass> null when the turn has to be built from the common fields */
    private static function keptItems(array $message): ?array
    {
        // Objects, so that {} does not become []
        $items = json_decode(self::kept($message, self::PROVIDER) ?? 'null');

        return is_array($items) && $items !== [] ? $items : null;
    }

    private static function assistant(array $message): array
    {
        $text = $message['text'] ?? '';
        $items = trim($text) === '' ? [] : [self::message('assistant', 'output_text', $text)];

        foreach ($message['calls'] ?? [] as $call) {
            $items[] = [
                'type' => 'function_call',
                'call_id' => $call['id'],
                'name' => $call['name'],
                'arguments' => json_encode(ToolSchema::object($call['arguments']), self::JSON | JSON_THROW_ON_ERROR),
            ];
        }

        return $items;
    }

    /** @param  list<array<string, string>>  $more  content parts after the text */
    private static function message(string $role, string $type, string $text, array $more = []): array
    {
        return ['type' => 'message', 'role' => $role, 'content' => [['type' => $type, 'text' => $text], ...$more]];
    }

    /** The pictures of a user message; a turn with tools carries none. */
    private static function images(array $message): array
    {
        return array_map(
            fn (array $image) => ['type' => 'input_image', 'image_url' => PromptImages::dataUrl($image), 'detail' => 'auto'],
            PromptImages::from($message),
        );
    }

    /** The text of the parts of one type in a message item. */
    private static function parts(array $item, string $type, string $key): string
    {
        $parts = array_filter($item['content'] ?? [], fn ($part) => ($part['type'] ?? null) === $type);

        return implode('', array_column($parts, $key));
    }
}
