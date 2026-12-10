<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\IntersectionAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IntersectionAnalyzerTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function conflictingTypes(): iterable
    {
        yield 'disjoint scalar types' => [
            ['allOf' => [['type' => 'string'], ['type' => 'integer']]],
            [],
            true,
        ];
        yield 'integer is compatible with number' => [
            ['allOf' => [['type' => 'integer'], ['type' => 'number']]],
            [],
            false,
        ];
        yield 'component reference types' => [
            ['$ref' => '#/components/schemas/Text', 'type' => 'object'],
            ['Text' => ['type' => 'string']],
            true,
        ];
        yield 'ordinary schema' => [
            ['type' => 'string'],
            [],
            false,
        ];
    }

    #[DataProvider('conflictingTypes')]
    public function testDetectsConflictingTypes(
        array $schema,
        array $componentSchemas,
        bool $expected,
    ): void {
        self::assertSame(
            $expected,
            (new IntersectionAnalyzer(supportsOpenApi30Nullable: true))
                ->hasConflictingIntersectionTypes($schema, $componentSchemas),
        );
    }

    public function testClassifiesScalarIntersectionsBySatisfiabilityAndSupport(): void
    {
        $analyzer = new IntersectionAnalyzer(supportsOpenApi30Nullable: false);

        self::assertSame('supported', $analyzer->scalarIntersectionStatus([
            'allOf' => [
                ['type' => 'string', 'minLength' => 2],
                ['type' => 'string', 'maxLength' => 8],
            ],
        ], []));
        self::assertSame('unsatisfiable', $analyzer->scalarIntersectionStatus([
            'allOf' => [
                ['type' => 'string', 'minLength' => 8],
                ['type' => 'string', 'maxLength' => 2],
            ],
        ], []));
        self::assertSame('unsupported', $analyzer->scalarIntersectionStatus([
            'allOf' => [
                ['type' => 'object'],
                ['type' => 'object'],
            ],
        ], []));
        self::assertSame('supported', $analyzer->scalarIntersectionStatus([
            'allOf' => [
                ['$ref' => '#/components/schemas/Count'],
                ['type' => 'integer', 'maximum' => 10],
            ],
        ], ['Count' => ['type' => 'integer', 'minimum' => 0]]));
    }

    public function testClassifiesObjectIntersectionsIncludingClosedAndConflictingProperties(): void
    {
        $analyzer = new IntersectionAnalyzer(supportsOpenApi30Nullable: true);

        self::assertSame('supported', $analyzer->objectIntersectionStatus([
            'allOf' => [
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
            ],
        ], []));
        self::assertSame('unsatisfiable', $analyzer->objectIntersectionStatus([
            'allOf' => [
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'minLength' => 8]]],
                ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string', 'maxLength' => 2]]],
            ],
        ], []));
        self::assertSame('supported', $analyzer->objectIntersectionStatus([
            'allOf' => [
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'minLength' => 8]]],
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'maxLength' => 2]]],
            ],
        ], []));
        self::assertSame('supported', $analyzer->scalarIntersectionStatus([
            'allOf' => [
                ['type' => 'array', 'items' => ['allOf' => [
                    ['type' => 'string'],
                    ['type' => 'integer'],
                ]]],
                ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ], []));
        self::assertSame('unsupported', $analyzer->objectIntersectionStatus([
            'allOf' => [
                ['type' => 'object', 'additionalProperties' => false, 'properties' => ['name' => ['type' => 'string']]],
                ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
            ],
        ], []));
    }

    public function testFindsObjectCompositionThroughReferencesWithoutLooping(): void
    {
        $analyzer = new IntersectionAnalyzer(supportsOpenApi30Nullable: true);
        $components = [
            'Recursive' => [
                'allOf' => [
                    ['$ref' => '#/components/schemas/Recursive'],
                    ['$ref' => '#/components/schemas/ObjectBranch'],
                ],
            ],
            'ObjectBranch' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        ];

        self::assertTrue($analyzer->containsObjectComposition(
            ['$ref' => '#/components/schemas/Recursive'],
            $components,
        ));
        self::assertFalse($analyzer->containsObjectComposition(
            ['$ref' => '#/components/schemas/Recursive'],
            ['Recursive' => ['$ref' => '#/components/schemas/Recursive']],
        ));
    }
}
