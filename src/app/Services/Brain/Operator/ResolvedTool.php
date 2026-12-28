<?php

namespace App\Services\Brain\Operator;

use App\Services\Brain\Tools\Enums\ToolLevel;

/** What stands behind a name the model calls: a tool of a connection or a built-in one. */
final readonly class ResolvedTool
{
    public const EXTERNAL = 'external';

    public const INTERNAL = 'internal';

    /**
     * @param  string  $kind  external|internal
     * @param  ToolLevel  $level  at the start of the task; the owner may have changed it since
     */
    public function __construct(
        public string $modelName,
        public string $kind,
        public ?int $connectionToolId,
        public ?string $internalKey,
        public ToolLevel $level,
        public string $label,
    ) {}
}
