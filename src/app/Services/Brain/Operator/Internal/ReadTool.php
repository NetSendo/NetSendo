<?php

namespace App\Services\Brain\Operator\Internal;

use App\Models\Subscriber;
use App\Models\User;
use App\Services\AI\Tools\ToolSpec;
use App\Services\Brain\Operator\ToolNamer;
use App\Services\Brain\Tools\Enums\ToolLevel;

/** What the built-in tools that only read have in common. */
abstract class ReadTool implements InternalTool
{
    protected const NOTHING = 'nothing found';

    /** An id as models write it; run() accepts both */
    protected const ID = ['type' => ['integer', 'string']];

    abstract protected function description(): string;

    /** @return array<string, array<string, mixed>> the arguments as JSON Schema properties */
    abstract protected function arguments(): array;

    /** @return array<string, array<string, mixed>> arguments that only some owners get */
    protected function ownerArguments(User $owner): array
    {
        return [];
    }

    /** @return string[] */
    protected function required(): array
    {
        return [];
    }

    final public function level(): ToolLevel
    {
        return ToolLevel::Read;
    }

    final public function spec(?User $owner = null): ToolSpec
    {
        $arguments = [...$this->arguments(), ...($owner ? $this->ownerArguments($owner) : [])];
        $schema = ['type' => 'object', 'properties' => $arguments];

        // An empty list of required arguments is not valid in every version of JSON Schema
        if ($this->required() !== []) {
            $schema['required'] = $this->required();
        }

        return new ToolSpec(ToolNamer::name('ns', $this->key(), []), $this->description(), $schema);
    }

    /** A positive whole number, also as a string of digits or as 5.0; null when it is anything else or too large. */
    protected function id(array $arguments, string $key): ?int
    {
        $value = $arguments[$key] ?? null;

        // The range first: casting a float that no integer can hold raises a warning
        if (is_float($value) && $value > 0 && $value < PHP_INT_MAX && floor($value) === $value) {
            return (int) $value;
        }

        // A string of too many digits becomes the largest integer, not the number it says
        if (is_string($value) && ctype_digit($value) && (string) (int) $value === ltrim($value, '0')) {
            return (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    protected function text(array $arguments, string $key): ?string
    {
        $value = $arguments[$key] ?? null;
        $text = is_string($value) || is_int($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    protected function person(User $owner, int $id): ?Subscriber
    {
        return Subscriber::where('user_id', $owner->id)->find($id);
    }

    protected function fullName(Subscriber $person): ?string
    {
        return trim("{$person->first_name} {$person->last_name}") ?: null;
    }

    /** One line, whatever the values hold: a line break in a value cannot start a line of its own. */
    protected function json(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** A record without its empty values. */
    protected function row(array $values): string
    {
        return $this->json(array_filter($values, fn (mixed $value) => $value !== null && $value !== ''));
    }

    protected function cut(?string $text, int $limit): string
    {
        $text = trim((string) $text);

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1).'…' : $text;
    }
}
