<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

use MaxBeckers\OpenApiGenerator\Generator\ImportManager;
use MaxBeckers\OpenApiGenerator\Generator\SchemaKind;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

/**
 * All information about a single schema needed by templates and plugins.
 */
class SchemaContext
{
    /** @var array<bool> */
    public array $unionAssignable = [];

    public function additionalPropertiesName(): string
    {
        $names = array_map(static fn (PropertyContext $property): string => $property->phpName, $this->constructorProperties);
        $name = 'additionalProperties';
        for ($suffix = 2; in_array($name, $names, true); ++$suffix) {
            $name = 'additionalProperties' . $suffix;
        }

        return $name;
    }

    /**
     * @param string $schemaName Original OAS component name (e.g. "Pet")
     * @param string $className Generated PHP class/enum/interface name (with prefix/suffix)
     * @param string $namespace Fully-qualified PHP namespace for the generated file
     * @param SchemaKind $kind What PHP construct to generate
     * @param Schema $schema The resolved spec schema
     * @param PropertyContext[] $properties Resolved + ordered property list
     * @param string[] $circularProperties Property names involved in circular refs
     * @param string|null $parentClass FQCN of parent class (from allOf single-$ref pattern)
     * @param PropertyContext[] $parentConstructorProperties Constructor params expected by parent::__construct()
     * @param PropertyContext[] $constructorProperties Full constructor params for this class (inherited + own)
     * @param array<string, string> $discriminatorCases map of discriminator value => generated class short name
     * @param string[] $implementsInterfaces FQCNs of interfaces this class implements
     * @param list<string|null> $unionTypes FQCNs for generated branches, null for raw-value branches
     * @param list<string|null> $unionArrayItemTypes Generated model FQCNs for array-union item hydration
     * @param array<string, mixed> $validationSchema Serialized schema rules for runtime validation
     * @param array<string, array<string, mixed>> $validationSchemas Referenced schemas for runtime validation
     * @param bool $hasAdvancedValidationRules Whether runtime JSON Schema evaluation is needed
     * @param ImportManager $imports Manages use-statement deduplication
     * @param bool $hasScalarUnionBranch Whether a wrapper accepts a scalar alternative
     * @param list<string>|null $closedObjectProperties Properties allowed by inherited closed-object schemas
     * @param string|null $requestDefaultDiscriminatorValue Discriminator value defaulted during request hydration
     */
    public function __construct(
        public readonly string $schemaName,
        public readonly string $className,
        public readonly string $namespace,
        public readonly SchemaKind $kind,
        public readonly Schema $schema,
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
        public array $validationSchema,
        public array $validationSchemas,
        public bool $hasAdvancedValidationRules,
        public readonly ImportManager $imports,
        public bool $isUnionWrapper = false,
        public bool $hasScalarUnionBranch = false,
        public ?array $closedObjectProperties = null,
        public ?string $requestDefaultDiscriminatorValue = null,
    ) {
    }
}
