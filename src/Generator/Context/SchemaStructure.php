<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

class SchemaStructure
{
    /**
     * @param array<PropertyContext> $properties
     * @param array<string> $circularProperties
     * @param array<PropertyContext> $parentConstructorProperties
     * @param array<PropertyContext> $constructorProperties
     * @param array<string, string> $discriminatorCases
     * @param list<string> $implementsInterfaces
     * @param list<string|null> $unionTypes
     * @param list<string|null> $unionArrayItemTypes
     * @param list<bool> $unionAssignable
     * @param list<string>|null $closedObjectProperties
     */
    public function __construct(
        public array $properties,
        public array $circularProperties,
        public ?string $parentClass,
        public array $parentConstructorProperties,
        public array $constructorProperties,
        public array $discriminatorCases,
        public array $implementsInterfaces,
        public array $unionTypes,
        public array $unionArrayItemTypes,
        public bool $hasRawArrayUnionBranch,
        public bool $isUnionWrapper,
        public bool $hasScalarUnionBranch,
        public ?array $closedObjectProperties,
        public ?string $requestDefaultDiscriminatorValue,
        public array $unionAssignable = [],
    ) {
    }
}
