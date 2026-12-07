<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;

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

        $reference = $schema['$ref'] ?? null;
        if (is_string($reference)) {
            $reference = $schema;
        } elseif (array_diff(array_keys($schema), ['allOf', 'title', 'description']) === []
            && is_array($schema['allOf'] ?? null) && count($schema['allOf']) === 1
            && is_array($schema['allOf'][0] ?? null)
            && array_keys($schema['allOf'][0]) === ['$ref']
        ) {
            $reference = $schema['allOf'][0];
        } else {
            return false;
        }

        $reference = $reference['$ref'] ?? null;
        if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)) {
            return false;
        }

        $target = RawNode::nodeAt($raw, substr($reference, 1));

        return ($target['type'] ?? null) === 'object'
            && ($target['nullable'] ?? false) !== true
            && !isset($target['allOf']) && !isset($target['oneOf']) && !isset($target['anyOf'])
            && !isset($target['enum']) && !isset($target['const'])
            && !$this->multipartSchemas->multipartOpenObjectHasSubclass(['$ref' => $reference], $raw);
    }

    /** @param array<string, mixed> $schema */
    public function supportsNullableMultipartJsonScalar(array $schema, mixed $encoding): bool
    {
        $types = $schema['type'] ?? null;
        $nullable30 = $this->supportsOpenApi30Nullable
            && is_string($types)
            && in_array($types, ['string', 'integer', 'number', 'boolean'], true)
            && ($schema['nullable'] ?? null) === true;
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

        $allowed = ['type', 'title', 'description', 'default', 'example', 'examples', 'deprecated'];
        if ($nullable30) {
            $allowed[] = 'nullable';
        }
        if (in_array('integer', $types, true) || in_array('number', $types, true)) {
            $allowed = [...$allowed, 'minimum', 'maximum'];
        } elseif (in_array('string', $types, true)) {
            $allowed = [...$allowed, 'minLength', 'maxLength'];
        }
        if (array_key_exists('enum', $schema)) {
            if (!in_array('string', $types, true)
                || !is_array($schema['enum'])
                || !in_array(null, $schema['enum'], true)
                || count($schema['enum']) < 2
                || array_filter($schema['enum'], static fn (mixed $value): bool => $value !== null && !is_string($value)) !== []
            ) {
                return false;
            }
            $allowed[] = 'enum';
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
        return array_key_exists('minimum', $schema) || array_key_exists('maximum', $schema)
            || array_key_exists('minLength', $schema) || array_key_exists('maxLength', $schema)
            || array_key_exists('enum', $schema);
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
        if (($object['type'] ?? null) !== 'object'
            || array_diff(array_keys($object), ['type', 'properties', 'required', 'description', 'title', 'additionalProperties']) !== []
            || !is_array($object['properties'] ?? null)
            || array_diff(array_keys($object['properties']), ['model', 'reasoning']) !== []
            || count($object['properties']) !== 2
            || ($object['required'] ?? []) !== []
            || !in_array($object['additionalProperties'] ?? true, [true, false], true)
        ) {
            return false;
        }
        $model = $object['properties']['model'];
        $reasoning = $object['properties']['reasoning'];
        if (!is_array($model) || ($model['type'] ?? null) !== 'string'
            || array_diff(array_keys($model), ['type', 'minLength', 'maxLength', 'description', 'title']) !== []
            || !is_array($reasoning)
        ) {
            return false;
        }
        $reasoningRef = $this->nullableMultipartObjectReference($reasoning, $raw);
        if ($reasoningRef === null) {
            return false;
        }
        $nested = RawNode::nodeAt($raw, substr($reasoningRef, 1));
        $effort = $nested['properties']['effort'] ?? null;
        if (($nested['type'] ?? null) !== 'object'
            || array_diff(array_keys($nested), ['type', 'properties', 'required', 'description', 'title', 'additionalProperties']) !== []
            || !is_array($nested['properties'] ?? null)
            || array_keys($nested['properties']) !== ['effort']
            || ($nested['required'] ?? []) !== []
            || !in_array($nested['additionalProperties'] ?? true, [true, false], true)
            || !is_array($effort) || array_keys($effort) !== ['oneOf']
            || !is_array($effort['oneOf']) || count($effort['oneOf']) !== 1
            || !is_array($effort['oneOf'][0])
        ) {
            return false;
        }
        $branch = $effort['oneOf'][0];
        $enumRef = $branch['$ref'] ?? null;
        if (!is_string($enumRef) || !SchemaReference::isComponentSchema($enumRef)
            || array_diff(array_keys($branch), ['$ref', 'title', 'description']) !== []
        ) {
            return false;
        }
        $enum = RawNode::nodeAt($raw, substr($enumRef, 1));

        return ($enum['type'] ?? null) === 'string'
            && is_array($enum['enum'] ?? null) && $enum['enum'] !== []
            && array_filter($enum['enum'], static fn (mixed $value): bool => !is_string($value)) === []
            && array_diff(array_keys($enum), ['type', 'enum', 'description', 'title']) === [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsNullableMultipartStringObjectUnion(array $schema, array $raw): bool
    {
        $annotations = ['title', 'description', 'default', 'example', 'examples', 'deprecated', 'x-oaiTypeLabel', 'x-stainless-const'];
        if (array_diff(array_keys($schema), ['anyOf', ...$annotations]) !== []
            || !is_array($schema['anyOf'] ?? null) || !array_is_list($schema['anyOf']) || count($schema['anyOf']) !== 2
        ) {
            return false;
        }
        $branches = $schema['anyOf'];
        if ($branches[0] === ['type' => 'null']) {
            $branches = array_reverse($branches);
        }
        $inner = $branches[0];
        if ($branches[1] !== ['type' => 'null'] || !is_array($inner)
            || array_diff(array_keys($inner), ['anyOf', ...$annotations]) !== []
            || !is_array($inner['anyOf'] ?? null) || !array_is_list($inner['anyOf']) || count($inner['anyOf']) !== 2
        ) {
            return false;
        }
        $string = null;
        $object = null;
        foreach ($inner['anyOf'] as $branch) {
            if (!is_array($branch)) {
                return false;
            }
            if (($branch['type'] ?? null) === 'string') {
                if ($string !== null || array_diff(array_keys($branch), ['type', 'enum', ...$annotations]) !== []
                    || !is_array($branch['enum'] ?? null) || $branch['enum'] === []
                    || array_filter($branch['enum'], static fn (mixed $value): bool => !is_string($value)) !== []
                ) {
                    return false;
                }
                $string = $branch;
            } elseif (is_string($branch['$ref'] ?? null)
                && SchemaReference::isComponentSchema($branch['$ref'])
                && array_diff(array_keys($branch), ['$ref', 'title', 'description']) === []
            ) {
                if ($object !== null) {
                    return false;
                }
                $object = RawNode::nodeAt($raw, substr($branch['$ref'], 1));
            } else {
                return false;
            }
        }

        return ($object['type'] ?? null) === 'object'
            && $this->supportsMultipartJsonObject($object);
    }

    /** @param array<string, mixed> $schema */
    public function supportsMultipartJsonObject(array $schema): bool
    {
        if (($schema['additionalProperties'] ?? null) !== false
            || !is_array($schema['properties'] ?? null)
            || isset($schema['allOf']) || isset($schema['anyOf']) || isset($schema['oneOf'])
            || ($schema['nullable'] ?? false) !== false
        ) {
            return false;
        }

        foreach ($schema['properties'] as $property) {
            if (!is_array($property)
                || ($property['nullable'] ?? false) !== false
                || ($property['readOnly'] ?? false) !== false || ($property['writeOnly'] ?? false) !== false
                || (!in_array($property['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                    && !$this->multipartSchemas->isRedundantMultipartScalarUnion($property))
                || isset($property['$ref']) || isset($property['allOf']) || isset($property['oneOf'])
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
        $branches = $schema['anyOf'] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) !== 2
            || array_diff(array_keys($schema), ['anyOf', 'title', 'description']) !== []
        ) {
            return null;
        }
        foreach ($branches as $index => $branch) {
            if (!is_array($branch) || !is_string($branch['$ref'] ?? null)
                || !SchemaReference::isComponentSchema($branch['$ref'])
                || array_diff(array_keys($branch), ['$ref', 'title', 'description']) !== []
                || $branches[1 - $index] !== ['type' => 'null']
            ) {
                continue;
            }
            $target = RawNode::nodeAt($raw, substr($branch['$ref'], 1));
            if (($target['type'] ?? null) === 'object') {
                return $branch['$ref'];
            }
        }

        return null;
    }
}
