<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use MaxBeckers\OpenApiGenerator\Spec\OpenApi;

final class RawNode
{
    /** @param array<string, mixed> $node */
    public static function referencePointer(array $node, string $pointer): string
    {
        $ref = $node[OpenApi::REF] ?? null;

        return is_string($ref) && str_starts_with($ref, '#/') ? rawurldecode(substr($ref, 1)) : $pointer;
    }

    /**
     * Whether the node is nothing but a `$ref` to a component schema.
     *
     * @param array<string, mixed> $node
     */
    public static function isBareComponentReference(array $node): bool
    {
        return is_string($node[OpenApi::REF] ?? null)
            && SchemaReference::isComponentSchema($node[OpenApi::REF])
            && array_diff(array_keys($node), [OpenApi::REF]) === [];
    }

    /**
     * Whether a bare component reference points at a schema that is itself a reference.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $raw
     */
    public static function targetsReference(array $node, array $raw): bool
    {
        return isset(self::nodeAt($raw, substr($node[OpenApi::REF], 1))[OpenApi::REF]);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function resolveLocalSchema(array $schema, array $raw): array
    {
        $visited = [];
        for ($depth = 0; $depth < 16; $depth++) {
            $ref = $schema[OpenApi::REF] ?? null;
            if (!is_string($ref) || !str_starts_with($ref, '#/') || isset($visited[$ref])) {
                break;
            }
            $visited[$ref] = true;
            $target = self::nodeAt($raw, substr($ref, 1));
            if ($target === []) {
                break;
            }
            unset($schema[OpenApi::REF]);
            $schema = array_replace($target, $schema);
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    public static function nodeAt(array $raw, string $pointer): array
    {
        $node = $raw;
        foreach (explode('/', substr($pointer, 1)) as $token) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $token);
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return [];
            }
            $node = $node[$key];
        }

        return is_array($node) ? $node : [];
    }
}
