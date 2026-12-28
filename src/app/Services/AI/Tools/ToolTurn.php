<?php

namespace App\Services\AI\Tools;

/**
 * One answer of the model: text, tool calls or both. `raw` is the provider's own form of the turn
 * (see ToolFormat); only that provider reads it.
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
    ) {}
}
