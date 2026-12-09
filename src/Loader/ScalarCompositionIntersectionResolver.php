<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use Closure;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final readonly class ScalarCompositionIntersectionResolver
{
    /**
     * @param Closure(Schema, Components, array<string, true>&, list<Schema>&, string): bool $collectScalarAssertions
     * @param Closure(Schema): bool $hasScalarAssertions
     */
    public function __construct(
        private ScalarConstraintMerger $scalarConstraintMerger,
        private Closure $collectScalarAssertions,
        private Closure $hasScalarAssertions,
    ) {
    }

    public function reduce(Schema $schema, Components $components, string $openapi): void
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
        if (($this->hasScalarAssertions)($compositionAssertions)) {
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
            if (!(($this->collectScalarAssertions)($branch, $components, $activeRefs, $operands, $openapi))) {
                return;
            }
            foreach ($otherAssertions as $assertion) {
                if (!(($this->collectScalarAssertions)($assertion, $components, $activeRefs, $operands, $openapi))) {
                    return;
                }
            }
            $merged = $this->scalarConstraintMerger->intersect($operands, $components, $openapi);
            if ($merged === null) {
                if (!$this->scalarConstraintMerger->hasDisjointTypes($operands)) {
                    return;
                }
                continue;
            }

            $survivors[] = $this->mergeBranchAssertions($branch, $merged);
        }

        if (count($survivors) !== 1) {
            return;
        }

        $this->applyMergedAssertions($schema, $survivors[0]);
        $schema->allOf = [];
    }

    private function mergeBranchAssertions(Schema $branch, Schema $merged): Schema
    {
        $branch = clone $branch;
        $this->applyMergedAssertions($branch, $merged);

        return $branch;
    }

    private function applyMergedAssertions(Schema $schema, Schema $merged): void
    {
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
        $schema->minItems = $merged->minItems;
        $schema->maxItems = $merged->maxItems;
        $schema->uniqueItems = $merged->uniqueItems;
        $schema->items = $merged->items;
        $schema->ref = null;
        $schema->allOf = [];
    }
}
