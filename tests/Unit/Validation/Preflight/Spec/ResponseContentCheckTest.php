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
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ResponseContentCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\ResponseScope;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class ResponseContentCheckTest extends TestCase
{
    public function testRejectsMalformedResponseContentTypes(): void
    {
        $response = new Response();
        $response->content['invalid type'] = new MediaType();
        $diagnostics = new DiagnosticBag();

        (new ResponseContentCheck())->check(
            $this->scope($response),
            null,
            $this->context($this->rawContent(['invalid type' => []]), $diagnostics),
        );

        self::assertSame(['representation.response'], array_column($diagnostics->all(), 'code'));
        self::assertSame(
            '/paths/~1pets/get/responses/200/content/invalid type',
            $diagnostics->all()[0]->pointer,
        );
    }

    public function testRequiresTypedResponsesForServerSentEvents(): void
    {
        $response = new Response();
        $stream = new MediaType();
        $stream->schema = $this->stringSchema();
        $response->content['text/event-stream'] = $stream;
        $raw = $this->rawContent(['text/event-stream' => ['schema' => ['type' => 'string']]]);
        $diagnostics = new DiagnosticBag();

        (new ResponseContentCheck())->check($this->scope($response), null, $this->context($raw, $diagnostics));

        self::assertSame(['representation.response'], array_column($diagnostics->all(), 'code'));
        self::assertStringContainsString('separate streaming response API', $diagnostics->all()[0]->message);

        $typedDiagnostics = new DiagnosticBag();
        $config = new GeneratorConfig();
        $config->generationTarget = GenerationTarget::Client;
        $config->typedResponses = true;
        (new ResponseContentCheck())->check(
            $this->scope($response),
            null,
            $this->context($raw, $typedDiagnostics, $config),
        );

        self::assertSame([], $typedDiagnostics->all());
    }

    public function testRejectsDifferentAlternativeSchemasWithoutASelector(): void
    {
        $response = new Response();
        $object = new MediaType();
        $object->schema = new Schema();
        $object->schema->type = 'object';
        $text = new MediaType();
        $text->schema = $this->stringSchema();
        $response->content = [
            'application/json' => $object,
            'application/problem+json' => $text,
        ];
        $raw = $this->rawContent([
            'application/json' => ['schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]],
            'application/problem+json' => ['schema' => ['type' => 'string']],
        ]);
        $diagnostics = new DiagnosticBag();

        (new ResponseContentCheck())->check(
            $this->scope($response),
            null,
            $this->context($raw, $diagnostics),
        );

        self::assertSame(['representation.response'], array_column($diagnostics->all(), 'code'));
        self::assertSame(
            '/paths/~1pets/get/responses/200/content/application~1problem+json',
            $diagnostics->all()[0]->pointer,
        );
        self::assertStringContainsString('Alternative response representations', $diagnostics->all()[0]->message);
    }

    private function scope(Response $response): ResponseScope
    {
        $operation = new Operation();

        return new ResponseScope(
            new OperationScope('/pets', 'get', $operation, '/paths/~1pets/get', []),
            '200',
            $response,
            '/paths/~1pets/get/responses/200',
            false,
            false,
        );
    }

    private function stringSchema(): Schema
    {
        $schema = new Schema();
        $schema->type = 'string';

        return $schema;
    }

    /** @param array<string, mixed> $content */
    private function rawContent(array $content): array
    {
        return ['paths' => [
            '/pets' => [
                'get' => [
                    'responses' => [
                        '200' => ['content' => $content],
                    ],
                ],
            ],
        ]];
    }

    /** @param array<string, mixed> $raw */
    private function context(array $raw, DiagnosticBag $diagnostics, ?GeneratorConfig $config = null): SpecValidationContext
    {
        $spec = new OpenApiSpec();
        $spec->openapi = '3.1.0';
        $config ??= new GeneratorConfig();
        $config->generationTarget = GenerationTarget::Client;

        return new SpecValidationContext(
            $spec,
            $raw,
            $config,
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
