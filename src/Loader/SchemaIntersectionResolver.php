<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApiSpec;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

/**
 * Materializes scalar and array allOf constraints and repeated object
 * properties where their conjunction has a faithful schema representation.
 */
final class SchemaIntersectionResolver
{
    /** @var array<int, true> */
    private array $visitedSchemas = [];

    public function resolve(OpenApiSpec $spec): void
    {
        $this->visitedSchemas = [];
        foreach ($spec->components->schemas as $schema) {
            $this->resolveSchema($schema, $spec->components, $spec->openapi);
        }

        foreach ([...$spec->paths, ...$spec->webhooks] as $path) {
            foreach ($path->parameters as $parameter) {
                if ($parameter->schema !== null) {
                    $this->resolveSchema($parameter->schema, $spec->components, $spec->openapi);
                }
            }
            foreach ($path->getOperations() as $operation) {
                foreach ($operation->parameters as $parameter) {
                    if ($parameter->schema !== null) {
                        $this->resolveSchema($parameter->schema, $spec->components, $spec->openapi);
                    }
                }
                if ($operation->requestBody !== null) {
                    foreach ($operation->requestBody->content as $mediaType) {
                        if ($mediaType->schema !== null) {
                            $this->resolveSchema($mediaType->schema, $spec->components, $spec->openapi);
                        }
                    }
                }
                foreach ($operation->responses as $response) {
                    foreach ($response->content as $mediaType) {
                        if ($mediaType->schema !== null) {
                            $this->resolveSchema($mediaType->schema, $spec->components, $spec->openapi);
                        }
                    }
                }
            }
        }
    }

    private function resolveSchema(Schema $schema, Components $components, string $openapi): void
    {
        $id = spl_object_id($schema);
        if (isset($this->visitedSchemas[$id])) {
            return;
        }
        $this->visitedSchemas[$id] = true;

        foreach ($schema->properties as $property) {
            $this->resolveSchema($property, $components, $openapi);
            $this->materializeObjectPropertyIntersection($property, $components);
        }
        if ($schema->items !== null) {
            $this->resolveSchema($schema->items, $components, $openapi);
        }
        if ($schema->additionalProperties instanceof Schema) {
            $this->resolveSchema($schema->additionalProperties, $components, $openapi);
        }
        foreach ([...$schema->allOf, ...$schema->oneOf, ...$schema->anyOf] as $member) {
            $this->resolveSchema($member, $components, $openapi);
        }
        foreach ([$schema->not, $schema->if, $schema->then, $schema->else] as $member) {
            if ($member !== null) {
                $this->resolveSchema($member, $components, $openapi);
            }
        }

        $this->distributeCompositionIntersection($schema, $components, $openapi);
        $this->reduceScalarCompositionIntersection($schema, $components, $openapi);

        if ($schema->allOf === []) {
            return;
        }

        $this->mergeObjectPropertyIntersections($schema, $components, $openapi);

        $operands = [];
        $activeRefs = [];
        if ($this->hasScalarAssertions($schema)) {
            $operands[] = $schema;
        }
        foreach ($schema->allOf as $member) {
            if (!$this->collectScalarAssertions($member, $components, $activeRefs, $operands, $openapi)) {
                return;
            }
        }
        if ($operands === []) {
            return;
        }

        $merged = $this->intersect($operands, $components, $openapi);
        if ($merged === null) {
            return;
        }

        $schema->type = $merged->type;
        $schema->types = $merged->types;
        $schema->format = $merged->format;
        $schema->nullable = $merged->nullable;
        $schema->enum = $merged->enum;
        $schema->minLength = $merged->minLength;
        $schema->maxLength = $merged->maxLength;
        $schema->pattern = $merged->pattern;
        $schema->patterns = $merged->patterns;
        $schema->minimum = $merged->minimum;
        $schema->maximum = $merged->maximum;
        $schema->exclusiveMinimum = $merged->exclusiveMinimum;
        $schema->exclusiveMaximum = $merged->exclusiveMaximum;
        $schema->multipleOf = $merged->multipleOf;
        $schema->uniqueItems = $merged->uniqueItems;
        $schema->minItems = $merged->minItems;
        $schema->maxItems = $merged->maxItems;
        $schema->items = $merged->items;
        $schema->ref = null;
        $schema->allOf = [];
    }

