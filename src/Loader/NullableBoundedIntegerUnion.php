<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class NullableBoundedIntegerUnion implements SchemaNormalizer
{
    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $annotations = ['title', 'description', 'default', 'example', 'examples', 'deprecated'];
        if (!is_array($schema['anyOf'] ?? null) || !array_is_list($schema['anyOf']) || count($schema['anyOf']) !== 2
            || array_diff(array_keys($schema), ['anyOf', ...$annotations]) !== []
        ) {
            return $schema;
        }
        $branches = $schema['anyOf'];
        if ($branches[0] === ['type' => 'null']) {
            $branches = array_reverse($branches);
        }
        $integer = $branches[0];
        if ($branches[1] !== ['type' => 'null'] || !is_array($integer)
            || ($integer['type'] ?? null) !== 'integer'
            || array_diff(array_keys($integer), ['type', 'minimum', 'maximum', ...$annotations]) !== []
            || (isset($integer['minimum']) && !is_int($integer['minimum']) && !is_float($integer['minimum']))
            || (isset($integer['maximum']) && !is_int($integer['maximum']) && !is_float($integer['maximum']))
        ) {
            return $schema;
        }
        unset($schema['anyOf']);
        $schema['type'] = ['integer', 'null'];
        foreach (['minimum', 'maximum'] as $keyword) {
            if (array_key_exists($keyword, $integer)) {
                $schema[$keyword] = $integer[$keyword];
            }
        }

        return $schema;
    }

    /** @param array<string, mixed> $schema
     *  @return array<string, mixed>
     */
    public static function simplify(array $schema): array
    {
        return self::normalize($schema);
    }
}
