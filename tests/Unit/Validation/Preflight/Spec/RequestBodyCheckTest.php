<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\RequestBody;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody\RequestBodyCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationScope;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class RequestBodyCheckTest extends TestCase
{
    public function testAcceptsSupportedFormUrlEncodedObject(): void
    {
        $type = 'application/x-www-form-urlencoded';
        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
        ];
        $diagnostics = new DiagnosticBag();

        (new RequestBodyCheck())->check(
            $this->scope($this->requestBody($type, $this->objectSchema()), $this->rawOperation($type, $schema)),
            $this->context($this->raw($type, $schema), $diagnostics),
        );

        self::assertSame([], $diagnostics->all());
    }

    public function testRejectsStructuredSchemaForRawBodyEncoding(): void
    {
        $schema = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $diagnostics = new DiagnosticBag();

        (new RequestBodyCheck())->check(
            $this->scope($this->requestBody('text/plain', $this->objectSchema()), $this->rawOperation('text/plain', $schema)),
            $this->context($this->raw('text/plain', $schema), $diagnostics),
        );

        self::assertSame(['representation.request'], array_column($diagnostics->all(), 'code'));
        self::assertSame('/paths/~1pets/post/requestBody/content/text~1plain', $diagnostics->all()[0]->pointer);
    }

    public function testAcceptsEquivalentJsonAndTextObjectRepresentations(): void
    {
        $schema = ['$ref' => '#/components/schemas/Pet'];
        $body = new RequestBody();
        $body->content['application/json'] = $this->mediaType($this->referenceSchema());
        $body->content['text/plain'] = $this->mediaType($this->referenceSchema());
        $rawOperation = ['requestBody' => ['content' => [
            'application/json' => ['schema' => $schema],
            'text/plain' => ['schema' => $schema],
        ]]];
        $raw = [
            'components' => ['schemas' => ['Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]]],
            'paths' => ['/pets' => ['post' => $rawOperation]],
        ];
        $diagnostics = new DiagnosticBag();

        (new RequestBodyCheck())->check(
            $this->scope($body, $rawOperation),
            $this->context($raw, $diagnostics),
        );

        self::assertSame([], $diagnostics->all());
    }

    public function testReportsInvalidRequestContentType(): void
    {
        $type = "text/plain;\r\nX-Injected: value";
        $schema = ['type' => 'string'];
        $diagnostics = new DiagnosticBag();

        (new RequestBodyCheck())->check(
            $this->scope($this->requestBody($type, $this->stringSchema()), $this->rawOperation($type, $schema)),
            $this->context($this->raw($type, $schema), $diagnostics),
        );

        self::assertSame(['representation.request-content-type'], array_column($diagnostics->all(), 'code'));
    }

    public function testResolvesRequestBodyComponentPointer(): void
    {
        $scope = new OperationScope(
            '/pets',
            'post',
            new Operation(),
            '/paths/~1pets/post',
            ['requestBody' => ['$ref' => '#/components/requestBodies/CreatePet']],
        );

        self::assertSame('/components/requestBodies/CreatePet', RequestBodyCheck::bodyPointer($scope));
    }

    private function requestBody(string $type, Schema $schema): RequestBody
    {
        $body = new RequestBody();
        $body->content[$type] = $this->mediaType($schema);

        return $body;
    }

    private function mediaType(Schema $schema): MediaType
    {
        $media = new MediaType();
        $media->schema = $schema;

        return $media;
    }

    private function objectSchema(): Schema
    {
        $schema = new Schema();
        $schema->type = 'object';
        $property = $this->stringSchema();
        $schema->properties = ['name' => $property];

        return $schema;
    }

    private function stringSchema(): Schema
    {
        $schema = new Schema();
        $schema->type = 'string';

        return $schema;
    }

    private function referenceSchema(): Schema
    {
        $schema = new Schema();
        $schema->ref = '#/components/schemas/Pet';

        return $schema;
    }

    /** @param array<string, mixed> $rawOperation */
    private function scope(RequestBody $body, array $rawOperation): OperationScope
    {
        $operation = new Operation();
        $operation->requestBody = $body;

        return new OperationScope('/pets', 'post', $operation, '/paths/~1pets/post', $rawOperation);
    }

    /** @return array<string, mixed> */
    private function rawOperation(string $type, array $schema): array
    {
        return ['requestBody' => [
            'content' => [$type => ['schema' => $schema]],
        ]];
    }

    /** @return array<string, mixed> */
    private function raw(string $type, array $schema): array
    {
        return ['paths' => [
            '/pets' => ['post' => $this->rawOperation($type, $schema)],
        ]];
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
