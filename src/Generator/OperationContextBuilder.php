<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Generator\Context\ApiGroupContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\OperationContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\WebhookGroupContext;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use InvalidArgumentException;

/**
 * Builds ApiGroupContext objects from an OpenApiSpec.
 *
 * Groups operations by the first tag; untagged operations go into 'Default'.
 */
readonly class OperationContextBuilder
{
    private SecurityResolver $securityResolver;
    private OperationContextFactory $operationContextFactory;
    private WebhookContextBuilder $webhookContextBuilder;

    public function __construct(
        private GeneratorConfig $config,
        private NamingStrategy $naming,
        private SchemaResolver $resolver,
    ) {
        $this->securityResolver = new SecurityResolver($naming);
        $this->operationContextFactory = new OperationContextFactory($config, $naming, $resolver);
        $this->webhookContextBuilder = new WebhookContextBuilder(
            $naming,
            $this->resolveApiNamespace(),
            fn (string $path, string $method, Operation $operation, Components $components): OperationContext => $this->operationContextFactory->build($path, $method, $operation, $components),
        );
    }

    /**
     * @return list<ApiGroupContext>
     */
    public function build(OpenApiSpec $spec): array
    {
        $groups = [];   // tag → ['operations' => OperationContext[]]
        $isClient = $this->config->generationTarget === GenerationTarget::Client;
        $securitySchemes = $isClient && $this->config->generateSecuritySchemes
            ? $this->securityResolver->buildSchemes($spec->components)
            : [];
        $apiTags = [];
        foreach ($spec->paths as $pathItem) {
            foreach ($pathItem->getOperations() as $operation) {
                $tag = $operation->tags[0] ?? 'Default';
                $apiTags[$tag] = $tag;
            }
        }
        $apiGroupNames = $this->naming->apiGroupNames(array_values($apiTags));

        foreach ($spec->paths as $path => $pathItem) {
            foreach ($pathItem->getOperations() as $httpMethod => $operation) {
                $tag = $operation->tags[0] ?? 'Default';
                $opCtx = $this->operationContextFactory->build(
                    $path,
                    $httpMethod,
                    $operation,
                    $spec->components,
                    $securitySchemes === [] ? null : $this->securityResolver->resolve($operation, $spec->security, $securitySchemes),
                );
                foreach ($groups[$tag] ?? [] as $existingOperation) {
                    if ($existingOperation->identity->operationId === $opCtx->identity->operationId) {
                        throw new InvalidArgumentException(sprintf(
                            'Operations "%s" and "%s" in tag "%s" both normalize to PHP method "%s".',
                            $existingOperation->identity->operationId,
                            $opCtx->identity->operationId,
                            $tag,
                            $opCtx->identity->operationId,
                        ));
                    }
                }
                $groups[$tag][] = $opCtx;
            }
        }

        $apiNamespace = $this->resolveApiNamespace();
        $result = [];

        foreach ($groups as $tag => $operations) {
            $className = $apiGroupNames[$tag];
            $imports = new ImportManager($apiNamespace);
            $interfaceImports = new ImportManager($apiNamespace);
            $groupSchemes = [];
            if ($this->config->typedResponses) {
                $imports->add($apiNamespace . '\\ApiResponse');
                $interfaceImports->add($apiNamespace . '\\ApiResponse');
            }

            // Register all return/param types with the import manager
            foreach ($operations as $op) {
                foreach ($op->security->alternatives ?? [] as $alternative) {
                    foreach ($alternative as $schemeName) {
                        $groupSchemes[$schemeName] = $securitySchemes[$schemeName];
                    }
                }
                if ($isClient && ($this->config->typedErrorResponses || $op->response->hasErrorAlternatives())) {
                    $imports->add($apiNamespace . '\\Exception\\ApiException');
                }
                if ($isClient && $this->config->typedErrorResponses) {
                    foreach ($op->response->errorExceptionClasses() as $exceptionClass) {
                        $imports->add($apiNamespace . '\\Exception\\' . $exceptionClass);
                    }
                    foreach ($op->response->errorResponses as $status => $errorType) {
                        if ($errorType !== null && ($op->response->errorMediaModels[$status] ?? []) === []) {
                            $imports->add($errorType);
                        }
                    }
                }
                if ($op->request->type !== null && str_contains($op->request->type, '\\')) {
                    foreach (explode('|', $op->request->type) as $type) {
                        if ($this->config->generationTarget === GenerationTarget::Server
                            && $this->config->frameworkTarget === FrameworkTarget::Psr15
                            && str_ends_with($type, '[]')
                        ) {
                            continue;
                        }
                        if (str_ends_with($type, '[]')) {
                            $type = substr($type, 0, -2);
                        }
                        if (str_contains($type, '\\')) {
                            $imports->add($type);
                            $interfaceImports->add($type);
                        }
                    }
                }
                if ($op->response->returnType !== 'void' && $op->response->returnType !== 'mixed') {
                    foreach ($op->response->returnTypes as $returnType) {
                        if (!str_contains($returnType, '\\')) {
                            continue;
                        }
                        $isArray = str_ends_with($returnType, '[]');
                        $type = $returnType;
                        while (str_ends_with($type, '[]')) {
                            $type = substr($type, 0, -2);
                        }
                        if (!$isArray || $this->config->generationTarget === GenerationTarget::Client) {
                            $imports->add($type);
                        }
                        if (!$isArray) {
                            $interfaceImports->add($type);
                        }
                    }
                }
                foreach ($op->parameters->allParams() as $param) {
                    foreach ($param->importTypes() as $importType) {
                        $imports->add($importType);
                        $interfaceImports->add($importType);
                    }
                }
            }

            $result[] = new ApiGroupContext(
                tag: $tag,
                className: $className,
                namespace: $apiNamespace,
                operations: $operations,
                imports: $imports,
                interfaceImports: $interfaceImports,
                securitySchemes: $groupSchemes,
                allSecuritySchemes: $securitySchemes,
            );
        }

        return $result;
    }

    /**
     * Build the shared provider/handler contract context for top-level webhooks.
     */
    public function buildWebhooks(OpenApiSpec $spec): ?WebhookGroupContext
    {
        return $this->webhookContextBuilder->build($spec);
    }

    private function resolveApiNamespace(): string
    {
        if ($this->config->apiNamespace !== '') {
            return $this->config->apiNamespace;
        }
        // Default: modelNamespace parent + '\Api'
        $parts = explode('\\', rtrim($this->config->modelNamespace, '\\'));
        array_pop($parts);

        return implode('\\', $parts) . '\\Api';
    }

}
