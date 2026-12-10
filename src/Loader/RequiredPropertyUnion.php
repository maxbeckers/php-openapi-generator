<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class RequiredPropertyUnion
{
    /** @param array<string, mixed> $schema */
    public static function matches(array $schema): bool
    {
        if (($schema['type'] ?? null) !== 'object'
            || ($schema['additionalProperties'] ?? null) !== false
            || !is_array($schema['properties'] ?? null)
            || !is_array($schema['anyOf'] ?? null)
            || !array_is_list($schema['anyOf']) || count($schema['anyOf']) < 2
            || isset($schema['oneOf']) || isset($schema['allOf']) || isset($schema['discriminator'])
            || isset($schema['not']) || isset($schema['if']) || isset($schema['then']) || isset($schema['else'])
        ) {
            return false;
        }

        foreach ($schema['anyOf'] as $branch) {
            if (!is_array($branch) || array_keys($branch) !== ['required']
                || !is_array($branch['required']) || !array_is_list($branch['required'])
                || $branch['required'] === []
            ) {
                return false;
            }
            foreach ($branch['required'] as $name) {
                if (!is_string($name) || !isset($schema['properties'][$name])
                    || !is_array($schema['properties'][$name])
                ) {
                    return false;
                }
                $property = $schema['properties'][$name];
                if (!in_array($property['type'] ?? null, ['string', 'integer', 'number', 'boolean', 'array'], true)
                    || ($property['nullable'] ?? false) !== false
                    || array_key_exists('default', $property)
                    || ($property['readOnly'] ?? false) !== false || ($property['writeOnly'] ?? false) !== false
                    || isset($property['$ref']) || isset($property['anyOf']) || isset($property['oneOf'])
                    || isset($property['allOf'])
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
