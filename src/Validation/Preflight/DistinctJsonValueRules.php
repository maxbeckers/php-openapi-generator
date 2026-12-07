<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

/**
 * Decides whether a JSON schema maps to values a JSON representation can carry distinctly from a multipart one.
 */
final readonly class DistinctJsonValueRules
{
    private const SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];

    public function __construct(private MultipartSchemaRules $multipartSchemas)
    {
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsDistinctJsonObjectSchema(array $schema, array $raw, bool $allowValidatedUnions): bool
    {
        $additionalProperties = $schema['additionalProperties'] ?? null;

        if (($schema['type'] ?? null) !== 'object'
            || !is_array($schema['properties'] ?? null)
            || isset($schema['allOf']) || isset($schema['anyOf']) || isset($schema['oneOf'])
            || ($schema['nullable'] ?? false) !== false
            || is_array($additionalProperties)
            || array_diff(array_keys($schema), [
                'type', 'properties', 'required', 'additionalProperties', 'nullable',
                'title', 'description', 'example', 'examples', 'deprecated',
            ]) !== []
        ) {
            return false;
        }

        return $this->supportsDistinctJsonObjectProperties($schema, $raw, [], $allowValidatedUnions);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsDistinctJsonValueSchema(array $schema, array $raw, array $visited, bool $allowValidatedUnions): bool
    {
        if (!isset($schema['$ref'])) {
            return $this->supportsResolvedDistinctJsonValue($schema, $raw, $visited, $allowValidatedUnions);
        }
        $reference = $schema['$ref'];
        if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)) {
            return false;
        }
        if (isset($visited[$reference])) {
            return true;
        }
        $target = RawNode::nodeAt($raw, substr($reference, 1));
        if ($target === []) {
            return false;
        }
        $visited[$reference] = true;

        return $this->supportsResolvedDistinctJsonValue(
            array_replace($target, array_diff_key($schema, ['$ref' => true])),
            $raw,
            $visited,
            $allowValidatedUnions,
        );
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsResolvedDistinctJsonValue(array $schema, array $raw, array $visited, bool $allowValidatedUnions): bool
    {
        if ($allowValidatedUnions && $this->supportsNullableDistinctJsonUnion($schema, $raw, $visited)) {
            return true;
        }
        if ($allowValidatedUnions && $this->isSingleOneOfWrapper($schema)) {
            return $this->supportsEnumReferenceBranch($schema['oneOf'][0], $raw, $visited);
        }
        if ($allowValidatedUnions && $this->isRequiredPropertyChoice($schema)) {
            unset($schema['anyOf'], $schema['not']);
        }
        if (isset($schema['oneOf']) || isset($schema['anyOf']) || isset($schema['allOf']) || isset($schema['not'])
            || ($schema['format'] ?? null) === 'binary'
        ) {
            return false;
        }
        $type = $this->distinctJsonType($schema, $allowValidatedUnions);
        if (in_array($type, self::SCALAR_TYPES, true) || $this->hasScalarEnum($schema)) {
            return true;
        }
        if ($type === 'array') {
            return is_array($schema['items'] ?? null) && $this->supportsDistinctJsonValueSchema($schema['items'], $raw, $visited, $allowValidatedUnions);
        }

        return $type === 'object' && $this->supportsDistinctJsonObjectProperties($schema, $raw, $visited, $allowValidatedUnions);
    }

    /** @param array<string, mixed> $schema */
    private function isSingleOneOfWrapper(array $schema): bool
    {
        return is_array($schema['oneOf'] ?? null)
            && array_is_list($schema['oneOf']) && count($schema['oneOf']) === 1
            && array_diff(array_keys($schema), ['oneOf', 'title', 'description', 'example', 'examples', 'deprecated']) === []
            && is_array($schema['oneOf'][0]);
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsEnumReferenceBranch(array $branch, array $raw, array $visited): bool
    {
        $reference = $branch['$ref'] ?? null;
        if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)
            || array_diff(array_keys($branch), ['$ref', 'title', 'description']) !== []
        ) {
            return false;
        }
        $target = RawNode::nodeAt($raw, substr($reference, 1));

        return ($target['type'] ?? null) === 'string' && is_array($target['enum'] ?? null)
            && $this->supportsDistinctJsonValueSchema($branch, $raw, $visited, true);
    }

    /**
     * The schema type, with a validated `[type, "null"]` pair narrowed to its non-null member.
     *
     * @param array<string, mixed> $schema
     */
    private function distinctJsonType(array $schema, bool $allowValidatedUnions): mixed
    {
        $type = $schema['type'] ?? null;
        if ($allowValidatedUnions && is_array($type) && array_is_list($type)
            && array_filter($type, static fn (mixed $value): bool => !is_string($value)) === []
            && count($type) === 2 && count(array_unique($type, SORT_REGULAR)) === 2
            && in_array('null', $type, true)
        ) {
            return current(array_diff($type, ['null']));
        }

        return $type;
    }

    /** @param array<string, mixed> $schema */
    private function hasScalarEnum(array $schema): bool
    {
        return isset($schema['enum']) && is_array($schema['enum'])
            && array_filter($schema['enum'], static fn (mixed $value): bool => !is_scalar($value) && $value !== null) === [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsDistinctJsonObjectProperties(array $schema, array $raw, array $visited, bool $allowValidatedUnions): bool
    {
        if (!is_array($schema['properties'] ?? null) || is_array($schema['additionalProperties'] ?? null)) {
            return false;
        }
        foreach ($schema['properties'] as $property) {
            if (!is_array($property) || !$this->supportsDistinctJsonValueSchema($property, $raw, $visited, $allowValidatedUnions)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsNullableDistinctJsonUnion(array $schema, array $raw, array $visited): bool
    {
        $branches = $schema['anyOf'] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2
            || array_diff(array_keys($schema), ['anyOf', 'title', 'description', 'default', 'example', 'examples', 'deprecated', 'x-oaiTypeLabel']) !== []
        ) {
            return false;
        }
        $nonNull = [];
        $nullCount = 0;
        foreach ($branches as $branch) {
            if ($branch === ['type' => 'null']) {
                ++$nullCount;
            } elseif (is_array($branch)) {
                $nonNull[] = $branch;
            } else {
                return false;
            }
        }
        if ($nullCount !== 1) {
            return false;
        }
        if (count($nonNull) === 1) {
            return $this->supportsDistinctJsonValueSchema($nonNull[0], $raw, $visited, true);
        }

        return $this->multipartSchemas->isRedundantMultipartScalarUnion(['anyOf' => $nonNull]);
    }

    /** @param array<string, mixed> $schema */
    private function isRequiredPropertyChoice(array $schema): bool
    {
        if (($schema['type'] ?? null) !== 'object'
            || !is_array($schema['properties'] ?? null)
            || !is_array($schema['anyOf'] ?? null)
            || !array_is_list($schema['anyOf'])
            || count($schema['anyOf']) !== 2
        ) {
            return false;
        }
        $names = [];
        foreach ($schema['anyOf'] as $branch) {
            if (!is_array($branch) || array_keys($branch) !== ['required']
                || !is_array($branch['required']) || count($branch['required']) !== 1
                || !is_string($branch['required'][0] ?? null)
                || !array_key_exists($branch['required'][0], $schema['properties'])
            ) {
                return false;
            }
            $names[] = $branch['required'][0];
        }
        $not = $schema['not'] ?? null;
        if (!is_array($not) || array_keys($not) !== ['required']
            || !is_array($not['required']) || !array_is_list($not['required'])
            || array_filter($not['required'], static fn (mixed $name): bool => !is_string($name)) !== []
            || count($not['required']) !== 2 || count(array_unique($names)) !== 2
        ) {
            return false;
        }

        return array_diff($names, $not['required']) === [] && array_diff($not['required'], $names) === [];
    }
}
