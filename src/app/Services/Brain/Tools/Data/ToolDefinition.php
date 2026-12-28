<?php

namespace App\Services\Brain\Tools\Data;

/** A tool as its server describes it. */
final readonly class ToolDefinition
{
    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, mixed>  $annotations
     */
    public function __construct(
        public string $name,
        public ?string $title = null,
        public ?string $description = null,
        public array $inputSchema = [],
        public array $annotations = [],
    ) {
    }
}
