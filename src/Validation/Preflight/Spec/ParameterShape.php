<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight\Spec;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final readonly class ParameterShape
{
    private function __construct(public bool $isArray, public bool $isObject)
    {
    }

    /** @param array<string, mixed> $schema */
    public static function of(array $schema): self
    {
        $types = $schema[OpenApi::TYPE] ?? null;
        $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);
        $branches = is_array($schema[OpenApi::ANY_OF] ?? null) ? $schema[OpenApi::ANY_OF] : [];
        foreach ($branches as $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $branchShape = self::of($branch);
            $types[] = $branchShape->isArray ? 'array' : '';
            $types[] = $branchShape->isObject ? 'object' : '';
        }

        return new self(
            in_array('array', $types, true),
            in_array('object', $types, true) || isset($schema[OpenApi::PROPERTIES]) || array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $schema),
        );
    }

    public function label(): string
    {
        return $this->isObject ? 'object' : ($this->isArray ? 'array' : 'scalar');
    }
}
