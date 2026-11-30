<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

/**
 * A single resolved parameter (path/query/header/cookie) ready for template rendering.
 */
readonly class ParameterContext
{
    /**
     * @param string $name PHP parameter name (camelCase)
     * @param string $wireName Original OAS parameter name
     * @param string $phpType PHP type string; generated classes are fully qualified, builtin classes start with "\"
     * @param bool $required
     * @param string $in 'path' | 'query' | 'header' | 'cookie'
     * @param string|null $description
     * @param string $style OAS serialization style (form, simple, spaceDelimited, ...)
     * @param bool $explode OAS explode flag
     * @param string|null $docType PHPDoc type for array parameters, e.g. list<string>
     * @param string|null $format 'date' or 'date-time' for date parameters
     * @param string $valueType Scalar value type used for (de)serialization: string, int, float, bool, date,
     *                               date-time, or an enum FQCN; for arrays this is the item type
     * @param bool $deprecated
     * @param bool $isObject
     * @param bool $allowReserved
     * @param array<string, string> $objectFieldTypes
     * @param bool $isBooleanEnum
     * @param array{minProperties: int|null, maxProperties: int|null, minKeyLength: int|null, maxKeyLength: int|null, minValueLength: int|null, maxValueLength: int|null}|null $queryMapBounds
     * @param bool $nullableDeepObject
     * @param string|null $unsetValueType
     * @param bool $multiSegment Whether the path value consists of slash-separated segments
     */
    public function __construct(
        public string  $name,
        public string  $wireName,
        public string  $phpType,
        public bool    $required,
        public string  $in,
        public ?string $description,
        public string  $style = 'form',
        public bool    $explode = true,
        public ?string $docType = null,
        public ?string $format = null,
        public string  $valueType = 'string',
        public bool    $deprecated = false,
        public bool    $isObject = false,
        public bool    $allowReserved = false,
        public array   $objectFieldTypes = [],
        public bool    $isBooleanEnum = false,
        public ?array  $queryMapBounds = null,
        public bool    $nullableDeepObject = false,
        public ?string $unsetValueType = null,
        public bool    $multiSegment = false,
    )
    {
    }

    /**
     * PHP type for method signatures, using the short class name for generated types.
     */
    public function signatureType(): string
    {
        $nullable = str_starts_with($this->phpType, '?') || str_ends_with($this->phpType, '|null');
        $type = trim($this->phpType, '?');
        if (str_ends_with($type, '|null')) {
            $type = substr($type, 0, -5);
        }

        $types = array_map(static function (string $member): string {
            if (str_starts_with($member, '\\')) {
                return $member;
            }
            $parts = explode('\\', $member);

            return (string)end($parts);
        }, explode('|', $type));
        $signature = implode('|', array_values(array_unique($types)));

        if (!$nullable) {
            return $this->nullableDeepObject ? $signature . '|UnsetValue' : $signature;
        }

        if ($this->nullableDeepObject) {
            return $signature . '|null|UnsetValue';
        }

        return str_contains($signature, '|') ? $signature . '|null' : '?' . $signature;
    }

    public function isArray(): bool
    {
        return trim($this->phpType, '?') === 'array';
    }

    /**
     * Fully-qualified class name that must be imported, or null for builtin types.
     */
    public function importType(): ?string
    {
        $types = $this->importTypes();

        return $types[0] ?? null;
    }

    /**
     * Fully-qualified class names that must be imported, or an empty list for builtin types.
     *
     * @return list<string>
     */
    public function importTypes(): array
    {
        $types = explode('|', trim($this->phpType, '?'));
        $imports = [];
        foreach ($types as $type) {
            if (str_starts_with($type, '\\')) {
                continue;
            }
            if (str_ends_with($type, '|null') || $type === 'null' || str_ends_with($type, '[]')) {
                continue;
            }
            if (str_contains($type, '\\')) {
                $imports[] = $type;
            }
        }
        if ($imports === [] && str_contains($this->valueType, '\\')) {
            $imports[] = $this->valueType;
        }
        if ($this->nullableDeepObject && $this->unsetValueType !== null) {
            $imports[] = $this->unsetValueType;
        }

        return array_values(array_unique($imports));
    }

    /**
     * PHP expression that yields the wire-ready value of this parameter (formats dates; other values unchanged).
     */
    public function wireValueExpression(?bool $nullsafe = null): string
    {
        $variable = '$' . $this->name;
        $pattern = match ($this->format) {
            'date' => "'Y-m-d'",
            'date-time' => '\DateTimeInterface::RFC3339',
            default => null,
        };

        if ($pattern === null || $this->isArray()) {
            return $variable;
        }

        return $variable . (($nullsafe ?? !$this->required) ? '?->' : '->') . 'format(' . $pattern . ')';
    }

    /**
     * Delimiter used between array items on the wire for non-exploded parameters.
     */
    public function arrayDelimiter(): string
    {
        return match ($this->style) {
            'spaceDelimited' => ' ',
            'pipeDelimited' => '|',
            default => ',',
        };
    }

    /**
     * Whether an array query parameter is sent as repeated name=value pairs.
     */
    public function isMultiValueQuery(): bool
    {
        return $this->in === 'query' && $this->isArray() && ($this->style === 'form' || $this->style === 'deepObject') && $this->explode;
    }

    /**
     * Short class name of an enum value type, or null for scalar value types.
     */
    public function shortValueType(): ?string
    {
        if (!str_contains($this->valueType, '\\')) {
            return null;
        }

        $parts = explode('\\', $this->valueType);

        return end($parts);
    }

    public function objectClass(): ?string
    {
        $type = str_replace('|null', '', trim($this->phpType, '?'));

        return str_contains($type, '\\') ? $type : null;
    }
}
