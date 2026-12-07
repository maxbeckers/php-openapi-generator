<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

final readonly class ParameterShape
{
    private function __construct(public bool $isArray, public bool $isObject)
    {
    }

    /** @param array<string, mixed> $schema */
    public static function of(array $schema): self
    {
        $types = $schema['type'] ?? null;
        $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);

        return new self(
            in_array('array', $types, true),
            in_array('object', $types, true) || isset($schema['properties']) || array_key_exists('additionalProperties', $schema),
        );
    }

    public function label(): string
    {
        return $this->isObject ? 'object' : ($this->isArray ? 'array' : 'scalar');
    }
}
