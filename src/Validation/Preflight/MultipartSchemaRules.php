<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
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
        if (array_diff(array_keys($schema), [OpenApi::ALL_OF, OpenApi::TITLE, OpenApi::DESCRIPTION]) !== []
            || !is_array($schema[OpenApi::ALL_OF] ?? null)
            || count($schema[OpenApi::ALL_OF]) !== 1
            || !is_array($schema[OpenApi::ALL_OF][0] ?? null)
            || array_keys($schema[OpenApi::ALL_OF][0]) !== [OpenApi::REF]
            || !is_string($schema[OpenApi::ALL_OF][0][OpenApi::REF])
            || !SchemaReference::isComponentSchema($schema[OpenApi::ALL_OF][0][OpenApi::REF])
        ) {
            return $schema;
        }

        $target = RawNode::nodeAt($raw, substr($schema[OpenApi::ALL_OF][0][OpenApi::REF], 1));
        if (($target[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT || ($target[OpenApi::NULLABLE] ?? false) !== false
            || isset($target[OpenApi::REF]) || isset($target[OpenApi::ONE_OF]) || isset($target[OpenApi::ANY_OF])
            || array_key_exists(OpenApi::ENUM, $target) || array_key_exists(OpenApi::CONST, $target)
        ) {
            return $schema;
        }

        return $schema[OpenApi::ALL_OF][0];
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
                if (isset($resolved[OpenApi::ANY_OF]) && $this->supportsMultipartBinaryFileChoice($resolved, true)) {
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
            foreach ($objectSchema[OpenApi::PROPERTIES] as $property) {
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
            return $objectSchemas[0][OpenApi::PROPERTIES];
        }

        $properties = [];
        $wireTypes = [];
        foreach ($objectSchemas as $objectSchema) {
            foreach ($objectSchema[OpenApi::PROPERTIES] as $name => $property) {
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
            OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NULLABLE,
            OpenApi::ONE_OF, OpenApi::DISCRIMINATOR, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED,
            'x-oai-default-discriminator-value',
        ];
        if (array_diff(array_keys($resolvedSchema), $allowedSchemaKeys) !== []) {
            return false;
        }
        foreach ($objectSchemas as $objectSchema) {
            $additionalProperties = $objectSchema[OpenApi::ADDITIONAL_PROPERTIES] ?? null;
            if (($additionalProperties !== false && !($allowOpen && ($additionalProperties === null || $additionalProperties === true)))
                || ($objectSchema[OpenApi::NULLABLE] ?? false) !== false
                || array_diff(array_keys($objectSchema), [
                    OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NULLABLE,
                    OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED,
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
        $branches = $schema[OpenApi::ANY_OF] ?? null;
        if (!is_array($branches) || count($branches) < 2
            || array_diff(array_keys($schema), [OpenApi::ANY_OF, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED]) !== []
        ) {
            return false;
        }

        $types = [];
        $hasUnconstrainedBranch = false;
        foreach ($branches as $branch) {
            if (!is_array($branch) || !in_array($branch[OpenApi::TYPE] ?? null, ['string', 'integer', 'number', 'boolean'], true)) {
                return false;
            }
            foreach (array_keys($branch) as $key) {
                if (!in_array($key, [
                    OpenApi::TYPE, OpenApi::ENUM, OpenApi::CONST, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED,
                ], true) && !str_starts_with($key, 'x-')) {
                    return false;
                }
            }
            $types[] = $branch[OpenApi::TYPE];
            if (!array_key_exists(OpenApi::ENUM, $branch) && !array_key_exists(OpenApi::CONST, $branch)) {
                $hasUnconstrainedBranch = true;
            }
        }

        return $hasUnconstrainedBranch && count(array_unique($types)) === 1;
    }

    /** @param array<string, mixed> $schema */
    public function supportsMultipartBinaryFileChoice(array $schema, bool $allowAnyOf = false): bool
    {
        $keyword = isset($schema[OpenApi::ONE_OF]) ? OpenApi::ONE_OF : ($allowAnyOf ? OpenApi::ANY_OF : null);
        if ($keyword === null
            || array_diff(array_keys($schema), [$keyword, OpenApi::DESCRIPTION, OpenApi::TITLE]) !== []
            || !is_array($schema[$keyword] ?? null)
            || count($schema[$keyword]) !== 2
        ) {
            return false;
        }

        $hasSingleFile = false;
        $hasFileList = false;
        foreach ($schema[$keyword] as $branch) {
            if (!is_array($branch) || array_key_exists(OpenApi::REF, $branch)
                || ($branch[OpenApi::NULLABLE] ?? false) !== false
            ) {
                return false;
            }
            if (($branch[OpenApi::TYPE] ?? null) === 'string'
                && ($branch[OpenApi::FORMAT] ?? null) === 'binary'
                && array_diff(array_keys($branch), [OpenApi::TYPE, OpenApi::FORMAT, OpenApi::DESCRIPTION, OpenApi::TITLE]) === []
            ) {
                $hasSingleFile = true;
                continue;
            }

            $items = $branch[OpenApi::ITEMS] ?? null;
            if (($branch[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY
                && is_array($items)
                && ($items[OpenApi::TYPE] ?? null) === 'string'
                && ($items[OpenApi::FORMAT] ?? null) === 'binary'
                && array_diff(array_keys($items), [OpenApi::TYPE, OpenApi::FORMAT, OpenApi::DESCRIPTION, OpenApi::TITLE]) === []
                && array_diff(array_keys($branch), [OpenApi::TYPE, OpenApi::ITEMS, OpenApi::MAX_ITEMS, OpenApi::DESCRIPTION, OpenApi::TITLE]) === []
                && !array_key_exists(OpenApi::MIN_ITEMS, $branch)
                && ($branch[OpenApi::UNIQUE_ITEMS] ?? false) === false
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
        if (array_diff(array_keys($schema), [OpenApi::ONE_OF, OpenApi::DESCRIPTION, OpenApi::TITLE]) !== []
            || !is_array($schema[OpenApi::ONE_OF] ?? null)
            || count($schema[OpenApi::ONE_OF]) !== 2
        ) {
            return false;
        }

        $hasBinary = false;
        $hasObject = false;
        foreach ($schema[OpenApi::ONE_OF] as $branch) {
            if (!is_array($branch) || ($branch[OpenApi::NULLABLE] ?? false) !== false) {
                return false;
            }
            if (($branch[OpenApi::TYPE] ?? null) === 'string'
                && ($branch[OpenApi::FORMAT] ?? null) === 'binary'
                && array_diff(array_keys($branch), [OpenApi::TYPE, OpenApi::FORMAT, OpenApi::DESCRIPTION, OpenApi::TITLE]) === []
            ) {
                $hasBinary = true;
                continue;
            }

            $reference = $branch[OpenApi::REF] ?? null;
            if (!is_string($reference) || !SchemaReference::isComponentSchema($reference)
                || array_diff(array_keys($branch), [OpenApi::REF, OpenApi::DESCRIPTION, OpenApi::TITLE]) !== []
            ) {
                return false;
            }
            $object = RawNode::resolveLocalSchema($branch, $raw);
            $additionalProperties = $object[OpenApi::ADDITIONAL_PROPERTIES] ?? null;
            if (($object[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
                || !is_array($object[OpenApi::PROPERTIES] ?? null)
                || isset($object[OpenApi::ALL_OF]) || isset($object[OpenApi::ANY_OF]) || isset($object[OpenApi::ONE_OF])
                || ($object[OpenApi::NULLABLE] ?? false) !== false
                || ($additionalProperties !== null && $additionalProperties !== false && $additionalProperties !== true)
                || array_diff(array_keys($object), [
                    OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::NULLABLE,
                    OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED,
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
        $ref = $property[OpenApi::REF] ?? null;
        if (!is_string($ref)) {
            return false;
        }
        $target = RawNode::nodeAt($raw, substr($ref, 1));
        if (!SchemaReference::isComponentSchema($ref) || isset($target[OpenApi::REF])) {
            return true;
        }
        foreach ($raw[OpenApi::COMPONENTS][OpenApi::SCHEMAS] ?? [] as $schema) {
            if (!is_array($schema)) {
                continue;
            }
            foreach (is_array($schema[OpenApi::ALL_OF] ?? null) ? $schema[OpenApi::ALL_OF] : [] as $branch) {
                $branchRef = is_array($branch) ? ($branch[OpenApi::REF] ?? null) : null;
                $visited = [];
                while (is_string($branchRef) && SchemaReference::isComponentSchema($branchRef)
                    && !isset($visited[$branchRef])
                ) {
                    if ($branchRef === $ref) {
                        return true;
                    }
                    $visited[$branchRef] = true;
                    $branchRef = RawNode::nodeAt($raw, substr($branchRef, 1))[OpenApi::REF] ?? null;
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
        if (!isset($resolved[OpenApi::ONE_OF])) {
            return $this->isPlainObjectSchema($resolved) ? [$resolved] : null;
        }
        if (!$this->isMappedDiscriminatedUnionReference($schema, $resolved)) {
            return null;
        }
        $branches = [];
        foreach ($resolved[OpenApi::ONE_OF] as $branch) {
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
        return ($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
            && is_array($schema[OpenApi::PROPERTIES] ?? null)
            && !isset($schema[OpenApi::ALL_OF]) && !isset($schema[OpenApi::ANY_OF]);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $union
     */
    private function isMappedDiscriminatedUnionReference(array $schema, array $union): bool
    {
        $reference = $schema[OpenApi::REF] ?? null;

        return is_string($reference) && SchemaReference::isComponentSchema($reference)
            && array_diff(array_keys($schema), [OpenApi::REF]) === []
            && is_array($union[OpenApi::ONE_OF]) && count($union[OpenApi::ONE_OF]) >= 2
            && is_array($union[OpenApi::DISCRIMINATOR] ?? null)
            && is_string($union[OpenApi::DISCRIMINATOR]['propertyName'] ?? null)
            && is_array($union[OpenApi::DISCRIMINATOR]['mapping'] ?? null)
            && count($union[OpenApi::DISCRIMINATOR]['mapping']) === count($union[OpenApi::ONE_OF]);
    }

    /**
     * @param array<string, mixed> $union
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>|null
     */
    private function discriminatedObjectBranch(mixed $branch, array $union, array $raw): ?array
    {
        if (!is_array($branch) || !$this->isMappedBranchReference($branch, $union[OpenApi::DISCRIMINATOR]['mapping'])) {
            return null;
        }
        $discriminator = $union[OpenApi::DISCRIMINATOR]['propertyName'];
        $object = RawNode::resolveLocalSchema($branch, $raw);
        if (!$this->isClosedDiscriminatedObject($object, $discriminator)) {
            return null;
        }
        if (!in_array($discriminator, $object[OpenApi::REQUIRED], true)
            && !$this->defaultsToBranch($union, $branch[OpenApi::REF], $object[OpenApi::PROPERTIES][$discriminator])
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
        return is_string($branch[OpenApi::REF] ?? null)
            && SchemaReference::isComponentSchema($branch[OpenApi::REF])
            && array_diff(array_keys($branch), [OpenApi::REF]) === []
            && in_array($branch[OpenApi::REF], $mapping, true);
    }

    /** @param array<string, mixed> $object */
    private function isClosedDiscriminatedObject(array $object, string $discriminator): bool
    {
        return ($object[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT
            && ($object[OpenApi::ADDITIONAL_PROPERTIES] ?? null) === false
            && is_array($object[OpenApi::PROPERTIES] ?? null)
            && is_array($object[OpenApi::REQUIRED] ?? null)
            && is_array($object[OpenApi::PROPERTIES][$discriminator] ?? null)
            && ($object[OpenApi::PROPERTIES][$discriminator][OpenApi::TYPE] ?? null) === 'string'
            && !isset($object[OpenApi::ALL_OF]) && !isset($object[OpenApi::ONE_OF]) && !isset($object[OpenApi::ANY_OF]);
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
            && ($union[OpenApi::DISCRIMINATOR]['mapping'][$defaultValue] ?? null) === $branchReference
            && ($discriminatorProperty[OpenApi::DEFAULT] ?? null) === $defaultValue;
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

        $type = $resolved[OpenApi::TYPE] ?? null;
        if (in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
            return $type . (($resolved[OpenApi::FORMAT] ?? null) === 'binary' ? ':binary' : '');
        }
        if ($type === 'array') {
            $item = RawNode::resolveLocalSchema($resolved[OpenApi::ITEMS] ?? [], $raw);
            if (in_array($item[OpenApi::TYPE] ?? null, ['string', 'integer', 'number', 'boolean'], true)) {
                return 'array:' . $item[OpenApi::TYPE] . ':' . ($item[OpenApi::FORMAT] ?? '');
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
            static fn (array $branch): mixed => $branch[OpenApi::TYPE] ?? null,
            $schema[OpenApi::ANY_OF],
        )));

        return count($types) === 1 && is_string($types[0]) ? $types[0] : null;
    }
}
