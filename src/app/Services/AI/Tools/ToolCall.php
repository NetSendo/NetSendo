<?php

namespace App\Services\AI\Tools;

/**
 * A call the model asks for. When `invalid` holds a reason, the arguments could not be read: the
 * call must not be run, and the reason goes back to the model as the result.
 */
final readonly class ToolCall
{
    public function __construct(
        public string $id,
        public string $name,
        public array $arguments,
        public ?string $invalid = null,
    ) {}
}
