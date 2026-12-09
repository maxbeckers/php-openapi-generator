<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationScope;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ParameterCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class ParameterCheckTest extends TestCase
{
    public function testReportsMissingAndOptionalPathParameters(): void
    {
        $operation = new Operation();
        $parameter = $this->parameter('id', 'path', 'string');
        $parameter->required = false;
        $operation->parameters[] = $parameter;
        $rawOperation = ['parameters' => [[
            'name' => 'id',
            'in' => 'path',
            'required' => false,
            'schema' => ['type' => 'string'],
        ]]];
        $diagnostics = new DiagnosticBag();

        (new ParameterCheck())->check(
            new OperationScope('/pets/{id}/{locale}', 'get', $operation, '/paths/~1pets~1{id}~1{locale}/get', $rawOperation),
            $this->context([
                'paths' => ['/pets/{id}/{locale}' => ['get' => $rawOperation]],
            ], $diagnostics),
        );

        self::assertSame(
            ['parameter.path-missing', 'parameter.path-required'],
            array_column($diagnostics->all(), 'code'),
        );
    }

    public function testDetectsDuplicateDeclarationsAndResetsBetweenOperations(): void
    {
        $check = new ParameterCheck();
        $operation = new Operation();
        $operation->parameters = [
            $this->parameter('search', 'query', 'string'),
            $this->parameter('search', 'query', 'string'),
        ];
        $rawOperation = ['parameters' => [
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
        ]];
        $raw = ['paths' => ['/pets' => ['get' => $rawOperation]]];
        $diagnostics = new DiagnosticBag();
        $scope = new OperationScope('/pets', 'get', $operation, '/paths/~1pets/get', $rawOperation);

        $check->check($scope, $this->context($raw, $diagnostics));

        self::assertSame(['name.parameter-collision'], array_column($diagnostics->all(), 'code'));

        $nextDiagnostics = new DiagnosticBag();
        $nextOperation = new Operation();
        $nextOperation->parameters[] = $this->parameter('search', 'query', 'string');
        $nextRawOperation = ['parameters' => [
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
        ]];
        $check->check(
            new OperationScope('/animals', 'get', $nextOperation, '/paths/~1animals/get', $nextRawOperation),
            $this->context(['paths' => ['/animals' => ['get' => $nextRawOperation]]], $nextDiagnostics),
        );

        self::assertSame([], $nextDiagnostics->all());
    }

    private function parameter(string $name, string $location, string $type): Parameter
    {
        $parameter = new Parameter();
        $parameter->name = $name;
        $parameter->in = $location;
        $parameter->schema = new Schema();
        $parameter->schema->type = $type;

        return $parameter;
    }

    /** @param array<string, mixed> $raw */
    private function context(array $raw, DiagnosticBag $diagnostics): SpecValidationContext
    {
        return new SpecValidationContext(
            new OpenApiSpec(),
            $raw,
            new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
