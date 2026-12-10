<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use Closure;
use MaxBeckers\OpenApiGenerator\Support\IntegerMath;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final readonly class ScalarConstraintMerger
{
    /**
     * @param Closure(list<Schema>, Components, string): ?Schema $intersectItemSchemas
     */
    public function __construct(
        private Closure $intersectItemSchemas,
    ) {
    }

    /**
     * @param list<Schema> $operands
     */
    public function intersect(array $operands, Components $components, string $openapi): ?Schema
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
                $typeSet = $this->intersectTypes($typeSet, $types);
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
                    $gcd = IntegerMath::greatestCommonDivisor($multipleOf, $operand->multipleOf);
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
            $result->items = ($this->intersectItemSchemas)($itemSchemas, $components, $openapi);
            if ($result->items === null) {
                if (!$this->hasDisjointTypes($itemSchemas) || ($minItems ?? 0) > 0) {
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
    public function intersectTypes(array $left, array $right): array
    {
        $types = array_values(array_intersect($left, $right));
        if ((in_array('integer', $left, true) && in_array('number', $right, true))
            || (in_array('number', $left, true) && in_array('integer', $right, true))
        ) {
            $types[] = 'integer';
        }

        return array_values(array_unique($types));
    }

    /**
     * @param list<Schema> $operands
     */
    public function hasDisjointTypes(array $operands): bool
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
}
