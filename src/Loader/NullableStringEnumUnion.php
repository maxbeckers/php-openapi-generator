<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

final class NullableStringEnumUnion implements SchemaNormalizer
{
    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $annotations = ['title', 'description', 'default', 'example', 'examples', 'deprecated'];
        $branches = $schema['anyOf'] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) !== 2
            || array_diff(array_keys($schema), ['anyOf', ...$annotations]) !== []
        ) {
            return $schema;
        }
        if ($branches[0] === ['type' => 'null']) {
            $branches = array_reverse($branches);
        }
        $enum = $branches[0];
        if ($branches[1] !== ['type' => 'null'] || !is_array($enum)
            || ($enum['type'] ?? null) !== 'string'
            || array_diff(array_keys($enum), ['type', 'enum', 'x-openai-enum-deprecations', ...$annotations]) !== []
            || !is_array($enum['enum'] ?? null) || !array_is_list($enum['enum']) || $enum['enum'] === []
            || array_filter($enum['enum'], static fn (mixed $value): bool => !is_string($value)) !== []
        ) {
            return $schema;
        }
        unset($schema['anyOf']);
        $schema['type'] = ['string', 'null'];
        $schema['enum'] = [...$enum['enum'], null];
        if (array_key_exists('x-openai-enum-deprecations', $enum)) {
            $schema['x-openai-enum-deprecations'] = $enum['x-openai-enum-deprecations'];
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
