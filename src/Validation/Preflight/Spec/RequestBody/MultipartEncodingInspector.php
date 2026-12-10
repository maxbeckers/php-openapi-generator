<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MultipartSchemaRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Checks the `encoding` map of a multipart media type against the fields it describes.
 */
final readonly class MultipartEncodingInspector
{
    private const SUPPORTED_OPTIONS = ['contentType', 'style', 'explode'];
    private const FORM_STYLE = 'form';

    /** @param array<string, mixed> $raw */
    public function __construct(private MultipartSchemaRules $multipartSchemas, private array $raw)
    {
    }

    /**
     * @param array<mixed>                   $encoding
     * @param array<int|string, mixed> $properties
     */
    public function inspect(array $encoding, array $properties, RepresentationFindings $findings): void
    {
        foreach ($encoding as $field => $fieldEncoding) {
            if (!array_key_exists($field, $properties)) {
                $findings->markUnsupported();
            }
            if (is_array($fieldEncoding) && !$this->supportsFieldEncoding($fieldEncoding, $properties[$field] ?? [])) {
                $findings->markUnsupported();
            }
        }
    }

    /** @param array<mixed> $fieldEncoding */
    private function supportsFieldEncoding(array $fieldEncoding, mixed $property): bool
    {
        $property = is_array($property) ? $property : [];
        $fieldSchema = RawNode::resolveLocalSchema($this->multipartSchemas->unwrapMultipartObjectReference($property, $this->raw), $this->raw);

        return array_diff(array_keys($fieldEncoding), self::SUPPORTED_OPTIONS) === []
            && $this->hasValidContentType($fieldEncoding)
            && (($fieldSchema['type'] ?? null) !== 'object' || $this->isPlainJsonEncoding($fieldEncoding))
            && (!isset($fieldEncoding['style']) || $fieldEncoding['style'] === self::FORM_STYLE)
            && (($fieldEncoding['explode'] ?? true) !== false || ($property['type'] ?? null) !== 'array');
    }

    /** @param array<mixed> $fieldEncoding */
    private function hasValidContentType(array $fieldEncoding): bool
    {
        return !isset($fieldEncoding['contentType'])
            || (is_string($fieldEncoding['contentType']) && MediaTypeSyntax::isValidHeaderValue($fieldEncoding['contentType']));
    }

    /**
     * Object parts are only sent as JSON, without form serialization options.
     *
     * @param array<mixed> $fieldEncoding
     */
    private function isPlainJsonEncoding(array $fieldEncoding): bool
    {
        $contentType = $fieldEncoding['contentType'] ?? null;

        return (!isset($fieldEncoding['contentType'])
                || (is_string($contentType) && strtolower(trim($contentType)) === MediaTypeSyntax::JSON))
            && !array_key_exists('style', $fieldEncoding)
            && !array_key_exists('explode', $fieldEncoding);
    }
}
