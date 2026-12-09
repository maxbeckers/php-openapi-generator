<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\ParameterSchemaRules;
use PHPUnit\Framework\TestCase;

final class ParameterSchemaRulesTest extends TestCase
{
    public function testResolvesOnlyLocalComponentReferencesAndStopsCycles(): void
    {
        $rules = new ParameterSchemaRules();
        $components = [
            'Name/Value' => ['type' => 'string'],
            'Alias' => ['$ref' => '#/components/schemas/Name~1Value'],
            'CycleA' => ['$ref' => '#/components/schemas/CycleB'],
            'CycleB' => ['$ref' => '#/components/schemas/CycleA'],
        ];

        self::assertSame(
            ['type' => 'string'],
            $rules->resolveParameterSchema(['$ref' => '#/components/schemas/Alias'], $components),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/CycleA'],
            $rules->resolveParameterSchema(['$ref' => '#/components/schemas/CycleA'], $components),
        );
        self::assertSame(
            ['$ref' => './external.yaml#/Name'],
            $rules->resolveParameterSchema(['$ref' => './external.yaml#/Name'], $components),
        );
    }

    public function testRecognizesFlatObjectPropertiesAndRejectsNestedOrOpenObjects(): void
    {
        $rules = new ParameterSchemaRules();
        $components = ['Name' => ['type' => 'string']];
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['$ref' => '#/components/schemas/Name'],
                'active' => ['type' => ['boolean', 'null']],
            ],
            'additionalProperties' => false,
        ];

        self::assertTrue($rules->hasFlatObjectProperties($schema, $components));
        $schema['properties']['child'] = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]];
        self::assertFalse($rules->hasFlatObjectProperties($schema, $components));
        unset($schema['properties']['child']);
        $schema['additionalProperties'] = true;
        self::assertFalse($rules->hasFlatObjectProperties($schema, $components));
    }

    public function testAcceptsOnlyBoundedStringQueryMapShapes(): void
    {
        $rules = new ParameterSchemaRules();
        $schema = [
            'type' => 'object',
            'propertyNames' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
            'additionalProperties' => ['type' => 'string', 'maxLength' => 100],
            'maxProperties' => 25,
        ];

        self::assertTrue($rules->supportsStringQueryMap($schema));
        $schema['minProperties'] = 1;
        self::assertFalse($rules->supportsStringQueryMap($schema));
        unset($schema['minProperties']);
        $schema['additionalProperties']['minLength'] = 101;
        self::assertFalse($rules->supportsStringQueryMap($schema));
        $schema['additionalProperties']['minLength'] = 10;
        self::assertTrue($rules->supportsStringQueryMap($schema));
        $schema['additionalProperties']['maxLength'] = -1;
        self::assertFalse($rules->supportsStringQueryMap($schema));
    }

    public function testChecksScalarSchemasThroughComponentReferences(): void
    {
        $rules = new ParameterSchemaRules();
        $components = [
            'Scalar' => ['type' => ['integer', 'null']],
            'Object' => ['type' => 'object', 'properties' => []],
            'Alias' => ['$ref' => '#/components/schemas/Scalar'],
        ];

        self::assertTrue($rules->isScalarParameterSchema(['$ref' => '#/components/schemas/Alias'], $components));
        self::assertFalse($rules->isScalarParameterSchema(['$ref' => '#/components/schemas/Object'], $components));
        self::assertTrue($rules->isScalarParameterSchema(['enum' => ['a', 'b']], []));
    }
}
