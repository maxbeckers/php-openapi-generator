<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class NullableBooleanUnion implements SchemaNormalizer
{
    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $annotations = [OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED];
        if (!is_array($schema[OpenApi::ANY_OF] ?? null) || !array_is_list($schema[OpenApi::ANY_OF]) || count($schema[OpenApi::ANY_OF]) !== 2
            || array_diff(array_keys($schema), [OpenApi::ANY_OF, ...$annotations]) !== []
        ) {
            return $schema;
        }
        $types = [];
        foreach ($schema[OpenApi::ANY_OF] as $branch) {
            if (!is_array($branch)
                || array_diff(array_keys($branch), [OpenApi::TYPE, ...$annotations]) !== []
                || !in_array($branch[OpenApi::TYPE] ?? null, ['boolean', 'null'], true)
            ) {
                return $schema;
            }
            $types[] = $branch[OpenApi::TYPE];
        }
        if (count(array_unique($types)) !== 2) {
            return $schema;
        }
        unset($schema[OpenApi::ANY_OF]);
        $schema[OpenApi::TYPE] = ['boolean', 'null'];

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
