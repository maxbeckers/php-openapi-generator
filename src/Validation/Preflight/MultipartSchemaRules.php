<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class MultipartSchemaRules
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public function unwrapMultipartObjectReference(array $schema, array $raw): array
    {
        if (array_diff(array_keys($schema), ['allOf', 'title', 'description']) !== []
            || !is_array($schema['allOf'] ?? null)
            || count($schema['allOf']) !== 1
            || !is_array($schema['allOf'][0] ?? null)
            || array_keys($schema['allOf'][0]) !== ['$ref']
            || !is_string($schema['allOf'][0]['$ref'])
            || !SchemaReference::isComponentSchema($schema['allOf'][0]['$ref'])
        ) {
            return $schema;
        }

        $target = RawNode::nodeAt($raw, substr($schema['allOf'][0]['$ref'], 1));
        if (($target['type'] ?? null) !== 'object' || ($target['nullable'] ?? false) !== false
            || isset($target['$ref']) || isset($target['oneOf']) || isset($target['anyOf'])
            || array_key_exists('enum', $target) || array_key_exists('const', $target)
        ) {
            return $schema;
        }

        return $schema['allOf'][0];
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function multipartHasRepeatedBinaryChoice(array $schema, array $raw): bool
    {
        foreach ($this->multipartObjectProperties($schema, $raw) ?? [] as $property) {
            if (is_array($property)) {
                $resolved = RawNode::resolveLocalSchema($property, $raw);
                if (isset($resolved['anyOf']) && $this->supportsMultipartBinaryFileChoice($resolved, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function multipartHasBinaryObjectChoice(array $schema, array $raw): bool
    {
        foreach ($this->multipartObjectSchemas($schema, $raw) ?? [] as $objectSchema) {
            foreach ($objectSchema['properties'] as $property) {
                if (is_array($property)
                    && $this->supportsMultipartBinaryObjectChoice(RawNode::resolveLocalSchema($property, $raw), $raw)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return array<int|string, mixed>|null
     */
    public function multipartObjectProperties(array $schema, array $raw): ?array
    {
        $objectSchemas = $this->multipartObjectSchemas($schema, $raw);
        if ($objectSchemas === null) {
            return null;
        }
        if (count($objectSchemas) === 1) {
            return $objectSchemas[0]['properties'];
        }

        $properties = [];
        $wireTypes = [];
        foreach ($objectSchemas as $objectSchema) {
            foreach ($objectSchema['properties'] as $name => $property) {
                if (!is_string($name) || !is_array($property)) {
                    return null;
                }
                $wireType = $this->multipartPropertyWireType($property, $raw);
                if ($wireType === null || (isset($wireTypes[$name]) && $wireTypes[$name] !== $wireType)) {
                    return null;
                }
                $wireTypes[$name] = $wireType;
                $properties[$name] ??= $property;
            }
        }

        return $properties;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsMultipartObjectSelector(array $schema, array $raw, bool $allowOpen = false): bool
    {
        $objectSchemas = $this->multipartObjectSchemas($schema, $raw);
        if ($objectSchemas === null) {
            return false;
        }
        $resolvedSchema = RawNode::resolveLocalSchema($schema, $raw);
        $allowedSchemaKeys = [
            'type', 'properties', 'required', 'additionalProperties', 'nullable',
            'oneOf', 'discriminator', 'title', 'description', 'example', 'examples', 'deprecated',
            'x-oai-default-discriminator-value',
        ];
        if (array_diff(array_keys($resolvedSchema), $allowedSchemaKeys) !== []) {
            return false;
        }
        foreach ($objectSchemas as $objectSchema) {
            $additionalProperties = $objectSchema['additionalProperties'] ?? null;
            if (($additionalProperties !== false && !($allowOpen && ($additionalProperties === null || $additionalProperties === true)))
                || ($objectSchema['nullable'] ?? false) !== false
                || array_diff(array_keys($objectSchema), [
                    'type', 'properties', 'required', 'additionalProperties', 'nullable',
                    'title', 'description', 'example', 'examples', 'deprecated',
                ]) !== []
            ) {
                return false;
            }
        }

        return $this->multipartObjectProperties($schema, $raw) !== null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function isRedundantMultipartScalarUnion(array $schema): bool
    {
        $branches = $schema['anyOf'] ?? null;
        if (!is_array($branches) || count($branches) < 2
            || array_diff(array_keys($schema), ['anyOf', 'title', 'description', 'default', 'example', 'examples', 'deprecated']) !== []
        ) {
            return false;
        }

        $types = [];
        $hasUnconstrainedBranch = false;
        foreach ($branches as $branch) {
            if (!is_array($branch) || !in_array($branch['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)) {
                return false;
            }
            foreach (array_keys($branch) as $key) {
                if (!in_array($key, [
                    'type', 'enum', 'const', 'title', 'description', 'default', 'example', 'examples', 'deprecated',
                ], true) && !str_starts_with($key, 'x-')) {
                    return false;
                }
            }
            $types[] = $branch['type'];
            if (!array_key_exists('enum', $branch) && !array_key_exists('const', $branch)) {
                $hasUnconstrainedBranch = true;
            }
        }

        return $hasUnconstrainedBranch && count(array_unique($types)) === 1;
    }

    /** @param array<string, mixed> $schema */
    public function supportsMultipartBinaryFileChoice(array $schema, bool $allowAnyOf = false): bool
    {
        $keyword = isset($schema['oneOf']) ? 'oneOf' : ($allowAnyOf ? 'anyOf' : null);
        if ($keyword === null
            || array_diff(array_keys($schema), [$keyword, 'description', 'title']) !== []
            || !is_array($schema[$keyword] ?? null)
            || count($schema[$keyword]) !== 2
        ) {
            return false;
        }

        $hasSingleFile = false;
        $hasFileList = false;
        foreach ($schema[$keyword] as $branch) {
            if (!is_array($branch) || array_key_exists('$ref', $branch)
                || ($branch['nullable'] ?? false) !== false
            ) {
                return false;
            }
            if (($branch['type'] ?? null) === 'string'
                && ($branch['format'] ?? null) === 'binary'
                && array_diff(array_keys($branch), ['type', 'format', 'description', 'title']) === []
            ) {
                $hasSingleFile = true;
                continue;
            }

            $items = $branch['items'] ?? null;
            if (($branch['type'] ?? null) === 'array'
                && is_array($items)
                && ($items['type'] ?? null) === 'string'
                && ($items['format'] ?? null) === 'binary'
                && array_diff(array_keys($items), ['type', 'format', 'description', 'title']) === []
                && array_diff(array_keys($branch), ['type', 'items', 'maxItems', 'description', 'title']) === []
                && !array_key_exists('minItems', $branch)
                && ($branch['uniqueItems'] ?? false) === false
            ) {
                $hasFileList = true;
                continue;
            }

            return false;
        }

        return $hasSingleFile && $hasFileList;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    public function supportsMultipartBinaryObjectChoice(array $schema, array $raw): bool
    {
        if (array_diff(array_keys($schema), ['oneOf', 'description', 'title']) !== []
            || !is_array($schema['oneOf'] ?? null)
            || count($schema['oneOf']) !== 2
        ) {
            return false;
        }

        $hasBinary = false;
        $hasObject = false;
        foreach ($schema['oneOf'] as $branch) {
            if (!is_array($branch) || ($branch['nullable'] ?? false) !== false) {
                return false;
            }
            if (($branch['type'] ?? null) === 'string'
                && ($branch['format'] ?? null) === 'binary'
                && array_diff(array_keys($branch), ['type', 'format', 'description', 'title']) === []
            ) {
                $hasBinary = true;
                continue;
            }

            $reference = $branch['$ref'] ?? null;
            if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)
                || array_diff(array_keys($branch), ['$ref', 'description', 'title']) !== []
            ) {
                return false;
            }
            $object = RawNode::resolveLocalSchema($branch, $raw);
            $additionalProperties = $object['additionalProperties'] ?? null;
            if (($object['type'] ?? null) !== 'object'
                || !is_array($object['properties'] ?? null)
                || isset($object['allOf']) || isset($object['anyOf']) || isset($object['oneOf'])
                || ($object['nullable'] ?? false) !== false
                || ($additionalProperties !== null && $additionalProperties !== false && $additionalProperties !== true)
                || array_diff(array_keys($object), [
                    'type', 'properties', 'required', 'additionalProperties', 'nullable',
                    'title', 'description', 'example', 'examples', 'deprecated',
                ]) !== []
            ) {
                return false;
            }
            $hasObject = true;
        }

        return $hasBinary && $hasObject;
    }

    /**
     * @param array<string, mixed> $property
     * @param array<string, mixed> $raw
     */
    public function multipartOpenObjectHasSubclass(array $property, array $raw): bool
    {
        $ref = $property['$ref'] ?? null;
        if (!is_string($ref)) {
            return false;
        }
        $target = RawNode::nodeAt($raw, substr($ref, 1));
        if (!SchemaReference::isComponentSchema($ref) || isset($target['$ref'])) {
            return true;
        }
        foreach ($raw['components']['schemas'] ?? [] as $schema) {
            if (!is_array($schema)) {
                continue;
            }
            foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $branch) {
                $branchRef = is_array($branch) ? ($branch['$ref'] ?? null) : null;
                $visited = [];
                while (is_string($branchRef) && SchemaReference::isComponentSchema($branchRef)
                    && !isset($visited[$branchRef])
                ) {
                    if ($branchRef === $ref) {
                        return true;
                    }
                    $visited[$branchRef] = true;
                    $branchRef = RawNode::nodeAt($raw, substr($branchRef, 1))['$ref'] ?? null;
                }
            }
        }

        return false;
    }

    /**
     * The object schemas a multipart part may take: a plain object, or every branch of a mapped discriminated union.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return list<array<string, mixed>>|null
     */
    private function multipartObjectSchemas(array $schema, array $raw): ?array
    {
        $resolved = RawNode::resolveLocalSchema($schema, $raw);
        if (!isset($resolved['oneOf'])) {
            return $this->isPlainObjectSchema($resolved) ? [$resolved] : null;
        }
        if (!$this->isMappedDiscriminatedUnionReference($schema, $resolved)) {
            return null;
        }
        $branches = [];
        foreach ($resolved['oneOf'] as $branch) {
            $object = $this->discriminatedObjectBranch($branch, $resolved, $raw);
            if ($object === null) {
                return null;
            }
            $branches[] = $object;
        }

        return $branches;
    }

    /** @param array<string, mixed> $schema */
    private function isPlainObjectSchema(array $schema): bool
    {
        return ($schema['type'] ?? null) === 'object'
            && is_array($schema['properties'] ?? null)
            && !isset($schema['allOf']) && !isset($schema['anyOf']);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $union
     */
    private function isMappedDiscriminatedUnionReference(array $schema, array $union): bool
    {
        $reference = $schema['$ref'] ?? null;

        return is_string($reference) && SchemaReference::isComponentSchema($reference)
            && array_diff(array_keys($schema), ['$ref']) === []
            && is_array($union['oneOf']) && count($union['oneOf']) >= 2
            && is_array($union['discriminator'] ?? null)
            && is_string($union['discriminator']['propertyName'] ?? null)
            && is_array($union['discriminator']['mapping'] ?? null)
            && count($union['discriminator']['mapping']) === count($union['oneOf']);
    }

    /**
     * @param array<string, mixed> $union
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>|null
     */
    private function discriminatedObjectBranch(mixed $branch, array $union, array $raw): ?array
    {
        if (!is_array($branch) || !$this->isMappedBranchReference($branch, $union['discriminator']['mapping'])) {
            return null;
        }
        $discriminator = $union['discriminator']['propertyName'];
        $object = RawNode::resolveLocalSchema($branch, $raw);
        if (!$this->isClosedDiscriminatedObject($object, $discriminator)) {
            return null;
        }
        if (!in_array($discriminator, $object['required'], true)
            && !$this->defaultsToBranch($union, $branch['$ref'], $object['properties'][$discriminator])
        ) {
            return null;
        }

        return $object;
    }

    /**
     * @param array<string, mixed> $branch
     * @param array<mixed>         $mapping
     */
    private function isMappedBranchReference(array $branch, array $mapping): bool
    {
        return is_string($branch['$ref'] ?? null)
            && SchemaReference::isComponentSchema($branch['$ref'])
            && array_diff(array_keys($branch), ['$ref']) === []
            && in_array($branch['$ref'], $mapping, true);
    }

    /** @param array<string, mixed> $object */
    private function isClosedDiscriminatedObject(array $object, string $discriminator): bool
    {
        return ($object['type'] ?? null) === 'object'
            && ($object['additionalProperties'] ?? null) === false
            && is_array($object['properties'] ?? null)
            && is_array($object['required'] ?? null)
            && is_array($object['properties'][$discriminator] ?? null)
            && ($object['properties'][$discriminator]['type'] ?? null) === 'string'
            && !isset($object['allOf']) && !isset($object['oneOf']) && !isset($object['anyOf']);
    }

    /**
     * Whether an optional discriminator falls back to this branch through the default discriminator value.
     *
     * @param array<string, mixed> $union
     * @param array<string, mixed> $discriminatorProperty
     */
    private function defaultsToBranch(array $union, string $branchReference, array $discriminatorProperty): bool
    {
        $defaultValue = $union['x-oai-default-discriminator-value'] ?? null;

        return is_string($defaultValue)
            && ($union['discriminator']['mapping'][$defaultValue] ?? null) === $branchReference
            && ($discriminatorProperty['default'] ?? null) === $defaultValue;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     */
    private function multipartPropertyWireType(array $schema, array $raw): ?string
    {
        $resolved = RawNode::resolveLocalSchema($this->unwrapMultipartObjectReference($schema, $raw), $raw);
        if ($this->supportsMultipartBinaryFileChoice($resolved, true)) {
            return 'binary-choice';
        }
        if ($this->supportsMultipartBinaryObjectChoice($resolved, $raw)) {
            return 'binary-object-choice';
        }
        if ($this->isRedundantMultipartScalarUnion($resolved)) {
            return $this->multipartScalarUnionType($resolved);
        }

        $type = $resolved['type'] ?? null;
        if (in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
            return $type . (($resolved['format'] ?? null) === 'binary' ? ':binary' : '');
        }
        if ($type === 'array') {
            $item = RawNode::resolveLocalSchema($resolved['items'] ?? [], $raw);
            if (in_array($item['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)) {
                return 'array:' . $item['type'] . ':' . ($item['format'] ?? '');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function multipartScalarUnionType(array $schema): ?string
    {
        $types = array_values(array_unique(array_map(
            static fn (array $branch): mixed => $branch['type'] ?? null,
            $schema['anyOf'],
        )));

        return count($types) === 1 && is_string($types[0]) ? $types[0] : null;
    }
}
