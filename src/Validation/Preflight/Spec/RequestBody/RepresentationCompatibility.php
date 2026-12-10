<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;

/**
 * Decides whether several request media types can share one generated request selector.
 */
final readonly class RepresentationCompatibility
{
    private const PAIR = 2;
    private const SDP = 'application/sdp';
    private const PLAIN_OBJECT_KEYWORDS = [
        OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::ADDITIONAL_PROPERTIES,
        OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED,
    ];
    private const PLAIN_STRING_KEYWORDS = [OpenApi::TYPE, OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED];
    private const COMPOSITION_KEYWORDS = [OpenApi::ENUM, OpenApi::ONE_OF, OpenApi::ANY_OF, OpenApi::ALL_OF];

    public function __construct(private SpecValidationContext $context)
    {
    }

    /** @param list<RequestRepresentation> $representations */
    public function isCompatible(array $representations, bool $bodyRequired): bool
    {
        $byType = array_column($representations, null, OpenApi::TYPE);
        $isPair = count($representations) === self::PAIR;
        $json = $byType[MediaTypeSyntax::JSON] ?? null;
        $multipart = $byType[MediaTypeSyntax::MULTIPART] ?? null;
        $sdp = $byType[self::SDP] ?? null;
        if ($isPair && $json !== null && $this->shareRawSchemaWithJson($representations, $json)) {
            return $this->allSupported($representations);
        }
        if ($isPair && $multipart !== null
            && (($sdp !== null && $bodyRequired && $this->isRawMultipartPair($multipart, $sdp))
                || ($json !== null && $this->isDistinctJsonMultipartPair($json, $multipart)))
        ) {
            return $this->allSupported($representations);
        }

        return $this->shareOneSchema($representations, $isPair && $json !== null && $multipart !== null);
    }

    /** @param list<RequestRepresentation> $representations */
    private function shareRawSchemaWithJson(array $representations, RequestRepresentation $json): bool
    {
        foreach ($representations as $representation) {
            if ($representation !== $json && ($representation->encoding() !== 'raw'
                || !in_array($representation->type, ['text/plain', 'application/octet-stream'], true)
                || $representation->schema !== $json->schema || $representation->hasMediaEncoding())
            ) {
                return false;
            }
        }

        return count($representations) === self::PAIR;
    }

    /** @param list<RequestRepresentation> $representations */
    private function allSupported(array $representations): bool
    {
        foreach ($representations as $representation) {
            if ($representation->unsupported) {
                return false;
            }
        }

        return true;
    }

    /** @param list<RequestRepresentation> $representations */
    private function shareOneSchema(array $representations, bool $isJsonMultipartPair): bool
    {
        $first = $representations[0];
        $jsonMultipart = $isJsonMultipartPair && $this->isSharedJsonMultipartSchema($first);
        foreach ($representations as $representation) {
            if ($representation->unsupported || $representation->schema !== $first->schema) {
                return false;
            }
            $differs = $jsonMultipart
                ? $representation->isJson() && $representation->hasMediaEncoding()
                : $representation->encoding() !== $first->encoding() || $representation->mediaEncoding !== $first->mediaEncoding;
            if ($differs) {
                return false;
            }
        }

        return true;
    }

    /** JSON and multipart alternatives of the same referenced object schema. */
    private function isSharedJsonMultipartSchema(RequestRepresentation $first): bool
    {
        return RawNode::isBareComponentReference($first->schema)
            && $first->resolvedType() === 'object'
            && ($first->resolvedSchema[OpenApi::NULLABLE] ?? false) !== true
            && !RawNode::targetsReference($first->schema, $this->context->raw)
            && !isset($first->resolvedSchema[OpenApi::ENUM])
            && $this->context->config->generateFromArray;
    }

    private function isRawMultipartPair(RequestRepresentation $multipart, RequestRepresentation $sdp): bool
    {
        return !$multipart->unsupported && !$sdp->unsupported
            && RawNode::isBareComponentReference($multipart->schema)
            && $multipart->resolvedType() === 'object'
            && ($multipart->resolvedSchema[OpenApi::NULLABLE] ?? false) !== true
            && !isset($multipart->resolvedSchema[OpenApi::ENUM])
            && !RawNode::targetsReference($multipart->schema, $this->context->raw)
            && ($sdp->schema[OpenApi::TYPE] ?? null) === 'string'
            && array_diff(array_keys($sdp->schema), self::PLAIN_STRING_KEYWORDS) === []
            && !$sdp->hasMediaEncoding()
            && $this->context->target->mapsModels();
    }

    /** JSON and multipart alternatives with different, separately mapped object schemas. */
    private function isDistinctJsonMultipartPair(RequestRepresentation $json, RequestRepresentation $multipart): bool
    {
        $raw = $this->context->raw;
        $schemas = $this->context->multipartSchemas;
        $validatedChoices = $this->validatesMultipartChoices();
        $allowOpen = $this->context->target->supportsTypedSelectors()
            && ($schemas->multipartHasBinaryObjectChoice($multipart->schema, $raw)
                || ($validatedChoices && $schemas->multipartHasRepeatedBinaryChoice($multipart->schema, $raw)));
        $supportsJsonObject = $allowOpen
            ? $this->context->distinctJson->supportsDistinctJsonObjectSchema($json->resolvedSchema, $raw, $validatedChoices)
            : $this->context->multipartJson->supportsMultipartJsonObject($json->resolvedSchema);

        return !$json->unsupported && !$multipart->unsupported
            && $json->schema !== $multipart->schema
            && !$json->hasMediaEncoding()
            && $supportsJsonObject
            && $schemas->supportsMultipartObjectSelector($multipart->schema, $raw, $allowOpen)
            && $this->context->target->mapsModels()
            && $this->isReferencedSchema($json)
            && $this->isReferencedSchema($multipart)
            && $this->isPlainObject($json)
            && !$this->hasReadOnlyField($multipart);
    }

    private function validatesMultipartChoices(): bool
    {
        $target = $this->context->target;

        return $target->supportsTypedSelectors()
            && $target->parsesMultipartFields()
            && $target->usesNativeSentinelValidation()
            && $target->validatesRequests()
            && $target->rejectsUnknownEnums();
    }

    private function isReferencedSchema(RequestRepresentation $representation): bool
    {
        return RawNode::isBareComponentReference($representation->schema)
            && !RawNode::targetsReference($representation->schema, $this->context->raw);
    }

    private function isPlainObject(RequestRepresentation $representation): bool
    {
        $schema = $representation->resolvedSchema;
        foreach (self::COMPOSITION_KEYWORDS as $keyword) {
            if (isset($schema[$keyword])) {
                return false;
            }
        }

        return $representation->resolvedType() === 'object'
            && ($schema[OpenApi::NULLABLE] ?? false) === false
            && array_diff(array_keys($schema), self::PLAIN_OBJECT_KEYWORDS) === [];
    }

    private function hasReadOnlyField(RequestRepresentation $multipart): bool
    {
        $raw = $this->context->raw;
        foreach ($this->context->multipartSchemas->multipartObjectProperties($multipart->schema, $raw) ?? [] as $property) {
            if (is_array($property) && (($property[OpenApi::READ_ONLY] ?? false) !== false
                || (RawNode::resolveLocalSchema($property, $raw)[OpenApi::READ_ONLY] ?? false) !== false)
            ) {
                return true;
            }
        }

        return false;
    }
}
