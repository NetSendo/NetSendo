<?php

namespace Tests\Feature\Brain\Operator;

use App\Services\Brain\Operator\ArgumentCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ArgumentCheckTest extends TestCase
{
    private const MAIL = [
        'type' => 'object',
        'properties' => [
            'to' => ['type' => 'array', 'items' => ['type' => 'string']],
            'priority' => ['type' => 'string', 'enum' => ['low', 'high']],
            'options' => [
                'type' => 'object',
                'properties' => ['retries' => ['type' => 'integer'], 'ratio' => ['type' => 'number']],
                'required' => ['retries'],
            ],
        ],
        'required' => ['to'],
        'additionalProperties' => false,
    ];

    /** @return string[] */
    private function errors(array $schema, array $arguments): array
    {
        return (new ArgumentCheck)->errors($schema, $arguments);
    }

    /** @return string[] */
    private function errorsOf(array $property, mixed $value): array
    {
        return $this->errors(['type' => 'object', 'properties' => ['value' => $property]], ['value' => $value]);
    }

    public function test_a_correct_nested_object_passes(): void
    {
        $this->assertSame([], $this->errors(self::MAIL, [
            'to' => ['anna@example.com'], 'priority' => 'high', 'options' => ['retries' => 2, 'ratio' => 1],
        ]));
    }

    public function test_every_kind_of_error_is_named_with_its_place(): void
    {
        $this->assertSame([
            'to: is required',
            'priority: must be one of ["low","high"]',
            'options.retries: is required',
            'options.ratio: must be number, string given',
            'folder: is not an argument of this tool',
        ], $this->errors(self::MAIL, ['priority' => 'urgent', 'options' => ['ratio' => 'half'], 'folder' => 'inbox']));

        $this->assertSame(['to[1]: must be string, integer given'], $this->errors(self::MAIL, ['to' => ['a', 5]]));
    }

    public function test_an_empty_schema_accepts_anything(): void
    {
        $this->assertSame([], $this->errors([], []));
        $this->assertSame([], $this->errors([], ['any' => 'thing']));
        $this->assertSame([], $this->errors(['type' => 'object', 'properties' => []], ['any' => 'thing']));
    }

    #[DataProvider('accepted')]
    public function test_a_value_of_an_allowed_type_passes(array $property, mixed $value): void
    {
        $this->assertSame([], $this->errorsOf($property, $value));
    }

    public static function accepted(): array
    {
        return [
            'an integer as a number' => [['type' => 'number'], 5],
            'a float without a fraction as an integer' => [['type' => 'integer'], 5.0],
            'one of several types' => [['type' => ['integer', 'string']], '99999999999999999999'],
            'null among the types' => [['type' => ['string', 'null']], null],
            'an empty object' => [['type' => 'object'], []],
            'an empty list' => [['type' => 'array', 'required' => ['x']], []],
            'equal numbers in an enum' => [['enum' => [1, 2]], 1.0],
            'unknown keywords' => [['type' => 'string', 'format' => 'email', 'minLength' => 90], 'x'],
            'an unknown type' => [['type' => 'date'], 5],
            'names that follow a pattern' => [['additionalProperties' => false, 'patternProperties' => ['^x' => []]], ['x1' => 1]],
        ];
    }

    #[DataProvider('rejected')]
    public function test_a_value_of_another_type_is_an_error(array $property, mixed $value, string $error): void
    {
        $this->assertSame(["value: {$error}"], $this->errorsOf($property, $value));
    }

    public static function rejected(): array
    {
        return [
            'digits for an integer' => [['type' => 'integer'], '5', 'must be integer, string given'],
            'too large for an integer' => [['type' => 'integer'], '99999999999999999999', 'number outside the supported range'],
            'too small for a number' => [['type' => 'number'], '-99999999999999999999', 'number outside the supported range'],
            'a fraction' => [['type' => 'integer'], 5.5, 'must be integer, number given'],
            'a list for an object' => [['type' => 'object'], ['a'], 'must be object, array given'],
            'an object for a list' => [['type' => 'array'], ['a' => 1], 'must be array, object given'],
            'several types' => [['type' => ['string', 'null']], true, 'must be string or null, boolean given'],
            'an enum of another type' => [['enum' => [1]], '1', 'must be one of [1]'],
        ];
    }

    public function test_five_levels_are_checked_and_no_more(): void
    {
        $nest = function (int $levels): array {
            [$schema, $value] = [['type' => 'string'], 5];

            for ($i = 0; $i < $levels; $i++) {
                $schema = ['type' => 'object', 'properties' => ['in' => $schema]];
                $value = ['in' => $value];
            }

            return $this->errors($schema, $value);
        };

        $this->assertSame(['in.in.in.in.in: must be string, integer given'], $nest(5));
        $this->assertSame([], $nest(6));
    }
}
