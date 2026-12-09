<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Loader\NullableBooleanUnion;
use MaxBeckers\OpenApiGenerator\Loader\NullableBoundedIntegerUnion;
use MaxBeckers\OpenApiGenerator\Loader\NullableStringEnumUnion;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * The schema a multipart field would be JSON-encoded as when treated as a nullable scalar.
 */
final readonly class JsonScalarCandidate
{
    private const NULL_SCHEMA = ['type' => 'null'];
    private const UNION_BRANCH_COUNT = 2;
    private const UNION_KEYWORDS = ['anyOf', 'title', 'description', 'default', 'example', 'examples', 'deprecated'];
    private const REFERENCE_KEYWORDS = ['$ref', 'title', 'description'];
    private const DOCUMENTED_REFERENCE_KEYWORDS = ['$ref', 'description', 'title'];

    /** @param array<string, mixed> $schema */
    private function __construct(public array $schema, public bool $fromReferencedEnum)
    {
    }

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $raw
     */
    public static function of(array $property, array $raw, bool $supportsOpenApi30Nullable): self
    {
        $candidate = self::referencedEnumUnion($property, $raw)
            ?? new self(self::inlineSchema($property, $raw), false);
        if ($supportsOpenApi30Nullable) {
            return $candidate;
        }

        return new self(self::simplifyNullableUnions($candidate->schema), $candidate->fromReferencedEnum);
    }

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private static function inlineSchema(array $property, array $raw): array
    {
        return isset($property['$ref']) && array_diff(array_keys($property), self::DOCUMENTED_REFERENCE_KEYWORDS) === []
            ? RawNode::resolveLocalSchema($property, $raw)
            : $property;
    }

    /**
     * Turns `anyOf: [{$ref: StringEnum}, {type: null}]` into a nullable inline string enum.
     *
     * @param array<string, mixed> $property
     * @param array<string, mixed> $raw
     */
    private static function referencedEnumUnion(array $property, array $raw): ?self
    {
        if (!self::isTwoBranchUnion($property)) {
            return null;
        }
        foreach ($property['anyOf'] as $branch) {
            if (!self::isPlainReference($branch)) {
                continue;
            }
            $other = $property['anyOf'][0] === $branch ? $property['anyOf'][1] : $property['anyOf'][0];
            $target = SchemaReference::isComponentSchema($branch['$ref'])
                ? RawNode::nodeAt($raw, substr($branch['$ref'], 1))
                : [];
            if ($other === self::NULL_SCHEMA && self::isNonNullStringEnum($target)) {
                $target['type'] = ['string', 'null'];
                $target['enum'][] = null;

                return new self($target, true);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $property */
    private static function isTwoBranchUnion(array $property): bool
    {
        return is_array($property['anyOf'] ?? null)
            && array_is_list($property['anyOf'])
            && count($property['anyOf']) === self::UNION_BRANCH_COUNT
            && array_diff(array_keys($property), self::UNION_KEYWORDS) === [];
    }

    private static function isPlainReference(mixed $branch): bool
    {
        return is_array($branch)
            && is_string($branch['$ref'] ?? null)
            && array_diff(array_keys($branch), self::REFERENCE_KEYWORDS) === [];
    }

    /** @param array<string, mixed> $schema */
    private static function isNonNullStringEnum(array $schema): bool
    {
        return ($schema['type'] ?? null) === 'string'
            && is_array($schema['enum'] ?? null)
            && !isset($schema['$ref'])
            && !in_array(null, $schema['enum'], true);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function simplifyNullableUnions(array $schema): array
    {
        $schema = NullableBooleanUnion::normalize($schema);
        $schema = NullableBoundedIntegerUnion::normalize($schema);

        return NullableStringEnumUnion::normalize($schema);
    }
}
