<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Service;

use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;

final readonly class PreparedOpenApiSpec
{
    /**
     * @param array{generatedAt: string, openapiVersion: ?string, apiVersion: ?string, generatorVersion: ?string} $generationMeta
     */
    public function __construct(
        public OpenApiSpec $spec,
        public array $generationMeta,
    ) {
    }
}
