<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator\Context;

use MaxBeckers\OpenApiGenerator\Generator\Context\ResponseContext;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use PHPUnit\Framework\TestCase;

final class ResponseContextTest extends TestCase
{
    public function testEmptySuccessStatusesAreExcludedFromResponseEncodingArms(): void
    {
        $operation = new Operation();
        $operation->responses['200'] = $this->jsonResponse();
        $operation->responses['204'] = $this->jsonResponse();

        $context = new ResponseContext(
            returnType: 'mixed',
            returnsArray: false,
            successCodes: ['200', '204'],
            errorCodes: [],
            successResponses: ['200' => null, '204' => 'mixed'],
            returnTypes: [],
            returnsNullable: false,
            errorResponses: [],
            errorMediaModels: [],
            successMediaResponses: [],
            serverMediaAlternatives: [],
            serverSingleJsonSuccessModels: [],
            clientStatusMediaResponses: [],
            clientArrayObjectUnionMedia: [],
            returnsEnum: false,
            unmodeledJsonObjectResponse: false,
            operation: $operation,
            httpMethod: 'get',
            representation: new ResponseRepresentationRules(),
        );

        self::assertSame(
            [['$statusCode === 204', 'json']],
            $context->responseEncodingArms(),
        );
    }

    private function jsonResponse(): Response
    {
        $response = new Response();
        $response->content['application/json'] = new MediaType();

        return $response;
    }
}
