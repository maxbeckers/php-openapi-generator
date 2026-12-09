<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\FormUrlEncodedRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormUrlEncodedRulesTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function formSchemas(): iterable
    {
        yield 'scalar fields' => [[
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
            ],
        ], [], true];
        yield 'scalar array field' => [[
            'type' => 'object',
            'properties' => [
                'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ], [], true];
        yield 'resolved object reference' => [['$ref' => '#/components/schemas/Form'], [
            'components' => ['schemas' => [
                'Form' => ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']]],
            ]],
        ], true];
        yield 'array of objects' => [[
            'type' => 'object',
            'properties' => [
                'children' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
        ], [], false];
        yield 'binary property' => [[
            'type' => 'object',
            'properties' => ['file' => ['type' => 'string', 'format' => 'binary']],
        ], [], false];
        yield 'composed field' => [[
            'type' => 'object',
            'properties' => [
                'name' => ['anyOf' => [['type' => 'string'], ['type' => 'null']]],
            ],
        ], [], false];
        yield 'composed object' => [[
            'allOf' => [['type' => 'object', 'properties' => []]],
        ], [], false];
    }

    #[DataProvider('formSchemas')]
    public function testSupportsRepresentableFormSchemas(
        array $schema,
        array $raw,
        bool $expected,
    ): void {
        self::assertSame($expected, (new FormUrlEncodedRules())->supportsFormUrlEncodedSchema($schema, $raw));
    }

    public function testRejectsArrayItemsWithNullableOrComposedShapes(): void
    {
        $rules = new FormUrlEncodedRules();
        $schema = [
            'type' => 'object',
            'properties' => [
                'values' => ['type' => 'array', 'items' => ['type' => ['string', 'null']]],
            ],
        ];
        self::assertFalse($rules->supportsFormUrlEncodedSchema($schema, []));

        $schema['properties']['values']['items'] = [
            'anyOf' => [['type' => 'string'], ['type' => 'integer']],
        ];
        self::assertFalse($rules->supportsFormUrlEncodedSchema($schema, []));
    }
}
