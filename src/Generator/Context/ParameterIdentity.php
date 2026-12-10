<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class ParameterIdentity
{
    public function __construct(
        public string $name,
        public string $wireName,
        public string $in,
        public ?string $description,
    ) {
    }
}
