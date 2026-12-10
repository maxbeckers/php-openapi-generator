<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ComponentSchemaCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class ComponentSchemaCheckTest extends TestCase
{
    public function testReportsEnumValuesThatNormalizeToTheSamePhpCase(): void
    {
        $schema = new Schema();
        $schema->enum = ['foo-bar', 'foo_bar'];
        $spec = new OpenApiSpec();
        $spec->components->schemas['Status'] = $schema;
        $raw = [
            'components' => [
                'schemas' => [
                    'Status' => ['type' => 'string', 'enum' => ['foo-bar', 'foo_bar']],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();

        (new ComponentSchemaCheck())->check($this->context($spec, $raw, $diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('name.enum-collision', $diagnostics->all()[0]->code);
        self::assertSame('/components/schemas/Status/enum/1', $diagnostics->all()[0]->pointer);
        self::assertStringContainsString('FooBar', $diagnostics->all()[0]->message);
    }

    public function testReportsEnumsWithNoRepresentableValues(): void
    {
        $schema = new Schema();
        $schema->enum = [null];
        $spec = new OpenApiSpec();
        $spec->components->schemas['Empty'] = $schema;
        $diagnostics = new DiagnosticBag();

        (new ComponentSchemaCheck())->check($this->context(
            $spec,
            ['components' => ['schemas' => ['Empty' => ['enum' => [null]]]]],
            $diagnostics,
        ));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('representation.enum', $diagnostics->all()[0]->code);
        self::assertSame('/components/schemas/Empty/enum', $diagnostics->all()[0]->pointer);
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
