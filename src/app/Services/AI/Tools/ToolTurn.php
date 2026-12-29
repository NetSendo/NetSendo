<?php

namespace App\Services\AI\Tools;

/**
 * One answer of the model: text, tool calls or both. `raw` is the provider's own form of the turn
 * (see ToolFormat); only that provider reads it. Text null with no calls is a finished turn with
 * nothing to add; `cutOff` means the token limit ended the answer.
 */
final readonly class ToolTurn
{
    public function __construct(
        public ?string $text,
        /** @var ToolCall[] */
        public array $calls,
        public int $tokensInput,
        public int $tokensOutput,
        public string $model,
        public string $provider,
        public array $raw,
        public bool $cutOff = false,
    ) {}
}
