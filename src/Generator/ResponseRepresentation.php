<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Operation;
use MaxBeckers\OpenApiGenerator\Spec\Response;
use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class ResponseRepresentation
{
    public static function supportsClientStringSuccessAlternatives(Operation $operation, string $status): bool
    {
        if (!self::hasSingleBodySuccess($operation, $status)) {
            return false;
        }
        $content = $operation->responses[$status]->content;
        if (count($content) < 2) {
            return false;
        }

        $seen = [];
        $hasJson = false;
        $hasRaw = false;
        foreach ($content as $mediaType => $media) {
            $normalized = self::normalize($mediaType);
            $kind = self::kind($mediaType);
            if (str_contains($normalized, '*') || isset($seen[$normalized])
                || !in_array($kind, ['json', 'text', 'binary'], true)
                || !self::isPlainString($media->schema, $kind === 'json')
            ) {
                return false;
            }
            $seen[$normalized] = true;
            $hasJson = $hasJson || $kind === 'json';
            $hasRaw = $hasRaw || $kind !== 'json';
        }

        return $hasJson && $hasRaw;
    }

    public static function hasSingleBodySuccess(Operation $operation, string $status): bool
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

    private static function isPlainString(?Schema $schema, bool $json): bool
    {
        return $schema !== null && self::isUnconstrainedRawString($schema)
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

    public static function supportsUntypedJsonErrorAlternatives(Response $response): bool
    {
        if (count($response->content) !== 2) {
            return false;
        }

        $types = [];
        $schemas = [];
        foreach ($response->content as $type => $media) {
            if (str_contains($type, '*') || self::kind($type) !== 'json' || $media->schema === null) {
                return false;
            }
            $types[] = self::normalize($type);
            $schemas[] = $media->schema;
        }

        return count(array_unique($types)) === 2 && $schemas[0] != $schemas[1];
    }

    public static function supportsTypedJsonErrorAlternatives(Response $response, Components $components): bool
    {
        if (!self::supportsUntypedJsonErrorAlternatives($response)) {
            return false;
        }

        foreach ($response->content as $media) {
            $ref = $media->schema?->ref;
            if ($ref === null || !str_starts_with($ref, '#/components/schemas/')) {
                return false;
            }
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
            $schema = $components->schemas[$name] ?? null;
            if ($schema === null || $schema->ref !== null || $schema->enum !== null
                || ($schema->type !== 'object' && $schema->properties === [])
            ) {
                return false;
            }
        }

        return true;
    }

    public static function supportsServerJsonErrorAlternatives(Response $response, Components $components): bool
    {
        if (!self::supportsTypedJsonErrorAlternatives($response, $components)) {
            return false;
        }
        foreach ($response->content as $media) {
            $reference = $media->schema;
            if ($reference === null || !self::isPlainModelReference($reference, $components)) {
                return false;
            }
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($reference->ref, strlen('#/components/schemas/'))));
            $model = $components->schemas[$name];
            if ($model->nullable || in_array('null', $model->types, true)
                || $model->oneOf !== [] || $model->anyOf !== []
            ) {
                return false;
            }
        }

        return true;
    }

    public static function supportsSingleServerJsonError(Response $response, Components $components): bool
    {
        if (count($response->content) !== 1) {
            return false;
        }
        $type = (string) array_key_first($response->content);
        $reference = $response->content[$type]->schema;
        if (str_contains($type, '*') || self::kind($type) !== 'json'
            || $reference === null || !self::isPlainModelReference($reference, $components)
        ) {
            return false;
        }
        $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($reference->ref, strlen('#/components/schemas/'))));
        $model = $components->schemas[$name];

        return !$model->nullable && !in_array('null', $model->types, true)
            && $model->oneOf === [] && $model->anyOf === [];
    }

    public static function supportsClientSuccessModelAlternatives(Response $response, Components $components): bool
    {
        if (count($response->content) < 2) {
            return false;
        }

        $modelRepresentations = 0;
        $openJsonObjects = 0;
        $rawStrings = 0;
        $seen = [];
        foreach ($response->content as $type => $media) {
            $normalized = self::normalize($type);
            if (str_contains($type, '*') || $media->schema === null || isset($seen[$normalized])) {
                return false;
            }
            $seen[$normalized] = true;
            if (self::kind($type) === 'json') {
                if (self::isSupportedClientModelResponse($media->schema, $components)) {
                    ++$modelRepresentations;
                } elseif (self::isOpenJsonObject($media->schema)) {
                    ++$openJsonObjects;
                } else {
                    return false;
                }
                continue;
            }

            if (!in_array(self::kind($type), ['text', 'binary'], true)
                || !self::isUnconstrainedRawString($media->schema)
            ) {
                return false;
            }
            ++$rawStrings;
        }

        return $modelRepresentations > 0
            && ($openJsonObjects === 0 || ($openJsonObjects === 1 && $modelRepresentations === 1 && $rawStrings === 0));
    }

    public static function supportsServerSuccessAlternatives(Operation $operation, string $status, Components $components): bool
    {
        if (in_array($status, ['204', '205'], true) || !self::hasSingleBodySuccess($operation, $status)) {
            return false;
        }
        $response = $operation->responses[$status];
        if (!self::supportsClientSuccessModelAlternatives($response, $components)
            && !self::supportsClientStringSuccessAlternatives($operation, $status)
        ) {
            return false;
        }
        foreach ($response->content as $type => $media) {
            $schema = $media->schema;
            if ($schema === null) {
                return false;
            }
            if (self::kind($type) !== 'json') {
                if (!self::isPlainString($schema, false)) {
                    return false;
                }
                continue;
            }
            if (self::isOpenJsonObject($schema) || self::isPlainString($schema, true)) {
                continue;
            }
            $reference = $schema->type === 'array' ? $schema->items : $schema;
            if ($reference === null || !self::isPlainModelReference($reference, $components)) {
                return false;
            }
            $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($reference->ref, strlen('#/components/schemas/'))));
            $model = $components->schemas[$name];
            if ($model->nullable || in_array('null', $model->types, true)
                || $model->oneOf !== [] || $model->anyOf !== []
            ) {
                return false;
            }
        }

        return true;
    }

    public static function isOpenJsonObject(Schema $schema): bool
    {
        return $schema->type === 'object'
            && in_array($schema->types, [[], ['object']], true)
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

    private static function isSupportedClientModelResponse(Schema $schema, Components $components): bool
    {
        if (self::isPlainModelReference($schema, $components)) {
            return true;
        }

        return $schema->type === 'array' && in_array($schema->types, [[], ['array']], true)
            && $schema->ref === null && $schema->items !== null
            && self::isPlainModelReference($schema->items, $components)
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

    private static function isPlainModelReference(Schema $reference, Components $components): bool
    {
        $ref = $reference->ref;
        if ($ref === null || !str_starts_with($ref, '#/components/schemas/')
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

        $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
        $schema = $components->schemas[$name] ?? null;

        return $schema !== null && $schema->ref === null && $schema->enum === null
            && ($schema->type === 'object' || $schema->properties !== []);
    }

    public static function supportsErrorAlternatives(Response $response): bool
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
            $kind = self::kind($type);
            if ($kind === 'json') {
                ++$json;
            } elseif (in_array($kind, ['text', 'binary'], true)
                && $media->schema->ref === null && $media->schema->type === 'string'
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

    public static function supportsServerErrorAlternatives(Response $response, Components $components): bool
    {
        if (!self::supportsErrorAlternatives($response)) {
            return false;
        }
        foreach ($response->content as $type => $media) {
            if (self::kind($type) === 'json'
                && ($media->schema === null || !self::isPlainModelReference($media->schema, $components))
            ) {
                return false;
            }
            if (self::kind($type) === 'json') {
                $ref = $media->schema->ref;
                $name = str_replace(['~1', '~0'], ['/', '~'], rawurldecode(substr($ref, strlen('#/components/schemas/'))));
                $model = $components->schemas[$name];
                if ($model->nullable || in_array('null', $model->types, true)) {
                    return false;
                }
            }
            if (self::kind($type) !== 'json' && !self::isPlainString($media->schema, false)) {
                return false;
            }
        }

        return true;
    }

    public static function normalize(string $mediaType): string
    {
        return strtolower(trim(explode(';', $mediaType, 2)[0]));
    }

    public static function kind(string $mediaType): string
    {
        $normalized = self::normalize($mediaType);
        if ($normalized === 'application/json'
            || (str_starts_with($normalized, 'application/') && str_ends_with($normalized, '+json'))
        ) {
            return 'json';
        }

        if ($normalized === 'text/event-stream') {
            return 'stream';
        }

        return str_starts_with($normalized, 'text/') ? 'text' : 'binary';
    }

    public static function singleRawErrorContentType(Response $response): ?string
    {
        if (count($response->content) !== 1) {
            return null;
        }
        $type = (string) array_key_first($response->content);
        $schema = $response->content[$type]->schema;
        if (str_contains($type, '*') || !in_array(self::kind($type), ['text', 'binary'], true)
            || !self::isUnconstrainedRawString($schema)
        ) {
            return null;
        }

        return $type;
    }

    public static function isRawWildcard(string $type, ?Schema $schema): bool
    {
        return preg_match('/^(?:\*\/\*|[a-z0-9!#$&^_.+-]+\/\*)$/', self::normalize($type)) === 1
            && $schema !== null && $schema->format === 'binary' && self::isPlainString($schema, false);
    }

    private static function isUnconstrainedRawString(?Schema $schema): bool
    {
        return $schema !== null && $schema->ref === null && $schema->type === 'string'
            && !$schema->nullable && !in_array('null', $schema->types, true)
            && in_array($schema->format, [null, 'binary'], true)
            && $schema->enum === null && !$schema->hasConst
            && $schema->minLength === null && $schema->maxLength === null && $schema->patterns === []
            && $schema->allOf === [] && $schema->oneOf === [] && $schema->anyOf === []
            && $schema->not === null && $schema->if === null && $schema->then === null && $schema->else === null;
    }

    public static function serverRawSuccessContentType(Operation $operation, bool $typedResponses): ?string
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
            if ((str_contains($type, '*') && !($typedResponses && self::isRawWildcard($type, $schema)))
                || !in_array(self::kind($type), ['text', 'binary'], true)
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
}
