<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\PathItem;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RouteAmbiguityCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class RouteAmbiguityCheckTest extends TestCase
{
    public function testReportsRoutesWithEquivalentTemplatesAndOverlappingMethods(): void
    {
        $spec = new OpenApiSpec();
        $spec->paths = [
            '/pets/{petId}' => $this->pathWith('get'),
            '/pets/{id}' => $this->pathWith('get'),
        ];
        $diagnostics = new DiagnosticBag();

        (new RouteAmbiguityCheck())->check($this->context($spec, $diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('route.ambiguous', $diagnostics->all()[0]->code);
        self::assertSame('/paths/~1pets~1{id}', $diagnostics->all()[0]->pointer);
        self::assertSame('error', $diagnostics->all()[0]->severity);
    }

    public function testAllowsEquivalentTemplatesWithDifferentMethodsAndDistinctTemplates(): void
    {
        $spec = new OpenApiSpec();
        $spec->paths = [
            '/pets/{petId}' => $this->pathWith('get'),
            '/pets/{id}' => $this->pathWith('post'),
            '/animals/{id}' => $this->pathWith('get'),
        ];
        $diagnostics = new DiagnosticBag();

        (new RouteAmbiguityCheck())->check($this->context($spec, $diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testRunsOnlyForPsr15ServerGeneration(): void
    {
        $spec = new OpenApiSpec();
        $spec->paths = [
            '/pets/{petId}' => $this->pathWith('get'),
            '/pets/{id}' => $this->pathWith('get'),
        ];
        foreach ([
            [GenerationTarget::Server, FrameworkTarget::Symfony],
            [GenerationTarget::Server, FrameworkTarget::None],
            [GenerationTarget::Client, FrameworkTarget::Psr15],
        ] as [$target, $framework]) {
            $diagnostics = new DiagnosticBag();
            $config = new GeneratorConfig();
            $config->generationTarget = $target;
            $config->frameworkTarget = $framework;

            (new RouteAmbiguityCheck())->check($this->context($spec, $diagnostics, $config));

            self::assertSame([], $diagnostics->all());
        }
    }

    private function pathWith(string $method): PathItem
    {
        $path = new PathItem();
        $path->{$method} = new Operation();

        return $path;
    }

    private function context(OpenApiSpec $spec, DiagnosticBag $diagnostics, ?GeneratorConfig $config = null): SpecValidationContext
    {
        if ($config === null) {
            $config = new GeneratorConfig();
            $config->generationTarget = GenerationTarget::Server;
            $config->frameworkTarget = FrameworkTarget::Psr15;
        }

        return new SpecValidationContext(
            $spec,
            [],
            $config,
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
