<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Generator\ImportManager;

/**
 * Shared generated-contract context for top-level OpenAPI webhooks.
 */
readonly class WebhookGroupContext
{
    /**
     * @param WebhookOperationContext[] $operations
     */
    public function __construct(
        public string $namespace,
        public string $providerInterfaceName,
        public string $handlerInterfaceName,
        public array $operations,
        public ImportManager $imports,
    ) {
    }
}
