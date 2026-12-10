<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\UndiscriminatedUnionHydrationCheck;
use PHPUnit\Framework\TestCase;

final class UndiscriminatedUnionHydrationCheckTest extends TestCase
{
    public function testAcceptsInlineScalarAndStandaloneReferencedObjectBranches(): void
    {
        $schemas = [
            'Pet' => [
                'type' => 'object',
                'oneOf' => [
                    ['type' => 'string'],
                    ['$ref' => '#/components/schemas/Cat'],
                ],
            ],
            'Cat' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
        ];
        $diagnostics = new DiagnosticBag();

        (new UndiscriminatedUnionHydrationCheck())->check($this->context($schemas, $diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testRejectsMissingAndComposedReferencedObjectBranches(): void
    {
        $schemas = [
            'Pet' => [
                'type' => 'object',
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Missing'],
                    ['$ref' => '#/components/schemas/Child'],
                ],
            ],
            'Child' => [
                'allOf' => [
                    ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();

        (new UndiscriminatedUnionHydrationCheck())->check($this->context($schemas, $diagnostics));

        self::assertCount(2, $diagnostics->all());
        self::assertSame(
            ['/components/schemas/Pet/oneOf/0', '/components/schemas/Pet/oneOf/1'],
            array_column($diagnostics->all(), 'pointer'),
        );
        self::assertSame(
            ['feature.composition-branch', 'feature.composition-branch'],
            array_column($diagnostics->all(), 'code'),
        );
    }

    public function testDiscriminatedUnionsAndSentinelRequiredPropertyUnionsAreSkipped(): void
    {
        $schemas = [
            'Discriminated' => [
                'type' => 'object',
                'discriminator' => ['propertyName' => 'kind'],
                'oneOf' => [['type' => 'integer']],
            ],
            'RequiredChoice' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
                'anyOf' => [['required' => ['id']], ['required' => ['name']]],
                'not' => ['required' => ['id', 'name']],
            ],
        ];
        $config = new GeneratorConfig();
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $diagnostics = new DiagnosticBag();

        (new UndiscriminatedUnionHydrationCheck())->check($this->context($schemas, $diagnostics, $config));

        self::assertSame([], $diagnostics->all());
    }

    public function testReportsUnsupportedInlineCompositionBranches(): void
    {
        $schemas = [
            'Pet' => [
                'type' => 'object',
                'properties' => [],
                'anyOf' => [
                    ['allOf' => [['type' => 'string']]],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();

        (new UndiscriminatedUnionHydrationCheck())->check($this->context($schemas, $diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.composition-branch', $diagnostics->all()[0]->code);
        self::assertSame('/components/schemas/Pet/anyOf/0', $diagnostics->all()[0]->pointer);
    }

    /** @param array<string, mixed> $schemas */
    private function context(array $schemas, DiagnosticBag $diagnostics, ?GeneratorConfig $config = null): SpecValidationContext
    {
        $raw = ['components' => ['schemas' => $schemas]];

        return new SpecValidationContext(
            new OpenApiSpec(),
            $raw,
            $config ?? new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
