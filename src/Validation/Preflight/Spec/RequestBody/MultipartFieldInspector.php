<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Loader\OpenScalarObject;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;

/**
 * Decides whether one multipart field has a generated part encoder.
 */
final readonly class MultipartFieldInspector
{
    private const JSON_ENCODING = ['contentType' => MediaTypeSyntax::JSON];
    private const SCALAR_TYPES = ['string', 'integer', 'number', 'boolean'];
    private const NON_OBJECT_TYPES = ['string', 'integer', 'number', 'boolean', 'array'];

    private MultipartArrayFieldRules $arrayRules;

    public function __construct(private SpecValidationContext $context)
    {
        $this->arrayRules = new MultipartArrayFieldRules($context);
    }

    /** @param array<string, mixed> $bodySchema */
    public function inspect(MultipartField $field, array $bodySchema, RepresentationFindings $findings): void
    {
        if ($this->supportsDeepObjectField($field)) {
            return;
        }
        if ($this->isAssumedJsonObject($field)) {
            return;
        }
        $candidate = JsonScalarCandidate::of($field->property, $this->context->raw, $this->context->supportsOpenApi30Nullable);
        $field = $this->withAssumedJsonScalarEncoding($field, $candidate);
        if ($this->isJsonScalar($field, $candidate, $bodySchema)) {
            return;
        }
        if ($this->isNullableOrJsonScalarPart($field)) {
            $findings->markUnsupportedJsonScalar();
        }
        if ($this->isSupportedChoice($field)) {
            return;
        }
        if ($field->resolvedType() === 'object') {
            $this->inspectObject($field, $findings);

            return;
        }
        $this->inspectScalar($field, $findings);
    }

    private function supportsDeepObjectField(MultipartField $field): bool
    {
        if (!is_array($field->encoding) || ($field->encoding[OpenApi::STYLE] ?? null) !== 'deepObject'
            || ($field->encoding[OpenApi::EXPLODE] ?? true) !== true
        ) {
            return false;
        }

        return $this->isDeepObjectValue($field->resolved);
    }

    /** @param array<string, mixed> $schema */
    private function isDeepObjectValue(array $schema): bool
    {
        $type = $schema[OpenApi::TYPE] ?? null;
        if ($type === 'array') {
            return is_array($schema[OpenApi::ITEMS] ?? null)
                && $this->isDeepObjectValue(RawNode::resolveLocalSchema($schema[OpenApi::ITEMS], $this->context->raw));
        }
        if ($type === 'object' || isset($schema[OpenApi::PROPERTIES])) {
            if (($schema[OpenApi::ADDITIONAL_PROPERTIES] ?? false) === true) {
                return false;
            }
            foreach ($schema[OpenApi::PROPERTIES] ?? [] as $property) {
                if (!is_array($property) || !$this->isDeepObjectValue(RawNode::resolveLocalSchema($property, $this->context->raw))) {
                    return false;
                }
            }
            $additionalProperties = $schema[OpenApi::ADDITIONAL_PROPERTIES] ?? false;

            return !is_array($additionalProperties)
                || $this->isDeepObjectValue(RawNode::resolveLocalSchema($additionalProperties, $this->context->raw));
        }

        if (isset($schema[OpenApi::ANY_OF])) {
            foreach ($schema[OpenApi::ANY_OF] as $branch) {
                if (!is_array($branch) || !$this->isDeepObjectValue(RawNode::resolveLocalSchema($branch, $this->context->raw))) {
                    return false;
                }
            }

            return $schema[OpenApi::ANY_OF] !== [];
        }

        return in_array($type, self::SCALAR_TYPES, true);
    }

    /** Bracketed objects and nullable string/object unions that the configuration opts into as JSON parts. */
    private function isAssumedJsonObject(MultipartField $field): bool
    {
        $config = $this->context->config;
        if (!$field->hasDefaultEncoding() || !$field->hasPhpSafeName() || !$this->context->target->validatesMultipartJson()) {
            return false;
        }
        $multipartJson = $this->context->multipartJson;

        return ($config->assumeBracketedMultipartObjects
                && $this->context->target->parsesMultipartFields()
                && $this->context->target->rejectsUnknownEnums()
                && $multipartJson->supportsBracketedMultipartObject($field->property, $this->context->raw))
            || ($config->assumeJsonMultipartNullableUnions
                && $multipartJson->supportsNullableMultipartStringObjectUnion($field->property, $this->context->raw));
    }

    private function withAssumedJsonScalarEncoding(MultipartField $field, JsonScalarCandidate $candidate): MultipartField
    {
        $assumesJson = $this->context->config->assumeJsonMultipartNullableScalars
            && $field->hasDefaultEncoding()
            && $this->context->multipartJson->supportsNullableMultipartJsonScalar($candidate->schema, self::JSON_ENCODING);

        return $assumesJson ? $field->withEncoding(self::JSON_ENCODING) : $field;
    }

    /** @param array<string, mixed> $bodySchema */
    private function isJsonScalar(MultipartField $field, JsonScalarCandidate $candidate, array $bodySchema): bool
    {
        $target = $this->context->target;
        $multipartJson = $this->context->multipartJson;
        $enumIsSafe = (!$field->isReference() && !$candidate->fromReferencedEnum)
            || !isset($candidate->schema[OpenApi::ENUM])
            || $target->rejectsUnknownEnums();
        $constraintsAreValidated = !$multipartJson->hasMultipartJsonScalarConstraints($candidate->schema)
            || $target->validatesRequests();

        return $multipartJson->supportsNullableMultipartJsonScalar($candidate->schema, $field->encoding)
            && $enumIsSafe
            && RawNode::isBareComponentReference($bodySchema)
            && $field->hasPhpSafeName()
            && $target->usesNativeSentinelValidation()
            && $constraintsAreValidated
            && $target->mapsModels();
    }

    private function isNullableOrJsonScalarPart(MultipartField $field): bool
    {
        $types = $field->resolved[OpenApi::TYPE] ?? [];
        $types = is_array($types) ? $types : [$types];

        return ($field->resolved[OpenApi::NULLABLE] ?? false) === true
            || in_array('null', $types, true)
            || ($field->isJsonPart() && in_array($field->resolvedType(), self::NON_OBJECT_TYPES, true));
    }

    private function isSupportedChoice(MultipartField $field): bool
    {
        $schemas = $this->context->multipartSchemas;
        $target = $this->context->target;
        if ($schemas->isRedundantMultipartScalarUnion($field->resolved)
            || $schemas->supportsMultipartBinaryFileChoice($field->resolved, $target->supportsMultipartFileChoices())
        ) {
            return true;
        }

        return $target->supportsTypedSelectors()
            && $schemas->supportsMultipartBinaryObjectChoice($field->resolved, $this->context->raw)
            && ($field->partContentType() === '' || $field->isJsonPart())
            && $target->mapsModels();
    }

    private function inspectObject(MultipartField $field, RepresentationFindings $findings): void
    {
        if ($this->declaresExactJsonContentType($field) && $this->hasSubclass($field)) {
            $findings->markUnsupported();

            return;
        }
        if (!$this->supportsObject($field)) {
            $findings->markUnsupported();
        }
    }

    private function hasSubclass(MultipartField $field): bool
    {
        return $this->context->multipartSchemas->multipartOpenObjectHasSubclass($field->unwrapped, $this->context->raw);
    }

    private function declaresExactJsonContentType(MultipartField $field): bool
    {
        return is_array($field->encoding)
            && strtolower(trim((string) ($field->encoding['contentType'] ?? ''))) === MediaTypeSyntax::JSON;
    }

    private function supportsObject(MultipartField $field): bool
    {
        $config = $this->context->config;
        $target = $this->context->target;
        $multipartJson = $this->context->multipartJson;
        if ($multipartJson->supportsExplicitMultipartJsonObject($field->unwrapped, $field->encoding, $this->context->raw, $config)) {
            return true;
        }

        return $target->mapsModels()
            && (($target->usesNativeSentinelValidation() && $multipartJson->supportsMultipartJsonObject($field->resolved))
                || ($config->generateConstructor && OpenScalarObject::matches($field->resolved) && !$this->hasSubclass($field)));
    }

    private function inspectScalar(MultipartField $field, RepresentationFindings $findings): void
    {
        $type = $field->resolvedType();
        if ($type === 'array') {
            $type = RawNode::resolveLocalSchema($field->resolved[OpenApi::ITEMS] ?? [], $this->context->raw)[OpenApi::TYPE] ?? null;
        }
        if (!in_array($type, self::SCALAR_TYPES, true)) {
            $findings->markUnsupported();
        }
        if ($field->resolvedType() === 'array') {
            $this->arrayRules->inspect($field, $findings);
        }
    }
}
