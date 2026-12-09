<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\DocumentMetadataCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentMetadataCheckTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield 'OpenAPI 3.0' => ['3.0.4', true];
        yield 'OpenAPI 3.1' => ['3.1.1', true];
        yield 'OpenAPI 3.2' => ['3.2.0', true];
        yield 'unsupported minor' => ['3.3.0', false];
        yield 'missing patch' => ['3.1', false];
        yield 'malformed' => ['openapi', false];
    }

    #[DataProvider('versions')]
    public function testValidatesSupportedOpenApiVersion(string $version, bool $supported): void
    {
        $spec = new OpenApiSpec();
        $spec->openapi = $version;
        $raw = ['info' => ['title' => 'Pets', 'version' => '1.0.0']];
        $diagnostics = new DiagnosticBag();

        (new DocumentMetadataCheck())->check($this->context($spec, $raw, $diagnostics));

        self::assertSame($supported ? [] : ['openapi.version'], array_column($diagnostics->all(), 'code'));
    }

    public function testReportsMissingRequiredMetadataAndUnsupportedCallbacks(): void
    {
        $spec = new OpenApiSpec();
        $spec->openapi = '3.1.0';
        $raw = [
            'info' => ['title' => '', 'version' => null],
            'callbacks' => ['onEvent' => ['callback' => []]],
        ];
        $diagnostics = new DiagnosticBag();

        (new DocumentMetadataCheck())->check($this->context($spec, $raw, $diagnostics));

        self::assertSame(
            ['feature.unsupported', 'openapi.required', 'openapi.required'],
            array_column($diagnostics->all(), 'code'),
        );
        self::assertSame(
            ['/callbacks', '/info/title', '/info/version'],
            array_column($diagnostics->all(), 'pointer'),
        );
        self::assertSame(['warning', 'warning', 'warning'], array_column($diagnostics->all(), 'severity'));
    }

    private function context(OpenApiSpec $spec, array $raw, DiagnosticBag $diagnostics): SpecValidationContext
    {
        return new SpecValidationContext(
            $spec,
            $raw,
            new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
