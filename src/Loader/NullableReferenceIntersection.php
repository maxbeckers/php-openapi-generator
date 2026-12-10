<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;

final class NullableReferenceIntersection
{
    /**
     * @param list<array<string, mixed>> $schemas
     * @param array<string, mixed> $components
     */
    public static function supportsRaw(array $schemas, array $components): bool
    {
        $reference = null;
        foreach ($schemas as $schema) {
            $part = self::rawPart($schema);
            if ($part === null || ($reference !== null && $reference !== $part)) {
                return false;
            }
            $reference = $part;
        }
        if ($reference === null || !SchemaReference::isComponentSchema($reference)) {
            return false;
        }
        $name = SchemaReference::componentName($reference);
        $target = $components[$name] ?? null;

        return is_array($target) && ($target[OpenApi::TYPE] ?? null) === OpenApi::TYPE_OBJECT && ($target[OpenApi::NULLABLE] ?? false) !== true
            && !isset($target[OpenApi::REF]) && !isset($target[OpenApi::ONE_OF]) && !isset($target[OpenApi::ANY_OF])
            && !array_key_exists(OpenApi::ENUM, $target) && !array_key_exists(OpenApi::CONST, $target);
    }

    /** @param array<string, mixed> $schema */
    private static function rawPart(array $schema, bool $allowUnion = true): ?string
    {
        foreach (array_keys($schema) as $key) {
            if (in_array($key, Schema::REFERENCE_ANNOTATIONS, true) || str_starts_with((string) $key, 'x-')) {
                unset($schema[$key]);
            }
        }
        if (array_keys($schema) === [OpenApi::REF] && is_string($schema[OpenApi::REF])) {
            return $schema[OpenApi::REF];
        }
        if (array_keys($schema) === [OpenApi::ALL_OF] && is_array($schema[OpenApi::ALL_OF])
            && count($schema[OpenApi::ALL_OF]) === 1 && is_array($schema[OpenApi::ALL_OF][0])
        ) {
            return self::rawPart($schema[OpenApi::ALL_OF][0], $allowUnion);
        }
        if (!$allowUnion || array_keys($schema) !== [OpenApi::ANY_OF] || !is_array($schema[OpenApi::ANY_OF])
            || count($schema[OpenApi::ANY_OF]) !== 2 || !array_is_list($schema[OpenApi::ANY_OF])
        ) {
            return null;
        }
        foreach ([0, 1] as $i) {
            if ($schema[OpenApi::ANY_OF][$i] === [OpenApi::TYPE => 'null'] && is_array($schema[OpenApi::ANY_OF][1 - $i])) {
                return self::rawPart($schema[OpenApi::ANY_OF][1 - $i], false);
            }
        }

        return null;
    }

    /** @param list<Schema> $schemas */
    public static function materialize(array $schemas, Components $components): ?Schema
    {
        $reference = null;
        $nullable = true;
        foreach ($schemas as $schema) {
            $part = self::schemaPart($schema);
            if ($part === null || ($reference !== null && $reference !== $part[0])) {
                return null;
            }
            [$reference, $allowsNull] = $part;
            $nullable = $nullable && $allowsNull;
        }
        if ($reference === null || !SchemaReference::isComponentSchema($reference)) {
            return null;
        }
        $name = SchemaReference::componentName($reference);
        $target = $components->schemas[$name] ?? null;
        if ($target === null || $target->type !== OpenApi::TYPE_OBJECT || $target->nullable
            || $target->ref !== null || $target->oneOf !== [] || $target->anyOf !== []
            || $target->enum !== null || $target->hasConst
        ) {
            return null;
        }
        $result = new Schema();
        $result->ref = $reference;
        $result->nullable = $nullable;

        return $result;
    }

    /** @return array{string, bool}|null */
    private static function schemaPart(Schema $schema): ?array
    {
        $plain = clone $schema;
        $plain->description = null;
        $plain->deprecated = false;
        $plain->readOnly = false;
        $plain->writeOnly = false;
        $plain->default = null;
        $plain->hasDefault = false;
        $plain->example = null;
        $plain->extensions = [];
        if ($plain->ref !== null) {
            $ref = $plain->ref;
            $plain->ref = null;

            return $plain == new Schema() ? [$ref, false] : null;
        }
        if (count($plain->allOf) === 1) {
            $member = $plain->allOf[0];
            $plain->allOf = [];

            return $plain == new Schema() ? self::schemaPart($member) : null;
        }
        if (count($plain->anyOf) !== 2) {
            return null;
        }
        $branches = $plain->anyOf;
        $plain->anyOf = [];
        if ($plain != new Schema()) {
            return null;
        }
        foreach ([0, 1] as $i) {
            $null = new Schema();
            $null->type = 'null';
            $null->types = ['null'];
            $simpleNull = clone $null;
            $simpleNull->types = [];
            if ($branches[$i] == $null || $branches[$i] == $simpleNull) {
                $part = self::schemaPart($branches[1 - $i]);

                return $part !== null && !$part[1] ? [$part[0], true] : null;
            }
        }

        return null;
    }
}
