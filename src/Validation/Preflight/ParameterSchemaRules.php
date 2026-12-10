<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

final class ParameterSchemaRules
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     *
     * @return array<string, mixed>
     */
    public function resolveParameterSchema(array $schema, array $componentSchemas, int $depth = 0): array
    {
        if ($depth >= 16 || !isset($schema['$ref']) || !is_string($schema['$ref'])) {
            return $schema;
        }

        if (preg_match('~^#/components/schemas/([^/]+)$~', $schema['$ref'], $matches) !== 1) {
            return $schema;
        }

        $name = rawurldecode(str_replace(['~1', '~0'], ['/', '~'], $matches[1]));
        $target = $componentSchemas[$name] ?? null;
        if (!is_array($target)) {
            return $schema;
        }

        return $this->resolveParameterSchema($target, $componentSchemas, $depth + 1);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    public function hasFlatObjectProperties(array $schema, array $componentSchemas): bool
    {
        if (($schema['properties'] ?? []) === []
            || (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== false)
        ) {
            return false;
        }

        foreach ($schema['properties'] as $property) {
            if (!is_array($property)) {
                return false;
            }
            if (!$this->isScalarParameterSchema($property, $componentSchemas)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $schema */
    public function supportsStringQueryMap(array $schema): bool
    {
        $value = $schema['additionalProperties'] ?? null;
        $keys = $schema['propertyNames'] ?? ['type' => 'string', 'minLength' => 0];
        $types = $schema['type'] ?? null;
        $objectTypes = $types === 'object' || (is_array($types)
            && in_array('null', $types, true)
            && array_values(array_unique(array_diff($types, ['null']))) === ['object']);
        if (!$objectTypes
            || ($schema['properties'] ?? []) !== []
            || !is_array($value) || ($value['type'] ?? null) !== 'string'
            || !is_array($keys) || ($keys['type'] ?? null) !== 'string'
            || array_diff(array_keys($schema), ['type', 'additionalProperties', 'propertyNames', 'minProperties', 'maxProperties', 'description', 'title', 'example', 'examples', 'deprecated']) !== []
            || array_diff(array_keys($value), ['type', 'minLength', 'maxLength', 'description', 'title']) !== []
            || array_diff(array_keys($keys), ['type', 'minLength', 'maxLength', 'description', 'title']) !== []
        ) {
            return false;
        }

        foreach ([[$schema, 'minProperties', 'maxProperties'], [$keys, 'minLength', 'maxLength'], [$value, 'minLength', 'maxLength']] as [$bounds, $min, $max]) {
            foreach ([$min, $max] as $bound) {
                if (array_key_exists($bound, $bounds) && (!is_int($bounds[$bound]) || $bounds[$bound] < 0)) {
                    return false;
                }
            }
            if (isset($bounds[$min], $bounds[$max]) && $bounds[$min] > $bounds[$max]) {
                return false;
            }
        }

        if (($schema['minProperties'] ?? 0) !== 0) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    public function isScalarParameterSchema(array $schema, array $componentSchemas, int $depth = 0): bool
    {
        if ($depth >= 16) {
            return false;
        }
        $schema = $this->resolveParameterSchema($schema, $componentSchemas, $depth);
        if (isset($schema['$ref']) || isset($schema['properties']) || array_key_exists('additionalProperties', $schema)) {
            return false;
        }
        $types = $schema['type'] ?? null;
        $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);

        return $types === [] || count(array_diff($types, ['string', 'integer', 'number', 'boolean', 'null'])) === 0;
    }
}
