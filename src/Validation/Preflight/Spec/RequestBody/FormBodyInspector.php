<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\FormUrlEncodedRules;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;

/**
 * Checks an application/x-www-form-urlencoded body and its encoding map.
 */
final readonly class FormBodyInspector
{
    private const SUPPORTED_OPTIONS = [OpenApi::STYLE, OpenApi::EXPLODE, OpenApi::ALLOW_RESERVED];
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
        $encoding = is_array($media[OpenApi::ENCODING] ?? null) ? $media[OpenApi::ENCODING] : [];
        if (!$this->rules->supportsFormUrlEncodedSchema($schema, $this->raw, $encoding)) {
            $findings->markUnsupported();
        }
        foreach ($encoding as $field => $fieldEncoding) {
            $property = $resolvedSchema[OpenApi::PROPERTIES][$field] ?? null;
            if (!is_array($property) || !is_array($fieldEncoding) || !$this->hasSupportedOptions($fieldEncoding)) {
                $findings->markUnsupported();

                continue;
            }
            $isArray = (RawNode::resolveLocalSchema($property, $this->raw)[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY;
            $style = $fieldEncoding[OpenApi::STYLE] ?? self::FORM_STYLE;
            if ($isArray && ($fieldEncoding[OpenApi::EXPLODE] ?? true) !== true) {
                $findings->markUnsupported();
            }
        }
    }

    /** @param array<mixed> $fieldEncoding */
    private function hasSupportedOptions(array $fieldEncoding): bool
    {
        return array_diff(array_keys($fieldEncoding), self::SUPPORTED_OPTIONS) === []
            && (!isset($fieldEncoding[OpenApi::STYLE]) || in_array($fieldEncoding[OpenApi::STYLE], [self::FORM_STYLE, 'deepObject'], true));
    }
}
