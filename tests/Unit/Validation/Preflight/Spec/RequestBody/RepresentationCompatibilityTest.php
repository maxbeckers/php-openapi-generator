<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\RepresentationCompatibility;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\RequestRepresentation;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class RepresentationCompatibilityTest extends TestCase
{
    public function testAcceptsEquivalentJsonMediaTypesWithTheSameSchema(): void
    {
        $schema = ['type' => 'string'];
        $representations = [
            $this->representation('application/json', $schema, $schema),
            $this->representation('application/problem+json', $schema, $schema),
        ];

        self::assertTrue($this->compatibility()->isCompatible($representations, bodyRequired: false));
    }

    public function testRejectsUnsupportedOrDifferentSchemaAlternatives(): void
    {
        $schema = ['type' => 'string'];
        $sameSchema = [
            $this->representation('application/json', $schema, $schema),
            $this->representation('application/problem+json', $schema, $schema),
        ];
        $sameSchema[1] = $sameSchema[1]->withUnsupported(true);
        self::assertFalse($this->compatibility()->isCompatible($sameSchema, bodyRequired: false));

        $differentSchemas = [
            $this->representation('application/json', ['type' => 'string'], ['type' => 'string']),
            $this->representation('application/problem+json', ['type' => 'integer'], ['type' => 'integer']),
        ];
        self::assertFalse($this->compatibility()->isCompatible($differentSchemas, bodyRequired: false));
    }

    public function testAllowsJsonAndMultipartForTheSameReferencedObjectWhenMappingsExist(): void
    {
        $reference = ['$ref' => '#/components/schemas/Pet'];
        $resolved = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $representations = [
            $this->representation('application/json', $reference, $resolved),
            $this->representation('multipart/form-data', $reference, $resolved),
        ];
        $raw = ['components' => ['schemas' => ['Pet' => $resolved]]];

        self::assertTrue($this->compatibility($raw)->isCompatible($representations, bodyRequired: true));

        $config = new GeneratorConfig();
        $config->generateFromArray = false;
        self::assertFalse($this->compatibility($raw, $config)->isCompatible($representations, bodyRequired: true));
    }

    private function representation(
        string $type,
        array $schema,
        array $resolvedSchema,
        mixed $mediaEncoding = [],
    ): RequestRepresentation {
        return new RequestRepresentation($type, $schema, $resolvedSchema, $mediaEncoding);
    }

    /** @param array<string, mixed> $raw */
    private function compatibility(array $raw = [], ?GeneratorConfig $config = null): RepresentationCompatibility
    {
        $spec = new OpenApiSpec();
        $spec->openapi = '3.1.0';
        $diagnostics = new DiagnosticBag();

        return new RepresentationCompatibility(new SpecValidationContext(
            $spec,
            $raw,
            $config ?? new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        ));
    }
}
