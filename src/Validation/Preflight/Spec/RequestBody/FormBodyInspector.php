<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\FormUrlEncodedRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Checks an application/x-www-form-urlencoded body and its encoding map.
 */
final readonly class FormBodyInspector
{
    private const SUPPORTED_OPTIONS = ['style', 'explode', 'allowReserved'];
    private const FORM_STYLE = 'form';

    private FormUrlEncodedRules $rules;

    /** @param array<string, mixed> $raw */
    public function __construct(private array $raw)
    {
        $this->rules = new FormUrlEncodedRules();
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $resolvedSchema
     * @param array<string, mixed> $media
     */
    public function inspect(array $schema, array $resolvedSchema, array $media, RepresentationFindings $findings): void
    {
        if (!$this->rules->supportsFormUrlEncodedSchema($schema, $this->raw)) {
            $findings->markUnsupported();
        }
        $encoding = is_array($media['encoding'] ?? null) ? $media['encoding'] : [];
        foreach ($encoding as $field => $fieldEncoding) {
            $property = $resolvedSchema['properties'][$field] ?? null;
            if (!is_array($property) || !is_array($fieldEncoding) || !$this->hasSupportedOptions($fieldEncoding)) {
                $findings->markUnsupported();

                continue;
            }
            $isArray = (RawNode::resolveLocalSchema($property, $this->raw)['type'] ?? null) === 'array';
            if ($isArray && ($fieldEncoding['explode'] ?? true) !== true) {
                $findings->markUnsupported();
            }
        }
    }

    /** @param array<mixed> $fieldEncoding */
    private function hasSupportedOptions(array $fieldEncoding): bool
    {
        return array_diff(array_keys($fieldEncoding), self::SUPPORTED_OPTIONS) === []
            && (!isset($fieldEncoding['style']) || $fieldEncoding['style'] === self::FORM_STYLE);
    }
}
