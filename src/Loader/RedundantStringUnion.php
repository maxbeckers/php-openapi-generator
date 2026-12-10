<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class RedundantStringUnion implements SchemaNormalizer
{
    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $branches = $schema[OpenApi::ANY_OF] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2
            || !SchemaKeywords::hasOnly($schema, [OpenApi::ANY_OF])
        ) {
            return $schema;
        }

        $broad = null;
        $hasNull = false;
        foreach ($branches as $branch) {
            if ($branch === [OpenApi::TYPE => 'null']) {
                if ($hasNull) {
                    return $schema;
                }
                $hasNull = true;
                continue;
            }
            if (!is_array($branch) || ($branch[OpenApi::TYPE] ?? null) !== 'string'
                || !SchemaKeywords::hasOnly($branch, [OpenApi::TYPE, OpenApi::MIN_LENGTH, OpenApi::ENUM, OpenApi::CONST])
                || (array_key_exists(OpenApi::DESCRIPTION, $branch) && !is_string($branch[OpenApi::DESCRIPTION]))
                || (array_key_exists(OpenApi::DEPRECATED, $branch) && !is_bool($branch[OpenApi::DEPRECATED]))
                || (array_key_exists(OpenApi::READ_ONLY, $branch) && !is_bool($branch[OpenApi::READ_ONLY]))
                || (array_key_exists(OpenApi::WRITE_ONLY, $branch) && !is_bool($branch[OpenApi::WRITE_ONLY]))
                || ($branch[OpenApi::READ_ONLY] ?? false) === true
                || ($branch[OpenApi::WRITE_ONLY] ?? false) === true
                || ($branch[OpenApi::DEPRECATED] ?? false) === true
            ) {
                return $schema;
            }
            if (array_key_exists(OpenApi::ENUM, $branch) && array_key_exists(OpenApi::CONST, $branch)) {
                return $schema;
            }
            if (!array_key_exists(OpenApi::ENUM, $branch) && !array_key_exists(OpenApi::CONST, $branch)) {
                $minimum = array_key_exists(OpenApi::MIN_LENGTH, $branch) ? $branch[OpenApi::MIN_LENGTH] : 0;
                if (!is_int($minimum) || $minimum < 0 || $minimum > 1 || $broad !== null) {
                    return $schema;
                }
                $broad = $minimum;
            }
        }
        if ($broad === null) {
            return $schema;
        }
        foreach ($branches as $branch) {
            if ($branch === [OpenApi::TYPE => 'null']) {
                continue;
            }
            if (array_key_exists(OpenApi::CONST, $branch)) {
                if (array_key_exists(OpenApi::MIN_LENGTH, $branch) || !is_string($branch[OpenApi::CONST])
                    || ($broad === 1 && $branch[OpenApi::CONST] === '')
                ) {
                    return $schema;
                }
                continue;
            }
            if (!array_key_exists(OpenApi::ENUM, $branch)) {
                continue;
            }
            if (array_key_exists(OpenApi::MIN_LENGTH, $branch) || !is_array($branch[OpenApi::ENUM])
                || !array_is_list($branch[OpenApi::ENUM]) || $branch[OpenApi::ENUM] === []
            ) {
                return $schema;
            }
            foreach ($branch[OpenApi::ENUM] as $value) {
                if (!is_string($value) || ($broad === 1 && $value === '')) {
                    return $schema;
                }
            }
        }

        unset($schema[OpenApi::ANY_OF]);
        $schema[OpenApi::TYPE] = $hasNull ? ['string', 'null'] : 'string';
        if ($broad === 1) {
            $schema[OpenApi::MIN_LENGTH] = 1;
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function simplify(array $schema): array
    {
        return self::normalize($schema);
    }
}
