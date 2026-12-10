<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

/**
 * A single resolved parameter (path/query/header/cookie) ready for template rendering.
 */
final readonly class ParameterContext
{
    public function __construct(
        public ParameterIdentity $identity,
        public ParameterType $type,
        public ParameterSerialization $serialization,
        public ParameterConstraints $constraints,
    ) {
    }

    /**
     * PHP type for method signatures, using the short class name for generated types.
     */
    public function signatureType(): string
    {
        $nullable = str_starts_with($this->type->phpType, '?') || str_ends_with($this->type->phpType, '|null');
        $type = trim($this->type->phpType, '?');
        if (str_ends_with($type, '|null')) {
            $type = substr($type, 0, -5);
        }

        $types = array_map(static function (string $member): string {
            if (str_starts_with($member, '\\')) {
                return $member;
            }
            $parts = explode('\\', $member);

            return (string) end($parts);
        }, explode('|', $type));
        $signature = implode('|', array_values(array_unique($types)));

        if (!$nullable) {
            return $this->constraints->nullableDeepObject ? $signature . '|UnsetValue' : $signature;
        }

        if ($this->constraints->nullableDeepObject) {
            return $signature . '|null|UnsetValue';
        }

        return str_contains($signature, '|') ? $signature . '|null' : '?' . $signature;
    }

    public function isArray(): bool
    {
        return trim($this->type->phpType, '?') === 'array';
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
        $types = explode('|', trim($this->type->phpType, '?'));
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
        if ($imports === [] && str_contains($this->type->valueType, '\\')) {
            $imports[] = $this->type->valueType;
        }
        if ($this->constraints->nullableDeepObject && $this->type->unsetValueType !== null) {
            $imports[] = $this->type->unsetValueType;
        }

        return array_values(array_unique($imports));
    }

    /**
     * PHP expression that yields the wire-ready value of this parameter (formats dates; other values unchanged).
     */
    public function wireValueExpression(?bool $nullsafe = null): string
    {
        $variable = '$' . $this->identity->name;
        $pattern = match ($this->type->format) {
            'date' => "'Y-m-d'",
            'date-time' => '\DateTimeInterface::RFC3339',
            default => null,
        };

        if ($pattern === null || $this->isArray()) {
            return $variable;
        }

        return $variable . (($nullsafe ?? !$this->constraints->required) ? '?->' : '->') . 'format(' . $pattern . ')';
    }

    /**
     * Delimiter used between array items on the wire for non-exploded parameters.
     */
    public function arrayDelimiter(): string
    {
        return match ($this->serialization->style) {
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
        return $this->identity->in === 'query' && $this->isArray() && ($this->serialization->style === 'form' || $this->serialization->style === 'deepObject') && $this->serialization->explode;
    }

    /**
     * Short class name of an enum value type, or null for scalar value types.
     */
    public function shortValueType(): ?string
    {
        if (!str_contains($this->type->valueType, '\\')) {
            return null;
        }

        $parts = explode('\\', $this->type->valueType);

        return end($parts);
    }

    public function objectClass(): ?string
    {
        $type = str_replace('|null', '', trim($this->type->phpType, '?'));

        return str_contains($type, '\\') ? $type : null;
    }
}
