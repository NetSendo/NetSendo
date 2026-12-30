<?php

namespace App\Services\Brain\Operator;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Models\User;
use App\Services\AI\Tools\ToolSpec;
use App\Services\Brain\Operator\Internal\InternalTools;
use Illuminate\Support\Collection;

/** Puts together the tools of a new task. */
final class ToolboxBuilder
{
    private const MAX_DESCRIPTION = 1000;

    /** What brain_tool_calls.tool_name holds */
    private const MAX_LABEL = 191;

    public function __construct(private InternalTools $internalTools) {}

    /** The built-in tools, then those the owner switched on, by connection and name. */
    public function forChat(User $owner): Toolbox
    {
        $tools = [];

        foreach ($this->internalTools->all() as $tool) {
            $spec = $tool->spec($owner);
            $tools[$spec->name] = [
                new ResolvedTool($spec->name, ResolvedTool::INTERNAL, null, $tool->key(), $tool->level(), 'NetSendo · '.$tool->key()),
                $spec,
            ];
        }

        foreach (self::connections($owner->id) as $connection) {
            // Sorted here, by bytes: the order must not depend on the collation of the database
            $enabled = $connection->tools
                ->filter(fn (BrainConnectionTool $tool) => $tool->isEnabled())
                ->sort(fn (BrainConnectionTool $a, BrainConnectionTool $b) => strcmp($a->name, $b->name));

            foreach ($enabled as $tool) {
                $name = ToolNamer::name("c{$connection->id}", $tool->name, array_keys($tools));
                $label = mb_substr("{$connection->name} · {$tool->name}", 0, self::MAX_LABEL);
                $description = mb_substr((string) $tool->description, 0, self::MAX_DESCRIPTION);

                $tools[$name] = [
                    new ResolvedTool($name, ResolvedTool::EXTERNAL, $tool->id, null, $tool->level, $label),
                    new ToolSpec($name, $description, $tool->input_schema ?? []),
                ];
            }
        }

        return new Toolbox(array_values($tools));
    }

    /**
     * The owner's connections that put a tool into the toolbox, oldest first.
     *
     * @return Collection<int, BrainConnection> with their tools
     */
    public static function connections(int $userId): Collection
    {
        return BrainConnection::forOwner($userId)->with('tools')->orderBy('id')->get()
            ->filter(fn (BrainConnection $connection) => $connection->isUsable() && ! $connection->isPaused()
                && $connection->tools->contains(fn (BrainConnectionTool $tool) => $tool->isEnabled()));
    }
}
