<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class NullableStringEnumUnion implements SchemaNormalizer
{
    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array
    {
        $annotations = [OpenApi::TITLE, OpenApi::DESCRIPTION, OpenApi::DEFAULT, OpenApi::EXAMPLE, OpenApi::EXAMPLES, OpenApi::DEPRECATED];
        $branches = $schema[OpenApi::ANY_OF] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) !== 2
            || array_diff(array_keys($schema), [OpenApi::ANY_OF, ...$annotations]) !== []
        ) {
            return $schema;
        }
        if ($branches[0] === [OpenApi::TYPE => 'null']) {
            $branches = array_reverse($branches);
        }
        $enum = $branches[0];
        if ($branches[1] !== [OpenApi::TYPE => 'null'] || !is_array($enum)
            || ($enum[OpenApi::TYPE] ?? null) !== 'string'
            || array_diff(array_keys($enum), [OpenApi::TYPE, OpenApi::ENUM, 'x-openai-enum-deprecations', ...$annotations]) !== []
            || !is_array($enum[OpenApi::ENUM] ?? null) || !array_is_list($enum[OpenApi::ENUM]) || $enum[OpenApi::ENUM] === []
            || array_filter($enum[OpenApi::ENUM], static fn (mixed $value): bool => !is_string($value)) !== []
        ) {
            return $schema;
        }
        unset($schema[OpenApi::ANY_OF]);
        $schema[OpenApi::TYPE] = ['string', 'null'];
        $schema[OpenApi::ENUM] = [...$enum[OpenApi::ENUM], null];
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
