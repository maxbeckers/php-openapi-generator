<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\RequestBody;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationFeatureCheck;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\OperationScope;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use PHPUnit\Framework\TestCase;

final class OperationFeatureCheckTest extends TestCase
{
    public function testInspectsSchemaFeaturesInReferencedRequestBody(): void
    {
        $raw = [
            'components' => [
                'requestBodies' => [
                    'CreatePet' => [
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => [
                                            'type' => 'string',
                                            'not' => ['type' => 'integer'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'paths' => [
                '/pets' => [
                    'post' => [
                        'requestBody' => ['$ref' => '#/components/requestBodies/CreatePet'],
                    ],
                ],
            ],
        ];
        $spec = new OpenApiSpec();
        $spec->openapi = '3.1.0';
        $operation = new Operation();
        $operation->requestBody = new RequestBody();
        $scope = new OperationScope(
            '/pets',
            'post',
            $operation,
            '/paths/~1pets/post',
            $raw['paths']['/pets']['post'],
        );
        $diagnostics = new DiagnosticBag();
        $context = new SpecValidationContext(
            $spec,
            $raw,
            new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );

        (new OperationFeatureCheck())->check($scope, $context);

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.unsupported', $diagnostics->all()[0]->code);
        self::assertSame(
            '/components/requestBodies/CreatePet/content/application~1json/schema/properties/name/not',
            $diagnostics->all()[0]->pointer,
        );
    }
}
