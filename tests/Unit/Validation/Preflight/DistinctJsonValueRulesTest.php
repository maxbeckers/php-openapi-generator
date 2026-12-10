<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\DistinctJsonValueRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartSchemaRules;
use PHPUnit\Framework\TestCase;

final class DistinctJsonValueRulesTest extends TestCase
{
    public function testAcceptsSupportedNestedObjectAndArrayValues(): void
    {
        $rules = new DistinctJsonValueRules(new MultipartSchemaRules());

        self::assertTrue($rules->supportsDistinctJsonObjectSchema([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'metadata' => [
                    'type' => 'object',
                    'properties' => ['active' => ['type' => 'boolean']],
                ],
            ],
        ], [], false));
    }

    public function testRejectsUnsupportedRootAndPropertyShapes(): void
    {
        $rules = new DistinctJsonValueRules(new MultipartSchemaRules());
        $base = ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]];

        self::assertFalse($rules->supportsDistinctJsonObjectSchema(['type' => 'string'], [], false));
        self::assertFalse($rules->supportsDistinctJsonObjectSchema($base + ['oneOf' => []], [], false));
        self::assertFalse($rules->supportsDistinctJsonObjectSchema($base + ['additionalProperties' => ['type' => 'string']], [], false));
        self::assertFalse($rules->supportsDistinctJsonObjectSchema([
            'type' => 'object',
            'properties' => ['file' => ['type' => 'string', 'format' => 'binary']],
        ], [], false));
        self::assertFalse($rules->supportsDistinctJsonObjectSchema([
            'type' => 'object',
            'properties' => ['values' => ['type' => 'array']],
        ], [], false));
    }

    public function testResolvesLocalComponentReferencesAndRejectsUnresolvedOrExternalReferences(): void
    {
        $rules = new DistinctJsonValueRules(new MultipartSchemaRules());
        $raw = [
            'components' => [
                'schemas' => [
                    'Name' => ['type' => 'string'],
                    'Names' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Name']],
                ],
            ],
        ];

        self::assertTrue($rules->supportsDistinctJsonObjectSchema([
            'type' => 'object',
            'properties' => ['names' => ['$ref' => '#/components/schemas/Names']],
        ], $raw, false));
        self::assertFalse($rules->supportsDistinctJsonObjectSchema([
            'type' => 'object',
            'properties' => ['missing' => ['$ref' => '#/components/schemas/Missing']],
        ], $raw, false));
        self::assertFalse($rules->supportsDistinctJsonObjectSchema([
            'type' => 'object',
            'properties' => ['external' => ['$ref' => './common.yaml#/Name']],
        ], $raw, false));
    }

    public function testAllowsOnlyValidatedNullableUnionShapesWhenEnabled(): void
    {
        $rules = new DistinctJsonValueRules(new MultipartSchemaRules());
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => ['string', 'null']],
                'count' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']]],
            ],
        ];

        self::assertFalse($rules->supportsDistinctJsonObjectSchema($schema, [], false));
        self::assertTrue($rules->supportsDistinctJsonObjectSchema($schema, [], true));
        $schema['properties']['count']['anyOf'][] = ['type' => 'boolean'];
        self::assertFalse($rules->supportsDistinctJsonObjectSchema($schema, [], true));
    }

    public function testAllowsValidatedSingleEnumReferenceWrapper(): void
    {
        $rules = new DistinctJsonValueRules(new MultipartSchemaRules());
        $raw = [
            'components' => [
                'schemas' => [
                    'Status' => ['type' => 'string', 'enum' => ['open', 'closed']],
                ],
            ],
        ];
        $schema = [
            'type' => 'object',
            'properties' => [
                'status' => [
                    'oneOf' => [
                        ['$ref' => '#/components/schemas/Status'],
                    ],
                ],
            ],
        ];

        self::assertFalse($rules->supportsDistinctJsonObjectSchema($schema, $raw, false));
        self::assertTrue($rules->supportsDistinctJsonObjectSchema($schema, $raw, true));
        $schema['properties']['status']['oneOf'][0]['minLength'] = 1;
        self::assertFalse($rules->supportsDistinctJsonObjectSchema($schema, $raw, true));
    }
}
