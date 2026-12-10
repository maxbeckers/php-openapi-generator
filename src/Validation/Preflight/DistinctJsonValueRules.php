<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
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
        $additionalProperties = $schema[OpenApi::ADDITIONAL_PROPERTIES] ?? null;

        if (($schema[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
            || !is_array($schema[OpenApi::PROPERTIES] ?? null)
            || isset($schema[OpenApi::ALL_OF]) || isset($schema[OpenApi::ANY_OF]) || isset($schema[OpenApi::ONE_OF])
            || ($schema[OpenApi::NULLABLE] ?? false) !== false
            || is_array($additionalProperties)
            || array_diff(array_keys($schema), [
                OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NULLABLE,
                OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED,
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
        if (!isset($schema[OpenApi::REF])) {
            return $this->supportsResolvedDistinctJsonValue($schema, $raw, $visited, $allowValidatedUnions);
        }
        $reference = $schema[OpenApi::REF];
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
            array_replace($target, array_diff_key($schema, [OpenApi::REF => true])),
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
            return $this->supportsEnumReferenceBranch($schema[OpenApi::ONE_OF][0], $raw, $visited);
        }
        if ($allowValidatedUnions && $this->isRequiredPropertyChoice($schema)) {
            unset($schema[OpenApi::ANY_OF], $schema[OpenApi::NOT]);
        }
        if (isset($schema[OpenApi::ONE_OF]) || isset($schema[OpenApi::ANY_OF]) || isset($schema[OpenApi::ALL_OF]) || isset($schema[OpenApi::NOT])
            || ($schema[OpenApi::FORMAT] ?? null) === 'binary'
        ) {
            return false;
        }
        $type = $this->distinctJsonType($schema, $allowValidatedUnions);
        if (in_array($type, self::SCALAR_TYPES, true) || $this->hasScalarEnum($schema)) {
            return true;
        }
        if ($type === 'array') {
            return is_array($schema[OpenApi::ITEMS] ?? null) && $this->supportsDistinctJsonValueSchema($schema[OpenApi::ITEMS], $raw, $visited, $allowValidatedUnions);
        }

        return $type === 'object' && $this->supportsDistinctJsonObjectProperties($schema, $raw, $visited, $allowValidatedUnions);
    }

    /** @param array<string, mixed> $schema */
    private function isSingleOneOfWrapper(array $schema): bool
    {
        return is_array($schema[OpenApi::ONE_OF] ?? null)
            && array_is_list($schema[OpenApi::ONE_OF]) && count($schema[OpenApi::ONE_OF]) === 1
            && array_diff(array_keys($schema), [OpenApi::ONE_OF, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED]) === []
            && is_array($schema[OpenApi::ONE_OF][0]);
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsEnumReferenceBranch(array $branch, array $raw, array $visited): bool
    {
        $reference = $branch[OpenApi::REF] ?? null;
        if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)
            || array_diff(array_keys($branch), [OpenApi::REF, OpenApi::TITLE, OpenApi::DESCRIPTION]) !== []
        ) {
            return false;
        }
        $target = RawNode::nodeAt($raw, substr($reference, 1));

        return ($target[OpenApi::TYPE] ?? null) === 'string' && is_array($target[OpenApi::ENUM] ?? null)
            && $this->supportsDistinctJsonValueSchema($branch, $raw, $visited, true);
    }

    /**
     * The schema type, with a validated `[type, "null"]` pair narrowed to its non-null member.
     *
     * @param array<string, mixed> $schema
     */
    private function distinctJsonType(array $schema, bool $allowValidatedUnions): mixed
    {
        $type = $schema[OpenApi::TYPE] ?? null;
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
        return isset($schema[OpenApi::ENUM]) && is_array($schema[OpenApi::ENUM])
            && array_filter($schema[OpenApi::ENUM], static fn (mixed $value): bool => !is_scalar($value) && $value !== null) === [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     * @param array<string, true> $visited
     */
    private function supportsDistinctJsonObjectProperties(array $schema, array $raw, array $visited, bool $allowValidatedUnions): bool
    {
        if (!is_array($schema[OpenApi::PROPERTIES] ?? null) || is_array($schema[OpenApi::ADDITIONAL_PROPERTIES] ?? null)) {
            return false;
        }
        foreach ($schema[OpenApi::PROPERTIES] as $property) {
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
        $branches = $schema[OpenApi::ANY_OF] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2
            || array_diff(array_keys($schema), [OpenApi::ANY_OF, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED, 'x-oaiTypeLabel']) !== []
        ) {
            return false;
        }
        $nonNull = [];
        $nullCount = 0;
        foreach ($branches as $branch) {
            if ($branch === [OpenApi::TYPE => 'null']) {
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

        return $this->multipartSchemas->isRedundantMultipartScalarUnion([OpenApi::ANY_OF => $nonNull]);
    }

    /** @param array<string, mixed> $schema */
    private function isRequiredPropertyChoice(array $schema): bool
    {
        if (($schema[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
            || !is_array($schema[OpenApi::PROPERTIES] ?? null)
            || !is_array($schema[OpenApi::ANY_OF] ?? null)
            || !array_is_list($schema[OpenApi::ANY_OF])
            || count($schema[OpenApi::ANY_OF]) !== 2
        ) {
            return false;
        }
        $names = [];
        foreach ($schema[OpenApi::ANY_OF] as $branch) {
            if (!is_array($branch) || array_keys($branch) !== [OpenApi::REQUIRED]
                || !is_array($branch[OpenApi::REQUIRED]) || count($branch[OpenApi::REQUIRED]) !== 1
                || !is_string($branch[OpenApi::REQUIRED][0] ?? null)
                || !array_key_exists($branch[OpenApi::REQUIRED][0], $schema[OpenApi::PROPERTIES])
            ) {
                return false;
            }
            $names[] = $branch[OpenApi::REQUIRED][0];
        }
        $not = $schema[OpenApi::NOT] ?? null;
        if (!is_array($not) || array_keys($not) !== [OpenApi::REQUIRED]
            || !is_array($not[OpenApi::REQUIRED]) || !array_is_list($not[OpenApi::REQUIRED])
            || array_filter($not[OpenApi::REQUIRED], static fn (mixed $name): bool => !is_string($name)) !== []
            || count($not[OpenApi::REQUIRED]) !== 2 || count(array_unique($names)) !== 2
        ) {
            return false;
        }

        return array_diff($names, $not[OpenApi::REQUIRED]) === [] && array_diff($not[OpenApi::REQUIRED], $names) === [];
    }
}
