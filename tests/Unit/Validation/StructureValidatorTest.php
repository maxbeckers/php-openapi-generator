<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation;

use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\StructureValidator;
use PHPUnit\Framework\TestCase;

final class StructureValidatorTest extends TestCase
{
    public function testReportsMalformedNestedFieldsAtTheirSourceLocations(): void
    {
        $diagnostics = new DiagnosticBag();
        $source = static fn (string $pointer): array => [
            'external.yaml',
            '/definitions/Pet' . substr($pointer, strlen('/components/schemas/Pet')),
        ];

        (new StructureValidator())->validate([
            'openapi' => '3.1.0',
            'components' => [
                'schemas' => [
                    'Pet' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 'long'],
                        ],
                    ],
                ],
            ],
        ], $diagnostics, 'root.yaml', $source);

        self::assertCount(1, $diagnostics->all());
        self::assertSame('structure.type', $diagnostics->all()[0]->code);
        self::assertSame('external.yaml', $diagnostics->all()[0]->document);
        self::assertSame('/definitions/Pet/properties/name/minLength', $diagnostics->all()[0]->pointer);
    }

    public function testReportsBooleanSchemasAsUnsupportedFeatures(): void
    {
        $diagnostics = new DiagnosticBag();

        (new StructureValidator())->validate([
            'openapi' => '3.1.0',
            'components' => ['schemas' => ['Anything' => false]],
        ], $diagnostics);

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.boolean-schema', $diagnostics->all()[0]->code);
        self::assertSame('/components/schemas/Anything', $diagnostics->all()[0]->pointer);
    }

    public function testAppliesOpenApi32StructuralRulesOnlyToVersion32(): void
    {
        $validator = new StructureValidator();
        $data = [
            'openapi' => '3.2.0',
            'paths' => [
                '/pets' => [
                    'query' => ['operationId' => 42],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();

        $validator->validate($data, $diagnostics);

        self::assertSame(['/paths/~1pets/query/operationId'], array_column($diagnostics->all(), 'pointer'));

        $data['openapi'] = '3.1.0';
        $legacyDiagnostics = new DiagnosticBag();
        $validator->validate($data, $legacyDiagnostics);
        self::assertSame([], $legacyDiagnostics->all());
    }

    public function testReferenceOnlyObjectsSkipChildShapeValidation(): void
    {
        $diagnostics = new DiagnosticBag();

        (new StructureValidator())->validate([
            'openapi' => '3.1.0',
            'components' => [
                'schemas' => [
                    'Referenced' => ['$ref' => '#/components/schemas/Target'],
                ],
            ],
        ], $diagnostics);

        self::assertSame([], $diagnostics->all());
    }
}
