<?php

namespace App\Services\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Services\Brain\Tools\Enums\ConnectionStatus;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Support\Str;

/**
 * What the screen of the connections is given. Every field is named here: the address may hold a
 * key in its query, and the row holds tokens and client data.
 */
final class ConnectionPresenter
{
    /** The owner approves a tool by its description, so a longer one is cut only with a word about it. */
    private const MAX_DESCRIPTION_CHARS = 4000;

    public function __construct(private readonly ToolCatalogue $catalogue) {}

    /** @return list<array<string, mixed>> the owner's connections, without the disconnected ones */
    public function connections(int $userId): array
    {
        return BrainConnection::forOwner($userId)
            ->where('status', '!=', ConnectionStatus::Disconnected)
            ->withCount($this->counts())
            ->orderBy('id')
            ->get()
            ->map($this->shape(...))
            ->all();
    }

    /** @return array<string, mixed> */
    public function connection(BrainConnection $connection): array
    {
        return $this->shape($connection->loadCount($this->counts()));
    }

    /** @return list<array<string, mixed>> */
    public function tools(BrainConnection $connection): array
    {
        return $connection->tools()->orderBy('name')->get()->map($this->tool(...))->all();
    }

    private function counts(): array
    {
        return [
            'tools as total_count',
            'tools as enabled_count' => fn ($query) => $query->where('level', '!=', ToolLevel::Off->value),
            'tools as changed_count' => fn ($query) => $query->whereNotNull('changed_at'),
        ];
    }

    private function shape(BrainConnection $connection): array
    {
        return [
            'id' => $connection->id,
            'name' => $connection->name,
            'host' => $connection->host(),
            'auth' => $connection->auth->value,
            'status' => $connection->status->value,
            'paused' => $connection->isPaused(),
            'last_error' => $connection->last_error,
            'last_used_at' => $connection->last_used_at?->toIso8601String(),
            'tools_synced_at' => $connection->tools_synced_at?->toIso8601String(),
            // What the server granted; when it did not say, what was asked for.
            'scopes' => $connection->granted_scopes ?? $connection->scopes ?? [],
            'counts' => [
                'total' => (int) $connection->total_count,
                'enabled' => (int) $connection->enabled_count,
                'changed' => (int) $connection->changed_count,
            ],
        ];
    }

    private function tool(BrainConnectionTool $tool): array
    {
        $schema = $tool->input_schema ?? [];
        $previous = $tool->previous_definition;
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        return [
            'id' => $tool->id,
            'name' => $tool->name,
            'title' => $tool->title,
            ...$this->description($tool->description),
            'level' => $tool->level->value,
            'suggested_level' => $tool->suggested_level?->value,
            'send_profile' => $tool->send_profile,
            'suggested_send_profile' => SendProfile::suggest($schema),
            'properties' => $this->properties($schema),
            'required' => array_values(array_filter($required, is_string(...))),
            // Sent back with the review: a level is saved only for the definition that was shown.
            'definition_hash' => $tool->definition_hash,
            'changed' => $tool->changed_at !== null,
            'missing' => $tool->missing_at !== null,
            'previous' => $previous === null ? null : [
                ...$this->description($previous['description'] ?? null),
                // Of the whole texts: the difference may lie in a part that is not shown.
                'description_changed' => (string) ($previous['description'] ?? null) !== (string) $tool->description,
                'details_changed' => $this->catalogue->detailsChanged($tool),
                'properties' => $this->properties($previous['input_schema'] ?? []),
            ],
        ];
    }

    /** @return array{description: ?string, description_cut: bool} */
    private function description(?string $description): array
    {
        return [
            'description' => $description === null ? null : Str::substr($description, 0, self::MAX_DESCRIPTION_CHARS),
            'description_cut' => Str::length((string) $description) > self::MAX_DESCRIPTION_CHARS,
        ];
    }

    /** @return list<string> the names of the fields the schema describes */
    private function properties(mixed $schema): array
    {
        $properties = is_array($schema) ? ($schema['properties'] ?? null) : null;

        return is_array($properties) ? array_map(strval(...), array_keys($properties)) : [];
    }
}