    private function reduceScalarCompositionIntersection(Schema $schema, Components $components, string $openapi): void
    {
        if ($schema->oneOf !== [] || $schema->anyOf !== []) {
            return;
        }

        $compositionIndex = null;
        $composition = null;
        foreach ($schema->allOf as $index => $member) {
            if ($member->oneOf === [] || $member->anyOf !== []) {
                continue;
            }
            if ($composition !== null) {
                return;
            }
            $compositionIndex = $index;
            $composition = $member;
        }
        if ($compositionIndex === null || $composition === null) {
            return;
        }

        $compositionBranches = $composition->oneOf !== [] ? $composition->oneOf : $composition->anyOf;
        $compositionAssertions = clone $composition;
        $compositionAssertions->oneOf = [];
        $compositionAssertions->anyOf = [];
        $otherAssertions = array_values($schema->allOf);
        unset($otherAssertions[$compositionIndex]);
        if ($compositionAssertions->ref !== null) {
            return;
        }
        if ($this->hasScalarAssertions($compositionAssertions)) {
            $otherAssertions[] = $compositionAssertions;
        }
        foreach ($otherAssertions as $assertion) {
            if ($assertion->ref !== null) {
                return;
            }
        }

        $survivors = [];
        foreach ($compositionBranches as $branch) {
            $operands = [];
            $activeRefs = [];
            if (!$this->collectScalarAssertions($branch, $components, $activeRefs, $operands, $openapi)) {
                return;
            }
            foreach ($otherAssertions as $assertion) {
                if (!$this->collectScalarAssertions($assertion, $components, $activeRefs, $operands, $openapi)) {
                    return;
                }
            }
            $merged = $this->intersect($operands, $components, $openapi);
            if ($merged === null) {
                if (!$this->hasDisjointScalarTypes($operands)) {
                    return;
                }
                continue;
            }

            $branch = clone $branch;
            $branch->type = $merged->type;
            $branch->types = $merged->types;
            $branch->format = $merged->format;
            $branch->nullable = $merged->nullable;
            $branch->enum = $merged->enum;
            $branch->minLength = $merged->minLength;
            $branch->maxLength = $merged->maxLength;
            $branch->pattern = $merged->pattern;
            $branch->patterns = $merged->patterns;
            $branch->minimum = $merged->minimum;
            $branch->maximum = $merged->maximum;
            $branch->exclusiveMinimum = $merged->exclusiveMinimum;
            $branch->exclusiveMaximum = $merged->exclusiveMaximum;
            $branch->multipleOf = $merged->multipleOf;
            $branch->minItems = $merged->minItems;
            $branch->maxItems = $merged->maxItems;
            $branch->uniqueItems = $merged->uniqueItems;
            $branch->items = $merged->items;
            $branch->ref = null;
            $branch->allOf = [];
            $survivors[] = $branch;
        }

        if (count($survivors) !== 1) {
            return;
        }

        $survivor = $survivors[0];
        $schema->type = $survivor->type;
        $schema->types = $survivor->types;
        $schema->format = $survivor->format;
        $schema->nullable = $survivor->nullable;
        $schema->enum = $survivor->enum;
        $schema->minLength = $survivor->minLength;
        $schema->maxLength = $survivor->maxLength;
        $schema->pattern = $survivor->pattern;
        $schema->patterns = $survivor->patterns;
        $schema->minimum = $survivor->minimum;
        $schema->maximum = $survivor->maximum;
        $schema->exclusiveMinimum = $survivor->exclusiveMinimum;
        $schema->exclusiveMaximum = $survivor->exclusiveMaximum;
        $schema->multipleOf = $survivor->multipleOf;
        $schema->minItems = $survivor->minItems;
        $schema->maxItems = $survivor->maxItems;
        $schema->uniqueItems = $survivor->uniqueItems;
        $schema->items = $survivor->items;
        $schema->allOf = [];
    }

