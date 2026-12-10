<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class OpenScalarObject
{
    /** @param array<string, mixed> $schema */
    public static function matches(array $schema): bool
    {
        if (($schema[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
            || ($schema[OpenApi::ADDITIONAL_PROPERTIES] ?? true) !== true
            || !is_array($schema[OpenApi::PROPERTIES] ?? null) || $schema[OpenApi::PROPERTIES] === []
            || !is_array($schema[OpenApi::REQUIRED] ?? null) || !array_is_list($schema[OpenApi::REQUIRED])
            || !SchemaKeywords::hasOnly($schema, [OpenApi::TYPE, OpenApi::PROPERTIES, OpenApi::REQUIRED, OpenApi::ADDITIONAL_PROPERTIES])
        ) {
            return false;
        }
        foreach ($schema[OpenApi::PROPERTIES] as $name => $property) {
            if (!is_string($name) || !in_array($name, $schema[OpenApi::REQUIRED], true)
                || !is_array($property) || !in_array($property[OpenApi::TYPE] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                || !SchemaKeywords::hasOnly($property, [OpenApi::TYPE, OpenApi::FORMAT, OpenApi::ENUM, OpenApi::CONST, OpenApi::MINIMUM, OpenApi::MAXIMUM, OpenApi::EXCLUSIVE_MINIMUM, OpenApi::EXCLUSIVE_MAXIMUM, OpenApi::MULTIPLE_OF, OpenApi::MIN_LENGTH, OpenApi::MAX_LENGTH, OpenApi::PATTERN])
                || array_key_exists(OpenApi::DEFAULT, $property)
                || ($property[OpenApi::READ_ONLY] ?? false) !== false || ($property[OpenApi::WRITE_ONLY] ?? false) !== false
                || (isset($property[OpenApi::FORMAT])
                    && (!in_array($property[OpenApi::TYPE], ['integer', 'number'], true)
                        || !in_array($property[OpenApi::FORMAT], ['int32', 'int64', 'float', 'double'], true)))
            ) {
                return false;
            }
        }

        return count($schema[OpenApi::REQUIRED]) === count($schema[OpenApi::PROPERTIES]);
    }

}
