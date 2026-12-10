<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Support\IntegerMath;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class IntersectionAnalyzer
{
    public function __construct(
        private readonly bool $supportsOpenApi30Nullable,
    ) {
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     */
    public function hasConflictingIntersectionTypes(array $node, array $componentSchemas): bool
    {
        if (!isset($node['allOf']) && !isset($node['$ref'])) {
            return false;
        }

        $typeSets = [];
        $this->collectIntersectionTypes($node, $componentSchemas, [], $typeSets);
        $intersection = null;
        foreach ($typeSets as $types) {
            $intersection = $intersection === null ? $types : array_intersect($intersection, $types);
            if ($intersection === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'
     */
    public function scalarIntersectionStatus(array $node, array $componentSchemas): string
    {
        if (!isset($node['allOf']) && !isset($node['$ref'])) {
            return 'unsupported';
        }
        $compositionStatus = $this->scalarCompositionIntersectionStatus($node, $componentSchemas);
        if ($compositionStatus !== null) {
            return $compositionStatus;
        }
        $leaves = [];
        if (!$this->collectScalarIntersectionLeaves($node, $componentSchemas, [], $leaves)) {
            return 'unsupported';
        }

        $typeSet = null;
        $enum = null;
        $minLength = null;
        $maxLength = null;
        $minimum = null;
        $maximum = null;
        $exclusiveMinimum = false;
        $exclusiveMaximum = false;
        $multipleOf = null;
        $formats = [];
        $hasType = false;
        $minItems = null;
        $maxItems = null;
        $itemSchemas = [];
        $allowsNull = null;
        foreach ($leaves as $leaf) {
            $allowed = [
                '$ref', 'allOf', ...Schema::REFERENCE_ANNOTATIONS, 'x-*',
                'type', 'nullable', 'format', 'enum', 'const', 'minLength', 'maxLength', 'pattern',
                'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
                'minItems', 'maxItems', 'uniqueItems', 'items',
            ];
            foreach (array_keys($leaf) as $keyword) {
                if (in_array($keyword, $allowed, true) || str_starts_with((string) $keyword, 'x-')) {
                    continue;
                }

                return 'unsupported';
            }
            if (isset($leaf['type'])) {
                $types = is_array($leaf['type']) ? $leaf['type'] : [$leaf['type']];
                if ($types === [] || array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'null']) !== []) {
                    return 'unsupported';
                }
                $hasType = true;
                $leafAllowsNull = in_array('null', $types, true) || ($leaf['nullable'] ?? false) === true;
                $allowsNull = $allowsNull === null ? $leafAllowsNull : $allowsNull && $leafAllowsNull;
                if ($typeSet === null) {
                    $typeSet = $types;
                } else {
                    $previousTypes = $typeSet;
                    $typeSet = array_values(array_intersect($previousTypes, $types));
                    if ((in_array('integer', $previousTypes, true) && in_array('number', $types, true))
                        || (in_array('number', $previousTypes, true) && in_array('integer', $types, true))
                    ) {
                        $typeSet[] = 'integer';
                    }
                    $typeSet = array_values(array_unique($typeSet));
                    if ($typeSet === []) {
                        return 'unsatisfiable';
                    }
                }
            }
            $values = $leaf['enum'] ?? (array_key_exists('const', $leaf) ? [$leaf['const']] : null);
            if ($values !== null) {
                if (!is_array($values)) {
                    return 'unsupported';
                }
                $enum = $enum === null
                    ? array_values($values)
                    : array_values(array_filter($enum, static fn (mixed $value): bool => in_array($value, $values, true)));
                if ($enum === []) {
                    return 'unsatisfiable';
                }
            }
            if (isset($leaf['minLength'])) {
                $minLength = max($minLength ?? $leaf['minLength'], $leaf['minLength']);
            }
            if (isset($leaf['maxLength'])) {
                $maxLength = min($maxLength ?? $leaf['maxLength'], $leaf['maxLength']);
            }
            if (isset($leaf['minimum']) || (isset($leaf['exclusiveMinimum']) && !is_bool($leaf['exclusiveMinimum']))) {
                $value = $leaf['minimum'] ?? $leaf['exclusiveMinimum'];
                $exclusive = is_bool($leaf['exclusiveMinimum'] ?? null) ? $leaf['exclusiveMinimum'] : isset($leaf['exclusiveMinimum']);
                if ($minimum === null || $value > $minimum || (($value <=> $minimum) === 0 && $exclusive)) {
                    $minimum = $value;
                    $exclusiveMinimum = $exclusive;
                }
            }
            if (isset($leaf['maximum']) || (isset($leaf['exclusiveMaximum']) && !is_bool($leaf['exclusiveMaximum']))) {
                $value = $leaf['maximum'] ?? $leaf['exclusiveMaximum'];
                $exclusive = is_bool($leaf['exclusiveMaximum'] ?? null) ? $leaf['exclusiveMaximum'] : isset($leaf['exclusiveMaximum']);
                if ($maximum === null || $value < $maximum || (($value <=> $maximum) === 0 && $exclusive)) {
                    $maximum = $value;
                    $exclusiveMaximum = $exclusive;
                }
            }
            if (isset($leaf['multipleOf'])) {
                if ($multipleOf === null) {
                    $multipleOf = $leaf['multipleOf'];
                } elseif (($multipleOf <=> $leaf['multipleOf']) !== 0) {
                    if (!is_int($multipleOf) || !is_int($leaf['multipleOf'])
                        || $multipleOf < 1 || $leaf['multipleOf'] < 1
                    ) {
                        return 'unsupported';
                    }
                    $gcd = IntegerMath::greatestCommonDivisor($multipleOf, $leaf['multipleOf']);
                    $factor = intdiv($multipleOf, $gcd);
                    if ($factor > intdiv(PHP_INT_MAX, $leaf['multipleOf'])) {
                        return 'unsupported';
                    }
                    $multipleOf = $factor * $leaf['multipleOf'];
                }
            }
            if (isset($leaf['format']) && !in_array($leaf['format'], $formats, true)) {
                $formats[] = $leaf['format'];
            }
            if (isset($leaf['minItems'])) {
                $minItems = max($minItems ?? $leaf['minItems'], $leaf['minItems']);
            }
            if (isset($leaf['maxItems'])) {
                $maxItems = min($maxItems ?? $leaf['maxItems'], $leaf['maxItems']);
            }
            if (isset($leaf['items']) && is_array($leaf['items']) && $leaf['items'] !== []) {
                $itemSchemas[] = $leaf['items'];
            }
        }
        $nonNullTypes = array_values(array_filter($typeSet ?? [], static fn (mixed $type): bool => $type !== 'null'));
        if (!$hasType || count($formats) > 1 || count($nonNullTypes) > 1
            || ($nonNullTypes !== [] && $nonNullTypes[0] === 'array' && ($minLength !== null || $maxLength !== null || $minimum !== null || $maximum !== null || $enum !== null || $formats !== []))
            || ($nonNullTypes !== [] && $nonNullTypes[0] !== 'array' && ($minItems !== null || $maxItems !== null || $itemSchemas !== []))
        ) {
            return 'unsupported';
        }
        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            return 'unsatisfiable';
        }
        if ($minimum !== null && $maximum !== null
            && ($minimum > $maximum || (($minimum <=> $maximum) === 0 && ($exclusiveMinimum || $exclusiveMaximum)))
        ) {
            return 'unsatisfiable';
        }
        if ($minItems !== null && $maxItems !== null && $minItems > $maxItems) {
            return 'unsatisfiable';
        }
        if ($enum !== null) {
            $enum = array_values(array_filter(
                $enum,
                fn (mixed $value): bool => $this->enumValueSatisfiesConstraints(
                    $value,
                    array_values($typeSet ?? []),
                    $allowsNull ?? false,
                    $minLength,
                    $maxLength,
                    $minimum,
                    $maximum,
                    $exclusiveMinimum,
                    $exclusiveMaximum,
                ),
            ));
            if ($enum === []) {
                return 'unsatisfiable';
            }
        }
        if (count($itemSchemas) > 1) {
            $itemStatus = $this->scalarIntersectionStatus(['allOf' => $itemSchemas], $componentSchemas);
            if ($itemStatus === 'unsupported') {
                $itemStatus = $this->objectIntersectionStatus(['allOf' => $itemSchemas], $componentSchemas);
            }
            if ($itemStatus === 'unsatisfiable') {
                if (($minItems ?? 0) > 0) {
                    return $itemStatus;
                }
                if (!$this->hasDisjointScalarIntersectionTypes($itemSchemas, $componentSchemas)) {
                    return 'unsupported';
                }
            }
            if ($itemStatus === 'unsupported') {
                return $itemStatus;
            }
        }

        return 'supported';
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'
     */
    public function objectIntersectionStatus(array $node, array $componentSchemas, array $visited = []): string
    {
        if (!isset($node['allOf']) && !isset($node['$ref'])) {
            return 'unsupported';
        }
        $branches = [];
        $resolvedRefs = [];
        if (!$this->collectObjectIntersectionBranches($node, $componentSchemas, $visited, $branches, $resolvedRefs)) {
            return 'unsupported';
        }
        $visited += array_fill_keys($resolvedRefs, true);
        $hasObjectBranch = false;
        foreach ($branches as $branch) {
            $types = is_array($branch['type'] ?? null)
                ? $branch['type']
                : (isset($branch['type']) ? [$branch['type']] : []);
            $hasObjectBranch = $hasObjectBranch || in_array('object', $types, true);
        }

        $propertySchemas = [];
        $requiredProperties = [];
        $minProperties = null;
        $maxProperties = null;
        $closedObjectProperties = [];
        foreach ($branches as $branch) {
            foreach ($branch['properties'] ?? [] as $name => $property) {
                if (!is_array($property)) {
                    return 'unsupported';
                }
                $propertySchemas[$name][] = $property;
            }
            $requiredProperties = array_merge($requiredProperties, $branch['required'] ?? []);
            if (isset($branch['minProperties'])) {
                $minProperties = max($minProperties ?? $branch['minProperties'], $branch['minProperties']);
            }
            if (isset($branch['maxProperties'])) {
                $maxProperties = min($maxProperties ?? $branch['maxProperties'], $branch['maxProperties']);
            }
            if (array_key_exists('additionalProperties', $branch) && $branch['additionalProperties'] === false) {
                $closedObjectProperties[] = array_map('strval', array_keys($branch['properties'] ?? []));
            }
        }
        if (!$hasObjectBranch) {
            return 'unsupported';
        }
        if (($minProperties !== null && $maxProperties !== null && $minProperties > $maxProperties)
            || ($maxProperties !== null && count(array_unique($requiredProperties)) > $maxProperties)
        ) {
            return 'unsatisfiable';
        }
        foreach ($closedObjectProperties as $allowedProperties) {
            if (array_diff(array_keys($propertySchemas), $allowedProperties) !== []) {
                return 'unsupported';
            }
        }
        foreach ($propertySchemas as $schemas) {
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

            if (\MaxBeckers\OpenApiGenerator\Loader\NullableReferenceIntersection::supportsRaw($schemas, $componentSchemas)) {
                continue;
            }
            $propertyIntersection = ['allOf' => $schemas];
            $status = $this->scalarIntersectionStatus($propertyIntersection, $componentSchemas);
            if ($status === 'unsupported') {
                $status = $this->objectIntersectionStatus($propertyIntersection, $componentSchemas, $visited);
            }
            if ($status !== 'supported') {
                return $status;
            }
        }

        return 'supported';
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     */
    public function containsObjectComposition(array $node, array $componentSchemas, array $visited = []): bool
    {
        if (($node['type'] ?? null) === 'object' || isset($node['properties'])) {
            return true;
        }
        $ref = $node['$ref'] ?? null;
        if (is_string($ref) && SchemaReference::isComponentSchema($ref)) {
            $name = SchemaReference::componentName($ref);
            if (!isset($visited[$name]) && isset($componentSchemas[$name]) && is_array($componentSchemas[$name])
                && $this->containsObjectComposition($componentSchemas[$name], $componentSchemas, $visited + [$name => true])
            ) {
                return true;
            }
        }
        foreach ($node['allOf'] ?? [] as $member) {
            if (is_array($member) && $this->containsObjectComposition($member, $componentSchemas, $visited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     * @param list<list<string>> $typeSets
     */
    private function collectIntersectionTypes(array $node, array $componentSchemas, array $visited, array &$typeSets): void
    {
        $types = $node['type'] ?? null;
        $types = is_string($types) ? [$types] : $types;
        if (is_array($types) && $types !== []) {
            $stringTypes = array_values(array_filter($types, 'is_string'));
            if (count($stringTypes) === count($types)
                && array_diff($stringTypes, ['null', 'boolean', 'object', 'array', 'number', 'integer', 'string']) === []
            ) {
                if (in_array('number', $stringTypes, true)) {
                    $stringTypes[] = 'integer';
                }
                if (($node['nullable'] ?? false) === true) {
                    $stringTypes[] = 'null';
                }
                $typeSets[] = array_values(array_unique($stringTypes));
            }
        }

        $ref = $node['$ref'] ?? null;
        if (is_string($ref) && SchemaReference::isComponentSchema($ref)) {
            $name = SchemaReference::componentName($ref);
            if (!isset($visited[$name]) && isset($componentSchemas[$name]) && is_array($componentSchemas[$name])) {
                $this->collectIntersectionTypes($componentSchemas[$name], $componentSchemas, $visited + [$name => true], $typeSets);
            }
        }
        if (is_array($node['allOf'] ?? null)) {
            foreach ($node['allOf'] as $member) {
                if (is_array($member)) {
                    $this->collectIntersectionTypes($member, $componentSchemas, $visited, $typeSets);
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $schemas
     * @param array<string, mixed> $componentSchemas
     */
    private function hasDisjointScalarIntersectionTypes(array $schemas, array $componentSchemas): bool
    {
        $typeSets = [];
        foreach ($schemas as $schema) {
            $leaves = [];
            if (!$this->collectScalarIntersectionLeaves($schema, $componentSchemas, [], $leaves)) {
                return false;
            }
            foreach ($leaves as $leaf) {
                $types = $leaf['type'] ?? null;
                $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);
                if ($types !== [] && array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'null']) === []) {
                    $typeSets[] = $types;
                }
            }
        }

        $intersection = null;
        foreach ($typeSets as $types) {
            if (in_array('number', $types, true)) {
                $types[] = 'integer';
            }
            $intersection = $intersection === null ? $types : array_intersect($intersection, $types);
            if ($intersection === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'|null
     */
    private function scalarCompositionIntersectionStatus(array $node, array $componentSchemas): ?string
    {
        if (!is_array($node['allOf'] ?? null)) {
            return null;
        }

        $compositionIndex = null;
        $composition = null;
        foreach ($node['allOf'] as $index => $member) {
            if (!is_array($member) || !isset($member['oneOf']) || !is_array($member['oneOf'])
                || $member['oneOf'] === [] || isset($member['anyOf'])
            ) {
                continue;
            }
            if ($composition !== null) {
                return null;
            }
            $compositionIndex = $index;
            $composition = $member;
        }
        if ($compositionIndex === null || $composition === null) {
            return null;
        }

        $branches = $composition['oneOf'];
        $otherAssertions = array_values($node['allOf']);
        unset($otherAssertions[$compositionIndex]);
        unset($composition['oneOf'], $composition['anyOf']);
        if (isset($composition['$ref'])) {
            return null;
        }
        if ($composition !== []) {
            $otherAssertions[] = $composition;
        }
        if ($otherAssertions === []) {
            return null;
        }
        foreach ($otherAssertions as $assertion) {
            if (is_array($assertion) && isset($assertion['$ref'])) {
                return null;
            }
        }

        $supportedBranches = 0;
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return 'unsupported';
            }
            $status = $this->scalarIntersectionStatus(['allOf' => [$branch, ...$otherAssertions]], $componentSchemas);
            if ($status === 'unsupported') {
                return 'unsupported';
            }
            if ($status === 'supported') {
                ++$supportedBranches;
            }
        }

        return match ($supportedBranches) {
            0 => 'unsatisfiable',
            1 => 'supported',
            default => 'unsupported',
        };
    }

    /**
     * @param list<mixed> $types
     */
    private function enumValueSatisfiesConstraints(
        mixed $value,
        array $types,
        bool $allowsNull,
        ?int $minLength,
        ?int $maxLength,
        int|float|null $minimum,
        int|float|null $maximum,
        bool $exclusiveMinimum,
        bool $exclusiveMaximum,
    ): bool {
        if ($value === null) {
            return $types === [] || in_array('null', $types, true) || $allowsNull;
        }

        $nonNullTypes = array_values(array_filter($types, static fn (mixed $type): bool => $type !== 'null'));
        if ($nonNullTypes !== []) {
            $matchesType = false;
            foreach ($nonNullTypes as $type) {
                $matchesType = $matchesType || match ($type) {
                    'string' => is_string($value),
                    'integer' => is_int($value),
                    'number' => is_int($value) || is_float($value),
                    'boolean' => is_bool($value),
                    default => false,
                };
            }
            if (!$matchesType) {
                return false;
            }
        }

        if (is_string($value)) {
            $length = mb_strlen($value);
            if (($minLength !== null && $length < $minLength) || ($maxLength !== null && $length > $maxLength)) {
                return false;
            }
        }

        if ((is_int($value) || is_float($value))
            && (($minimum !== null && ($value < $minimum || ($exclusiveMinimum && ($value <=> $minimum) === 0)))
                || ($maximum !== null && ($value > $maximum || ($exclusiveMaximum && ($value <=> $maximum) === 0))))
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     * @param list<array<string, mixed>> $branches
     * @param list<string> $resolvedRefs
     */
    private function collectObjectIntersectionBranches(
        array $node,
        array $componentSchemas,
        array $visited,
        array &$branches,
        array &$resolvedRefs,
    ): bool {
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if (!SchemaReference::isComponentSchema($ref)) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            if ($name === '' || isset($visited[$name]) || !isset($componentSchemas[$name]) || !is_array($componentSchemas[$name])) {
                return false;
            }
            $resolvedRefs[] = $name;
            $visited[$name] = true;
            if (!$this->collectObjectIntersectionBranches($componentSchemas[$name], $componentSchemas, $visited, $branches, $resolvedRefs)) {
                return false;
            }
            unset($node['$ref']);
        }

        $types = is_array($node['type'] ?? null)
            ? $node['type']
            : (isset($node['type']) ? [$node['type']] : []);
        if (($types !== [] && !in_array('object', $types, true))
            || array_diff($types, ['object', 'null']) !== []
        ) {
            return false;
        }
        if (isset($node['properties']) && !is_array($node['properties'])) {
            return false;
        }
        if (isset($node['required']) && !is_array($node['required'])) {
            return false;
        }
        foreach (array_keys($node) as $keyword) {
            if (in_array($keyword, [
                'allOf', ...Schema::REFERENCE_ANNOTATIONS, 'x-*', 'type', 'properties', 'required',
                'additionalProperties', 'discriminator', 'nullable', 'minProperties', 'maxProperties', 'not',
            ], true) || str_starts_with((string) $keyword, 'x-')) {
                continue;
            }

            return false;
        }
        if (!in_array($node['additionalProperties'] ?? true, [true, false], true)) {
            return false;
        }
        if (isset($node['allOf'])) {
            if (!is_array($node['allOf'])) {
                return false;
            }
            $base = $node;
            unset($base['allOf']);
            if (array_diff(array_keys($base), [...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []) {
                $branches[] = $base;
            }
            foreach ($node['allOf'] as $member) {
                if (!is_array($member)
                    || !$this->collectObjectIntersectionBranches($member, $componentSchemas, $visited, $branches, $resolvedRefs)
                ) {
                    return false;
                }
            }

            return true;
        }
        if (($node['type'] ?? null) === 'object' || ($node['properties'] ?? []) !== [] || ($node['required'] ?? []) !== []) {
            $branches[] = $node;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     * @param array<string, true> $visited
     * @param list<array<string, mixed>> $leaves
     */
    private function collectScalarIntersectionLeaves(array $node, array $componentSchemas, array $visited, array &$leaves): bool
    {
        if (isset($node['anyOf'])) {
            $nullableUnion = $this->nullableScalarUnion($node);
            if ($nullableUnion === null) {
                return false;
            }
            $node = $nullableUnion;
        }

        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if (!SchemaReference::isComponentSchema($ref)) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            if ($name === '' || isset($visited[$name]) || !isset($componentSchemas[$name]) || !is_array($componentSchemas[$name])) {
                return false;
            }
            $visited[$name] = true;
            if (!$this->collectScalarIntersectionLeaves($componentSchemas[$name], $componentSchemas, $visited, $leaves)) {
                return false;
            }
            unset($node['$ref']);
        }
        if (isset($node['allOf'])) {
            if (!is_array($node['allOf'])) {
                return false;
            }
            $base = $node;
            unset($base['allOf']);
            if (array_diff(array_keys($base), [...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []) {
                $leaves[] = $base;
            }
            foreach ($node['allOf'] as $member) {
                if (!is_array($member) || !$this->collectScalarIntersectionLeaves($member, $componentSchemas, $visited, $leaves)) {
                    return false;
                }
            }

            return true;
        }
        if ($node !== []) {
            $leaves[] = $node;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>|null
     */
    private function nullableScalarUnion(array $node): ?array
    {
        if ($this->supportsOpenApi30Nullable || !is_array($node['anyOf']) || count($node['anyOf']) !== 2
            || array_diff(array_keys($node), ['anyOf', ...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []
        ) {
            return null;
        }

        $scalarBranch = null;
        $hasNullBranch = false;
        foreach ($node['anyOf'] as $branch) {
            if (!is_array($branch)) {
                return null;
            }
            if (($branch['type'] ?? null) === 'null'
                && array_diff(array_keys($branch), ['type', ...Schema::REFERENCE_ANNOTATIONS, 'x-*']) === []
            ) {
                $hasNullBranch = true;
                continue;
            }
            if ($scalarBranch !== null
                || !in_array($branch['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                || isset($branch['$ref']) || isset($branch['allOf']) || isset($branch['oneOf']) || isset($branch['anyOf'])
                || isset($branch['properties']) || isset($branch['items'])
            ) {
                return null;
            }
            $supportedKeywords = [
                'type', 'enum', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum',
                'multipleOf', 'minLength', 'maxLength', 'pattern', 'description', 'title', 'default', 'example',
                'examples', 'deprecated', 'readOnly', 'writeOnly', '$comment', 'nullable',
            ];
            foreach (array_keys($branch) as $keyword) {
                if (in_array($keyword, $supportedKeywords, true) || str_starts_with((string) $keyword, 'x-')) {
                    continue;
                }

                return null;
            }
            $scalarBranch = $branch;
        }
        if (!$hasNullBranch || $scalarBranch === null) {
            return null;
        }

        $type = $scalarBranch['type'];
        $scalarBranch['type'] = [$type, 'null'];
        if (isset($scalarBranch['enum']) && !in_array(null, $scalarBranch['enum'], true)) {
            $scalarBranch['enum'][] = null;
        }

        return $scalarBranch;
    }
}
