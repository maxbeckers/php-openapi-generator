<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class ResponseRepresentationRules
{
    /** @var list<string> */
    private array $jsonMediaTypes;

    /** @param list<string> $jsonMediaTypes */
    public function __construct(array $jsonMediaTypes = [])
    {
        $this->jsonMediaTypes = array_map(
            static fn (string $mediaType): string => strtolower($mediaType),
            array_values(array_filter($jsonMediaTypes, 'is_string')),
        );
    }

    public function supportsClientStringSuccessAlternatives(Operation $operation, string $status): bool
    {
        if (preg_match('/^2[0-9]{2}$/', $status) !== 1 || !isset($operation->responses[$status])) {
            return false;
        }
        $multipleBodyStatuses = !$this->hasSingleBodySuccess($operation, $status);
        if ($multipleBodyStatuses) {
            foreach ($operation->responses as $otherStatus => $otherResponse) {
                if (preg_match('/^2[0-9]{2}$/', (string) $otherStatus) === 1 && $otherResponse->content !== []
                    && (in_array((string) $otherStatus, ['204', '205'], true)
                        || !$this->isStringSuccessAlternative($otherResponse, false))
                ) {
                    return false;
                }
            }
        }

        return $this->isStringSuccessAlternative($operation->responses[$status], !$multipleBodyStatuses);
    }

    public function hasSingleBodySuccess(Operation $operation, string $status): bool
    {
        if (preg_match('/^2[0-9]{2}$/', $status) !== 1 || !isset($operation->responses[$status])) {
            return false;
        }
        foreach ($operation->responses as $otherStatus => $otherResponse) {
            $otherStatus = (string) $otherStatus;
            if ($otherStatus !== $status && preg_match('/^2[0-9]{2}$/', $otherStatus) === 1
                && $otherResponse->content !== []
            ) {
                return false;
            }
        }

        return true;
    }

    public function supportsUntypedJsonErrorAlternatives(Response $response): bool
    {
        if (count($response->content) !== 2) {
            return false;
        }

        $types = [];
        $schemas = [];
        foreach ($response->content as $type => $media) {
            if (str_contains($type, '*') || $this->kind($type) !== 'json' || $media->schema === null) {
                return false;
            }
            $types[] = $this->normalize($type);
            $schemas[] = $media->schema;
        }

        return count(array_unique($types)) === 2 && $schemas[0] != $schemas[1];
    }

    public function supportsTypedJsonErrorAlternatives(Response $response, Components $components): bool
    {
        if (!$this->supportsUntypedJsonErrorAlternatives($response)) {
            return false;
        }

        foreach ($response->content as $media) {
            $ref = $media->schema?->ref;
            if ($ref === null || !SchemaReference::isComponentSchema($ref)) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            $schema = $components->schemas[$name] ?? null;
            if ($schema === null || $schema->ref !== null || $schema->enum !== null
                || ($schema->type !== OpenApi::TYPE_OBJECT && $schema->properties === [])
            ) {
                return false;
            }
        }

        return true;
    }

    public function supportsServerJsonErrorAlternatives(Response $response, Components $components): bool
    {
        if (!$this->supportsTypedJsonErrorAlternatives($response, $components)) {
            return false;
        }
        foreach ($response->content as $media) {
            $reference = $media->schema;
            if ($reference === null || !$this->isPlainModelReference($reference, $components)) {
                return false;
            }
            $ref = $reference->ref;
            if ($ref === null) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            $model = $components->schemas[$name];
            if ($model->nullable || in_array('null', $model->types, true)
                || $model->oneOf !== [] || $model->anyOf !== []
            ) {
                return false;
            }
        }

        return true;
    }

    public function supportsSingleServerJsonError(Response $response, Components $components): bool
    {
        return $this->supportsSingleServerJsonModel($response, $components);
    }

    public function supportsSingleServerJsonModel(Response $response, Components $components): bool
    {
        if (count($response->content) !== 1) {
            return false;
        }
        $type = (string) array_key_first($response->content);
        $reference = $response->content[$type]->schema;
        if (str_contains($type, '*') || $this->kind($type) !== 'json'
            || $reference === null || !$this->isPlainModelReference($reference, $components)
        ) {
            return false;
        }
        $ref = $reference->ref;
        if ($ref === null) {
            return false;
        }
        $name = SchemaReference::componentName($ref);
        $model = $components->schemas[$name];

        return !$model->nullable && !in_array('null', $model->types, true)
            && $model->oneOf === [] && $model->anyOf === [];
    }

    public function supportsStatusSpecificModelStringSuccess(Operation $operation, Components $components): bool
    {
        $hasModel = false;
        $hasString = false;
        foreach ($operation->responses as $status => $response) {
            $status = (string) $status;
            if (preg_match('/^2[0-9]{2}$/', $status) !== 1 || $response->content === []) {
                continue;
            }
            if (in_array($status, ['204', '205'], true)) {
                return false;
            }
            if ($this->supportsSingleServerJsonModel($response, $components)) {
                $hasModel = true;
            } elseif ($this->isStringSuccessAlternative($response, false)) {
                $hasString = true;
            } else {
                return false;
            }
        }

        return $hasModel && $hasString;
    }

    public function supportsClientSuccessModelAlternatives(Response $response, Components $components): bool
    {
        if (count($response->content) < 2) {
            return false;
        }

        $modelRepresentations = 0;
        $openJsonObjects = 0;
        $rawStrings = 0;
        $seen = [];
        foreach ($response->content as $type => $media) {
            $normalized = $this->normalize($type);
            $kind = $this->kind($type);
            if (str_contains($type, '*') || isset($seen[$normalized])) {
                return false;
            }
            $seen[$normalized] = true;
            if ($kind === 'stream') {
                continue;
            }
            if ($media->schema === null) {
                if (!$this->isXmlMediaType($type)) {
                    return false;
                }
                ++$rawStrings;
                continue;
            }
            if ($kind === 'json') {
                if ($this->isArrayObjectUnion($media->schema, $components)
                    || $this->isSupportedClientModelResponse($media->schema, $components)
                ) {
                    ++$modelRepresentations;
                } elseif ($this->isOpenJsonObject($media->schema)) {
                    ++$openJsonObjects;
                } else {
                    return false;
                }
                continue;
            }

            if (!in_array($kind, ['text', 'binary'], true) || !$this->isUnconstrainedRawString($media->schema)) {
                return false;
            }
            ++$rawStrings;
        }

        return $modelRepresentations > 0 && $modelRepresentations + $openJsonObjects + $rawStrings >= 2
            && ($openJsonObjects === 0 || ($openJsonObjects === 1 && $modelRepresentations === 1 && $rawStrings === 0));
    }

    public function supportsServerSuccessAlternatives(
        Operation $operation,
        string $status,
        Components $components,
        bool $allowServerSentEventAlternative = false,
    ): bool {
        if (in_array($status, ['204', '205'], true)
            || preg_match('/^2[0-9]{2}$/', $status) !== 1
            || !isset($operation->responses[$status])
        ) {
            return false;
        }
        if ($allowServerSentEventAlternative
            && $this->supportsServerSentEventJsonAlternative($operation, $status, $components)
        ) {
            return true;
        }
        if ($allowServerSentEventAlternative
            && $this->supportsServerSentEventBinaryAlternatives($operation, $status)
        ) {
            return true;
        }
        if ($operation->responses[$status]->content !== []
            && $this->supportsStatusSpecificModelStringSuccess($operation, $components)
        ) {
            return true;
        }
        if (!$this->hasSingleBodySuccess($operation, $status)
            && !$this->supportsClientStringSuccessAlternatives($operation, $status)
        ) {
            return false;
        }
        $response = $operation->responses[$status];
        if (!$this->supportsRawSuccessAlternatives($response)
            && !$this->supportsClientSuccessModelAlternatives($response, $components)
            && !$this->supportsClientStringSuccessAlternatives($operation, $status)
        ) {
            return false;
        }
        foreach ($response->content as $type => $media) {
            $schema = $media->schema;
            if ($schema === null) {
                return false;
            }
            if ($this->kind($type) === 'stream') {
                continue;
            }
            if ($this->isArrayObjectUnion($schema, $components)) {
                continue;
            }
            if ($this->kind($type) !== 'json') {
                if (!$this->isPlainString($schema, false)) {
                    return false;
                }
                continue;
            }
            if ($this->isOpenJsonObject($schema) || $this->isPlainString($schema, true)) {
                continue;
            }
            if ($this->isInlineObjectReferenceUnion($schema, $components)) {
                continue;
            }
            $reference = $schema->type === OpenApi::TYPE_ARRAY ? $schema->items : $schema;
            if ($reference === null || (
                !$this->isPlainModelReference($reference, $components)
                && !$this->isPlainObjectUnionReference($reference, $components)
            )) {
                return false;
            }
            $ref = $reference->ref;
            if ($ref === null) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            $model = $components->schemas[$name];
            if ($model->nullable || in_array('null', $model->types, true)) {
                return false;
            }
        }

        return true;
    }

    public function supportsServerSentEventJsonAlternative(
        Operation $operation,
        string $status,
        Components $components,
    ): bool {
        if (preg_match('/^2[0-9]{2}$/', $status) !== 1
            || !$this->hasSingleBodySuccess($operation, $status)
        ) {
            return false;
        }

        $response = $operation->responses[$status] ?? null;
        if ($response === null || count($response->content) !== 2) {
            return false;
        }

        $streamCount = 0;
        $jsonResponse = new Response();
        foreach ($response->content as $mediaType => $media) {
            if ($this->normalize($mediaType) === 'text/event-stream') {
                if ($media->schema === null) {
                    return false;
                }
                ++$streamCount;
                continue;
            }
            if ($this->kind($mediaType) !== 'json' || $media->schema === null) {
                return false;
            }
            $jsonResponse->content[$mediaType] = $media;
        }

        return $streamCount === 1
            && count($jsonResponse->content) === 1
            && $this->supportsSingleServerJsonObjectModel($jsonResponse, $components);
    }

    public function supportsRawSuccessAlternatives(Response $response): bool
    {
        if (count($response->content) < 2) {
            return false;
        }
        $seen = [];
        foreach ($response->content as $type => $media) {
            $normalized = $this->normalize($type);
            if (str_contains($normalized, '*') || isset($seen[$normalized])
                || !in_array($this->kind($type), ['text', 'binary'], true)
                || !$this->isPlainString($media->schema, false)
            ) {
                return false;
            }
            $seen[$normalized] = true;
        }

        return true;
    }

    public function isOpenJsonObject(Schema $schema): bool
    {
        return $schema->type === OpenApi::TYPE_OBJECT
            && in_array($schema->types, [[], [OpenApi::TYPE_OBJECT]], true)
            && $schema->ref === null && $schema->additionalProperties === true
            && $schema->properties === [] && $schema->required === []
            && $schema->propertyNames === null && $schema->minProperties === null && $schema->maxProperties === null
            && !$schema->openScalarObject && !$schema->requiredPropertyUnion && !$schema->uniqueItems
            && $schema->discriminator === null
            && $schema->format === null && !$schema->nullable
            && $schema->enum === null && !$schema->hasConst
            && $schema->minItems === null && $schema->maxItems === null && $schema->items === null
            && $schema->minLength === null && $schema->maxLength === null && $schema->pattern === null
            && $schema->patterns === [] && $schema->minimum === null && $schema->maximum === null
            && !$schema->exclusiveMinimum && !$schema->exclusiveMaximum && $schema->multipleOf === null
            && $schema->allOf === [] && $schema->oneOf === [] && $schema->anyOf === []
            && $schema->not === null && $schema->if === null && $schema->then === null && $schema->else === null;
    }

    public function isInlineObjectReferenceUnion(Schema $schema, Components $components): bool
    {
        if ($schema->ref !== null || $schema->discriminator !== null
            || $schema->type !== null || $schema->types !== [] || $schema->format !== null || $schema->nullable
            || $schema->properties !== [] || $schema->required !== [] || $schema->additionalProperties !== null
            || $schema->propertyNames !== null || $schema->minProperties !== null || $schema->maxProperties !== null
            || $schema->openScalarObject || $schema->requiredPropertyUnion
            || $schema->items !== null || $schema->minItems !== null || $schema->maxItems !== null || $schema->uniqueItems
            || $schema->minLength !== null || $schema->maxLength !== null || $schema->pattern !== null || $schema->patterns !== []
            || $schema->minimum !== null || $schema->maximum !== null || $schema->exclusiveMinimum || $schema->exclusiveMaximum
            || $schema->multipleOf !== null || $schema->enum !== null || $schema->hasConst || $schema->allOf !== []
            || $schema->not !== null || $schema->if !== null || $schema->then !== null || $schema->else !== null
            || ($schema->oneOf !== [] && $schema->anyOf !== [])
        ) {
            return false;
        }
        $branches = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
        if ($branches === []) {
            return false;
        }
        foreach ($branches as $branch) {
            if (!$this->isPlainModelReference($branch, $components)) {
                return false;
            }
            $ref = $branch->ref;
            if ($ref === null) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            if ($ref !== SchemaReference::COMPONENT_SCHEMA_PREFIX . $name) {
                return false;
            }
            $model = $components->schemas[$name];
            if ($model->type !== OpenApi::TYPE_OBJECT || !in_array($model->types, [[], [OpenApi::TYPE_OBJECT]], true)
                || $model->nullable || $model->allOf !== [] || $model->oneOf !== [] || $model->anyOf !== []
                || $model->discriminator !== null
            ) {
                return false;
            }
        }

        return true;
    }

    public function isArrayObjectUnion(Schema $schema, Components $components): bool
    {
        if ($schema->ref !== null) {
            if (!SchemaReference::isComponentSchema($schema->ref)
                || $schema->type !== null || $schema->types !== [] || $schema->nullable
                || $schema->properties !== [] || $schema->required !== []
                || $schema->items !== null || $schema->allOf !== []
                || $schema->oneOf !== [] || $schema->anyOf !== []
            ) {
                return false;
            }

            $name = SchemaReference::componentName($schema->ref);
            $schema = $components->schemas[$name] ?? null;
            if ($schema === null) {
                return false;
            }
        }

        if ($schema->type !== null || $schema->types !== [] || $schema->nullable
            || $schema->enum !== null || $schema->hasConst || $schema->properties !== []
            || $schema->required !== [] || $schema->additionalProperties !== null
            || $schema->propertyNames !== null || $schema->minProperties !== null || $schema->maxProperties !== null
            || $schema->items !== null || $schema->minItems !== null || $schema->maxItems !== null
            || $schema->uniqueItems || $schema->minLength !== null || $schema->maxLength !== null
            || $schema->pattern !== null || $schema->patterns !== [] || $schema->minimum !== null
            || $schema->maximum !== null || $schema->exclusiveMinimum || $schema->exclusiveMaximum
            || $schema->multipleOf !== null || $schema->allOf !== []
            || $schema->not !== null || $schema->if !== null || $schema->then !== null || $schema->else !== null
            || ($schema->oneOf !== [] && $schema->anyOf !== [])
        ) {
            return false;
        }

        $branches = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
        if (count($branches) < 2) {
            return false;
        }

        $arrayBranches = 0;
        $objectBranches = 0;
        foreach ($branches as $branch) {
            if (!$this->isPlainComponentReference($branch)) {
                return false;
            }

            $ref = $branch->ref;
            if ($ref === null) {
                return false;
            }
            $name = SchemaReference::componentName($ref);
            $target = $components->schemas[$name] ?? null;
            if ($target === null) {
                return false;
            }
            if ($target->type === OpenApi::TYPE_ARRAY && $target->items !== null
                && $this->isObjectSchema($target->items, $components) && $target->nullable === false
                && in_array($target->types, [[], [OpenApi::TYPE_ARRAY]], true)
                && $target->enum === null && !$target->hasConst
                && $target->allOf === [] && $target->oneOf === [] && $target->anyOf === []
                && $target->minItems === null && $target->maxItems === null && !$target->uniqueItems
            ) {
                ++$arrayBranches;
                continue;
            }
            if ($this->isPlainModelReference($branch, $components)) {
                ++$objectBranches;
                continue;
            }

            return false;
        }

        return $arrayBranches === 1 && $objectBranches > 0;
    }

    public function supportsErrorAlternatives(Response $response): bool
    {
        if (count($response->content) !== 2) {
            return false;
        }
        $json = 0;
        $raw = 0;
        foreach ($response->content as $type => $media) {
            if (str_contains($type, '*') || $media->schema === null) {
                return false;
            }
            $kind = $this->kind($type);
            if ($kind === 'json') {
                ++$json;
            } elseif (in_array($kind, ['text', 'binary'], true)
                && $media->schema->ref === null && $media->schema->type === OpenApi::TYPE_STRING
                && in_array($media->schema->format, [null, 'binary'], true)
                && !$media->schema->nullable && !in_array('null', $media->schema->types, true)
                && $media->schema->enum === null && !$media->schema->hasConst
                && $media->schema->minLength === null && $media->schema->maxLength === null
                && $media->schema->patterns === [] && $media->schema->allOf === []
                && $media->schema->oneOf === [] && $media->schema->anyOf === []
                && $media->schema->not === null && $media->schema->if === null
                && $media->schema->then === null && $media->schema->else === null
            ) {
                ++$raw;
            } else {
                return false;
            }
        }

        return $json === 1 && $raw === 1;
    }

    public function supportsServerErrorAlternatives(Response $response, Components $components): bool
    {
        if (!$this->supportsErrorAlternatives($response)) {
            return false;
        }
        foreach ($response->content as $type => $media) {
            if ($this->kind($type) === 'json') {
                $schema = $media->schema;
                if ($schema === null || !$this->isPlainModelReference($schema, $components)) {
                    return false;
                }
                $ref = $schema->ref;
                if ($ref === null) {
                    return false;
                }
                $name = SchemaReference::componentName($ref);
                $model = $components->schemas[$name];
                if ($model->nullable || in_array('null', $model->types, true)) {
                    return false;
                }
            }
            if ($this->kind($type) !== 'json' && !$this->isPlainString($media->schema, false)) {
                return false;
            }
        }

        return true;
    }

    public function normalize(string $mediaType): string
    {
        return strtolower(trim(explode(';', $mediaType, 2)[0]));
    }

    public function kind(string $mediaType): string
    {
        $normalized = $this->normalize($mediaType);
        if ($normalized === 'application/json'
            || in_array($normalized, $this->jsonMediaTypes, true)
            || (str_contains($normalized, '/') && str_ends_with($normalized, '+json'))
        ) {
            return 'json';
        }

        if ($normalized === 'text/event-stream') {
            return 'stream';
        }

        return str_starts_with($normalized, 'text/') ? 'text' : 'binary';
    }

    public function isInferredObjectJson(string $mediaType): bool
    {
        $normalized = $this->normalize($mediaType);

        return preg_match('/^application\/vnd\.[a-z0-9!#$&^_.+-]+\.object$/', $normalized) === 1;
    }

    public function singleRawErrorContentType(Response $response): ?string
    {
        if (count($response->content) !== 1) {
            return null;
        }
        $type = (string) array_key_first($response->content);
        $schema = $response->content[$type]->schema;
        if (str_contains($type, '*') || !in_array($this->kind($type), ['text', 'binary'], true)
            || !$this->isUnconstrainedRawString($schema)
        ) {
            return null;
        }

        return $type;
    }

    public function isRawWildcard(string $type, ?Schema $schema): bool
    {
        return preg_match('/^(?:\*\/\*|[a-z0-9!#$&^_.+-]+\/\*)$/', $this->normalize($type)) === 1
            && $schema !== null && $schema->format === 'binary' && $this->isPlainString($schema, false);
    }

    public function serverRawSuccessContentType(Operation $operation, bool $typedResponses): ?string
    {
        $contentType = null;
        foreach ($operation->responses as $status => $response) {
            $status = (string) $status;
            if (!ctype_digit($status) || (int) $status < 200 || (int) $status >= 300) {
                continue;
            }
            if (!$typedResponses && $response->headers !== []) {
                return null;
            }
            if ($response->content === []) {
                continue;
            }
            if (in_array((int) $status, [204, 205], true) || $contentType !== null || count($response->content) !== 1) {
                return null;
            }
            $type = (string) array_key_first($response->content);
            $schema = $response->content[$type]->schema;
            if ((str_contains($type, '*') && !($typedResponses && $this->isRawWildcard($type, $schema)))
                || !in_array($this->kind($type), ['text', 'binary'], true)
                || $schema === null || $schema->ref !== null || $schema->type !== 'string'
                || $schema->nullable || in_array('null', $schema->types, true)
                || !in_array($schema->format, [null, 'binary'], true)
                || $schema->enum !== null || $schema->hasConst
                || $schema->minLength !== null || $schema->maxLength !== null || $schema->patterns !== []
                || $schema->allOf !== [] || $schema->oneOf !== [] || $schema->anyOf !== []
                || $schema->not !== null || $schema->if !== null || $schema->then !== null || $schema->else !== null
            ) {
                return null;
            }
            $contentType = $type;
        }

        return $contentType;
    }

    private function isStringSuccessAlternative(Response $response, bool $requireJsonAndRaw): bool
    {
        $content = $response->content;
        if ($content === [] || ($requireJsonAndRaw && count($content) < 2)) {
            return false;
        }

        $seen = [];
        $hasJson = false;
        $hasRaw = false;
        foreach ($content as $mediaType => $media) {
            $normalized = $this->normalize($mediaType);
            $kind = $this->kind($mediaType);
            if (str_contains($normalized, '*') || isset($seen[$normalized])
                || !in_array($kind, ['json', 'text', 'binary'], true)
                || !$this->isPlainString($media->schema, $kind === 'json')
            ) {
                return false;
            }
            $seen[$normalized] = true;
            $hasJson = $hasJson || $kind === 'json';
            $hasRaw = $hasRaw || $kind !== 'json';
        }

        return !$requireJsonAndRaw || ($hasJson && $hasRaw);
    }

    private function isPlainString(?Schema $schema, bool $json): bool
    {
        return $schema !== null && $this->isUnconstrainedRawString($schema)
            && in_array($schema->types, [[], ['string']], true)
            && (!$json || $schema->format === null)
            && $schema->pattern === null
            && $schema->properties === [] && $schema->required === []
            && $schema->additionalProperties === null && $schema->propertyNames === null
            && $schema->minProperties === null && $schema->maxProperties === null
            && $schema->items === null && $schema->minItems === null && $schema->maxItems === null
            && !$schema->uniqueItems && $schema->minimum === null && $schema->maximum === null
            && !$schema->exclusiveMinimum && !$schema->exclusiveMaximum && $schema->multipleOf === null
            && $schema->discriminator === null && !$schema->openScalarObject && !$schema->requiredPropertyUnion;
    }

    private function supportsServerSentEventBinaryAlternatives(Operation $operation, string $status): bool
    {
        if (preg_match('/^2[0-9]{2}$/', $status) !== 1
            || !$this->hasSingleBodySuccess($operation, $status)
        ) {
            return false;
        }

        $response = $operation->responses[$status] ?? null;
        if ($response === null || count($response->content) < 2) {
            return false;
        }

        $streamCount = 0;
        $binaryCount = 0;
        $seen = [];
        foreach ($response->content as $mediaType => $media) {
            $normalized = $this->normalize($mediaType);
            if (str_contains($normalized, '*') || isset($seen[$normalized]) || $media->schema === null) {
                return false;
            }
            $seen[$normalized] = true;

            if ($normalized === 'text/event-stream') {
                ++$streamCount;
                continue;
            }

            if ($this->kind($mediaType) !== 'binary' || !$this->isPlainString($media->schema, false)) {
                return false;
            }
            ++$binaryCount;
        }

        return $streamCount === 1 && $binaryCount > 0;
    }

    private function supportsSingleServerJsonObjectModel(Response $response, Components $components): bool
    {
        if (count($response->content) !== 1) {
            return false;
        }

        $type = (string) array_key_first($response->content);
        $reference = $response->content[$type]->schema;
        if (str_contains($type, '*') || $this->kind($type) !== 'json'
            || $reference === null || !$this->isBareComponentReference($reference) || $reference->ref === null
        ) {
            return false;
        }

        $name = SchemaReference::componentName($reference->ref);
        $schema = $components->schemas[$name] ?? null;

        return $schema !== null && $this->isGeneratedObjectModel($schema, $components, [$name => true]);
    }

    /**
     * @param array<string, true> $activeReferences
     */
    private function isGeneratedObjectModel(Schema $schema, Components $components, array $activeReferences): bool
    {
        if ($schema->nullable || in_array('null', $schema->types, true)
            || !in_array($schema->types, [[], [OpenApi::TYPE_OBJECT]], true)
            || ($schema->type !== null && $schema->type !== OpenApi::TYPE_OBJECT)
            || $schema->enum !== null || $schema->hasConst || $schema->oneOf !== [] || $schema->anyOf !== []
        ) {
            return false;
        }

        if ($schema->ref !== null) {
            $reference = $schema->ref;
            if (!$this->isBareComponentReference($schema)) {
                return false;
            }

            $name = SchemaReference::componentName($reference);
            if (isset($activeReferences[$name]) || !isset($components->schemas[$name])) {
                return false;
            }

            $activeReferences[$name] = true;

            return $this->isGeneratedObjectModel($components->schemas[$name], $components, $activeReferences);
        }

        if ($schema->allOf !== []) {
            foreach ($schema->allOf as $member) {
                if (!$this->isGeneratedObjectModel($member, $components, $activeReferences)) {
                    return false;
                }
            }

            return true;
        }

        return $schema->type === OpenApi::TYPE_OBJECT || $schema->properties !== [];
    }

    private function isBareComponentReference(Schema $reference): bool
    {
        return $reference->ref !== null && SchemaReference::isComponentSchema($reference->ref)
            && $reference->type === null && $reference->types === [] && $reference->format === null
            && !$reference->nullable && $reference->enum === null && !$reference->hasConst
            && $reference->properties === [] && $reference->required === []
            && $reference->additionalProperties === null && $reference->propertyNames === null
            && $reference->minProperties === null && $reference->maxProperties === null
            && $reference->minItems === null && $reference->maxItems === null && $reference->items === null
            && $reference->minLength === null && $reference->maxLength === null && $reference->pattern === null
            && $reference->patterns === [] && $reference->minimum === null && $reference->maximum === null
            && !$reference->exclusiveMinimum && !$reference->exclusiveMaximum && $reference->multipleOf === null
            && $reference->allOf === [] && $reference->oneOf === [] && $reference->anyOf === []
            && $reference->not === null && $reference->if === null && $reference->then === null && $reference->else === null;
    }

    private function isSupportedClientModelResponse(Schema $schema, Components $components): bool
    {
        if ($this->isPlainModelReference($schema, $components)
            || $this->isPlainObjectUnionReference($schema, $components)
            || $this->isInlineObjectReferenceUnion($schema, $components)
        ) {
            return true;
        }

        return $schema->type === OpenApi::TYPE_ARRAY && in_array($schema->types, [[], [OpenApi::TYPE_ARRAY]], true)
            && $schema->ref === null && $schema->items !== null
            && $this->isPlainModelReference($schema->items, $components)
            && $schema->format === null && !$schema->nullable
            && $schema->enum === null && !$schema->hasConst
            && $schema->properties === [] && $schema->required === []
            && $schema->additionalProperties === null && $schema->propertyNames === null
            && $schema->minProperties === null && $schema->maxProperties === null
            && $schema->minItems === null && $schema->maxItems === null
            && $schema->minLength === null && $schema->maxLength === null && $schema->pattern === null
            && $schema->patterns === [] && $schema->minimum === null && $schema->maximum === null
            && !$schema->exclusiveMinimum && !$schema->exclusiveMaximum && $schema->multipleOf === null
            && !$schema->uniqueItems && $schema->allOf === [] && $schema->oneOf === []
            && $schema->anyOf === [] && $schema->not === null && $schema->if === null
            && $schema->then === null && $schema->else === null;
    }

    private function isPlainComponentReference(Schema $schema): bool
    {
        return $schema->ref !== null && SchemaReference::isComponentSchema($schema->ref)
            && $schema->type === null && $schema->types === [] && !$schema->nullable
            && $schema->format === null && $schema->enum === null && !$schema->hasConst
            && $schema->properties === [] && $schema->required === []
            && $schema->additionalProperties === null && $schema->propertyNames === null
            && $schema->minProperties === null && $schema->maxProperties === null
            && $schema->items === null && $schema->minItems === null && $schema->maxItems === null
            && !$schema->uniqueItems && $schema->minLength === null && $schema->maxLength === null
            && $schema->pattern === null && $schema->patterns === []
            && $schema->minimum === null && $schema->maximum === null
            && !$schema->exclusiveMinimum && !$schema->exclusiveMaximum && $schema->multipleOf === null
            && $schema->allOf === [] && $schema->oneOf === [] && $schema->anyOf === []
            && $schema->not === null && $schema->if === null && $schema->then === null && $schema->else === null;
    }

    private function isObjectSchema(Schema $schema, Components $components): bool
    {
        if ($schema->type === OpenApi::TYPE_OBJECT || $schema->properties !== []) {
            return true;
        }
        if ($schema->ref === null || !SchemaReference::isComponentSchema($schema->ref)) {
            return false;
        }

        $name = SchemaReference::componentName($schema->ref);
        $target = $components->schemas[$name] ?? null;

        return $target !== null && ($target->type === OpenApi::TYPE_OBJECT || $target->properties !== []);
    }

    private function isPlainObjectUnionReference(Schema $reference, Components $components): bool
    {
        $ref = $reference->ref;
        if ($ref === null || !SchemaReference::isComponentSchema($ref)
            || $reference->type !== null || $reference->types !== [] || $reference->format !== null
            || $reference->nullable || $reference->enum !== null || $reference->hasConst
            || $reference->properties !== [] || $reference->required !== []
            || $reference->additionalProperties !== null || $reference->propertyNames !== null
            || $reference->minProperties !== null || $reference->maxProperties !== null
            || $reference->minItems !== null || $reference->maxItems !== null || $reference->items !== null
            || $reference->minLength !== null || $reference->maxLength !== null || $reference->pattern !== null
            || $reference->patterns !== [] || $reference->minimum !== null || $reference->maximum !== null
            || $reference->exclusiveMinimum || $reference->exclusiveMaximum || $reference->multipleOf !== null
            || $reference->allOf !== [] || $reference->oneOf !== [] || $reference->anyOf !== []
            || $reference->not !== null || $reference->if !== null || $reference->then !== null || $reference->else !== null
        ) {
            return false;
        }

        $name = SchemaReference::componentName($ref);
        $schema = $components->schemas[$name] ?? null;
        if ($schema === null || $schema->discriminator !== null || $schema->allOf !== []
            || $schema->properties !== [] || !in_array($schema->type, [null, OpenApi::TYPE_OBJECT], true)
        ) {
            return false;
        }

        $branches = $schema->oneOf !== [] ? $schema->oneOf : $schema->anyOf;
        if ($branches === []) {
            return false;
        }
        foreach ($branches as $branch) {
            if (!$this->isPlainModelReference($branch, $components)) {
                return false;
            }
        }

        return true;
    }

    private function isPlainModelReference(Schema $reference, Components $components): bool
    {
        $ref = $reference->ref;
        if (!$this->isBareComponentReference($reference) || $ref === null) {
            return false;
        }

        $name = SchemaReference::componentName($ref);
        $schema = $components->schemas[$name] ?? null;

        return $schema !== null && $schema->ref === null && $schema->enum === null
            && ($schema->type === OpenApi::TYPE_OBJECT || $schema->properties !== []);
    }

    private function isXmlMediaType(string $mediaType): bool
    {
        $normalized = $this->normalize($mediaType);

        return $normalized === 'application/xml' || $normalized === 'text/xml' || str_ends_with($normalized, '+xml');
    }

    private function isUnconstrainedRawString(?Schema $schema): bool
    {
        return $schema !== null && $schema->ref === null && $schema->type === 'string'
            && !$schema->nullable && !in_array('null', $schema->types, true)
            && in_array($schema->format, [null, 'binary'], true)
            && $schema->enum === null && !$schema->hasConst
            && $schema->minLength === null && $schema->maxLength === null && $schema->patterns === []
            && $schema->allOf === [] && $schema->oneOf === [] && $schema->anyOf === []
            && $schema->not === null && $schema->if === null && $schema->then === null && $schema->else === null;
    }
}
