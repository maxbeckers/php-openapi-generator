<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class OperationIdentity
{
    /**
     * @param array<string> $tags
     */
    public function __construct(
        public string $operationId,
        public string $httpMethod,
        public string $path,
        public string $phpPath,
        public array $tags,
        public ?string $summary,
        public ?string $description,
        public bool $deprecated,
    ) {
    }
}
