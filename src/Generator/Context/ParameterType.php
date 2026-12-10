<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class ParameterType
{
    /**
     * @param array<string, string> $objectFieldTypes
     */
    public function __construct(
        public string $phpType,
        public ?string $docType,
        public ?string $format,
        public string $valueType,
        public bool $isObject,
        public array $objectFieldTypes,
        public bool $isBooleanEnum,
        public ?string $unsetValueType,
    ) {
    }
}
