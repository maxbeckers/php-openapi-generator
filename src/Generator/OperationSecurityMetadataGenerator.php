<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;

/**
 * Generates the effective OpenAPI security requirements for retained operations.
 */
readonly class OperationSecurityMetadataGenerator
{
    public function __construct(
        private GeneratorConfig $config,
        private TemplateEngine $templateEngine,
    ) {
    }

    /** @return array<string, string> */
    public function generate(OpenApiSpec $spec, string $namespace): array
    {
        $operations = [OpenApi::PATHS => [], OpenApi::WEBHOOKS => []];
        foreach ([OpenApi::PATHS => $spec->paths, OpenApi::WEBHOOKS => $spec->webhooks] as $kind => $pathItems) {
            foreach ($pathItems as $path => $pathItem) {
                foreach ($pathItem->getOperations() as $method => $operation) {
                    $operations[$kind][$path][$method] = [
                        OpenApi::OPERATION_ID => $operation->operationId,
                        OpenApi::SECURITY => $operation->security ?? $spec->security,
                    ];
                }
            }
        }

        $subDir = $this->config->apiOutputDir !== ''
            ? $this->config->apiOutputDir
            : ($this->config->generationTarget === GenerationTarget::Server ? 'Server' : 'Client');

        return [
            $subDir . DIRECTORY_SEPARATOR . 'OperationSecurityMetadata.php' => $this->templateEngine->render(
                'shared/operation-security-metadata.php.twig',
                ['namespace' => $namespace, 'operations' => $operations],
            ),
        ];
    }
}
