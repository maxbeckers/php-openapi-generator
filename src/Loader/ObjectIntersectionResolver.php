<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use Closure;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final readonly class ObjectIntersectionResolver
{
    /**
     * @param Closure(Schema, Components, string): void $resolveSchema
     */
    public function __construct(private Closure $resolveSchema)
    {
    }

    public function mergePropertyIntersections(Schema $schema, Components $components, string $openapi): void
    {
        $branches = [];
        $activeRefs = [];
        if (!$this->collectObjectBranches($schema, $components, $activeRefs, $branches)) {
            return;
        }
        if (!$this->hasObjectBranch($branches)) {
            return;
        }

        $propertySchemas = [];
        foreach ($branches as $branch) {
            foreach ($branch->properties as $name => $property) {
                $propertySchemas[$name][] = $property;
            }
        }
        foreach ($propertySchemas as $name => $schemas) {
            if (count($schemas) < 2) {
                continue;
            }
            $firstSchema = $schemas[0];
            $allIdentical = true;
            foreach (array_slice($schemas, 1) as $propertySchema) {
                if ($propertySchema !== $firstSchema) {
                    $allIdentical = false;
                    break;
                }
            }
            if ($allIdentical) {
                continue;
            }

            $intersection = new Schema();
            $intersection->allOf = $schemas;
            foreach ($schemas as $propertySchema) {
                $intersection->description = $propertySchema->description ?? $intersection->description;
                $intersection->deprecated = $intersection->deprecated || $propertySchema->deprecated;
                $intersection->readOnly = $intersection->readOnly || $propertySchema->readOnly;
                $intersection->writeOnly = $intersection->writeOnly || $propertySchema->writeOnly;
                if ($propertySchema->hasDefault) {
                    $intersection->default = $propertySchema->default;
                    $intersection->hasDefault = true;
                }
                $intersection->example = $propertySchema->example ?? $intersection->example;
                $intersection->extensions = array_replace($intersection->extensions, $propertySchema->extensions);
            }
            $referenceIntersection = NullableReferenceIntersection::materialize($schemas, $components);
            if ($referenceIntersection !== null) {
                $intersection->ref = $referenceIntersection->ref;
                $intersection->nullable = $referenceIntersection->nullable;
                $intersection->allOf = [];
                $schema->properties[$name] = $intersection;
                continue;
            }
            ($this->resolveSchema)($intersection, $components, $openapi);
            $this->materializePropertyIntersection($intersection, $components);
            $schema->properties[$name] = $intersection;
        }
    }

    public function materializePropertyIntersection(Schema $schema, Components $components): void
    {
        if ($schema->allOf === []) {
            return;
        }
        $reference = NullableReferenceIntersection::materialize([$schema], $components);
        if ($reference !== null) {
            $schema->ref = $reference->ref;
            $schema->nullable = $reference->nullable;
            $schema->allOf = [];

            return;
        }
        $branches = [];
        $activeRefs = [];
        if (!$this->collectObjectBranches($schema, $components, $activeRefs, $branches)) {
            return;
        }
        if (!$this->hasObjectBranch($branches)) {
            return;
        }

        $properties = [];
        $required = [];
        $minProperties = null;
        $maxProperties = null;
        $nullable = true;
        foreach ($branches as $branch) {
            $properties = array_replace($properties, $branch->properties);
            $required = array_merge($required, $branch->required);
            if (($branch->type !== null || $branch->types !== [])
                && !$branch->nullable
                && !$branch->hasType('null')
            ) {
                $nullable = false;
            }
            if ($branch->minProperties !== null) {
                $minProperties = max($minProperties ?? $branch->minProperties, $branch->minProperties);
            }
            if ($branch->maxProperties !== null) {
                $maxProperties = min($maxProperties ?? $branch->maxProperties, $branch->maxProperties);
            }
        }
        if (($minProperties !== null && $maxProperties !== null && $minProperties > $maxProperties)
            || ($maxProperties !== null && count(array_unique($required)) > $maxProperties)
        ) {
            return;
        }
        $schema->type = OpenApi::TYPE_OBJECT;
        $schema->types = $nullable ? [OpenApi::TYPE_OBJECT, 'null'] : [OpenApi::TYPE_OBJECT];
        $schema->properties = $properties;
        $schema->required = array_values(array_unique($required));
        $schema->minProperties = $minProperties;
        $schema->maxProperties = $maxProperties;
        $schema->nullable = $nullable;
        $schema->ref = null;
        $schema->allOf = [];
    }

    /**
     * @param list<Schema> $branches
     */
    private function hasObjectBranch(array $branches): bool
    {
        foreach ($branches as $branch) {
            if ($branch->hasType(OpenApi::TYPE_OBJECT) || $branch->properties !== [] || $branch->required !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $activeRefs
     * @param list<Schema> $branches
     */
    private function collectObjectBranches(Schema $schema, Components $components, array &$activeRefs, array &$branches): bool
    {
        if ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if ($name === '' || isset($activeRefs[$name]) || !isset($components->schemas[$name])) {
                return false;
            }
            $activeRefs[$name] = true;
            $result = $this->collectObjectBranches($components->schemas[$name], $components, $activeRefs, $branches);
            unset($activeRefs[$name]);
            if (!$result) {
                return false;
            }
        }

        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
        if (($types !== [] && !in_array(OpenApi::TYPE_OBJECT, $types, true))
            || array_diff($types, [OpenApi::TYPE_OBJECT, 'null']) !== []
        ) {
            return false;
        }
        if ($schema->additionalProperties instanceof Schema || $schema->items !== null
            || $schema->oneOf !== [] || $schema->anyOf !== [] || $schema->not !== null
            || $schema->enum !== null || $schema->const !== null
        ) {
            return false;
        }
        if ($schema->allOf !== []) {
            foreach ($schema->allOf as $member) {
                if (!$this->collectObjectBranches($member, $components, $activeRefs, $branches)) {
                    return false;
                }
            }
        }
        if ($schema->type === OpenApi::TYPE_OBJECT || $schema->properties !== [] || $schema->required !== []) {
            $branches[] = $schema;
        }

        return true;
    }
}
