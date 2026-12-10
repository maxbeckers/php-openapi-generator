<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\MultipartBodyInspector;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\RepresentationFindings;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class MultipartBodyInspectorTest extends TestCase
{
    public function testAcceptsScalarMultipartFieldsWithSupportedEncoding(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'count' => ['type' => 'integer'],
            ],
            'additionalProperties' => false,
        ];
        $media = [
            'encoding' => [
                'name' => ['contentType' => 'text/plain'],
                'count' => ['style' => 'form', 'explode' => true],
            ],
        ];
        $findings = new RepresentationFindings();

        $this->inspector()->inspect($schema, $media, $findings);

        self::assertFalse($findings->isUnsupported());
    }

    public function testRejectsUnknownFieldsAndUnsupportedEncodingOptions(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'additionalProperties' => false,
        ];
        $findings = new RepresentationFindings();

        $this->inspector()->inspect($schema, [
            'encoding' => [
                'missing' => ['contentType' => 'application/json'],
                'name' => ['style' => 'deepObject'],
            ],
        ], $findings);

        self::assertTrue($findings->isUnsupported());
    }

    public function testRejectsNonObjectMultipartSchemas(): void
    {
        $findings = new RepresentationFindings();

        $this->inspector()->inspect(['type' => 'string'], [], $findings);

        self::assertTrue($findings->isUnsupported());
    }

    private function inspector(): MultipartBodyInspector
    {
        $spec = new OpenApiSpec();
        $spec->openapi = '3.1.0';
        $diagnostics = new DiagnosticBag();

        return new MultipartBodyInspector(new SpecValidationContext(
            $spec,
            [],
            new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        ));
    }
}
