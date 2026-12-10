<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class PropertyType
{
    public function __construct(
        public string $phpType,
        public bool $nullable,
        public bool $isEnum,
        public bool $isUnionWrapper,
        public bool $isArrayItemEnum,
        public bool $isArrayItemNullable,
        public bool $isInlineEnum,
        public ?string $unionArrayItemType,
    ) {
    }
}
