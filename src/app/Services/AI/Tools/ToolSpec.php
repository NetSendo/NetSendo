<?php

namespace App\Services\AI\Tools;

/** A tool offered to the model; the schema of its arguments is plain JSON Schema. */
final readonly class ToolSpec
{
    public function __construct(
        public string $name,
        public string $description,
        public array $schema,
    ) {}
}
