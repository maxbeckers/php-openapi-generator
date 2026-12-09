<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticReporter;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\WebhookCheck;
use PHPUnit\Framework\TestCase;

final class WebhookCheckTest extends TestCase
{
    public function testRequiresWebhookOperationsToHaveTypedRequestBodies(): void
    {
        $raw = ['webhooks' => ['onPet' => ['post' => []]]];
        $diagnostics = new DiagnosticBag();

        (new WebhookCheck())->check($this->context('3.1.0', $raw, $diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.webhook-payload', $diagnostics->all()[0]->code);
        self::assertSame('/webhooks/onPet/post/requestBody', $diagnostics->all()[0]->pointer);
    }

    public function testRejectsInlineObjectPayloads(): void
    {
        $raw = [
            'webhooks' => [
                'onPet' => [
                    'post' => [
                        'requestBody' => [
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => ['name' => ['type' => 'string']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();

        (new WebhookCheck())->check($this->context('3.1.0', $raw, $diagnostics));

        self::assertCount(1, $diagnostics->all());
        self::assertSame('feature.webhook-payload', $diagnostics->all()[0]->code);
        self::assertStringContainsString('Inline object', $diagnostics->all()[0]->message);
    }

    public function testAcceptsRequestBodyComponentWithReferencedPayloadSchema(): void
    {
        $raw = [
            'components' => [
                'requestBodies' => [
                    'PetEvent' => [
                        'content' => [
                            'application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/PetEvent'],
                            ],
                        ],
                    ],
                ],
                'schemas' => [
                    'PetEvent' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ],
            ],
            'webhooks' => [
                'onPet' => [
                    'post' => [
                        'requestBody' => ['$ref' => '#/components/requestBodies/PetEvent'],
                    ],
                ],
            ],
        ];
        $diagnostics = new DiagnosticBag();

        (new WebhookCheck())->check($this->context('3.1.0', $raw, $diagnostics));

        self::assertSame([], $diagnostics->all());
    }

    public function testChecksQueryWebhookOperationsOnlyForOpenApi32(): void
    {
        $raw = ['webhooks' => ['search' => ['query' => []]]];
        $legacyDiagnostics = new DiagnosticBag();
        (new WebhookCheck())->check($this->context('3.1.0', $raw, $legacyDiagnostics));
        self::assertSame([], $legacyDiagnostics->all());

        $currentDiagnostics = new DiagnosticBag();
        (new WebhookCheck())->check($this->context('3.2.0', $raw, $currentDiagnostics));
        self::assertSame(['feature.webhook-payload'], array_column($currentDiagnostics->all(), 'code'));
        self::assertSame('/webhooks/search/query/requestBody', $currentDiagnostics->all()[0]->pointer);
    }

    private function context(string $version, array $raw, DiagnosticBag $diagnostics): SpecValidationContext
    {
        $spec = new OpenApiSpec();
        $spec->openapi = $version;

        return new SpecValidationContext(
            $spec,
            $raw,
            new GeneratorConfig(),
            DiagnosticReporter::forConfiguration($diagnostics, strict: false),
        );
    }
}
