<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator;

use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use PHPUnit\Framework\TestCase;

final class ResponseRepresentationTest extends TestCase
{
    public function testDefaultRulesUseStandardMediaTypes(): void
    {
        self::assertSame('json', (new ResponseRepresentationRules())->kind('text/example+json; charset=utf-8'));
        self::assertSame('binary', (new ResponseRepresentationRules())->kind('application/vnd.example.object'));
        self::assertSame('stream', (new ResponseRepresentationRules())->kind('text/event-stream'));
    }

    public function testExplicitCustomMediaTypesAndObjectSuffixInference(): void
    {
        $custom = new ResponseRepresentationRules(['Application/Vnd.Example.Object']);
        $default = new ResponseRepresentationRules();

        self::assertSame('json', $custom->kind('application/vnd.example.object; charset=utf-8'));
        self::assertSame('binary', $default->kind('application/vnd.example.object'));
        self::assertSame('binary', $custom->kind('application/vnd.other.object'));
        self::assertTrue($default->isInferredObjectJson('application/vnd.example.object'));
        self::assertSame('binary', $default->kind('application/vnd.other.custom'));
    }

    public function testRecognizesOnlySingleBodySuccessStatuses(): void
    {
        $rules = new ResponseRepresentationRules();
        $operation = new Operation();
        $operation->responses['200'] = $this->responseWith('application/json', new Schema());

        self::assertTrue($rules->hasSingleBodySuccess($operation, '200'));
        self::assertFalse($rules->hasSingleBodySuccess($operation, '201'));
        self::assertFalse($rules->hasSingleBodySuccess($operation, 'default'));

        $operation->responses['201'] = new Response();
        self::assertTrue($rules->hasSingleBodySuccess($operation, '200'));

        $operation->responses['201']->content['application/json'] = $this->mediaType(new Schema());
        self::assertFalse($rules->hasSingleBodySuccess($operation, '200'));
    }

    public function testRecognizesDistinctRawSuccessRepresentations(): void
    {
        $rules = new ResponseRepresentationRules();
        $response = $this->responseWith(
            'text/plain',
            $this->stringSchema(),
            'application/octet-stream',
            $this->stringSchema(),
        );

        self::assertTrue($rules->supportsRawSuccessAlternatives($response));

        $response->content['application/json'] = $this->mediaType($this->stringSchema());
        self::assertFalse($rules->supportsRawSuccessAlternatives($response));

        unset($response->content['application/json']);
        $response->content['text/plain']->schema->minLength = 1;
        self::assertFalse($rules->supportsRawSuccessAlternatives($response));
    }

    public function testAcceptsOnlyDistinctJsonErrorAlternatives(): void
    {
        $rules = new ResponseRepresentationRules();
        $response = $this->responseWith(
            'application/json',
            $this->stringSchema(),
            'application/problem+json',
            new Schema(),
        );

        self::assertTrue($rules->supportsUntypedJsonErrorAlternatives($response));

        $response->content['application/problem+json']->schema = $this->stringSchema();
        self::assertFalse($rules->supportsUntypedJsonErrorAlternatives($response));

        $response->content['application/problem+json']->schema = new Schema();
        $response->content['text/plain'] = $this->mediaType($this->stringSchema());
        self::assertFalse($rules->supportsUntypedJsonErrorAlternatives($response));
    }

    private function responseWith(string $type, Schema $schema, ?string $secondType = null, ?Schema $secondSchema = null): Response
    {
        $response = new Response();
        $response->content[$type] = $this->mediaType($schema);
        if ($secondType !== null && $secondSchema !== null) {
            $response->content[$secondType] = $this->mediaType($secondSchema);
        }

        return $response;
    }

    private function mediaType(Schema $schema): MediaType
    {
        $media = new MediaType();
        $media->schema = $schema;

        return $media;
    }

    private function stringSchema(): Schema
    {
        $schema = new Schema();
        $schema->type = 'string';
        $schema->types = ['string'];

        return $schema;
    }
}
