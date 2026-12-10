<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Support\IntegerMath;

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
        if (!isset($node[OpenApi::ALL_OF]) && !isset($node[OpenApi::REF])) {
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
        if (!isset($node[OpenApi::ALL_OF]) && !isset($node[OpenApi::REF])) {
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
                OpenApi::REF, OpenApi::ALL_OF, ...Schema::REFERENCE_ANNOTATIONS, 'x-*',
                OpenApi::TYPE, OpenApi::NULLABLE, OpenApi::FORMAT, OpenApi::ENUM, OpenApi::CONST, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::PATTERN,
                OpenApi::MINIMUM, OpenApi::MAXIMUM, OpenApi::EXCLUSIVE_MINIMUM, OpenApi::EXCLUSIVE_MAXIMUM, OpenApi::MULTIPLE_OF,
                OpenApi::MIN_ITEMS, OpenApi::MAX_ITEMS, OpenApi::UNIQUE_ITEMS, OpenApi::ITEMS,
            ];
            foreach (array_keys($leaf) as $keyword) {
                if (in_array($keyword, $allowed, true) || str_starts_with((string) $keyword, 'x-')) {
                    continue;
                }

                return 'unsupported';
            }
            if (isset($leaf[OpenApi::TYPE])) {
                $types = is_array($leaf[OpenApi::TYPE]) ? $leaf[OpenApi::TYPE] : [$leaf[OpenApi::TYPE]];
                if ($types === [] || array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'null']) !== []) {
                    return 'unsupported';
                }
                $hasType = true;
                $leafAllowsNull = in_array('null', $types, true) || ($leaf[OpenApi::NULLABLE] ?? false) === true;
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
            $values = $leaf[OpenApi::ENUM] ?? (array_key_exists(OpenApi::CONST, $leaf) ? [$leaf[OpenApi::CONST]] : null);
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
            if (isset($leaf[OpenApi::MIN_LENGTH])) {
                $minLength = max($minLength ?? $leaf[OpenApi::MIN_LENGTH], $leaf[OpenApi::MIN_LENGTH]);
            }
            if (isset($leaf[OpenApi::MAX_LENGTH])) {
                $maxLength = min($maxLength ?? $leaf[OpenApi::MAX_LENGTH], $leaf[OpenApi::MAX_LENGTH]);
            }
            if (isset($leaf[OpenApi::MINIMUM]) || (isset($leaf[OpenApi::EXCLUSIVE_MINIMUM]) && !is_bool($leaf[OpenApi::EXCLUSIVE_MINIMUM]))) {
                $value = $leaf[OpenApi::MINIMUM] ?? $leaf[OpenApi::EXCLUSIVE_MINIMUM];
                $exclusive = is_bool($leaf[OpenApi::EXCLUSIVE_MINIMUM] ?? null) ? $leaf[OpenApi::EXCLUSIVE_MINIMUM] : isset($leaf[OpenApi::EXCLUSIVE_MINIMUM]);
                if ($minimum === null || $value > $minimum || (($value <=> $minimum) === 0 && $exclusive)) {
                    $minimum = $value;
                    $exclusiveMinimum = $exclusive;
                }
            }
            if (isset($leaf[OpenApi::MAXIMUM]) || (isset($leaf[OpenApi::EXCLUSIVE_MAXIMUM]) && !is_bool($leaf[OpenApi::EXCLUSIVE_MAXIMUM]))) {
                $value = $leaf[OpenApi::MAXIMUM] ?? $leaf[OpenApi::EXCLUSIVE_MAXIMUM];
                $exclusive = is_bool($leaf[OpenApi::EXCLUSIVE_MAXIMUM] ?? null) ? $leaf[OpenApi::EXCLUSIVE_MAXIMUM] : isset($leaf[OpenApi::EXCLUSIVE_MAXIMUM]);
                if ($maximum === null || $value < $maximum || (($value <=> $maximum) === 0 && $exclusive)) {
                    $maximum = $value;
                    $exclusiveMaximum = $exclusive;
                }
            }
            if (isset($leaf[OpenApi::MULTIPLE_OF])) {
                if ($multipleOf === null) {
                    $multipleOf = $leaf[OpenApi::MULTIPLE_OF];
                } elseif (($multipleOf <=> $leaf[OpenApi::MULTIPLE_OF]) !== 0) {
                    if (!is_int($multipleOf) || !is_int($leaf[OpenApi::MULTIPLE_OF])
                        || $multipleOf < 1 || $leaf[OpenApi::MULTIPLE_OF] < 1
                    ) {
                        return 'unsupported';
                    }
                    $gcd = IntegerMath::greatestCommonDivisor($multipleOf, $leaf[OpenApi::MULTIPLE_OF]);
                    $factor = intdiv($multipleOf, $gcd);
                    if ($factor > intdiv(PHP_INT_MAX, $leaf[OpenApi::MULTIPLE_OF])) {
                        return 'unsupported';
                    }
                    $multipleOf = $factor * $leaf[OpenApi::MULTIPLE_OF];
                }
            }
            if (isset($leaf[OpenApi::FORMAT]) && !in_array($leaf[OpenApi::FORMAT], $formats, true)) {
                $formats[] = $leaf[OpenApi::FORMAT];
            }
            if (isset($leaf[OpenApi::MIN_ITEMS])) {
                $minItems = max($minItems ?? $leaf[OpenApi::MIN_ITEMS], $leaf[OpenApi::MIN_ITEMS]);
            }
            if (isset($leaf[OpenApi::MAX_ITEMS])) {
                $maxItems = min($maxItems ?? $leaf[OpenApi::MAX_ITEMS], $leaf[OpenApi::MAX_ITEMS]);
            }
            if (isset($leaf[OpenApi::ITEMS]) && is_array($leaf[OpenApi::ITEMS]) && $leaf[OpenApi::ITEMS] !== []) {
                $itemSchemas[] = $leaf[OpenApi::ITEMS];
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
            $itemStatus = $this->scalarIntersectionStatus([OpenApi::ALL_OF => $itemSchemas], $componentSchemas);
            if ($itemStatus === 'unsupported') {
                $itemStatus = $this->objectIntersectionStatus([OpenApi::ALL_OF => $itemSchemas], $componentSchemas);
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
        if (!isset($node[OpenApi::ALL_OF]) && !isset($node[OpenApi::REF])) {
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
            $types = is_array($branch[OpenApi::TYPE] ?? null)
                ? $branch[OpenApi::TYPE]
                : (isset($branch[OpenApi::TYPE]) ? [$branch[OpenApi::TYPE]] : []);
            $hasObjectBranch = $hasObjectBranch || in_array('object', $types, true)
                || isset($branch[OpenApi::PROPERTIES]) || isset($branch[OpenApi::REQUIRED]);
        }

        $propertySchemas = [];
        $requiredProperties = [];
        $minProperties = null;
        $maxProperties = null;
        $closedObjectProperties = [];
        foreach ($branches as $branch) {
            foreach ($branch[OpenApi::PROPERTIES] ?? [] as $name => $property) {
                if (!is_array($property)) {
                    return 'unsupported';
                }
                $propertySchemas[$name][] = $property;
            }
            $requiredProperties = array_merge($requiredProperties, $branch[OpenApi::REQUIRED] ?? []);
            if (isset($branch[OpenApi::MIN_PROPERTIES])) {
                $minProperties = max($minProperties ?? $branch[OpenApi::MIN_PROPERTIES], $branch[OpenApi::MIN_PROPERTIES]);
            }
            if (isset($branch[OpenApi::MAX_PROPERTIES])) {
                $maxProperties = min($maxProperties ?? $branch[OpenApi::MAX_PROPERTIES], $branch[OpenApi::MAX_PROPERTIES]);
            }
            if (array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $branch) && $branch[OpenApi::ADDITIONAL_PROPERTIES] === false) {
                $closedObjectProperties[] = array_map('strval', array_keys($branch[OpenApi::PROPERTIES] ?? []));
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

            if (\MaxBeckers\OpenApiGenerator\Loader\NullableReferenceIntersection::supportsRaw($schemas, $componentSchemas)) {
                continue;
            }
            $propertyIntersection = [OpenApi::ALL_OF => $schemas];
            $status = $this->scalarIntersectionStatus($propertyIntersection, $componentSchemas);
            if ($status === 'unsupported') {
                $status = $this->objectIntersectionStatus($propertyIntersection, $componentSchemas, $visited);
            }
            $isRequiredProperty = in_array((string) $name, $requiredProperties, true);
            $isArrayProperty = array_filter(
                $schemas,
                static fn (array $schema): bool => ($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY,
            ) !== [];
            if ($status === 'unsatisfiable' && $resolvedRefs === []
                && !$isRequiredProperty && !$isArrayProperty
            ) {
                continue;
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
        if (($node[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT || isset($node[OpenApi::PROPERTIES])) {
            return true;
        }
        $ref = $node[OpenApi::REF] ?? null;
        if (is_string($ref) && SchemaReference::isComponentSchema($ref)) {
            $name = SchemaReference::componentName($ref);
            if (!isset($visited[$name]) && isset($componentSchemas[$name]) && is_array($componentSchemas[$name])
                && $this->containsObjectComposition($componentSchemas[$name], $componentSchemas, $visited + [$name => true])
            ) {
                return true;
            }
        }
        foreach ($node[OpenApi::ALL_OF] ?? [] as $member) {
            if (is_array($member) && $this->containsObjectComposition($member, $componentSchemas, $visited)) {
                return true;
            }
        }

        return false;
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
                $types = $leaf[OpenApi::TYPE] ?? null;
                $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);
                if ($types !== [] && array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'null']) === []) {
                    $typeSets[] = $types;
                }
            }
        }

        $intersection = null;
        foreach ($typeSets as $types) {
            if (in_array(OpenApi::TYPE_NUMBER, $types, true)) {
                $types[] = OpenApi::TYPE_INTEGER;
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
     * @param array<string, true> $visited
     * @param list<list<string>> $typeSets
     */
    private function collectIntersectionTypes(array $node, array $componentSchemas, array $visited, array &$typeSets): void
    {
        $types = $node[OpenApi::TYPE] ?? null;
        $types = is_string($types) ? [$types] : $types;
        if (is_array($types) && $types !== []) {
            $stringTypes = array_values(array_filter($types, 'is_string'));
            if (count($stringTypes) === count($types)
                && array_diff($stringTypes, ['null', 'boolean', 'object', 'array', 'number', 'integer', 'string']) === []
            ) {
                if (in_array('number', $stringTypes, true)) {
                    $stringTypes[] = 'integer';
                }
                if (($node[OpenApi::NULLABLE] ?? false) === true) {
                    $stringTypes[] = 'null';
                }
                $typeSets[] = array_values(array_unique($stringTypes));
            }
        }

        $ref = $node[OpenApi::REF] ?? null;
        if (is_string($ref) && SchemaReference::isComponentSchema($ref)) {
            $name = SchemaReference::componentName($ref);
            if (!isset($visited[$name]) && isset($componentSchemas[$name]) && is_array($componentSchemas[$name])) {
                $this->collectIntersectionTypes($componentSchemas[$name], $componentSchemas, $visited + [$name => true], $typeSets);
            }
        }
        if (is_array($node[OpenApi::ALL_OF] ?? null)) {
            foreach ($node[OpenApi::ALL_OF] as $member) {
                if (is_array($member)) {
                    $this->collectIntersectionTypes($member, $componentSchemas, $visited, $typeSets);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $componentSchemas
     *
     * @return 'supported'|'unsupported'|'unsatisfiable'|null
     */
    private function scalarCompositionIntersectionStatus(array $node, array $componentSchemas): ?string
    {
        if (!is_array($node[OpenApi::ALL_OF] ?? null)) {
            return null;
        }

        $compositionIndex = null;
        $composition = null;
        foreach ($node[OpenApi::ALL_OF] as $index => $member) {
            if (!is_array($member) || !isset($member[OpenApi::ONE_OF]) || !is_array($member[OpenApi::ONE_OF])
                || $member[OpenApi::ONE_OF] === [] || isset($member[OpenApi::ANY_OF])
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

        $branches = $composition[OpenApi::ONE_OF];
        $otherAssertions = array_values($node[OpenApi::ALL_OF]);
        unset($otherAssertions[$compositionIndex]);
        unset($composition[OpenApi::ONE_OF], $composition[OpenApi::ANY_OF]);
        if (isset($composition[OpenApi::REF])) {
            return null;
        }
        if ($composition !== []) {
            $otherAssertions[] = $composition;
        }
        if ($otherAssertions === []) {
            return null;
        }
        foreach ($otherAssertions as $assertion) {
            if (is_array($assertion) && isset($assertion[OpenApi::REF])) {
                return null;
            }
        }

        $supportedBranches = 0;
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                return 'unsupported';
            }
            $status = $this->scalarIntersectionStatus([OpenApi::ALL_OF => [$branch, ...$otherAssertions]], $componentSchemas);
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
        if (isset($node[OpenApi::REF]) && is_string($node[OpenApi::REF])) {
            $ref = $node[OpenApi::REF];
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
            unset($node[OpenApi::REF]);
        }

        $types = is_array($node[OpenApi::TYPE] ?? null)
            ? $node[OpenApi::TYPE]
            : (isset($node[OpenApi::TYPE]) ? [$node[OpenApi::TYPE]] : []);
        if (($types !== [] && !in_array('object', $types, true))
            || array_diff($types, ['object', 'null']) !== []
        ) {
            return false;
        }
        if (isset($node[OpenApi::PROPERTIES]) && !is_array($node[OpenApi::PROPERTIES])) {
            return false;
        }
        if (isset($node[OpenApi::REQUIRED]) && !is_array($node[OpenApi::REQUIRED])) {
            return false;
        }
        foreach (array_keys($node) as $keyword) {
            if (in_array($keyword, [
                OpenApi::ALL_OF, ...Schema::REFERENCE_ANNOTATIONS, 'x-*', OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED,
                OpenApi::ADDITIONAL_PROPERTIES, OpenApi::DISCRIMINATOR, OpenApi::NULLABLE, OpenApi::MIN_PROPERTIES, OpenApi::MAX_PROPERTIES, OpenApi::NOT,
            ], true) || str_starts_with((string) $keyword, 'x-')) {
                continue;
            }

            return false;
        }
        if (!in_array($node[OpenApi::ADDITIONAL_PROPERTIES] ?? true, [true, false], true)) {
            return false;
        }
        if (isset($node[OpenApi::ALL_OF])) {
            if (!is_array($node[OpenApi::ALL_OF])) {
                return false;
            }
            $base = $node;
            unset($base[OpenApi::ALL_OF]);
            if (array_diff(array_keys($base), [...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []) {
                $branches[] = $base;
            }
            foreach ($node[OpenApi::ALL_OF] as $member) {
                if (!is_array($member)
                    || !$this->collectObjectIntersectionBranches($member, $componentSchemas, $visited, $branches, $resolvedRefs)
                ) {
                    return false;
                }
            }

            return true;
        }
        if (($node[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT || ($node[OpenApi::PROPERTIES] ?? []) !== [] || ($node[OpenApi::REQUIRED] ?? []) !== []) {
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
        if (isset($node[OpenApi::ANY_OF])) {
            $nullableUnion = $this->nullableScalarUnion($node);
            if ($nullableUnion === null) {
                return false;
            }
            $node = $nullableUnion;
        }

        if (isset($node[OpenApi::REF]) && is_string($node[OpenApi::REF])) {
            $ref = $node[OpenApi::REF];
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
            unset($node[OpenApi::REF]);
        }
        if (isset($node[OpenApi::ALL_OF])) {
            if (!is_array($node[OpenApi::ALL_OF])) {
                return false;
            }
            $base = $node;
            unset($base[OpenApi::ALL_OF]);
            if (array_diff(array_keys($base), [...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []) {
                $leaves[] = $base;
            }
            foreach ($node[OpenApi::ALL_OF] as $member) {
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
        if ($this->supportsOpenApi30Nullable || !is_array($node[OpenApi::ANY_OF]) || count($node[OpenApi::ANY_OF]) !== 2
            || array_diff(array_keys($node), [OpenApi::ANY_OF, ...Schema::REFERENCE_ANNOTATIONS, 'x-*']) !== []
        ) {
            return null;
        }

        $scalarBranch = null;
        $hasNullBranch = false;
        foreach ($node[OpenApi::ANY_OF] as $branch) {
            if (!is_array($branch)) {
                return null;
            }
            if (($branch[OpenApi::TYPE] ?? null) === 'null'
                && array_diff(array_keys($branch), [OpenApi::TYPE, ...Schema::REFERENCE_ANNOTATIONS, 'x-*']) === []
            ) {
                $hasNullBranch = true;
                continue;
            }
            if ($scalarBranch !== null
                || !in_array($branch[OpenApi::TYPE] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                || isset($branch[OpenApi::REF]) || isset($branch[OpenApi::ALL_OF]) || isset($branch[OpenApi::ONE_OF]) || isset($branch[OpenApi::ANY_OF])
                || isset($branch[OpenApi::PROPERTIES]) || isset($branch[OpenApi::ITEMS])
            ) {
                return null;
            }
            $supportedKeywords = [
                OpenApi::TYPE, OpenApi::ENUM, OpenApi::FORMAT, OpenApi::MINIMUM, OpenApi::MAXIMUM, OpenApi::EXCLUSIVE_MINIMUM, OpenApi::EXCLUSIVE_MAXIMUM,
                OpenApi::MULTIPLE_OF, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::PATTERN, OpenApi::DESCRIPTION, OpenApi::TITLE, OpenApi::DEFAULT, OpenApi::EXAMPLE,
                OpenApi::EXAMPLES, OpenApi::DEPRECATED, OpenApi::READ_ONLY, OpenApi::WRITE_ONLY, '$comment', OpenApi::NULLABLE,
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

        $type = $scalarBranch[OpenApi::TYPE];
        $scalarBranch[OpenApi::TYPE] = [$type, 'null'];
        if (isset($scalarBranch[OpenApi::ENUM]) && !in_array(null, $scalarBranch[OpenApi::ENUM], true)) {
            $scalarBranch[OpenApi::ENUM][] = null;
        }

        return $scalarBranch;
    }
}
