<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\Operation;

final readonly class OperationScope
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public string $path,
        public string $method,
        public Operation $operation,
        public string $pointer,
        public array $raw,
    ) {
    }
}
