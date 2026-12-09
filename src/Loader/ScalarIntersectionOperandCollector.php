<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class ScalarIntersectionOperandCollector
{
    /**
     * @param array<string, true> $activeRefs
     * @param list<Schema> $operands
     */
    public function collect(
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

            return $this->collect($nullableUnion, $components, $activeRefs, $operands, $openapi);
        }

        if ($schema->ref !== null) {
            $name = SchemaReference::lastSegment($schema->ref);
            if ($name === '' || isset($activeRefs[$name]) || !isset($components->schemas[$name])) {
                return false;
            }

            $activeRefs[$name] = true;
            $target = $components->schemas[$name];
            $result = $this->collect($target, $components, $activeRefs, $operands, $openapi);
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

    public function hasScalarAssertions(Schema $schema): bool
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
            if (!$this->collect($member, $components, $activeRefs, $operands, $openapi)) {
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
}
