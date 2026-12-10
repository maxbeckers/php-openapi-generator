<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class RequiredPropertyUnion
{
    /** @param array<string, mixed> $schema */
    public static function matches(array $schema): bool
    {
        if (($schema[OpenApi::TYPE] ?? null) !== OpenApi::TYPE_OBJECT
            || ($schema[OpenApi::ADDITIONAL_PROPERTIES] ?? null) !== false
            || !is_array($schema[OpenApi::PROPERTIES] ?? null)
            || !is_array($schema[OpenApi::ANY_OF] ?? null)
            || !array_is_list($schema[OpenApi::ANY_OF]) || count($schema[OpenApi::ANY_OF]) < 2
            || isset($schema[OpenApi::ONE_OF]) || isset($schema[OpenApi::ALL_OF]) || isset($schema[OpenApi::DISCRIMINATOR])
            || isset($schema[OpenApi::NOT]) || isset($schema[OpenApi::IF]) || isset($schema[OpenApi::THEN]) || isset($schema[OpenApi::ELSE])
        ) {
            return false;
        }

        foreach ($schema[OpenApi::ANY_OF] as $branch) {
            if (!is_array($branch) || array_keys($branch) !== [OpenApi::REQUIRED]
                || !is_array($branch[OpenApi::REQUIRED]) || !array_is_list($branch[OpenApi::REQUIRED])
                || $branch[OpenApi::REQUIRED] === []
            ) {
                return false;
            }
            foreach ($branch[OpenApi::REQUIRED] as $name) {
                if (!is_string($name) || !isset($schema[OpenApi::PROPERTIES][$name])
                    || !is_array($schema[OpenApi::PROPERTIES][$name])
                ) {
                    return false;
                }
                $property = $schema[OpenApi::PROPERTIES][$name];
                if (!in_array($property[OpenApi::TYPE] ?? null, ['string', 'integer', 'number', 'boolean', 'array'], true)
                    || ($property[OpenApi::NULLABLE] ?? false) !== false
                    || array_key_exists(OpenApi::DEFAULT, $property)
                    || ($property[OpenApi::READ_ONLY] ?? false) !== false || ($property[OpenApi::WRITE_ONLY] ?? false) !== false
                    || isset($property[OpenApi::REF]) || isset($property[OpenApi::ANY_OF]) || isset($property[OpenApi::ONE_OF])
                    || isset($property[OpenApi::ALL_OF])
                ) {
                    return false;
                }
            }
        }

        return true;
    }
}
