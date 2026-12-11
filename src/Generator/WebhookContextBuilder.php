<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use Closure;
use InvalidArgumentException;
use MaxBeckers\OpenApiGenerator\Generator\Context\WebhookGroupContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\WebhookOperationContext;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Operation;

readonly class WebhookContextBuilder
{
    /**
     * @param Closure(string, string, Operation, Components): Context\OperationContext $buildOperationContext
     */
    public function __construct(
        private NamingStrategy $naming,
        private string $namespace,
        private Closure $buildOperationContext,
    ) {
    }

    /**
     * Build the shared provider/handler contract context for top-level webhooks.
     */
    public function build(OpenApiSpec $spec): ?WebhookGroupContext
    {
        if ($spec->webhooks === []) {
            return null;
        }

        $namespace = $this->namespace;
        $imports = new ImportManager($namespace);
        $operations = [];
        $methodNames = [];

        foreach ($spec->webhooks as $name => $pathItem) {
            foreach ($pathItem->getOperations() as $httpMethod => $operation) {
                $context = ($this->buildOperationContext)(
                    '/' . ltrim((string) $name, '/'),
                    $httpMethod,
                    $operation,
                    $spec->components,
                );
                $providerMethod = 'send' . ucfirst($context->identity->operationId);
                $handlerMethod = 'handle' . ucfirst($context->identity->operationId);
                $normalizedName = strtolower($context->identity->operationId);
                if (isset($methodNames[$normalizedName])) {
                    throw new InvalidArgumentException(sprintf(
                        'Webhook operations "%s" and "%s" both normalize to PHP method "%s".',
                        $methodNames[$normalizedName],
                        $name,
                        $context->identity->operationId,
                    ));
                }
                $methodNames[$normalizedName] = (string) $name;

                if ($context->request->type !== null) {
                    foreach (explode('|', $context->request->type) as $type) {
                        if (str_ends_with($type, '[]')) {
                            $type = substr($type, 0, -2);
                        }
                        if (str_contains($type, '\\')) {
                            $imports->add($type);
                        }
                    }
                }
                foreach ($context->response->returnTypes as $type) {
                    if (str_ends_with($type, '[]')) {
                        $type = substr($type, 0, -2);
                    }
                    if (str_contains($type, '\\')) {
                        $imports->add($type);
                    }
                }

                $operations[] = new WebhookOperationContext($context, $providerMethod, $handlerMethod);
            }
        }

        if ($operations === []) {
            return null;
        }

        return new WebhookGroupContext(
            namespace: $namespace,
            providerInterfaceName: $this->naming->className('WebhookProvider') . 'Interface',
            handlerInterfaceName: $this->naming->className('WebhookHandler') . 'Interface',
            operations: $operations,
            imports: $imports,
        );
    }
}
