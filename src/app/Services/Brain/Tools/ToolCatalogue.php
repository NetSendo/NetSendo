<?php

namespace App\Services\Brain\Tools;

use App\Models\BrainConnection;
use App\Models\BrainConnectionTool;
use App\Services\Brain\Tools\Data\SyncReport;
use App\Services\Brain\Tools\Data\ToolDefinition;
use App\Services\Brain\Tools\Enums\ToolLevel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;

/** The stored list of the tools of a connection: what the server offers and what the owner allowed. */
final class ToolCatalogue
{
    /** Width of the name column; titles are cut to the same length. */
    private const MAX_NAME_LENGTH = 191;

    /** MySQL refuses JSON documents nested deeper than this. */
    private const MAX_JSON_DEPTH = 100;

    public function __construct(private readonly LevelSuggester $suggester)
    {
    }

    /** @param  list<ToolDefinition>  $tools  the whole list the server offers now */
    public function sync(BrainConnection $connection, array $tools): SyncReport
    {
        return DB::transaction(function () use ($connection, $tools): SyncReport {
            $stored = $connection->tools()->lockForUpdate()->get()->keyBy('name');
            $maxTools = (int) config('netsendo.brain_tools.max_tools_per_connection');

            $added = $changed = $missing = $switchedOff = [];
            $seen = $kept = [];
            $skipped = 0;

            foreach ($tools as $definition) {
                $name = $definition->name;
                $repeated = isset($seen[$name]);
                $seen[$name] = true;
                $hash = $repeated || count($kept) >= $maxTools ? null : $this->hash($definition);

                if ($hash === null || $name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
                    $skipped++;

                    continue;
                }

                $tool = $stored->get($name) ?? new BrainConnectionTool([
                    'brain_connection_id' => $connection->id,
                    'name' => $name,
                ]);
                $isNew = ! $tool->exists;
                $isChanged = ! $isNew && $tool->definition_hash !== $hash;

                if ($isChanged) {
                    $this->rememberReviewed($tool, $hash);

                    if ($tool->level === ToolLevel::Send && ! $this->profileFits($tool->send_profile, $definition->inputSchema)) {
                        $tool->level = ToolLevel::Off;
                        $switchedOff[] = $name;
                    }
                }

                if ($isNew || $isChanged) {
                    $tool->fill([
                        'description' => $definition->description,
                        'input_schema' => $definition->inputSchema,
                        'annotations' => $definition->annotations,
                        'definition_hash' => $hash,
                    ]);
                }

                $tool->fill([
                    'title' => $definition->title === null ? null : mb_substr($definition->title, 0, self::MAX_NAME_LENGTH),
                    'suggested_level' => $this->suggester->suggest($definition),
                    'missing_at' => null,
                ]);

                try {
                    $tool->save();
                } catch (UniqueConstraintViolationException) {
                    // The database may hold two names equal that PHP does not: MySQL ignores trailing spaces.
                    $skipped++;

                    continue;
                }

                $kept[$name] = true;

                if ($isNew) {
                    $added[] = $name;
                } elseif ($isChanged && $tool->changed_at !== null) {
                    // Not one that is again as the owner reviewed it.
                    $changed[] = $name;
                }
            }

            // Whatever was not stored this time is gone, so it cannot be used on a stale definition.
            // Only a tool with a level is worth remembering, in case it returns.
            foreach ($stored as $tool) {
                if (isset($kept[$tool->name])) {
                    continue;
                }

                if ($tool->level === ToolLevel::Off) {
                    $tool->delete();
                } elseif ($tool->missing_at === null) {
                    $tool->update(['missing_at' => now()]);
                    $missing[] = $tool->name;
                }
            }

            $connection->update(['tools_synced_at' => now()]);

            return new SyncReport($added, $changed, $missing, $switchedOff, $skipped);
        });
    }

