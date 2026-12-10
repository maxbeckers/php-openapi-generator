<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationScope;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ResponseCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class ResponseCheckTest extends TestCase
{
    public function testReportsWhenAnOperationDeclaresNoResponses(): void
    {
        $diagnostics = new DiagnosticBag();

        (new ResponseCheck())->check(
            $this->scope(new Operation()),
            $this->context([], $diagnostics),
        );

        self::assertSame(['openapi.required'], array_column($diagnostics->all(), 'code'));
        self::assertSame('/paths/~1pets/get/responses', $diagnostics->all()[0]->pointer);
    }

    public function testAcceptsExactStatusesAndDefaultButRejectsInvalidStatus(): void
    {
        $operation = new Operation();
        $operation->responses = [
            '200' => new Response(),
            'default' => new Response(),
            '600' => new Response(),
        ];
        $raw = ['paths' => ['/pets' => ['get' => ['responses' => [
            '200' => [],
            'default' => [],
            '600' => [],
        ]]]]];
        $diagnostics = new DiagnosticBag();

        (new ResponseCheck())->check($this->scope($operation, $raw['paths']['/pets']['get']), $this->context($raw, $diagnostics));

        self::assertSame(['response.status'], array_column($diagnostics->all(), 'code'));
        self::assertSame('/paths/~1pets/get/responses/600', $diagnostics->all()[0]->pointer);
    }

    public function testReportsSuccessRangesAsUnsupported(): void
    {
        $operation = new Operation();
        $operation->responses['2XX'] = new Response();
        $raw = ['paths' => ['/pets' => ['get' => ['responses' => ['2XX' => []]]]]];
        $diagnostics = new DiagnosticBag();

        (new ResponseCheck())->check($this->scope($operation, $raw['paths']['/pets']['get']), $this->context($raw, $diagnostics));

        self::assertSame(['feature.success-range'], array_column($diagnostics->all(), 'code'));
        self::assertSame('/paths/~1pets/get/responses/2XX', $diagnostics->all()[0]->pointer);
    }

    public function testReportsNonStringSchemasForTextRepresentations(): void
    {
        $operation = new Operation();
        $response = new Response();
        $media = new MediaType();
        $media->schema = new Schema();
        $media->schema->type = 'object';
        $response->content['text/plain'] = $media;
        $operation->responses['200'] = $response;
        $rawResponse = [
            'content' => [
                'text/plain' => ['schema' => ['type' => 'object']],
            ],
        ];
        $raw = ['paths' => ['/pets' => ['get' => ['responses' => ['200' => $rawResponse]]]]];
        $diagnostics = new DiagnosticBag();

        (new ResponseCheck())->check($this->scope($operation, $raw['paths']['/pets']['get']), $this->context($raw, $diagnostics));

        self::assertSame(['representation.response'], array_column($diagnostics->all(), 'code'));
        self::assertSame('/paths/~1pets/get/responses/200/content/text~1plain', $diagnostics->all()[0]->pointer);
    }

    /** @param array<string, mixed> $raw */
    private function scope(Operation $operation, array $raw = []): OperationScope
    {
        return new OperationScope('/pets', 'get', $operation, '/paths/~1pets/get', $raw);
    }

    /** @param array<string, mixed> $raw */
    private function context(array $raw, DiagnosticBag $diagnostics): SpecValidationContext
    {
        $spec = new OpenApiSpec();
        $spec->openapi = '3.1.0';
        $config = new GeneratorConfig();
        $config->generationTarget = GenerationTarget::Client;

        return new SpecValidationContext(
            $spec,
            $raw,
            $config,
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
