<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\SchemaFeatureInspector;
use PHPUnit\Framework\TestCase;

final class SchemaFeatureInspectorTest extends TestCase
{
    public function testReportsUnsupportedReferenceSiblingsAtTheirKeywordPointer(): void
    {
        $diagnostics = new DiagnosticBag();
        $inspector = new SchemaFeatureInspector(supportsOpenApi30Nullable: false, componentSchemas: [
            'Name' => ['type' => 'string'],
        ]);

        $inspector->checkFeatures(
            ['$ref' => '#/components/schemas/Name', 'minLength' => 2],
            '/components/schemas/Pet/properties/name',
            $this->reporter($diagnostics),
        );

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.ref-sibling', $diagnostics->all()[0]->code);
        self::assertSame('/components/schemas/Pet/properties/name/minLength', $diagnostics->all()[0]->pointer);
        self::assertSame('error', $diagnostics->all()[0]->severity);
    }

    public function testSupportedScalarIntersectionDoesNotReportUnsupportedAllOfMembers(): void
    {
        $diagnostics = new DiagnosticBag();
        $inspector = new SchemaFeatureInspector(supportsOpenApi30Nullable: false);

        $inspector->checkFeatures([
            'allOf' => [
                ['type' => 'string', 'minLength' => 2],
                ['type' => 'string', 'maxLength' => 10],
            ],
        ], '/components/schemas/Name', $this->reporter($diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testAllowsImpossibleItemsWhenTheArrayMayBeEmpty(): void
    {
        $diagnostics = new DiagnosticBag();

        (new SchemaFeatureInspector(supportsOpenApi30Nullable: false))->checkFeatures([
            'type' => 'array',
            'items' => ['allOf' => [
                ['type' => 'string'],
                ['type' => 'integer'],
            ]],
        ], '/schemas/Values', $this->reporter($diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testAdvancedValidationOptionControlsAdvancedKeywordDiagnostics(): void
    {
        $diagnostics = new DiagnosticBag();
        $node = ['type' => 'object', 'not' => ['type' => 'string']];

        (new SchemaFeatureInspector(supportsOpenApi30Nullable: false))
            ->checkFeatures($node, '/schemas/Value', $this->reporter($diagnostics));
        self::assertSame('feature.unsupported', $diagnostics->all()[0]->code);
        self::assertSame('/schemas/Value/not', $diagnostics->all()[0]->pointer);

        $enabledDiagnostics = new DiagnosticBag();
        (new SchemaFeatureInspector(supportsOpenApi30Nullable: false, advancedValidationEnabled: true))
            ->checkFeatures($node, '/schemas/Value', $this->reporter($enabledDiagnostics));
        self::assertSame([], $enabledDiagnostics->all());
    }

    public function testAdvancedValidationSupportsComposedObjectIntersections(): void
    {
        $diagnostics = new DiagnosticBag();
        $inspector = new SchemaFeatureInspector(
            supportsOpenApi30Nullable: false,
            componentSchemas: [
                'Firewall' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string']],
                ],
            ],
            advancedValidationEnabled: true,
        );

        $inspector->checkFeatures([
            'allOf' => [
                ['$ref' => '#/components/schemas/Firewall'],
                ['anyOf' => [
                    ['required' => ['inbound_rules']],
                    ['required' => ['outbound_rules']],
                ]],
            ],
        ], '/components/schemas/FirewallRequest', $this->reporter($diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testTraversesSchemaChildrenButDoesNotInspectExampleData(): void
    {
        $diagnostics = new DiagnosticBag();
        $inspector = new SchemaFeatureInspector(supportsOpenApi30Nullable: false);

        $inspector->checkFeatures([
            'type' => 'object',
            'example' => ['not' => ['type' => 'string']],
            'properties' => [
                'count' => ['type' => 'integer', 'contains' => ['type' => 'string']],
            ],
        ], '/schemas/Container', $this->reporter($diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.unsupported', $diagnostics->all()[0]->code);
        self::assertSame('/schemas/Container/properties/count/contains', $diagnostics->all()[0]->pointer);
    }

    private function reporter(DiagnosticBag $diagnostics): DiagnosticReporter
    {
        return DiagnosticReporter::forConfiguration($diagnostics, strict: false);
    }
}
