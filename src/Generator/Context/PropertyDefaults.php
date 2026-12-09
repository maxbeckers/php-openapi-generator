<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class PropertyDefaults
{
    public function __construct(
        public mixed $default,
        public bool $hasDefault,
        public bool $hasFactoryDefault,
        public mixed $factoryDefault,
        public ?string $enumDefaultType,
        public ?string $enumDefaultCase,
        public ?string $objectDefaultType,
    ) {
    }
}
