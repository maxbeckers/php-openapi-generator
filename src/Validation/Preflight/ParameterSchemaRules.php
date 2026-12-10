<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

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
        if ($depth >= 16 || !isset($schema[OpenApi::REF]) || !is_string($schema[OpenApi::REF])) {
            return $schema;
        }

        if (preg_match('~^#/components/schemas/([^/]+)$~', $schema[OpenApi::REF], $matches) !== 1) {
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
        if (($schema[OpenApi::PROPERTIES] ?? []) === []
            || (array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $schema) && $schema[OpenApi::ADDITIONAL_PROPERTIES] !== false)
        ) {
            return false;
        }

        foreach ($schema[OpenApi::PROPERTIES] as $property) {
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
        $value = $schema[OpenApi::ADDITIONAL_PROPERTIES] ?? null;
        $keys = $schema[OpenApi::PROPERTY_NAMES] ?? [OpenApi::TYPE => 'string', OpenApi::MIN_LENGTH => 0];
        $types = $schema[OpenApi::TYPE] ?? null;
        $objectTypes = in_array($types, ['object', 'string', null], true) || (is_array($types)
            && in_array('null', $types, true)
            && array_values(array_unique(array_diff($types, ['null']))) === ['object']);
        if (!$objectTypes
            || ($schema[OpenApi::PROPERTIES] ?? []) !== []
            || !is_array($value) || ($value[OpenApi::TYPE] ?? null) !== 'string'
            || !is_array($keys) || ($keys[OpenApi::TYPE] ?? null) !== 'string'
            || array_diff(array_keys($schema), [OpenApi::TYPE, OpenApi::ADDITIONAL_PROPERTIES, OpenApi::PROPERTY_NAMES, OpenApi::MIN_PROPERTIES, OpenApi::MAX_PROPERTIES, OpenApi::DESCRIPTION, OpenApi::TITLE, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED]) !== []
            || array_diff(array_keys($value), [OpenApi::TYPE, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::DESCRIPTION, OpenApi::TITLE]) !== []
            || array_diff(array_keys($keys), [OpenApi::TYPE, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::DESCRIPTION, OpenApi::TITLE]) !== []
        ) {
            return false;
        }

        foreach ([[$schema, OpenApi::MIN_PROPERTIES, OpenApi::MAX_PROPERTIES], [$keys, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH], [$value, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH]] as [$bounds, $min, $max]) {
            foreach ([$min, $max] as $bound) {
                if (array_key_exists($bound, $bounds) && (!is_int($bounds[$bound]) || $bounds[$bound] < 0)) {
                    return false;
                }
            }
            if (isset($bounds[$min], $bounds[$max]) && $bounds[$min] > $bounds[$max]) {
                return false;
            }
        }

        if (($schema[OpenApi::MIN_PROPERTIES] ?? 0) !== 0) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $componentSchemas
     */
    public function supportsDeepObjectSchema(array $schema, array $componentSchemas, int $depth = 0): bool
    {
        if ($depth >= 16) {
            return false;
        }
        $schema = $this->resolveParameterSchema($schema, $componentSchemas, $depth);
        if (isset($schema[OpenApi::REF])) {
            return false;
        }
        if (isset($schema[OpenApi::ANY_OF])) {
            if (!is_array($schema[OpenApi::ANY_OF]) || $schema[OpenApi::ANY_OF] === []) {
                return false;
            }
            foreach ($schema[OpenApi::ANY_OF] as $branch) {
                if (!is_array($branch) || !$this->supportsDeepObjectSchema($branch, $componentSchemas, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }
        if (($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_ARRAY) {
            return is_array($schema[OpenApi::ITEMS] ?? null)
                && $this->supportsDeepObjectSchema($schema[OpenApi::ITEMS], $componentSchemas, $depth + 1);
        }
        if (($schema[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT || isset($schema[OpenApi::PROPERTIES])
            || array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $schema)
        ) {
            $properties = $schema[OpenApi::PROPERTIES] ?? [];
            $additionalProperties = $schema[OpenApi::ADDITIONAL_PROPERTIES] ?? false;
            if (!is_array($properties)) {
                return false;
            }
            foreach ($properties as $property) {
                if (!is_array($property) || !$this->supportsDeepObjectSchema($property, $componentSchemas, $depth + 1)) {
                    return false;
                }
            }

            return !is_array($additionalProperties)
                || $this->supportsDeepObjectSchema($additionalProperties, $componentSchemas, $depth + 1);
        }

        return $this->isScalarParameterSchema($schema, $componentSchemas, $depth + 1);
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
        if (isset($schema[OpenApi::REF]) || isset($schema[OpenApi::PROPERTIES]) || array_key_exists(OpenApi::ADDITIONAL_PROPERTIES, $schema)) {
            return false;
        }
        $types = $schema[OpenApi::TYPE] ?? null;
        $types = is_array($types) ? $types : (is_string($types) ? [$types] : []);

        return $types === [] || count(array_diff($types, ['string', 'integer', 'number', 'boolean', 'null'])) === 0;
    }
}
