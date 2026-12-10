<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class NullableBoundedIntegerUnion implements SchemaNormalizer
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
        $branches = $schema[OpenApi::ANY_OF];
        if ($branches[0] === [OpenApi::TYPE => 'null']) {
            $branches = array_reverse($branches);
        }
        $integer = $branches[0];
        if ($branches[1] !== [OpenApi::TYPE => 'null'] || !is_array($integer)
            || ($integer[OpenApi::TYPE] ?? null) !== 'integer'
            || array_diff(array_keys($integer), [OpenApi::TYPE, OpenApi::MINIMUM, OpenApi::MAXIMUM, ...$annotations]) !== []
            || (isset($integer[OpenApi::MINIMUM]) && !is_int($integer[OpenApi::MINIMUM]) && !is_float($integer[OpenApi::MINIMUM]))
            || (isset($integer[OpenApi::MAXIMUM]) && !is_int($integer[OpenApi::MAXIMUM]) && !is_float($integer[OpenApi::MAXIMUM]))
        ) {
            return $schema;
        }
        unset($schema[OpenApi::ANY_OF]);
        $schema[OpenApi::TYPE] = ['integer', 'null'];
        foreach ([OpenApi::MINIMUM, OpenApi::MAXIMUM] as $keyword) {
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
