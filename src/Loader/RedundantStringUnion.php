<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class RedundantStringUnion
{
    /** @param array<string, mixed> $schema
     *  @return array<string, mixed>
     */
    public static function simplify(array $schema): array
    {
        $branches = $schema['anyOf'] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2
            || !self::hasOnlyKeywords($schema, ['anyOf'])
        ) {
            return $schema;
        }

        $broad = null;
        $hasNull = false;
        foreach ($branches as $branch) {
            if ($branch === ['type' => 'null']) {
                if ($hasNull) {
                    return $schema;
                }
                $hasNull = true;
                continue;
            }
            if (!is_array($branch) || ($branch['type'] ?? null) !== 'string'
                || !self::hasOnlyKeywords($branch, ['type', 'minLength', 'enum', 'const'])
                || (array_key_exists('description', $branch) && !is_string($branch['description']))
                || (array_key_exists('deprecated', $branch) && !is_bool($branch['deprecated']))
                || (array_key_exists('readOnly', $branch) && !is_bool($branch['readOnly']))
                || (array_key_exists('writeOnly', $branch) && !is_bool($branch['writeOnly']))
                || ($branch['readOnly'] ?? false) === true
                || ($branch['writeOnly'] ?? false) === true
                || ($branch['deprecated'] ?? false) === true
            ) {
                return $schema;
            }
            if (array_key_exists('enum', $branch) && array_key_exists('const', $branch)) {
                return $schema;
            }
            if (!array_key_exists('enum', $branch) && !array_key_exists('const', $branch)) {
                $minimum = array_key_exists('minLength', $branch) ? $branch['minLength'] : 0;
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
            if ($branch === ['type' => 'null']) {
                continue;
            }
            if (array_key_exists('const', $branch)) {
                if (array_key_exists('minLength', $branch) || !is_string($branch['const'])
                    || ($broad === 1 && $branch['const'] === '')
                ) {
                    return $schema;
                }
                continue;
            }
            if (!array_key_exists('enum', $branch)) {
                continue;
            }
            if (array_key_exists('minLength', $branch) || !is_array($branch['enum'])
                || !array_is_list($branch['enum']) || $branch['enum'] === []
            ) {
                return $schema;
            }
            foreach ($branch['enum'] as $value) {
                if (!is_string($value) || ($broad === 1 && $value === '')) {
                    return $schema;
                }
            }
        }

        unset($schema['anyOf']);
        $schema['type'] = $hasNull ? ['string', 'null'] : 'string';
        if ($broad === 1) {
            $schema['minLength'] = 1;
        }

        return $schema;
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
