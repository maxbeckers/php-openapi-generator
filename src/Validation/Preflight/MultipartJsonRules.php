<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class MultipartJsonRules
{
    public function __construct(
        private readonly bool $supportsOpenApi30Nullable,
        private readonly MultipartSchemaRules $multipartSchemas,
    ) {
    }

    /**
     * @param array<string, mixed> $schema
     * @param mixed $encoding
     * @param array<string, mixed> $raw
     */
    public function supportsExplicitMultipartJsonObject(array $schema, mixed $encoding, array $raw, GeneratorConfig $config): bool
    {
        if (!is_array($encoding)
            || strtolower(trim((string) ($encoding['contentType'] ?? ''))) !== 'application/json'
            || array_diff(array_keys($encoding), ['contentType']) !== []
            || !$config->generateFromArray || !$config->generateToArray
        ) {
            return false;
        }

        $reference = $schema[OpenApi::REF] ?? null;
        if (is_string($reference)) {
            $reference = $schema;
        } elseif (array_diff(array_keys($schema), [OpenApi::ALL_OF, OpenApi::TITLE, OpenApi::DESCRIPTION]) === []
            && is_array($schema[OpenApi::ALL_OF] ?? null) && count($schema[OpenApi::ALL_OF]) === 1
            && is_array($schema[OpenApi::ALL_OF][0] ?? null)
            && array_keys($schema[OpenApi::ALL_OF][0]) === [OpenApi::REF]
        ) {
            $reference = $schema[OpenApi::ALL_OF][0];
        } else {
            return false;
        }

        $reference = $reference[OpenApi::REF] ?? null;
        if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)) {
            return false;
        }

        $target = RawNode::nodeAt($raw, substr($reference, 1));

        return ($target[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
            && ($target[OpenApi::NULLABLE] ?? false) !== true
            && !isset($target[OpenApi::ALL_OF]) && !isset($target[OpenApi::ONE_OF]) && !isset($target[OpenApi::ANY_OF])
            && !isset($target[OpenApi::ENUM]) && !isset($target[OpenApi::CONST])
            && !$this->multipartSchemas->multipartOpenObjectHasSubclass([OpenApi::REF => $reference], $raw);
    }

    /** @param array<string, mixed> $schema */
    public function supportsNullableMultipartJsonScalar(array $schema, mixed $encoding): bool
    {
        $types = $schema[OpenApi::TYPE] ?? null;
        $nullable30 = $this->supportsOpenApi30Nullable
            && is_string($types)
            && in_array($types, ['string', 'integer', 'number', 'boolean'], true)
            && ($schema[OpenApi::NULLABLE] ?? null) === true;
        if ($nullable30) {
            $types = [$types, 'null'];
        }

        if (!is_array($types) || count($types) !== 2 || !in_array('null', $types, true)
            || count(array_intersect($types, ['string', 'integer', 'number', 'boolean'])) !== 1
            || !is_array($encoding)
            || count($encoding) !== 1
            || !is_string($encoding['contentType'] ?? null)
            || strtolower(trim($encoding['contentType'])) !== 'application/json'
        ) {
            return false;
        }

        $allowed = [OpenApi::TYPE, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED];
        if ($nullable30) {
            $allowed[] = OpenApi::NULLABLE;
        }
        if (in_array('integer', $types, true) || in_array('number', $types, true)) {
            $allowed = [...$allowed, OpenApi::MINIMUM, OpenApi::MAXIMUM];
        } elseif (in_array('string', $types, true)) {
            $allowed = [...$allowed, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH];
        }
        if (array_key_exists(OpenApi::ENUM, $schema)) {
            if (!in_array('string', $types, true)
                || !is_array($schema[OpenApi::ENUM])
                || !in_array(null, $schema[OpenApi::ENUM], true)
                || count($schema[OpenApi::ENUM]) < 2
                || array_filter($schema[OpenApi::ENUM], static fn (mixed $value): bool => $value !== null && !is_string($value)) !== []
            ) {
                return false;
            }
            $allowed[] = OpenApi::ENUM;
        }

        foreach (array_keys($schema) as $key) {
            if (!in_array($key, $allowed, true) && !str_starts_with($key, 'x-')) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $schema */
    public function hasMultipartJsonScalarConstraints(array $schema): bool
    {
        return array_key_exists(OpenApi::MINIMUM, $schema) || array_key_exists(OpenApi::MAXIMUM, $schema)
            || array_key_exists(OpenApi::MIN_LENGTH, $schema) || array_key_exists(OpenApi::MAX_LENGTH, $schema)
            || array_key_exists(OpenApi::ENUM, $schema);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsBracketedMultipartObject(array $schema, array $raw): bool
    {
        $reference = $this->nullableMultipartObjectReference($schema, $raw);
        if ($reference === null) {
            return false;
        }
        $object = RawNode::nodeAt($raw, substr($reference, 1));
        if (($object[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
            || array_diff(array_keys($object), [OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::DESCRIPTION, OpenApi::TITLE, OpenApi::ADDITIONAL_PROPERTIES]) !== []
            || !is_array($object[OpenApi::PROPERTIES] ?? null)
            || array_diff(array_keys($object[OpenApi::PROPERTIES]), ['model', 'reasoning']) !== []
            || count($object[OpenApi::PROPERTIES]) !== 2
            || ($object[OpenApi::REQUIRED] ?? []) !== []
            || !in_array($object[OpenApi::ADDITIONAL_PROPERTIES] ?? true, [true, false], true)
        ) {
            return false;
        }
        $model = $object[OpenApi::PROPERTIES]['model'];
        $reasoning = $object[OpenApi::PROPERTIES]['reasoning'];
        if (!is_array($model) || ($model[OpenApi::TYPE] ?? null) !== 'string'
            || array_diff(array_keys($model), [OpenApi::TYPE, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::DESCRIPTION, OpenApi::TITLE]) !== []
            || !is_array($reasoning)
        ) {
            return false;
        }
        $reasoningRef = $this->nullableMultipartObjectReference($reasoning, $raw);
        if ($reasoningRef === null) {
            return false;
        }
        $nested = RawNode::nodeAt($raw, substr($reasoningRef, 1));
        $effort = $nested[OpenApi::PROPERTIES]['effort'] ?? null;
        if (($nested[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
            || array_diff(array_keys($nested), [OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::DESCRIPTION, OpenApi::TITLE, OpenApi::ADDITIONAL_PROPERTIES]) !== []
            || !is_array($nested[OpenApi::PROPERTIES] ?? null)
            || array_keys($nested[OpenApi::PROPERTIES]) !== ['effort']
            || ($nested[OpenApi::REQUIRED] ?? []) !== []
            || !in_array($nested[OpenApi::ADDITIONAL_PROPERTIES] ?? true, [true, false], true)
            || !is_array($effort) || array_keys($effort) !== [OpenApi::ONE_OF]
            || !is_array($effort[OpenApi::ONE_OF]) || count($effort[OpenApi::ONE_OF]) !== 1
            || !is_array($effort[OpenApi::ONE_OF][0])
        ) {
            return false;
        }
        $branch = $effort[OpenApi::ONE_OF][0];
        $enumRef = $branch[OpenApi::REF] ?? null;
        if (!is_string($enumRef) || !SchemaReference::isComponentSchema($enumRef)
            || array_diff(array_keys($branch), [OpenApi::REF, OpenApi::TITLE, OpenApi::DESCRIPTION]) !== []
        ) {
            return false;
        }
        $enum = RawNode::nodeAt($raw, substr($enumRef, 1));

        return ($enum[OpenApi::TYPE] ?? null) === 'string'
            && is_array($enum[OpenApi::ENUM] ?? null) && $enum[OpenApi::ENUM] !== []
            && array_filter($enum[OpenApi::ENUM], static fn (mixed $value): bool => !is_string($value)) === []
            && array_diff(array_keys($enum), [OpenApi::TYPE, OpenApi::ENUM, OpenApi::DESCRIPTION, OpenApi::TITLE]) === [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsNullableMultipartStringObjectUnion(array $schema, array $raw): bool
    {
        $annotations = [OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED, 'x-oaiTypeLabel', 'x-stainless-const'];
        if (array_diff(array_keys($schema), [OpenApi::ANY_OF, ...$annotations]) !== []
            || !is_array($schema[OpenApi::ANY_OF] ?? null) || !array_is_list($schema[OpenApi::ANY_OF]) || count($schema[OpenApi::ANY_OF]) !== 2
        ) {
            return false;
        }
        $branches = $schema[OpenApi::ANY_OF];
        if ($branches[0] === [OpenApi::TYPE => 'null']) {
            $branches = array_reverse($branches);
        }
        $inner = $branches[0];
        if ($branches[1] !== [OpenApi::TYPE => 'null'] || !is_array($inner)
            || array_diff(array_keys($inner), [OpenApi::ANY_OF, ...$annotations]) !== []
            || !is_array($inner[OpenApi::ANY_OF] ?? null) || !array_is_list($inner[OpenApi::ANY_OF]) || count($inner[OpenApi::ANY_OF]) !== 2
        ) {
            return false;
        }
        $string = null;
        $object = null;
        foreach ($inner[OpenApi::ANY_OF] as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            if (($branch[OpenApi::TYPE] ?? null) === 'string') {
                if ($string !== null || array_diff(array_keys($branch), [OpenApi::TYPE, OpenApi::ENUM, ...$annotations]) !== []
                    || !is_array($branch[OpenApi::ENUM] ?? null) || $branch[OpenApi::ENUM] === []
                    || array_filter($branch[OpenApi::ENUM], static fn (mixed $value): bool => !is_string($value)) !== []
                ) {
                    return false;
                }
                $string = $branch;
            } elseif (is_string($branch[OpenApi::REF] ?? null)
                && SchemaReference::isComponentSchema($branch[OpenApi::REF])
                && array_diff(array_keys($branch), [OpenApi::REF, OpenApi::TITLE, OpenApi::DESCRIPTION]) === []
            ) {
                if ($object !== null) {
                    return false;
                }
                $object = RawNode::nodeAt($raw, substr($branch[OpenApi::REF], 1));
            } else {
                return false;
            }
        }

        return ($object[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
            && $this->supportsMultipartJsonObject($object);
    }

    /** @param array<string, mixed> $schema */
    public function supportsMultipartJsonObject(array $schema): bool
    {
        if (($schema[OpenApi::ADDITIONAL_PROPERTIES] ?? null) !== false
            || !is_array($schema[OpenApi::PROPERTIES] ?? null)
            || isset($schema[OpenApi::ALL_OF]) || isset($schema[OpenApi::ANY_OF]) || isset($schema[OpenApi::ONE_OF])
            || ($schema[OpenApi::NULLABLE] ?? false) !== false
        ) {
            return false;
        }

        foreach ($schema[OpenApi::PROPERTIES] as $property) {
            if (!is_array($property)
                || ($property[OpenApi::NULLABLE] ?? false) !== false
                || ($property[OpenApi::READ_ONLY] ?? false) !== false || ($property[OpenApi::WRITE_ONLY] ?? false) !== false
                || (!in_array($property[OpenApi::TYPE] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                    && !$this->multipartSchemas->isRedundantMultipartScalarUnion($property))
                || isset($property[OpenApi::REF]) || isset($property[OpenApi::ALL_OF]) || isset($property[OpenApi::ONE_OF])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    private function nullableMultipartObjectReference(array $schema, array $raw): ?string
    {
        $branches = $schema[OpenApi::ANY_OF] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) !== 2
            || array_diff(array_keys($schema), [OpenApi::ANY_OF, OpenApi::TITLE, OpenApi::DESCRIPTION]) !== []
        ) {
            return null;
        }
        foreach ($branches as $index => $branch) {
            if (!is_array($branch) || !is_string($branch[OpenApi::REF] ?? null)
                || !SchemaReference::isComponentSchema($branch[OpenApi::REF])
                || array_diff(array_keys($branch), [OpenApi::REF, OpenApi::TITLE, OpenApi::DESCRIPTION]) !== []
                || $branches[1 - $index] !== [OpenApi::TYPE => 'null']
            ) {
                continue;
            }
            $target = RawNode::nodeAt($raw, substr($branch[OpenApi::REF], 1));
            if (($target[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT) {
                return $branch[OpenApi::REF];
            }
        }

        return null;
    }
}
