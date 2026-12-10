<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class PropertyDocumentation
{
    /**
     * @param array<string, mixed> $extensions
     */
    public function __construct(
        public ?string $description,
        public array $extensions,
    ) {
    }
}
