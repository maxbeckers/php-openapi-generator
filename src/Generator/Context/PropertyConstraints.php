<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Spec\Schema;

readonly class PropertyConstraints
{
    /**
     * @param array<string, string> $itemDiscriminatorCases
     */
    public function __construct(
        public bool $required,
        public bool $readOnly,
        public bool $writeOnly,
        public bool $isCircular,
        public ?Schema $schema,
        public array $itemDiscriminatorCases,
    ) {
    }
}
