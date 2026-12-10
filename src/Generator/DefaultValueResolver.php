<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class DefaultValueResolver
{
    public function __construct(
        private NamingStrategy $naming,
        private SchemaResolver $resolver,
    ) {
    }

    public function enumCaseForDefault(Schema $propertySchema, Components $components): ?string
    {
        if ($propertySchema->ref === null || !$propertySchema->hasDefault || $propertySchema->default === null) {
            return null;
        }

        $enumName = SchemaReference::lastSegment($propertySchema->ref);
        $enum = $components->schemas[$enumName] ?? null;
        foreach ($enum->enum ?? [] as $value) {
            if ($value !== $propertySchema->default) {
                continue;
            }

            return is_bool($value)
                ? ($value ? 'TrueValue' : 'FalseValue')
                : $this->naming->enumCaseName((string) $value);
        }

        return null;
    }

    public function objectTypeForDefault(Schema $propertySchema, Components $components, string $phpType): ?string
    {
        if ($propertySchema->ref === null || !$propertySchema->hasDefault || !is_array($propertySchema->default)) {
            return null;
        }

        $typeName = SchemaReference::lastSegment($propertySchema->ref);
        $schema = $components->schemas[$typeName] ?? null;
        if ($this->resolver->getKind($typeName) !== SchemaKind::Object
            || $schema === null
            || $schema->required !== []
            || $schema->allOf !== []
            || $schema->oneOf !== []
            || $schema->anyOf !== []
        ) {
            return null;
        }
        if ($propertySchema->default !== []
            && !$this->defaultMatchesObjectPropertyDefaults($propertySchema->default, $schema)
        ) {
            return null;
        }

        return $phpType;
    }

    /**
     * @param array<array-key, mixed> $default
     */
    private function defaultMatchesObjectPropertyDefaults(array $default, Schema $schema): bool
    {
        if (array_is_list($default) || count($default) !== count($schema->properties)) {
            return false;
        }

        foreach ($schema->properties as $name => $property) {
            if (!$property->hasDefault || !array_key_exists($name, $default)
                || $default[$name] !== $property->default
            ) {
                return false;
            }
        }

        return true;
    }
}
