<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\SpecValidationContext;

/**
 * Multipart arrays are sent as repeated parts: bracketed (`field[]`) or, with raw multipart parsing, plain repeats.
 */
final readonly class MultipartArrayFieldRules
{
    private const ARRAY_STYLE = 'x-php-multipart-array';
    private const BRACKETED = 'bracketed';
    private const MIN_ITEMS = 1;

    public function __construct(private SpecValidationContext $context)
    {
    }

    public function inspect(MultipartField $field, RepresentationFindings $findings): void
    {
        $items = RawNode::resolveLocalSchema($field->resolved[OpenApi::ITEMS] ?? [], $this->context->raw);
        if (($items[OpenApi::FORMAT] ?? null) === 'binary') {
            $this->inspectFileArray($field, $items, $findings);

            return;
        }
        if (!$this->supportsScalarArray($field, $items)) {
            $findings->markUnsupportedScalarArray();
        }
    }

    /** @param array<string, mixed> $items */
    private function inspectFileArray(MultipartField $field, array $items, RepresentationFindings $findings): void
    {
        if (($items[OpenApi::TYPE] ?? null) !== 'string'
            || !$this->isBracketed($field)
            || !$this->isValidBracketedArray($field, $items)
        ) {
            $findings->markUnsupported();
        }
    }

    /** @param array<string, mixed> $items */
    private function supportsScalarArray(MultipartField $field, array $items): bool
    {
        if ($this->isBracketed($field)) {
            return $this->isValidBracketedArray($field, $items);
        }
        if (array_key_exists(self::ARRAY_STYLE, $field->resolved)) {
            return false;
        }

        return !$this->context->target->isServer() || $this->isRawScalarArray($field, $items);
    }

    /** @param array<string, mixed> $items */
    private function isRawScalarArray(MultipartField $field, array $items): bool
    {
        $target = $this->context->target;

        return $target->supportsRawScalarArrays()
            && $target->usesSentinelPresence()
            && !$field->isReference()
            && $field->hasPhpSafeName()
            && ($items[OpenApi::NULLABLE] ?? false) === false
            && ($field->resolved[OpenApi::NULLABLE] ?? false) === false
            && $target->mapsModels();
    }

    private function isBracketed(MultipartField $field): bool
    {
        return ($field->resolved[self::ARRAY_STYLE] ?? null) === self::BRACKETED;
    }

    /** @param array<string, mixed> $items */
    private function isValidBracketedArray(MultipartField $field, array $items): bool
    {
        $minItems = $field->resolved[OpenApi::MIN_ITEMS] ?? null;

        return ($items[OpenApi::NULLABLE] ?? false) === false
            && ($field->resolved[OpenApi::NULLABLE] ?? false) === false
            && !$field->isReference()
            && $field->hasPhpSafeName()
            && !array_key_exists(OpenApi::DEFAULT, $field->resolved)
            && is_int($minItems)
            && $minItems >= self::MIN_ITEMS
            && $this->context->target->mapsModels();
    }
}
