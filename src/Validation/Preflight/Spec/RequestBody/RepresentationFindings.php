<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

/**
 * Collects why one request media type has no generated body encoder.
 */
final class RepresentationFindings
{
    private const JSON_SCALAR_HINT = 'Nullable scalar parts require JSON encoding, a PHP-safe field name, native validation, and sentinel presence. Bounds and enums require request validation; referenced enums require strict unknown-value handling.';
    private const SCALAR_ARRAY_HINT = 'Use bracketed multipart arrays, or opt into Symfony raw multipart parsing with sentinel presence and PHP-safe field names.';
    private const DEFAULT_HINT = 'Use a string raw body, a multipart object, JSON, or a form-urlencoded object of scalar fields and scalar arrays.';

    private bool $unsupported = false;
    private bool $multipartJsonScalar = false;
    private bool $multipartScalarArray = false;

    public function markUnsupported(): void
    {
        $this->unsupported = true;
    }

    public function markUnsupportedJsonScalar(): void
    {
        $this->unsupported = true;
        $this->multipartJsonScalar = true;
    }

    public function markUnsupportedScalarArray(): void
    {
        $this->unsupported = true;
        $this->multipartScalarArray = true;
    }

    public function isUnsupported(): bool
    {
        return $this->unsupported;
    }

    public function hint(): string
    {
        if ($this->multipartJsonScalar) {
            return self::JSON_SCALAR_HINT;
        }

        return $this->multipartScalarArray ? self::SCALAR_ARRAY_HINT : self::DEFAULT_HINT;
    }
}