    /**
     * @param list<Schema> $operands
     */
    private function hasDisjointScalarTypes(array $operands): bool
    {
        $types = null;
        foreach ($operands as $operand) {
            $operandTypes = $operand->types !== [] ? $operand->types : ($operand->type !== null ? [$operand->type] : []);
            if ($operandTypes === []) {
                continue;
            }
            $types = $types === null ? $operandTypes : $this->intersectTypes($types, $operandTypes);
            if ($types === []) {
                return true;
            }
        }

        return false;
    }

    private function distributeCompositionIntersection(Schema $schema, Components $components, string $openapi): void
    {
        if ($schema->oneOf !== [] || $schema->anyOf !== []) {
            return;
        }

        $composition = null;
        $intersections = [];
        foreach ($schema->allOf as $member) {
            if ($this->isCompositionOnlyWrapper($member)) {
                if ($composition !== null) {
                    return;
                }
                $composition = $member;
            } else {
                $intersections[] = $member;
            }
        }
        if ($composition === null) {
            return;
        }
        foreach ($intersections as $member) {
            if ($member->type !== 'object' && ($member->type !== null || $member->properties === [])) {
                return;
            }
        }

        $branches = $composition->oneOf !== [] ? $composition->oneOf : $composition->anyOf;
        if ($intersections !== []) {
            $branches = array_map(
                static function (Schema $branch) use ($intersections): Schema {
                    $intersection = new Schema();
                    $intersection->allOf = [$branch, ...$intersections];

                    return $intersection;
                },
                $branches,
            );
            foreach ($branches as $branch) {
                $this->resolveSchema($branch, $components, $openapi);
            }
        }

        $schema->oneOf = $composition->oneOf !== [] ? $branches : [];
        $schema->anyOf = $composition->anyOf !== [] ? $branches : [];
        $schema->description ??= $composition->description;
        $schema->deprecated = $schema->deprecated || $composition->deprecated;
        $schema->readOnly = $schema->readOnly || $composition->readOnly;
        $schema->writeOnly = $schema->writeOnly || $composition->writeOnly;
        $schema->default = $composition->hasDefault && !$schema->hasDefault ? $composition->default : $schema->default;
        $schema->hasDefault = $schema->hasDefault || $composition->hasDefault;
        $schema->example ??= $composition->example;
        $schema->extensions = array_replace($composition->extensions, $schema->extensions);
        $schema->allOf = [];
    }

    private function isCompositionOnlyWrapper(Schema $member): bool
    {
        return $member->ref === null && $member->allOf === []
            && (($member->oneOf !== []) !== ($member->anyOf !== []))
            && $member->type === null && $member->types === [] && $member->format === null
            && !$member->nullable && $member->enum === null && !$member->hasConst
            && $member->properties === [] && $member->required === []
            && $member->additionalProperties === null && $member->propertyNames === null
            && $member->items === null && $member->minProperties === null && $member->maxProperties === null
            && $member->minItems === null && $member->maxItems === null && !$member->uniqueItems
            && $member->minLength === null && $member->maxLength === null && $member->pattern === null
            && $member->patterns === [] && $member->minimum === null && $member->maximum === null
            && !$member->exclusiveMinimum && !$member->exclusiveMaximum && $member->multipleOf === null
            && $member->not === null && $member->if === null && $member->then === null && $member->else === null
            && $member->discriminator === null && !$member->openScalarObject && !$member->requiredPropertyUnion;
    }

