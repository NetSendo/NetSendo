<?php

namespace App\Services\AI\Tools;

/**
 * Tool schemas arrive as PHP arrays, where an empty JSON object has become an empty array.
 * Providers reject `"properties": []`, so the places that hold an object get one back. Nothing
 * else in the schema changes.
 */
final class ToolSchema
{
    /** Keywords whose value is a map of names to schemas. */
    private const MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /** Keywords whose value is a schema. */
    private const SCHEMAS = [
        'items', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems', 'contains',
        'propertyNames', 'not', 'if', 'then', 'else', 'additionalItems',
    ];

    /** Keywords whose value is a list of schemas. */
    private const LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    /** The schema of a tool's arguments, always an object with properties. */
    public static function forArguments(array $schema): \stdClass
    {
        $schema['type'] ??= 'object';
        $schema['properties'] ??= [];

        return self::schema($schema);
    }

    /** An array that stands for a JSON object. */
    public static function object(array $values): \stdClass
    {
        return (object) $values;
    }

    private static function schema(array $schema): \stdClass
    {
        foreach ($schema as $keyword => $value) {
            if (! is_array($value)) {
                continue;
            }

            if (in_array($keyword, self::MAPS, true)) {
                $schema[$keyword] = self::object(array_map(self::nested(...), $value));
            } elseif (in_array($keyword, self::LISTS, true) || ($keyword === 'items' && $value !== [] && array_is_list($value))) {
                $schema[$keyword] = array_map(self::nested(...), $value);
            } elseif (in_array($keyword, self::SCHEMAS, true)) {
                $schema[$keyword] = self::schema($value);
            }
        }

        return self::object($schema);
    }

    /** A schema can also be true or false. */
    private static function nested(mixed $schema): mixed
    {
        return is_array($schema) ? self::schema($schema) : $schema;
    }
}
