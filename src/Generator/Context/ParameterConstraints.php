<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class ParameterConstraints
{
    /**
     * @param array{minProperties: int|null, maxProperties: int|null, minKeyLength: int|null, maxKeyLength: int|null, minValueLength: int|null, maxValueLength: int|null}|null $queryMapBounds
     */
    public function __construct(
        public bool $required,
        public ?array $queryMapBounds,
        public bool $nullableDeepObject,
    ) {
    }
}
