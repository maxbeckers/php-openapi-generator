<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;

/**
 * Checks a multipart/form-data body: its object schema, every field and the encoding map.
 */
final readonly class MultipartBodyInspector
{
    private const ARRAY_STYLE = 'x-php-multipart-array';

    private MultipartFieldInspector $fields;
    private MultipartEncodingInspector $encoding;

    public function __construct(private SpecValidationContext $context)
    {
        $this->fields = new MultipartFieldInspector($context);
        $this->encoding = new MultipartEncodingInspector($context->multipartSchemas, $context->raw);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $media
     */
    public function inspect(array $schema, array $media, RepresentationFindings $findings): void
    {
        $properties = $this->context->multipartSchemas->multipartObjectProperties($schema, $this->context->raw);
        if ($properties === null) {
            $findings->markUnsupported();
            $properties = [];
        }
        $requiresPhpSafeNames = $this->usesRawMultipart($properties);
        foreach ($properties as $name => $property) {
            if (!is_array($property)) {
                continue;
            }
            $field = $this->field($name, $property, $media[OpenApi::ENCODING][$name] ?? []);
            if ($requiresPhpSafeNames && !$field->hasPhpSafeName()) {
                $findings->markUnsupported();
            }
            $this->fields->inspect($field, $schema, $findings);
        }
        $this->encoding->inspect(is_array($media[OpenApi::ENCODING] ?? null) ? $media[OpenApi::ENCODING] : [], $properties, $findings);
    }

    /** @param array<string, mixed> $property */
    private function field(int|string $name, array $property, mixed $encoding): MultipartField
    {
        $unwrapped = $this->context->multipartSchemas->unwrapMultipartObjectReference($property, $this->context->raw);

        return new MultipartField($name, $property, $unwrapped, RawNode::resolveLocalSchema($unwrapped, $this->context->raw), $encoding);
    }

    /**
     * Raw multipart parsing kicks in when any field needs it; then every field name must be PHP-safe.
     *
     * @param array<int|string, mixed> $properties
     */
    private function usesRawMultipart(array $properties): bool
    {
        if (!$this->context->target->isRawMultipartServer()) {
            return false;
        }
        foreach ($properties as $property) {
            if (is_array($property) && $this->needsRawMultipart($property)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $property */
    private function needsRawMultipart(array $property): bool
    {
        $raw = $this->context->raw;
        $schemas = $this->context->multipartSchemas;
        if ($this->context->config->assumeBracketedMultipartObjects
            && $this->context->multipartJson->supportsBracketedMultipartObject($property, $raw)
        ) {
            return true;
        }
        $resolved = RawNode::resolveLocalSchema($schemas->unwrapMultipartObjectReference($property, $raw), $raw);
        if ($schemas->supportsMultipartBinaryFileChoice($resolved, true) && isset($resolved[OpenApi::ANY_OF])) {
            return true;
        }

        return ($resolved[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY
            && ($resolved[self::ARRAY_STYLE] ?? null) === null
            && $this->context->target->usesSentinelPresence()
            && (RawNode::resolveLocalSchema($resolved[OpenApi::ITEMS] ?? [], $raw)[OpenApi::FORMAT] ?? null) !== 'binary';
    }
}
