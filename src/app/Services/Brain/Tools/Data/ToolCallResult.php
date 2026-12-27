<?php

namespace App\Services\Brain\Tools\Data;

/** The text a tool answered with. */
final readonly class ToolCallResult
{
    public function __construct(
        public string $text,
        public bool $truncated = false,
        public bool $isError = false,
    ) {
    }
}
