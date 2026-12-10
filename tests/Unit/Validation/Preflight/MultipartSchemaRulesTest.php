<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartSchemaRules;
use PHPUnit\Framework\TestCase;

final class MultipartSchemaRulesTest extends TestCase
{
    public function testUnwrapsOnlySimpleObjectReferenceIntersections(): void
    {
        $rules = new MultipartSchemaRules();
        $schema = ['allOf' => [['$ref' => '#/components/schemas/Upload']], 'description' => 'Upload'];
        $raw = ['components' => ['schemas' => [
            'Upload' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            'Union' => ['oneOf' => [['type' => 'object'], ['type' => 'object']]],
        ]]];

        self::assertSame(
            ['$ref' => '#/components/schemas/Upload'],
            $rules->unwrapMultipartObjectReference($schema, $raw),
        );
        self::assertSame(
            ['allOf' => [['$ref' => '#/components/schemas/Union']]],
            $rules->unwrapMultipartObjectReference(['allOf' => [['$ref' => '#/components/schemas/Union']]], $raw),
        );
        self::assertSame(
            ['allOf' => [['$ref' => '#/components/schemas/Upload']], 'maxProperties' => 2],
            $rules->unwrapMultipartObjectReference([
                'allOf' => [['$ref' => '#/components/schemas/Upload']],
                'maxProperties' => 2,
            ], $raw),
        );
    }

    public function testRecognizesSingleFileOrFileListChoiceAndRejectsConstrainedLists(): void
    {
        $rules = new MultipartSchemaRules();
        $valid = [
            'oneOf' => [
                ['type' => 'string', 'format' => 'binary'],
                ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']],
            ],
        ];

        self::assertTrue($rules->supportsMultipartBinaryFileChoice($valid));
        $valid['oneOf'][1]['minItems'] = 1;
        self::assertFalse($rules->supportsMultipartBinaryFileChoice($valid));
    }

    public function testSelectsClosedMultipartObjectPropertiesAndAllowsOpenObjectsOnlyWhenRequested(): void
    {
        $rules = new MultipartSchemaRules();
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
            ],
            'additionalProperties' => false,
        ];

        self::assertSame($schema['properties'], $rules->multipartObjectProperties($schema, []));
        self::assertTrue($rules->supportsMultipartObjectSelector($schema, []));

        unset($schema['additionalProperties']);
        self::assertFalse($rules->supportsMultipartObjectSelector($schema, []));
        self::assertTrue($rules->supportsMultipartObjectSelector($schema, [], allowOpen: true));
    }

    public function testFindsBinaryOrObjectAlternativesInMultipartProperties(): void
    {
        $rules = new MultipartSchemaRules();
        $raw = [
            'components' => ['schemas' => [
                'Metadata' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ]],
        ];
        $property = [
            'oneOf' => [
                ['type' => 'string', 'format' => 'binary'],
                ['$ref' => '#/components/schemas/Metadata'],
            ],
        ];

        self::assertTrue($rules->supportsMultipartBinaryObjectChoice($property, $raw));
        self::assertTrue($rules->multipartHasBinaryObjectChoice([
            'type' => 'object',
            'properties' => ['fileOrMetadata' => $property],
        ], $raw));

        self::assertFalse($rules->supportsMultipartBinaryObjectChoice([
            'oneOf' => [
                ['type' => 'string', 'format' => 'binary'],
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
            ],
        ], $raw));
    }

    public function testDetectsRepeatedBinaryChoicesAndRedundantScalarUnions(): void
    {
        $rules = new MultipartSchemaRules();
        $scalarUnion = ['anyOf' => [
            ['type' => 'string', 'enum' => ['a']],
            ['type' => 'string'],
        ]];
        $schema = [
            'type' => 'object',
            'properties' => ['file' => $scalarUnion],
        ];
        $repeatedChoice = [
            'type' => 'object',
            'properties' => [
                'files' => ['anyOf' => [
                    ['type' => 'string', 'format' => 'binary'],
                    ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']],
                ]],
            ],
        ];

        self::assertTrue($rules->isRedundantMultipartScalarUnion($scalarUnion));
        self::assertFalse($rules->isRedundantMultipartScalarUnion([
            'anyOf' => [['type' => 'string'], ['type' => 'integer']],
        ]));
        self::assertTrue($rules->multipartHasRepeatedBinaryChoice($repeatedChoice, []));
        self::assertFalse($rules->multipartHasRepeatedBinaryChoice($schema, []));
    }
}