    /**
     * @param  list<array{id: int, level: string, definition_hash: string, send_profile?: ?array}>  $rows
     *     the hash is that of the definition the owner was shown
     *
     * @throws ValidationException
     */
    public function saveReview(BrainConnection $connection, array $rows): void
    {
        DB::transaction(function () use ($connection, $rows): void {
            $tools = $connection->tools()->lockForUpdate()->get()->keyBy('id');
            $errors = $reviewed = [];

            foreach ($rows as $i => $row) {
                $id = $row['id'] ?? null;
                $tool = is_numeric($id) ? $tools->get((int) $id) : null;
                $level = is_string($row['level'] ?? null) ? ToolLevel::tryFrom($row['level']) : null;

                if ($tool === null) {
                    $errors["tools.{$i}.id"] = __('brain.tools.review.unknown_tool');

                    continue;
                }

                if (($row['definition_hash'] ?? null) !== $tool->definition_hash) {
                    $errors["tools.{$i}.definition_hash"] = __('brain.tools.review.definition_changed');

                    continue;
                }

                if ($level === null) {
                    $errors["tools.{$i}.level"] = __('brain.tools.review.unknown_level');

                    continue;
                }

                // A row without the key leaves the stored profile as it is.
                $profile = array_key_exists('send_profile', $row)
                    ? SendProfile::normalise($row['send_profile'])
                    : $tool->send_profile;

                if ($level === ToolLevel::Send && ! $this->allowsSending($profile, $tool->input_schema ?? [])) {
                    $errors["tools.{$i}.send_profile"] = __('brain.tools.review.send_profile_required');

                    continue;
                }

                $reviewed[$tool->id] = $tool->fill(['level' => $level, 'send_profile' => $profile]);
            }

            if ($errors === [] && $this->wouldExceedLimit($connection->user_id, $reviewed)) {
                $errors['tools'] = __('brain.tools.review.too_many_enabled', [
                    'max' => (int) config('netsendo.brain_tools.max_enabled_tools'),
                ]);
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($reviewed as $tool) {
                $tool->fill(['reviewed_at' => now(), 'changed_at' => null, 'previous_definition' => null])->save();
            }
        });
    }

    /**
     * Called before a changed definition replaces the stored one. What is remembered is the definition
     * the owner last reviewed, not a version in between.
     */
    private function rememberReviewed(BrainConnectionTool $tool, string $newHash): void
    {
        if ($tool->changed_at === null) {
            // The hash is kept too: one computed from the stored JSON may not match the server's.
            $tool->previous_definition = $tool->only(['description', 'input_schema', 'annotations', 'definition_hash']);
            $tool->changed_at = now();
        } elseif (($tool->previous_definition['definition_hash'] ?? null) === $newHash) {
            $tool->previous_definition = null;
            $tool->changed_at = null;
        }
    }

    /**
     * Whether a changed tool differs from the one the owner reviewed in more than its description and
     * the names of its fields, which are compared on the screen.
     */
    public function detailsChanged(BrainConnectionTool $tool): bool
    {
        $reviewed = $tool->previous_definition ?? [];
        $now = $tool->input_schema ?? [];
        $before = $reviewed['input_schema'] ?? [];
        $fields = fn (array $schema): array => is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

        // A field that only one of them has is a difference of names
        $shared = fn (array $schema, array $other): array => [
            'properties' => array_intersect_key($fields($schema), $fields($other)),
        ] + $schema;

        return $this->sortKeys([$shared($now, $before), $tool->annotations ?? []])
            !== $this->sortKeys([$shared($before, $now), $reviewed['annotations'] ?? []]);
    }

    /** Tools switched on anywhere on the account, including those a server stopped offering for now. */
    public function enabledCount(int $userId): int
    {
        return $this->enabled($userId)->count();
    }

    private function enabled(int $userId): Builder
    {
        return BrainConnectionTool::query()
            ->where('level', '!=', ToolLevel::Off->value)
            ->whereHas('brainConnection', fn ($query) => $query->forOwner($userId));
    }

    /** @param  array<int, BrainConnectionTool>  $reviewed  tools about to be saved, by id */
    private function wouldExceedLimit(int $userId, array $reviewed): bool
    {
        $untouched = $this->enabled($userId)->whereKeyNot(array_keys($reviewed))->count();
        $switchedOn = count(array_filter($reviewed, fn (BrainConnectionTool $tool) => $tool->level !== ToolLevel::Off));

        return $untouched + $switchedOn > (int) config('netsendo.brain_tools.max_enabled_tools');
    }

    private function allowsSending(?array $profile, array $inputSchema): bool
    {
        if ($profile === null) {
            return false;
        }

        return ($profile['no_email_recipient'] ?? false) === true
            || (($profile['recipients'] ?? []) !== [] && SendProfile::fits($profile, $inputSchema));
    }

    private function profileFits(?array $profile, array $inputSchema): bool
    {
        return $profile !== null && SendProfile::fits($profile, $inputSchema);
    }

    /** Fingerprint of the definition, or null when it is too large or cannot be stored. */
    private function hash(ToolDefinition $tool): ?string
    {
        try {
            $json = json_encode(
                $this->sortKeys([$tool->description, $tool->inputSchema, $tool->annotations]),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                self::MAX_JSON_DEPTH,
            );
        } catch (JsonException) {
            return null;
        }

        return strlen($json) > (int) config('netsendo.brain_tools.max_definition_bytes') ? null : hash('sha256', $json);
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map($this->sortKeys(...), $value);
    }
}
