<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec\RequestBody;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;
use MaxBeckers\OpenApiGenerator\Validation\Preflight\PhpIdentifier;

/**
 * One property of a multipart request object together with its part encoding.
 */
final readonly class MultipartField
{
    /**
     * @param array<string, mixed> $property  the property as declared
     * @param array<string, mixed> $unwrapped the property with object references unwrapped
     * @param array<string, mixed> $resolved  the unwrapped property with local references resolved
     */
    public function __construct(
        public int|string $name,
        public array $property,
        public array $unwrapped,
        public array $resolved,
        public mixed $encoding,
    ) {
    }

    public function withEncoding(mixed $encoding): self
    {
        return new self($this->name, $this->property, $this->unwrapped, $this->resolved, $encoding);
    }

    public function hasPhpSafeName(): bool
    {
        return PhpIdentifier::isValid($this->name);
    }

    public function hasDefaultEncoding(): bool
    {
        return $this->encoding === [];
    }

    public function isReference(): bool
    {
        return isset($this->property[OpenApi::REF]);
    }

    public function resolvedType(): mixed
    {
        return $this->resolved[OpenApi::TYPE] ?? null;
    }

    public function partContentType(): string
    {
        return is_array($this->encoding) && is_string($this->encoding['contentType'] ?? null)
            ? MediaTypeSyntax::essence($this->encoding['contentType'])
            : '';
    }

    public function isJsonPart(): bool
    {
        return MediaTypeSyntax::isJson($this->partContentType());
    }
}
