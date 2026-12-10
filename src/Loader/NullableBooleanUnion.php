<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class NullableBooleanUnion implements SchemaNormalizer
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
        $types = [];
        foreach ($schema['anyOf'] as $branch) {
            if (!is_array($branch)
                || array_diff(array_keys($branch), ['type', ...$annotations]) !== []
                || !in_array($branch['type'] ?? null, ['boolean', 'null'], true)
            ) {
                return $schema;
            }
            $types[] = $branch['type'];
        }
        if (count(array_unique($types)) !== 2) {
            return $schema;
        }
        unset($schema['anyOf']);
        $schema['type'] = ['boolean', 'null'];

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
