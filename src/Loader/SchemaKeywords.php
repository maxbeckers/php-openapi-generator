<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Schema;

final class SchemaKeywords
{
    /**
     * True when the raw schema uses only the given keywords, reference annotations and "x-" extensions.
     *
     * @param array<array-key, mixed> $schema
     * @param list<string> $keywords
     */
    public static function hasOnly(array $schema, array $keywords): bool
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
