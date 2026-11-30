<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class OpenScalarObject
{
    /** @param array<string, mixed> $schema */
    public static function matches(array $schema): bool
    {
        if (($schema['type'] ?? null) !== 'object'
            || ($schema['additionalProperties'] ?? true) !== true
            || !is_array($schema['properties'] ?? null) || $schema['properties'] === []
            || !is_array($schema['required'] ?? null) || !array_is_list($schema['required'])
            || !self::hasOnlyKeywords($schema, ['type', 'properties', 'required', 'additionalProperties'])
        ) {
            return false;
        }
        foreach ($schema['properties'] as $name => $property) {
            if (!is_string($name) || !in_array($name, $schema['required'], true)
                || !is_array($property) || !in_array($property['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                || !self::hasOnlyKeywords($property, ['type', 'format', 'enum', 'const', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern'])
                || array_key_exists('default', $property)
                || ($property['readOnly'] ?? false) !== false || ($property['writeOnly'] ?? false) !== false
                || (isset($property['format'])
                    && (!in_array($property['type'], ['integer', 'number'], true)
                        || !in_array($property['format'], ['int32', 'int64', 'float', 'double'], true)))
            ) {
                return false;
            }
        }

        return count($schema['required']) === count($schema['properties']);
    }

    /** @param array<string, mixed> $schema
     *  @param list<string> $keywords
     */
    private static function hasOnlyKeywords(array $schema, array $keywords): bool
    {
        foreach (array_keys($schema) as $keyword) {
            if (!in_array($keyword, [...$keywords, ...Schema::REFERENCE_ANNOTATIONS], true)
                && !str_starts_with((string) $keyword, 'x-')
            ) {
                return false;
            }
        }

        return true;
    }
}
