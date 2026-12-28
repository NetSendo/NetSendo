<?php

namespace App\Services\Brain\Operator;

use App\Services\AI\Tools\ToolSpec;
use App\Services\Brain\Tools\Enums\ToolLevel;

/**
 * The tools of one task, fixed when it starts: some models reject a conversation whose tool list
 * changes, so the list shown to the model is kept with the task and replayed as it was.
 */
final class Toolbox
{
    /** @var array<string, array{ResolvedTool, ToolSpec}> */
    private array $tools = [];

    /**
     * @param  list<array{ResolvedTool, ToolSpec}>  $tools  in the order the model sees them
     */
    public function __construct(array $tools)
    {
        foreach ($tools as [$tool, $spec]) {
            $this->tools[$tool->modelName] = [$tool, $spec];
        }
    }

    /** @return ToolSpec[] */
    public function specs(): array
    {
        return array_column(array_values($this->tools), 1);
    }

    public function resolve(string $modelName): ?ResolvedTool
    {
        return $this->tools[$modelName][0] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->tools === [];
    }

    /**
     * For a json column. The schema goes in as text: MySQL sorts the keys of a json column, and the
     * model would then get another list after the task is read back.
     *
     * @return list<array<string, scalar|null>>
     */
    public function toArray(): array
    {
        return array_map(function (array $entry) {
            [$tool, $spec] = $entry;

            return [
                'name' => $tool->modelName,
                'kind' => $tool->kind,
                'connection_tool_id' => $tool->connectionToolId,
                'internal_key' => $tool->internalKey,
                'level' => $tool->level->value,
                'label' => $tool->label,
                'description' => $spec->description,
                'schema' => json_encode(
                    $spec->schema,
                    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ),
            ];
        }, array_values($this->tools));
    }

    /**
     * @param  list<array<string, scalar|null>>  $data  as toArray() gives it
     */
    public static function fromArray(array $data): self
    {
        return new self(array_map(fn (array $tool) => [
            new ResolvedTool(
                $tool['name'],
                $tool['kind'],
                $tool['connection_tool_id'],
                $tool['internal_key'],
                ToolLevel::from($tool['level']),
                $tool['label'],
            ),
            new ToolSpec($tool['name'], $tool['description'], json_decode($tool['schema'], true, flags: JSON_THROW_ON_ERROR)),
        ], $data));
    }
}
