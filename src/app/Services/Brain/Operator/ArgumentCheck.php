<?php

namespace App\Services\Brain\Operator;

/**
 * Checks the arguments of a call against the part of JSON Schema that tools commonly use. Keywords
 * it does not know are left out, so the server still has the last word.
 */
final class ArgumentCheck
{
    /** Levels of nesting below the arguments themselves; what lies deeper is not checked */
    private const MAX_DEPTH = 5;

    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'];

    /** @return string[] in words the model can act on; [] when nothing is wrong */
    public function errors(array $schema, array $arguments): array
    {
        return $this->check($schema, $arguments, '', 0);
    }

    /** @return string[] */
    private function check(array $schema, mixed $value, string $path, int $depth): array
    {
        $types = array_values(array_intersect((array) ($schema['type'] ?? []), self::TYPES));

        if ($types !== [] && ! array_any($types, fn (string $type) => $this->is($type, $value))) {
            return [$this->at($path).$this->typeError($types, $value)];
        }

        $allowed = $schema['enum'] ?? null;

        if (is_array($allowed) && ! array_any($allowed, fn (mixed $one) => $this->same($one, $value))) {
            return [$this->at($path).'must be one of '.json_encode(
                $allowed,
                JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            )];
        }

        if (! is_array($value) || $depth === self::MAX_DEPTH) {
            return [];
        }

        // An empty array can be either, and then only the object can lack something
        return $this->is('object', $value)
            ? $this->checkObject($schema, $value, $path, $depth)
            : $this->checkItems($schema, $value, $path, $depth);
    }

    /** @return string[] */
    private function checkObject(array $schema, array $value, string $path, int $depth): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $mustBeObject = in_array('object', (array) ($schema['type'] ?? 'object'), true);
        $errors = [];

        if (is_array($schema['required'] ?? null) && $mustBeObject) {
            foreach ($schema['required'] as $name) {
                if (is_string($name) && ! array_key_exists($name, $value)) {
                    $errors[] = $this->at($this->join($path, $name)).'is required';
                }
            }
        }

        $isClosed = ($schema['additionalProperties'] ?? null) === false && ! isset($schema['patternProperties']);

        foreach ($value as $name => $inner) {
            $innerPath = $this->join($path, (string) $name);

            if (! array_key_exists($name, $properties)) {
                if ($isClosed) {
                    $errors[] = $this->at($innerPath).'is not an argument of this tool';
                }
            } elseif (is_array($properties[$name])) {
                array_push($errors, ...$this->check($properties[$name], $inner, $innerPath, $depth + 1));
            }
        }

        return $errors;
    }

    /** @return string[] */
    private function checkItems(array $schema, array $value, string $path, int $depth): array
    {
        $items = $schema['items'] ?? null;
        $errors = [];

        // A list of schemas, one per position, is an old form that is not checked
        if (is_array($items) && $items !== [] && ! array_is_list($items)) {
            foreach ($value as $index => $inner) {
                array_push($errors, ...$this->check($items, $inner, "{$path}[{$index}]", $depth + 1));
            }
        }

        return $errors;
    }

    private function is(string $type, mixed $value): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            // PHP reads {} and [] alike
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'null' => $value === null,
        };
    }

    /** In JSON 1 and 1.0 are one number */
    private function same(mixed $allowed, mixed $value): bool
    {
        $areNumbers = (is_int($allowed) || is_float($allowed)) && (is_int($value) || is_float($value));

        return $areNumbers ? $allowed == $value : $allowed === $value;
    }

    /** @param  string[]  $types */
    private function typeError(array $types, mixed $value): string
    {
        // A number PHP cannot hold exactly arrives as its digits
        if (is_string($value)
            && array_intersect($types, ['integer', 'number'])
            && preg_match('/^-?[1-9]\d*$/D', $value)
            && filter_var($value, FILTER_VALIDATE_INT) === false) {
            return 'number outside the supported range';
        }

        $given = match (true) {
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            is_array($value) => array_is_list($value) ? 'array' : 'object',
            default => 'null',
        };

        return 'must be '.implode(' or ', $types).", {$given} given";
    }

    private function join(string $path, string $name): string
    {
        return $path === '' ? $name : "{$path}.{$name}";
    }

    private function at(string $path): string
    {
        return ($path === '' ? 'arguments' : $path).': ';
    }
}
