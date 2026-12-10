<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\PathItem;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationNameCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class OperationNameCheckTest extends TestCase
{
    public function testReportsOperationIdsThatNormalizeToTheSameMethodWithinAnApiGroup(): void
    {
        $first = new Operation();
        $first->operationId = 'getPet';
        $first->tags = ['Pets'];
        $second = new Operation();
        $second->operationId = 'get_pet';
        $second->tags = ['Pets'];
        $spec = new OpenApiSpec();
        $spec->paths = [
            '/pets/{id}' => $this->pathWith('get', $first),
            '/animals/{id}' => $this->pathWith('get', $second),
        ];
        $diagnostics = new DiagnosticBag();

        (new OperationNameCheck())->check($this->context($spec, $diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('name.operation-collision', $diagnostics->all()[0]->code);
        self::assertSame('/paths/~1animals~1{id}/get/operationId', $diagnostics->all()[0]->pointer);
    }

    public function testAllowsSameMethodNameInDifferentApiGroups(): void
    {
        $petsOperation = new Operation();
        $petsOperation->operationId = 'getPet';
        $petsOperation->tags = ['Pets'];
        $animalsOperation = new Operation();
        $animalsOperation->operationId = 'getPet';
        $animalsOperation->tags = ['Animals'];
        $spec = new OpenApiSpec();
        $spec->paths = [
            '/pets' => $this->pathWith('get', $petsOperation),
            '/animals' => $this->pathWith('get', $animalsOperation),
        ];
        $diagnostics = new DiagnosticBag();

        (new OperationNameCheck())->check($this->context($spec, $diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testReportsClientHelperNamesAsReserved(): void
    {
        $operation = new Operation();
        $operation->operationId = 'buildQueryString';
        $spec = new OpenApiSpec();
        $spec->paths = ['/pets' => $this->pathWith('get', $operation)];
        $diagnostics = new DiagnosticBag();
        $config = new GeneratorConfig();
        $config->generationTarget = GenerationTarget::Client;

        (new OperationNameCheck())->check($this->context($spec, $diagnostics, $config));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('name.reserved-method', $diagnostics->all()[0]->code);
        self::assertSame('/paths/~1pets/get/operationId', $diagnostics->all()[0]->pointer);
    }

    private function pathWith(string $method, Operation $operation): PathItem
    {
        $path = new PathItem();
        $path->{$method} = $operation;

        return $path;
    }

    private function context(OpenApiSpec $spec, DiagnosticBag $diagnostics, ?GeneratorConfig $config = null): SpecValidationContext
    {
        return new SpecValidationContext(
            $spec,
            [],
            $config ?? new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
