<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use Closure;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class ScalarIntersectionResolver
{
    private readonly ScalarIntersectionOperandCollector $operandCollector;
    private readonly ScalarConstraintMerger $constraintMerger;
    private readonly ScalarCompositionIntersectionResolver $compositionIntersections;

    /**
     * @param Closure(Schema, Components, string): void $resolveSchema
     */
    public function __construct(
        private readonly Closure $resolveSchema,
        private readonly ObjectIntersectionResolver $objectIntersections,
    ) {
        $this->operandCollector = new ScalarIntersectionOperandCollector();
        $this->constraintMerger = new ScalarConstraintMerger(
            fn (array $schemas, Components $components, string $openapi): ?Schema => $this->intersectItemSchemas($schemas, $components, $openapi),
        );
        $this->compositionIntersections = new ScalarCompositionIntersectionResolver(
            $this->constraintMerger,
            function (Schema $schema, Components $components, array &$activeRefs, array &$operands, string $openapi): bool {
                return $this->operandCollector->collect($schema, $components, $activeRefs, $operands, $openapi);
            },
            fn (Schema $schema): bool => $this->operandCollector->hasScalarAssertions($schema),
        );
    }

    public function reduceComposition(Schema $schema, Components $components, string $openapi): void
    {
        $this->compositionIntersections->reduce($schema, $components, $openapi);
    }

    public function mergeAllOf(Schema $schema, Components $components, string $openapi): void
    {
        $operands = [];
        $activeRefs = [];
        if ($this->operandCollector->hasScalarAssertions($schema)) {
            $operands[] = $schema;
        }
        foreach ($schema->allOf as $member) {
            if (!$this->operandCollector->collect($member, $components, $activeRefs, $operands, $openapi)) {
                return;
            }
        }
        if ($operands === []) {
            return;
        }

        $merged = $this->constraintMerger->intersect($operands, $components, $openapi);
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
            if (!$this->operandCollector->collect($itemSchema, $components, $activeRefs, $operands, $openapi)) {
                $scalarItems = false;
                break;
            }
        }
        if ($scalarItems && $operands !== []) {
            return $this->constraintMerger->intersect($operands, $components, $openapi);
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
        ($this->resolveSchema)($intersection, $components, $openapi);
        $this->objectIntersections->materializePropertyIntersection($intersection, $components);

        return $intersection->allOf === [] ? $intersection : null;
    }
}
