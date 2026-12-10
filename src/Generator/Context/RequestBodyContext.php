<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

readonly class RequestBodyContext
{
    /**
     * @param list<string> $contentTypes
     * @param array<string, MultipartField> $multipartFields
     * @param array<string, FormField> $formFields
     * @param list<string> $jsonFields
     */
    public function __construct(
        public ?string $type,
        public bool $required,
        public ?string $contentType,
        public array $contentTypes,
        public string $mediaTypeParameterName,
        public string $multipartFilesParameterName,
        public string $encoding,
        public array $multipartFields,
        public array $formFields,
        public array $jsonFields,
        public bool $isEnum,
        public bool $multipartAllowsAdditionalProperties,
        public bool $jsonAllowsAdditionalProperties,
        public bool $allowsNull,
        public bool $requiresJsonObject,
        public bool $multipartTypeCheckRequired,
        public bool $jsonTypeCheckRequired,
    ) {
    }

    public function hasMultipartFiles(): bool
    {
        foreach ($this->multipartFields as $field) {
            if ($field->binary) {
                return true;
            }
        }

        return false;
    }


    public function multipartRequestModelType(): string
    {
        return explode('|', $this->type ?? '')[0];
    }


    public function jsonRequestModelType(): string
    {
        return explode('|', $this->type ?? '')[1] ?? '';
    }


    /**
     * PHP type for an operation body parameter, using short class names.
     */
    public function requestBodySignatureType(): string
    {
        if ($this->type === null) {
            return '';
        }

        $types = array_map(static function (string $type): string {
            if (str_ends_with($type, '[]')) {
                return 'array';
            }

            $parts = explode('\\', $type);

            return (string) end($parts);
        }, explode('|', $this->type));
        $type = implode('|', array_values(array_unique($types)));

        if ($this->required || $type === 'mixed' || $type === 'null' || in_array('null', $types, true)) {
            return $type;
        }

        return str_contains($type, '|') ? $type . '|null' : '?' . $type;
    }


    public function requestBodyIsModel(): bool
    {
        return $this->type !== null
            && str_contains($this->type, '\\')
            && !str_contains($this->type, '|')
            && !str_ends_with($this->type, '[]');
    }


    public function requestBodyDocType(): ?string
    {
        if ($this->type === null || (!str_contains($this->type, '[]') && !in_array('array', explode('|', $this->type), true))) {
            return null;
        }
        $types = array_map(static function (string $type): string {
            if ($type === 'array') {
                return 'array<array-key, mixed>';
            }
            if (str_ends_with($type, '[]')) {
                $item = substr($type, 0, -2);

                return 'list<' . (str_contains($item, '\\') ? '\\' : '') . $item . '>';
            }

            return (str_contains($type, '\\') ? '\\' : '') . $type;
        }, explode('|', $this->type));
        if (!$this->required && !in_array('null', $types, true)) {
            $types[] = 'null';
        }

        return implode('|', $types);
    }


    public function requestBodyWireExpression(bool $nullable = false, bool $json = false): string
    {
        $method = $json ? 'toRequestJsonValue()' : 'toRequestArray()';
        if ($this->requestBodyIsModel()) {
            return '$body' . ($nullable ? '?->' : '->') . $method;
        }

        if ($this->type !== null && str_ends_with($this->type, '[]') && str_contains($this->type, '\\')) {
            $expression = 'array_map(static fn($item) => $item->' . $method . ', $body)';

            return $nullable ? '$body !== null ? ' . $expression . ' : null' : $expression;
        }

        return '$body';
    }

}
