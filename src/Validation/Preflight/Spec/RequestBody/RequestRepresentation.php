<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;

/**
 * One request body media type, as needed to decide whether alternatives share a selector.
 */
final readonly class RequestRepresentation
{
    private const ENCODING_JSON = 'json';
    private const ENCODING_MULTIPART = 'multipart';
    private const ENCODING_FORM = 'form';
    private const ENCODING_RAW = 'raw';

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $resolvedSchema
     */
    public function __construct(
        public string $type,
        public array $schema,
        public array $resolvedSchema,
        public mixed $mediaEncoding,
        public bool $unsupported = false,
    ) {
    }

    public function withUnsupported(bool $unsupported): self
    {
        return new self($this->type, $this->schema, $this->resolvedSchema, $this->mediaEncoding, $unsupported);
    }

    public function encoding(): string
    {
        return match (true) {
            MediaTypeSyntax::isJson($this->type) => self::ENCODING_JSON,
            $this->type === MediaTypeSyntax::MULTIPART => self::ENCODING_MULTIPART,
            $this->type === MediaTypeSyntax::FORM_URL_ENCODED => self::ENCODING_FORM,
            default => self::ENCODING_RAW,
        };
    }

    public function isJson(): bool
    {
        return $this->encoding() === self::ENCODING_JSON;
    }

    public function hasMediaEncoding(): bool
    {
        return $this->mediaEncoding !== [];
    }

    public function resolvedType(): mixed
    {
        return $this->resolvedSchema[OpenApi::TYPE] ?? null;
    }
}
