<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterConstraints;
use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterContext;
use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterIdentity;
use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterSerialization;
use MaxBeckers\OpenApiGenerator\Generator\Context\ParameterType;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Parameter;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class ParameterResolver
{
    public function __construct(
        private NamingStrategy $naming,
        private PhpTypeMapper $typeMapper,
    ) {
    }

    /**
     * @param Parameter[] $parameters
     *
     * @return array{list<ParameterContext>, list<ParameterContext>, list<ParameterContext>, list<ParameterContext>}
     */
    public function resolve(array $parameters, Components $components): array
    {
        $parameters = array_values(array_filter(
            $parameters,
            static fn (Parameter $parameter): bool => $parameter->in !== 'header' || $parameter->name !== '',
        ));
        $path = [];
        $query = [];
        $header = [];
        $cookie = [];
        $baseNames = [];
        $nameCounts = [];

        foreach ($parameters as $index => $parameter) {
            $baseNames[$index] = lcfirst($this->naming->className($parameter->name));
            $nameCounts[$baseNames[$index]] = ($nameCounts[$baseNames[$index]] ?? 0) + 1;
        }

        $usedNames = [];
        foreach ($nameCounts as $name => $count) {
            if ($count === 1) {
                $usedNames[$name] = true;
            }
        }

        foreach ($parameters as $index => $parameter) {
            $baseName = $baseNames[$index];
            $name = $baseName;
            if ($nameCounts[$baseName] > 1) {
                $location = ucfirst($parameter->in);
                $name = $baseName . $location;
                $suffix = 2;
                while (isset($usedNames[$name])) {
                    $name = $baseName . $location . $suffix++;
                }
            }
            $usedNames[$name] = true;

            $schema = $parameter->schema;
            $phpType = $schema !== null ? $this->typeMapper->schemaToPhpType($schema, $components) : 'string';
            $isObject = $schema !== null && $this->isObjectSchema($schema, $components);
            if ($isObject && $schema->ref === null) {
                $phpType = 'array';
            }
            [$format, $valueType] = $schema !== null
                ? $this->typeMapper->parameterValueType($schema, $components)
                : [null, 'string'];

            if ($format !== null) {
                $phpType = str_ends_with($phpType, '[]') ? '\\DateTimeInterface[]' : '\\DateTimeInterface';
            }

            $defaultStyle = in_array($parameter->in, ['query', 'cookie'], true) ? 'form' : 'simple';
            $style = $parameter->style ?? $defaultStyle;
            $queryMapBounds = $schema !== null && $isObject && $parameter->in === 'query' && $style === 'deepObject'
                && !$parameter->required && $schema->ref === null
                ? $this->queryMapBounds($schema, $components)
                : null;
            $nullableDeepObject = $queryMapBounds !== null
                && $this->typeMapper->isNullableSchema($schema, $components);
            $docType = $queryMapBounds !== null ? 'array<array-key, string>' : null;
            if (str_ends_with($phpType, '[]')) {
                $itemType = substr($phpType, 0, -2);
                $docType = 'list<' . (str_contains($itemType, '\\') ? '\\' . ltrim($itemType, '\\') : $itemType) . '>';
                $phpType = 'array';
            } elseif ($phpType === 'array' && $docType === null) {
                $docType = 'array<array-key, mixed>';
            }

            if (!$parameter->required || ($schema !== null && $this->typeMapper->isNullableSchema($schema, $components))) {
                if ($phpType !== 'mixed' && $phpType !== 'null'
                    && !str_starts_with($phpType, '?') && !in_array('null', explode('|', $phpType), true)
                ) {
                    $phpType = str_contains($phpType, '|') ? $phpType . '|null' : '?' . $phpType;
                }
                if ($docType !== null) {
                    $docType .= '|null';
                }
            }

            $context = new ParameterContext(
                identity: new ParameterIdentity(
                    name: $name,
                    wireName: $parameter->name,
                    in: $parameter->in,
                    description: $parameter->description,
                ),
                type: new ParameterType(
                    phpType: $phpType,
                    docType: $docType,
                    format: $format,
                    valueType: $valueType,
                    isObject: $isObject,
                    objectFieldTypes: $schema !== null && $isObject ? $this->objectFieldTypes($schema, $components) : [],
                    isBooleanEnum: $this->isBooleanEnumSchema($schema, $components),
                    unsetValueType: $nullableDeepObject ? $this->naming->modelNamespace() . '\\UnsetValue' : null,
                ),
                serialization: new ParameterSerialization(
                    style: $style,
                    explode: $parameter->explode ?? ($style === 'form'),
                    deprecated: $parameter->deprecated,
                    allowReserved: $parameter->allowReserved,
                    multiSegment: $parameter->in === 'path' && ($parameter->extensions['x-multi-segment'] ?? false) === true,
                ),
                constraints: new ParameterConstraints(
                    required: $parameter->required,
                    queryMapBounds: $queryMapBounds,
                    nullableDeepObject: $nullableDeepObject,
                ),
            );

            match ($parameter->in) {
                'path' => $path[] = $context,
                'query' => $query[] = $context,
                'header' => $header[] = $context,
                'cookie' => $cookie[] = $context,
                default => null,
            };
        }

        return [$path, $query, $header, $cookie];
    }

    private function isBooleanEnumSchema(?Schema $schema, Components $components): bool
    {
        $seen = [];
        while ($schema?->ref !== null) {
            $refName = SchemaReference::lastSegment($schema->ref);
            if (isset($seen[$refName])) {
                return false;
            }

            $seen[$refName] = true;
            $schema = $components->schemas[$refName] ?? null;
        }

        if ($schema?->enum === null || $schema->enum === []) {
            return false;
        }
        foreach ($schema->enum as $value) {
            if ($value !== null && !is_bool($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{minProperties: int|null, maxProperties: int|null, minKeyLength: int|null, maxKeyLength: int|null, minValueLength: int|null, maxValueLength: int|null}|null
     */
    private function queryMapBounds(Schema $schema, Components $components): ?array
    {
        $seen = [];
        while ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if (isset($seen[$name]) || !isset($components->schemas[$name])) {
                return null;
            }
            $seen[$name] = true;
            $schema = $components->schemas[$name];
        }
        if ($schema->properties !== [] || !$schema->additionalProperties instanceof Schema
            || $schema->additionalProperties->type !== 'string'
        ) {
            return null;
        }

        return [
            OpenApi::MIN_PROPERTIES => $schema->minProperties,
            OpenApi::MAX_PROPERTIES => $schema->maxProperties,
            'minKeyLength' => $schema->propertyNames?->minLength,
            'maxKeyLength' => $schema->propertyNames?->maxLength,
            'minValueLength' => $schema->additionalProperties->minLength,
            'maxValueLength' => $schema->additionalProperties->maxLength,
        ];
    }

    private function isObjectSchema(Schema $schema, Components $components, int $depth = 0): bool
    {
        if ($depth >= 16) {
            return false;
        }
        if ($schema->ref !== null) {
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;

            return $target !== null && $this->isObjectSchema($target, $components, $depth + 1);
        }

        return $schema->type === OpenApi::TYPE_OBJECT
            || in_array(OpenApi::TYPE_OBJECT, $schema->types, true)
            || $schema->properties !== []
            || $schema->additionalProperties !== null;
    }

    /** @return array<string, string> */
    private function objectFieldTypes(Schema $schema, Components $components, int $depth = 0): array
    {
        if ($depth >= 16) {
            return [];
        }
        if ($schema->ref !== null) {
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;

            return $target !== null ? $this->objectFieldTypes($target, $components, $depth + 1) : [];
        }

        $types = [];
        foreach ($schema->properties as $name => $property) {
            $propertyTypes = $property->types !== []
                ? $property->types
                : ($property->type !== null ? [$property->type] : []);
            if (in_array(OpenApi::TYPE_ARRAY, $propertyTypes, true) || in_array(OpenApi::TYPE_OBJECT, $propertyTypes, true)) {
                continue;
            }
            [, $types[$name]] = $this->typeMapper->parameterValueType($property, $components);
        }

        return $types;
    }
}