    private function mergeObjectPropertyIntersections(Schema $schema, Components $components, string $openapi): void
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
            $this->resolveSchema($intersection, $components, $openapi);
            $this->materializeObjectPropertyIntersection($intersection, $components);
            $schema->properties[$name] = $intersection;
        }
    }

    private function materializeObjectPropertyIntersection(Schema $schema, Components $components): void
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
        $schema->type = 'object';
        $schema->types = $nullable ? ['object', 'null'] : ['object'];
        $schema->properties = $properties;
        $schema->required = array_values(array_unique($required));
        $schema->minProperties = $minProperties;
        $schema->maxProperties = $maxProperties;
        $schema->nullable = $nullable;
        $schema->ref = null;
        $schema->allOf = [];
    }

    /**
     * An object intersection only guarantees a non-null result when at least
     * one branch explicitly requires an object and does not allow null.
     *
     * @param list<Schema> $branches
     */
    private function hasObjectBranch(array $branches): bool
    {
        foreach ($branches as $branch) {
            if ($branch->hasType('object')) {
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
            $name = $this->extractRefName($schema->ref);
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
        if (($types !== [] && !in_array('object', $types, true))
            || array_diff($types, ['object', 'null']) !== []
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
        if ($schema->type === 'object' || $schema->properties !== [] || $schema->required !== []) {
            $branches[] = $schema;
        }

        return true;
    }

    /**
     * @param array<string, true> $activeRefs
     * @param list<Schema> $operands
     */
    private function collectScalarAssertions(
        Schema $schema,
        Components $components,
        array &$activeRefs,
        array &$operands,
        string $openapi,
    ): bool {
        if ($schema->anyOf !== []) {
            $nullableUnion = preg_match('/^3\.[12]\.\d+$/', $openapi) === 1
                ? $this->nullableScalarUnion($schema)
                : null;
            if ($nullableUnion === null) {
                return false;
            }

            return $this->collectScalarAssertions($nullableUnion, $components, $activeRefs, $operands, $openapi);
        }

        if ($schema->ref !== null) {
            $name = $this->extractRefName($schema->ref);
            if ($name === '' || isset($activeRefs[$name]) || !isset($components->schemas[$name])) {
                return false;
            }

            $activeRefs[$name] = true;
            $target = $components->schemas[$name];
            $result = $this->collectScalarAssertions($target, $components, $activeRefs, $operands, $openapi);
            unset($activeRefs[$name]);
            if (!$result) {
                return false;
            }

            return $this->hasScalarAssertions($schema) ? $this->appendScalarOperand($schema, $operands) : true;
        }

        if ($schema->allOf !== []) {
            return $this->collectSchemaAssertions($schema, $components, $activeRefs, $operands, $openapi);
        }

        return $this->appendScalarOperand($schema, $operands);
    }

    private function nullableScalarUnion(Schema $schema): ?Schema
    {
        if (count($schema->anyOf) !== 2 || $schema->ref !== null || $schema->allOf !== []
            || $schema->oneOf !== [] || $schema->properties !== [] || $schema->items !== null
            || $schema->additionalProperties !== null || $schema->not !== null
            || $schema->required !== [] || $schema->propertyNames !== null
            || $schema->if !== null || $schema->then !== null || $schema->else !== null
            || $schema->discriminator !== null || $schema->minProperties !== null
            || $schema->maxProperties !== null
            || $schema->type !== null || $schema->types !== [] || $schema->enum !== null
            || $schema->hasConst || $schema->format !== null || $schema->minLength !== null
            || $schema->maxLength !== null || $schema->pattern !== null || $schema->patterns !== []
            || $schema->minimum !== null || $schema->maximum !== null || $schema->multipleOf !== null
            || $schema->minItems !== null || $schema->maxItems !== null || $schema->uniqueItems
        ) {
            return null;
        }

        $scalarBranch = null;
        $scalarTypes = null;
        $hasNullBranch = false;
        foreach ($schema->anyOf as $branch) {
            $types = $branch->types !== [] ? $branch->types : ($branch->type !== null ? [$branch->type] : []);
            if ($types === ['null'] && $branch->ref === null && $branch->allOf === []
                && $branch->oneOf === [] && $branch->anyOf === [] && $branch->enum === null
                && !$branch->hasConst && $branch->properties === [] && $branch->required === []
                && $branch->additionalProperties === null && $branch->propertyNames === null
                && $branch->items === null && $branch->not === null && $branch->if === null
                && $branch->then === null && $branch->else === null && $branch->discriminator === null
                && $branch->minProperties === null && $branch->maxProperties === null
                && $branch->minimum === null && $branch->maximum === null
                && !$branch->exclusiveMinimum && !$branch->exclusiveMaximum
                && $branch->multipleOf === null && $branch->minLength === null
                && $branch->maxLength === null && $branch->pattern === null
                && $branch->patterns === [] && $branch->format === null
                && $branch->minItems === null && $branch->maxItems === null && !$branch->uniqueItems
            ) {
                $hasNullBranch = true;
                continue;
            }

            if ($scalarBranch !== null || count($types) !== 1
                || !in_array($types[0], ['string', 'integer', 'number', 'boolean'], true)
                || $branch->nullable || $branch->ref !== null || $branch->allOf !== []
                || $branch->oneOf !== [] || $branch->anyOf !== [] || $branch->properties !== []
                || $branch->hasConst || $branch->required !== [] || $branch->additionalProperties !== null
                || $branch->propertyNames !== null || $branch->items !== null || $branch->not !== null
                || $branch->if !== null || $branch->then !== null || $branch->else !== null
                || $branch->discriminator !== null || $branch->minProperties !== null
                || $branch->maxProperties !== null || $branch->minItems !== null
                || $branch->maxItems !== null || $branch->uniqueItems
            ) {
                return null;
            }
            $scalarBranch = clone $branch;
            $scalarTypes = $types;
        }
        if (!$hasNullBranch || $scalarBranch === null || $scalarTypes === null) {
            return null;
        }

        $scalarBranch->types = [...$scalarTypes, 'null'];
        $scalarBranch->nullable = true;
        if ($scalarBranch->enum !== null && !in_array(null, $scalarBranch->enum, true)) {
            $scalarBranch->enum[] = null;
        }

        return $scalarBranch;
    }

    /**
     * @param array<string, true> $activeRefs
     * @param list<Schema> $operands
     */
    private function collectSchemaAssertions(
        Schema $schema,
        Components $components,
        array &$activeRefs,
        array &$operands,
        string $openapi,
    ): bool {
        if ($this->hasScalarAssertions($schema) && !$this->appendScalarOperand($schema, $operands)) {
            return false;
        }
        foreach ($schema->allOf as $member) {
            if (!$this->collectScalarAssertions($member, $components, $activeRefs, $operands, $openapi)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<Schema> $operands */
    private function appendScalarOperand(Schema $schema, array &$operands): bool
    {
        if (!$this->isScalarSchema($schema)) {
            return false;
        }
        if ($this->hasScalarAssertions($schema)) {
            $operands[] = $schema;
        }

        return true;
    }

    private function isScalarSchema(Schema $schema): bool
    {
        $types = $schema->types !== [] ? $schema->types : ($schema->type !== null ? [$schema->type] : []);
        $nonNullTypes = array_values(array_filter($types, static fn (string $type): bool => $type !== 'null'));
        $isArray = count($nonNullTypes) === 1 && $nonNullTypes[0] === 'array';
        $hasOnlyScalarTypes = $nonNullTypes === []
            || array_diff($nonNullTypes, ['string', 'integer', 'number', 'boolean']) === [];

        return $schema->properties === []
            && !($schema->additionalProperties instanceof Schema)
            && $schema->oneOf === []
            && $schema->anyOf === []
            && $schema->not === null
            && ($isArray
                ? true
                : $schema->items === null && $hasOnlyScalarTypes);
    }

    private function hasScalarAssertions(Schema $schema): bool
    {
        return $schema->type !== null
            || $schema->types !== []
            || $schema->format !== null
            || $schema->enum !== null
            || $schema->minLength !== null
            || $schema->maxLength !== null
            || $schema->pattern !== null
            || $schema->patterns !== []
            || $schema->minimum !== null
            || $schema->maximum !== null
            || $schema->multipleOf !== null
            || $schema->minItems !== null
            || $schema->maxItems !== null
            || $schema->uniqueItems
            || $schema->items !== null;
    }

    /**
     * @param list<Schema> $operands
     */
    private function intersect(array $operands, Components $components, string $openapi): ?Schema
    {
        $result = new Schema();
        /** @var list<string>|null $typeSet */
        $typeSet = null;
        $enum = null;
        $patterns = [];
        $minLength = null;
        $maxLength = null;
        $minimum = null;
        $maximum = null;
        $exclusiveMinimum = false;
        $exclusiveMaximum = false;
        $multipleOf = null;
        $formats = [];
        $minItems = null;
        $maxItems = null;
        $uniqueItems = false;
        $itemSchemas = [];

        foreach ($operands as $operand) {
            /** @var list<string> $types */
            $types = $operand->types !== [] ? $operand->types : ($operand->type !== null ? [$operand->type] : []);
            if ($typeSet === null && $types !== []) {
                $typeSet = $types;
            } elseif ($types !== []) {
                $previousTypes = $typeSet ?? [];
                $typeSet = $this->intersectTypes($previousTypes, $types);
                if ($typeSet === []) {
                    return null;
                }
            }

            if ($operand->enum !== null) {
                $enum = $enum === null
                    ? $operand->enum
                    : array_values(array_filter($enum, static fn (mixed $value): bool => in_array($value, $operand->enum, true)));
                if ($enum === []) {
                    return null;
                }
            }
            if ($operand->minLength !== null) {
                $minLength = max($minLength ?? $operand->minLength, $operand->minLength);
            }
            if ($operand->maxLength !== null) {
                $maxLength = min($maxLength ?? $operand->maxLength, $operand->maxLength);
            }
            foreach ([...$operand->patterns, ...($operand->pattern !== null ? [$operand->pattern] : [])] as $pattern) {
                if (!in_array($pattern, $patterns, true)) {
                    $patterns[] = $pattern;
                }
            }
            if ($operand->minimum !== null && ($minimum === null || $operand->minimum > $minimum || (($operand->minimum <=> $minimum) === 0 && $operand->exclusiveMinimum))) {
                $minimum = $operand->minimum;
                $exclusiveMinimum = $operand->exclusiveMinimum;
            }
            if ($operand->maximum !== null && ($maximum === null || $operand->maximum < $maximum || (($operand->maximum <=> $maximum) === 0 && $operand->exclusiveMaximum))) {
                $maximum = $operand->maximum;
                $exclusiveMaximum = $operand->exclusiveMaximum;
            }
            if ($operand->multipleOf !== null) {
                if ($multipleOf === null) {
                    $multipleOf = $operand->multipleOf;
                } elseif (($multipleOf <=> $operand->multipleOf) !== 0) {
                    if (!is_int($multipleOf) || !is_int($operand->multipleOf)
                        || $multipleOf < 1 || $operand->multipleOf < 1
                    ) {
                        return null;
                    }
                    $gcd = $this->greatestCommonDivisor($multipleOf, $operand->multipleOf);
                    $factor = intdiv($multipleOf, $gcd);
                    if ($factor > intdiv(PHP_INT_MAX, $operand->multipleOf)) {
                        return null;
                    }
                    $multipleOf = $factor * $operand->multipleOf;
                }
            }
            if ($operand->format !== null && !in_array($operand->format, $formats, true)) {
                $formats[] = $operand->format;
            }
            if ($operand->minItems !== null) {
                $minItems = max($minItems ?? $operand->minItems, $operand->minItems);
            }
            if ($operand->maxItems !== null) {
                $maxItems = min($maxItems ?? $operand->maxItems, $operand->maxItems);
            }
            $uniqueItems = $uniqueItems || $operand->uniqueItems;
            if ($operand->items !== null) {
                $itemSchemas[] = $operand->items;
            }
        }

        if (($minLength !== null && $maxLength !== null && $minLength > $maxLength)
            || ($minItems !== null && $maxItems !== null && $minItems > $maxItems)
            || ($minimum !== null && $maximum !== null
                && ($minimum > $maximum || (($minimum <=> $maximum) === 0 && ($exclusiveMinimum || $exclusiveMaximum))))
            || count($formats) > 1
        ) {
            return null;
        }

        $result->types = $typeSet ?? [];
        $nonNullTypes = array_values(array_filter($result->types, static fn (string $type): bool => $type !== 'null'));
        if (count($nonNullTypes) > 1) {
            return null;
        }
        $nullOnly = $nonNullTypes === [] && in_array('null', $result->types, true);
        $result->type = count($nonNullTypes) === 1 ? $nonNullTypes[0] : ($nullOnly ? 'null' : null);
        $typedOperands = array_values(array_filter(
            $operands,
            static fn (Schema $operand): bool => $operand->type !== null || $operand->types !== [],
        ));
        $result->nullable = !$nullOnly && (preg_match('/^3\.0\./', $openapi) === 1
            ? $typedOperands !== [] && array_reduce($typedOperands, static fn (bool $carry, Schema $item): bool => $carry && $item->nullable, true)
            : in_array('null', $result->types, true));
        $result->types = array_values(array_filter($result->types, static fn (string $type): bool => $type !== 'null'));
        if ($result->nullable && $result->types !== []) {
            $result->types[] = 'null';
        }
        $result->enum = $enum;
        $result->minLength = $minLength;
        $result->maxLength = $maxLength;
        $result->patterns = $patterns;
        $result->pattern = $patterns[0] ?? null;
        $result->minimum = $minimum;
        $result->maximum = $maximum;
        $result->exclusiveMinimum = $exclusiveMinimum;
        $result->exclusiveMaximum = $exclusiveMaximum;
        $result->multipleOf = $multipleOf;
        $result->format = $formats[0] ?? null;
        $result->minItems = $minItems;
        $result->maxItems = $maxItems;
        $result->uniqueItems = $uniqueItems;
        if ($itemSchemas !== []) {
            $result->items = $this->intersectItemSchemas($itemSchemas, $components, $openapi);
            if ($result->items === null) {
                if (!$this->hasDisjointScalarTypes($itemSchemas) || ($minItems ?? 0) > 0) {
                    return null;
                }
                $result->maxItems = min($result->maxItems ?? 0, 0);
            }
        }

        return $result;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     *
     * @return list<string>
     */
    private function intersectTypes(array $left, array $right): array
    {
        $types = array_values(array_intersect($left, $right));
        if ((in_array('integer', $left, true) && in_array('number', $right, true))
            || (in_array('number', $left, true) && in_array('integer', $right, true))
        ) {
            $types[] = 'integer';
        }

        return array_values(array_unique($types));
    }

    private function greatestCommonDivisor(int $left, int $right): int
    {
        while ($right !== 0) {
            [$left, $right] = [$right, $left % $right];
        }

        return $left;
    }

    /**
     * @param list<Schema> $schemas
     */
    private function intersectItemSchemas(array $schemas, Components $components, string $openapi): ?Schema
    {
        if (count($schemas) === 1) {
            return $schemas[0];
        }

        $operands = [];
        $activeRefs = [];
        $scalarItems = true;
        foreach ($schemas as $itemSchema) {
            if (!$this->collectScalarAssertions($itemSchema, $components, $activeRefs, $operands, $openapi)) {
                $scalarItems = false;
                break;
            }
        }
        if ($scalarItems && $operands !== []) {
            return $this->intersect($operands, $components, $openapi);
        }

        $intersection = new Schema();
        $intersection->allOf = $schemas;
        foreach ($schemas as $itemSchema) {
            $intersection->description = $itemSchema->description ?? $intersection->description;
            $intersection->deprecated = $intersection->deprecated || $itemSchema->deprecated;
            $intersection->readOnly = $intersection->readOnly || $itemSchema->readOnly;
            $intersection->writeOnly = $intersection->writeOnly || $itemSchema->writeOnly;
            if ($itemSchema->hasDefault) {
                $intersection->default = $itemSchema->default;
                $intersection->hasDefault = true;
            }
            $intersection->example = $itemSchema->example ?? $intersection->example;
            $intersection->extensions = array_replace($intersection->extensions, $itemSchema->extensions);
        }
        $this->resolveSchema($intersection, $components, $openapi);
        $this->materializeObjectPropertyIntersection($intersection, $components);

        return $intersection->allOf === [] ? $intersection : null;
    }

    private function extractRefName(string $ref): string
    {
        return (string) (array_reverse(explode('/', $ref))[0] ?? '');
    }
}
