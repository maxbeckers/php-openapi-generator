<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class PropertyIdentity
{
    public function __construct(
        public string $wireName,
        public string $phpName,
    ) {
    }
}
