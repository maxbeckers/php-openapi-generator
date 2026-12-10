<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class ParameterSerialization
{
    public function __construct(
        public string $style,
        public bool $explode,
        public bool $deprecated,
        public bool $allowReserved,
        public bool $multiSegment,
    ) {
    }
}
