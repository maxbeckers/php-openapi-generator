<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\MediaType;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

readonly class RequestBodyResolver
{
    public function __construct(
        private GeneratorConfig $config,
        private SchemaResolver $resolver,
        private ResponseRepresentationRules $responseRepresentation,
        private PhpTypeMapper $typeMapper,
    ) {
    }

    /**
     * @return array{string|null, bool, string|null, list<string>, string, array<string, array{binary: bool, contentType: string|null, array?: bool, scalarArray?: bool, repeatedScalarArray?: bool, binaryChoice?: bool, repeatedBinaryChoice?: bool, maxItems?: int, binaryObjectChoice?: bool, json?: bool, jsonScalar?: bool, jsonStringObject?: bool, bracketedObject?: bool, deepObject?: bool}>, array<string, array{type: string, array: bool, required?: bool, deepObject?: bool}>, list<string>, bool, bool, bool, bool}
     */
    public function resolve(Operation $operation, Components $components): array
    {
        if ($operation->requestBody === null) {
            return [null, false, null, [], 'json', [], [], [], false, false, true, true];
        }

        $contentTypes = array_map('strval', array_keys($operation->requestBody->content));
        $contentType = (string) array_key_first($operation->requestBody->content);
        $contentType = $this->equivalentJsonContentType($operation->requestBody->content) ?? $contentType;
        $mediaType = $operation->requestBody->content[$contentType] ?? null;
        if ($mediaType === null) {
            return ['array', $operation->requestBody->required, $contentType !== '' ? $contentType : null, $contentTypes, 'json', [], [], [], false, false, true, true];
        }

        $normalizedContentType = strtolower(trim(explode(';', $contentType, 2)[0]));
        $encoding = match (true) {
            $normalizedContentType === 'application/json' || str_ends_with($normalizedContentType, '+json') => 'json',
            $normalizedContentType === 'multipart/form-data' => 'multipart',
            $normalizedContentType === 'application/x-www-form-urlencoded' => 'form',
            default => 'raw',
        };

        if ($mediaType->schema === null) {
            $type = match ($encoding) {
                'raw' => 'string',
                'json' => 'mixed',
                default => 'array',
            };

            return [$type, $operation->requestBody->required, $contentType, $contentTypes, $encoding, [], [], [], false, false, true, true];
        }

        if (count($contentTypes) === 2) {
            $normalized = array_map(fn (string $value): string => $this->responseRepresentation->normalize($value), $contentTypes);
            $jsonIndex = array_search('application/json', $normalized, true);
            $multipartIndex = array_search('multipart/form-data', $normalized, true);
            $multipartMediaType = $multipartIndex !== false
                ? $operation->requestBody->content[$contentTypes[$multipartIndex]]
                : null;
            if ($jsonIndex !== false && $multipartMediaType?->schema !== null) {
                $jsonSchema = $operation->requestBody->content[$contentTypes[$jsonIndex]]->schema;
                $mediaType = $multipartMediaType;
                $encoding = $jsonSchema?->ref !== $multipartMediaType->schema->ref ? 'json-multipart-distinct' : 'json-multipart';
            } elseif (($sdpIndex = array_search('application/sdp', $normalized, true)) !== false
                && $multipartIndex !== false
                && $operation->requestBody->content[$contentTypes[$multipartIndex]]->schema !== null
            ) {
                $encoding = 'raw-multipart';
                $mediaType = $operation->requestBody->content[$contentTypes[$multipartIndex]];
            }
        }

        $mediaSchema = $mediaType->schema;
        if ($mediaSchema === null) {
            $type = match ($encoding) {
                'raw' => 'string',
                'json' => 'mixed',
                default => 'array',
            };

            return [$type, $operation->requestBody->required, $contentType, $contentTypes, $encoding, [], [], [], false, false, true, true];
        }
        if ($encoding === 'raw' && $normalizedContentType === 'application/octet-stream'
            && ($mediaSchema->type === OpenApi::TYPE_OBJECT || $mediaSchema->properties !== [])
        ) {
            $encoding = 'json';
        }

        $multipartAllowsAdditionalProperties = false;
        $jsonAllowsAdditionalProperties = false;
        $multipartTypeCheckRequired = true;
        $jsonTypeCheckRequired = true;
        if ($encoding === 'json-multipart-distinct' && isset($jsonSchema)) {
            $multipartAllowsAdditionalProperties = $this->schemaAllowsAdditionalProperties($mediaSchema, $components);
            $jsonAllowsAdditionalProperties = $this->schemaAllowsAdditionalProperties($jsonSchema, $components);
            $multipartTypeCheckRequired = !$this->isSchemaAssignableTo($jsonSchema, $mediaSchema, $components);
            $jsonTypeCheckRequired = !$this->isSchemaAssignableTo($mediaSchema, $jsonSchema, $components);
        }

        $type = $this->typeMapper->schemaToPhpType($mediaSchema, $components);
        if ($encoding === 'raw-multipart') {
            $type .= '|string';
        } elseif ($encoding === 'json-multipart-distinct' && isset($jsonSchema)) {
            $type .= '|' . $this->typeMapper->schemaToPhpType($jsonSchema, $components);
        }
        $multipartFields = [];
        $formFields = [];
        $jsonFields = [];
        $multipartSchemas = [];
        $multipartUnion = false;
        $multipartProperties = [];
        if ($encoding === 'json-multipart-distinct' && isset($jsonSchema) && $jsonSchema->ref !== null) {
            $jsonTarget = $components->schemas[SchemaReference::lastSegment($jsonSchema->ref)] ?? null;
            $jsonFields = $jsonTarget !== null ? array_keys($jsonTarget->properties) : [];
        }
        if (in_array($encoding, ['form', 'multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
            $multipartSchemas = $this->multipartObjectSchemas($mediaSchema, $components);
            $multipartUnion = count($multipartSchemas) > 1;
            foreach ($multipartSchemas as $multipartSchema) {
                foreach ($multipartSchema->properties as $name => $property) {
                    $multipartProperties[$name] ??= $property;
                }
            }
        }
        if (in_array($encoding, ['multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
            foreach ($multipartProperties as $name => $property) {
                $allowAnyOfBinaryChoice = $this->config->generationTarget === GenerationTarget::Client
                    || ($this->config->frameworkTarget === FrameworkTarget::Psr15
                            || (in_array($this->config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true)
                                && $this->config->symfonyRawMultipart));
                $isBinaryChoice = $this->isBinaryFileChoice($property, $allowAnyOfBinaryChoice);
                $supportsMultipartObjectChoice = $this->config->generationTarget === GenerationTarget::Client
                    || in_array($this->config->frameworkTarget, [
                            FrameworkTarget::Symfony,
                            FrameworkTarget::Laravel,
                            FrameworkTarget::Psr15,
                        ], true);
                $isBinaryObjectChoice = $supportsMultipartObjectChoice
                    && $this->isBinaryObjectChoice($property, $components);
                $isBinaryArray = $property->type === OpenApi::TYPE_ARRAY && $property->items !== null
                    && $this->isBinaryRequestSchema($property->items, $components);
                $isBinary = $isBinaryChoice || $isBinaryObjectChoice || $isBinaryArray || $this->isBinaryRequestSchema($property, $components);
                $jsonStringObject = $this->config->assumeJsonMultipartNullableUnions
                    && ($mediaType->encoding[$name] ?? []) === []
                    && $this->isNullableMultipartStringObjectUnion($property, $components);
                $resolvedProperty = $property->ref !== null
                    ? ($components->schemas[SchemaReference::lastSegment($property->ref)] ?? $property)
                    : $property;
                $nullableEnumReference = null;
                if (count($property->anyOf) === 2) {
                    foreach ($property->anyOf as $branch) {
                        if ($branch->ref !== null) {
                            $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
                            if ($target?->type === 'string' && $target->enum !== null) {
                                $nullableEnumReference = $target;
                            }
                        }
                    }
                    if ($nullableEnumReference !== null
                        && count(array_filter($property->anyOf, static fn (Schema $branch): bool => $branch->type === 'null')) === 1
                    ) {
                        $resolvedProperty = clone $nullableEnumReference;
                        $resolvedProperty->nullable = true;
                    }
                }
                $fieldContentType = $mediaType->encoding[$name]['contentType'] ?? null;
                if ($this->config->assumeJsonMultipartNullableScalars
                    && ($mediaType->encoding[$name] ?? []) === []
                    && $resolvedProperty->nullable
                    && in_array($resolvedProperty->type, ['string', 'integer', 'number', 'boolean'], true)
                ) {
                    $fieldContentType = 'application/json';
                }
                $multipartFields[$name] = [
                    'binary' => $isBinary,
                    'contentType' => is_string($fieldContentType)
                        ? $fieldContentType
                        : null,
                    'deepObject' => ($mediaType->encoding[$name][OpenApi::STYLE] ?? null) === 'deepObject',
                ];
                if ($this->config->assumeBracketedMultipartObjects
                    && ($mediaType->encoding[$name] ?? []) === []
                    && $this->isBracketedMultipartObject($property, $components)
                ) {
                    $multipartFields[$name]['bracketedObject'] = true;
                }
                if ($jsonStringObject) {
                    $multipartFields[$name]['jsonStringObject'] = true;
                    $multipartFields[$name]['contentType'] = 'application/json';
                }
                if (is_string($fieldContentType) && strtolower(trim($fieldContentType)) === 'application/json'
                    && $resolvedProperty->nullable
                    && in_array($resolvedProperty->type, ['string', 'integer', 'number', 'boolean'], true)
                ) {
                    $multipartFields[$name]['jsonScalar'] = true;
                }
                if ($isBinaryArray) {
                    $multipartFields[$name]['array'] = true;
                }
                if (!$isBinaryArray && $property->type === OpenApi::TYPE_ARRAY
                    && ($property->extensions['x-php-multipart-array'] ?? null) === 'bracketed'
                ) {
                    $multipartFields[$name]['scalarArray'] = true;
                }
                if (!$isBinaryArray && $property->type === OpenApi::TYPE_ARRAY
                    && !isset($property->extensions['x-php-multipart-array'])
                    && $this->config->symfonyRawMultipart
                    && $this->config->propertyPresenceMode === PropertyPresenceMode::Sentinel
                    && (($this->config->generationTarget === GenerationTarget::Server
                            && in_array($this->config->frameworkTarget, [FrameworkTarget::Symfony, FrameworkTarget::Laravel], true))
                        || $this->config->generationTarget === GenerationTarget::Client)
                ) {
                    $multipartFields[$name]['repeatedScalarArray'] = true;
                }
                if ($isBinaryChoice) {
                    $multipartFields[$name]['binaryChoice'] = true;
                    if ($property->anyOf !== []) {
                        $multipartFields[$name]['repeatedBinaryChoice'] = true;
                        foreach ($property->anyOf as $branch) {
                            if ($branch->type === OpenApi::TYPE_ARRAY && $branch->maxItems !== null) {
                                $multipartFields[$name][OpenApi::MAX_ITEMS] = $branch->maxItems;
                            }
                        }
                    }
                }
                if ($isBinaryObjectChoice) {
                    $multipartFields[$name]['binaryObjectChoice'] = true;
                }
                if ($resolvedProperty->type === OpenApi::TYPE_OBJECT) {
                    $multipartFields[$name]['json'] = true;
                }
            }
        }
        if (in_array($encoding, ['form', 'multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
            foreach ($multipartProperties as $name => $property) {
                $isArray = $property->type === OpenApi::TYPE_ARRAY;
                $valueSchema = $isArray ? $property->items : $property;
                $valueType = $valueSchema->type ?? 'string';
                if ($valueSchema?->ref !== null) {
                    $refName = SchemaReference::lastSegment($valueSchema->ref);
                    $referencedSchema = $components->schemas[$refName] ?? null;
                    if ($referencedSchema?->enum !== null) {
                        $enumValues = array_values(array_filter($referencedSchema->enum, static fn (mixed $value): bool => $value !== null));
                        $valueType = $enumValues !== [] && is_int($enumValues[0]) ? 'int' : 'string';
                    } else {
                        $valueType = $referencedSchema->type ?? 'string';
                    }
                } elseif ($valueSchema?->enum !== null) {
                    $enumValues = array_values(array_filter($valueSchema->enum, static fn (mixed $value): bool => $value !== null));
                    $valueType = $enumValues !== [] && is_int($enumValues[0]) ? 'int' : $valueType;
                }
                $formFields[$name] = [
                    OpenApi::TYPE => match ($valueType) {
                        'int', 'integer' => 'int',
                        'number' => 'float',
                        'boolean' => 'bool',
                        default => 'string',
                    },
                    'array' => $isArray,
                    'deepObject' => ($mediaType->encoding[$name][OpenApi::STYLE] ?? null) === 'deepObject',
                ];
                if (in_array($encoding, ['multipart', 'json-multipart', 'json-multipart-distinct', 'raw-multipart'], true)) {
                    $referencedProperty = $property->ref !== null
                        ? ($components->schemas[SchemaReference::lastSegment($property->ref)] ?? null)
                        : null;
                    $isRequired = !$multipartUnion && in_array($name, $multipartSchemas[0]->required, true);
                    $formFields[$name][OpenApi::REQUIRED] = $isRequired
                        && !$property->readOnly && ($referencedProperty === null || !$referencedProperty->readOnly);
                    if (($multipartFields[$name]['binaryChoice'] ?? false) === true) {
                        $formFields[$name][OpenApi::TYPE] = 'binary-choice';
                    } elseif (($multipartFields[$name]['bracketedObject'] ?? false) === true) {
                        $formFields[$name][OpenApi::TYPE] = 'bracketed-object';
                    } elseif (($multipartFields[$name]['binaryObjectChoice'] ?? false) === true) {
                        $formFields[$name][OpenApi::TYPE] = 'binary-object-choice';
                    } elseif ($valueType === OpenApi::TYPE_OBJECT) {
                        $formFields[$name][OpenApi::TYPE] = 'json-object';
                    } elseif (($multipartFields[$name]['jsonStringObject'] ?? false) === true) {
                        $formFields[$name][OpenApi::TYPE] = 'json-string-object';
                    } elseif (($multipartFields[$name]['jsonScalar'] ?? false) === true) {
                        $formFields[$name][OpenApi::TYPE] = 'json-' . $formFields[$name][OpenApi::TYPE];
                    } elseif ($isArray && $valueSchema !== null && $this->isBinaryRequestSchema($valueSchema, $components)) {
                        $formFields[$name][OpenApi::TYPE] = 'binary-array';
                    }
                }
            }
        }

        return [
            $type,
            $operation->requestBody->required,
            $contentType,
            $contentTypes,
            $encoding,
            $multipartFields,
            $formFields,
            $jsonFields,
            $multipartAllowsAdditionalProperties,
            $jsonAllowsAdditionalProperties,
            $multipartTypeCheckRequired,
            $jsonTypeCheckRequired,
        ];
    }

    private function isSchemaAssignableTo(Schema $candidate, Schema $target, Components $components): bool
    {
        $candidateName = $this->componentSchemaName($candidate);
        $targetName = $this->componentSchemaName($target);
        if ($candidateName === null || $targetName === null) {
            return false;
        }

        return $this->isGeneratedSchemaAssignableTo($candidateName, $targetName, $components);
    }

    /**
     * @param array<string, true> $visited
     */
    private function isGeneratedSchemaAssignableTo(
        string $candidateName,
        string $targetName,
        Components $components,
        array $visited = [],
    ): bool {
        if ($candidateName === $targetName) {
            return true;
        }
        if (isset($visited[$candidateName])) {
            return false;
        }
        $visited[$candidateName] = true;
        $candidate = $components->schemas[$candidateName] ?? null;
        if ($candidate === null) {
            return false;
        }

        $parents = array_values(array_filter(
            $candidate->allOf,
            static fn (Schema $member): bool => $member->ref !== null,
        ));
        if (count($parents) === 1 && $parents[0]->ref !== null) {
            $parentName = SchemaReference::lastSegment($parents[0]->ref);
            if ($parentName === $targetName
                || $this->isGeneratedSchemaAssignableTo($parentName, $targetName, $components, $visited)
            ) {
                return true;
            }
        }

        $target = $components->schemas[$targetName] ?? null;
        if ($target?->discriminator === null || $this->isDiscriminatorWrapperRoot($targetName, $target, $components)) {
            return false;
        }

        return in_array($candidateName, $this->discriminatorChildSchemaNames($target), true);
    }

    private function componentSchemaName(Schema $schema): ?string
    {
        if ($schema->ref === null || !SchemaReference::isComponentSchema($schema->ref)) {
            return null;
        }

        return SchemaReference::lastSegment($schema->ref);
    }

    /**
     * @return list<string>
     */
    private function discriminatorChildSchemaNames(Schema $schema): array
    {
        $names = [];
        $mapping = $schema->discriminator === null ? [] : $schema->discriminator->mapping;
        foreach ($mapping as $target) {
            if (SchemaReference::isComponentSchema($target)) {
                $names[] = SchemaReference::lastSegment($target);
            }
        }
        if ($names === []) {
            foreach ([...$schema->oneOf, ...$schema->anyOf] as $member) {
                $name = $member->ref === null ? null : $this->componentSchemaName($member);
                if ($name !== null) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function isDiscriminatorWrapperRoot(string $rootName, Schema $root, Components $components): bool
    {
        $children = $this->discriminatorChildSchemaNames($root);
        if ($root->discriminator === null || $root->properties !== [] || $root->allOf !== [] || $children === []) {
            return false;
        }

        foreach ($components->schemas as $schema) {
            foreach ([...$schema->allOf, ...$schema->oneOf, ...$schema->anyOf] as $member) {
                if ($member->ref !== null && SchemaReference::lastSegment($member->ref) === $rootName) {
                    return false;
                }
            }
        }

        foreach ($root->oneOf !== [] ? $root->oneOf : $root->anyOf as $member) {
            $memberName = $this->componentSchemaName($member);
            if ($memberName === null || $this->resolver->getKind($memberName) !== SchemaKind::Object) {
                return false;
            }
        }

        foreach ($children as $childName) {
            $child = $components->schemas[$childName] ?? null;
            if ($child === null) {
                continue;
            }
            $parents = array_filter(
                $child->allOf,
                static fn (Schema $member): bool => $member->ref !== null,
            );
            if (count($parents) === 1) {
                return true;
            }
            foreach ($components->schemas as $otherRootName => $otherRoot) {
                if ($otherRootName !== $rootName
                    && in_array($childName, $this->discriminatorChildSchemaNames($otherRoot), true)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, MediaType> $content
     */
    private function equivalentJsonContentType(array $content): ?string
    {
        if (count($content) !== 2) {
            return null;
        }

        $jsonType = null;
        $jsonMedia = null;
        $rawMedia = null;
        foreach ($content as $type => $media) {
            $normalized = strtolower(trim(explode(';', (string) $type, 2)[0]));
            if ($normalized === 'application/json') {
                $jsonType = (string) $type;
                $jsonMedia = $media;
            } elseif (in_array($normalized, ['text/plain', 'application/octet-stream'], true)) {
                $rawMedia = $media;
            }
        }
        if ($jsonType === null || $jsonMedia?->schema === null || $rawMedia?->schema === null
            || $jsonMedia->schema != $rawMedia->schema
            || $jsonMedia->encoding !== [] || $rawMedia->encoding !== []
        ) {
            return null;
        }

        return $jsonType;
    }

    private function schemaAllowsAdditionalProperties(Schema $schema, Components $components): bool
    {
        $visited = [];
        while ($schema->ref !== null) {
            if (isset($visited[$schema->ref])) {
                return false;
            }
            $visited[$schema->ref] = true;
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;
            if ($target === null) {
                return false;
            }
            $schema = $target;
        }

        return $schema->type === OpenApi::TYPE_OBJECT
            && ($schema->additionalProperties === null || $schema->additionalProperties === true);
    }

    /**
     * @return list<Schema>
     */
    private function multipartObjectSchemas(Schema $schema, Components $components): array
    {
        while ($schema->ref !== null) {
            $target = $components->schemas[SchemaReference::lastSegment($schema->ref)] ?? null;
            if ($target === null) {
                return [];
            }
            $schema = $target;
        }

        if ($schema->oneOf === []) {
            return [$schema];
        }

        $schemas = [];
        foreach ($schema->oneOf as $branch) {
            if ($branch->ref === null) {
                return [];
            }
            $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
            if ($target === null) {
                return [];
            }
            $schemas[] = $target;
        }

        return $schemas;
    }

    /** @param array<string, true> $seen */
    private function isBinaryRequestSchema(Schema $schema, Components $components, array $seen = []): bool
    {
        if ($schema->type === 'string' && $schema->format === 'binary') {
            return true;
        }
        if ($schema->ref === null) {
            return false;
        }

        $refName = SchemaReference::lastSegment($schema->ref);
        if (isset($seen[$refName]) || !isset($components->schemas[$refName])) {
            return false;
        }
        $seen[$refName] = true;

        return $this->isBinaryRequestSchema($components->schemas[$refName], $components, $seen);
    }

    private function isBracketedMultipartObject(Schema $schema, Components $components): bool
    {
        $object = $this->nullableMultipartObject($schema, $components);
        if ($object === null || count($object->properties) !== 2
            || ($object->properties['model']->type ?? null) !== 'string'
            || !isset($object->properties['reasoning'])
        ) {
            return false;
        }
        $reasoning = $this->nullableMultipartObject($object->properties['reasoning'], $components);
        if ($reasoning === null || count($reasoning->properties) !== 1 || !isset($reasoning->properties['effort'])) {
            return false;
        }
        $branches = $reasoning->properties['effort']->oneOf;
        if (count($branches) !== 1 || $branches[0]->ref === null) {
            return false;
        }
        $enum = $components->schemas[SchemaReference::lastSegment($branches[0]->ref)] ?? null;

        return $enum?->type === 'string' && $enum->enum !== null;
    }

    private function nullableMultipartObject(Schema $schema, Components $components): ?Schema
    {
        if (count($schema->anyOf) !== 2) {
            return null;
        }
        $object = null;
        $null = 0;
        foreach ($schema->anyOf as $branch) {
            if ($branch->type === 'null') {
                ++$null;
            } elseif ($branch->ref !== null) {
                $object = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
            }
        }

        return $null === 1 && $object?->type === OpenApi::TYPE_OBJECT ? $object : null;
    }

    private function isNullableMultipartStringObjectUnion(Schema $schema, Components $components): bool
    {
        if (count($schema->anyOf) !== 2) {
            return false;
        }
        $null = 0;
        $union = null;
        foreach ($schema->anyOf as $branch) {
            if ($branch->type === 'null') {
                ++$null;
            } elseif (count($branch->anyOf) === 2) {
                $union = $branch;
            }
        }
        if ($null !== 1 || $union === null) {
            return false;
        }
        $hasString = false;
        $hasObject = false;
        foreach ($union->anyOf as $branch) {
            if ($branch->type === 'string' && $branch->enum !== null) {
                $hasString = true;
            } elseif ($branch->ref !== null) {
                $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
                $hasObject = $target?->type === OpenApi::TYPE_OBJECT;
            }
        }

        return $hasString && $hasObject;
    }

    private function isBinaryFileChoice(Schema $schema, bool $allowAnyOf = false): bool
    {
        $branches = $schema->oneOf !== [] ? $schema->oneOf : ($allowAnyOf ? $schema->anyOf : []);
        if ($schema->ref !== null || $branches === []
            || ($schema->oneOf !== [] && $schema->anyOf !== [])
            || $schema->type !== null || $schema->types !== [] || $schema->nullable
            || count($branches) !== 2
        ) {
            return false;
        }

        $hasSingleFile = false;
        $hasFileList = false;
        foreach ($branches as $branch) {
            if ($branch->ref !== null || $branch->nullable || $branch->oneOf !== [] || $branch->anyOf !== []) {
                return false;
            }
            if ($branch->type === 'string' && $branch->format === 'binary') {
                $hasSingleFile = true;
                continue;
            }
            if ($branch->type === OpenApi::TYPE_ARRAY && $branch->items !== null
                && $branch->items->type === 'string' && $branch->items->format === 'binary'
                && $branch->minItems === null && !$branch->uniqueItems
            ) {
                $hasFileList = true;
                continue;
            }

            return false;
        }

        return $hasSingleFile && $hasFileList;
    }

    private function isBinaryObjectChoice(Schema $schema, Components $components): bool
    {
        if ($schema->ref !== null || $schema->oneOf === [] || $schema->anyOf !== []
            || $schema->type !== null || $schema->types !== [] || $schema->nullable
            || count($schema->oneOf) !== 2
        ) {
            return false;
        }

        $hasBinary = false;
        $hasObject = false;
        foreach ($schema->oneOf as $branch) {
            if ($branch->nullable) {
                return false;
            }
            if ($branch->type === 'string' && $branch->format === 'binary'
                && $branch->ref === null && $branch->oneOf === [] && $branch->anyOf === []
            ) {
                $hasBinary = true;
                continue;
            }
            if ($branch->ref === null || $branch->oneOf !== [] || $branch->anyOf !== []) {
                return false;
            }

            $target = $components->schemas[SchemaReference::lastSegment($branch->ref)] ?? null;
            if ($target?->type !== OpenApi::TYPE_OBJECT || $target->oneOf !== [] || $target->anyOf !== [] || $target->allOf !== []
                || $target->nullable || $target->additionalProperties instanceof Schema
            ) {
                return false;
            }
            $hasObject = true;
        }

        return $hasBinary && $hasObject;
    }

}
