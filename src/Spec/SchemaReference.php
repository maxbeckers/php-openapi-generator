<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Spec;

/**
 * Helpers for JSON references such as "#/components/schemas/Pet".
 */
final class SchemaReference
{
    public const COMPONENT_SCHEMA_PREFIX = '#/components/schemas/';

    public static function isComponentSchema(string $reference): bool
    {
        return str_starts_with($reference, self::COMPONENT_SCHEMA_PREFIX);
    }

    /**
     * Decoded component name of a "#/components/schemas/..." reference (JSON pointer and URL escapes resolved).
     */
    public static function componentName(string $reference): string
    {
        return str_replace(
            ['~1', '~0'],
            ['/', '~'],
            rawurldecode(substr($reference, strlen(self::COMPONENT_SCHEMA_PREFIX))),
        );
    }

    /**
     * Raw last path segment of a reference, e.g. "Pet" for "#/components/schemas/Pet".
     */
    public static function lastSegment(string $reference): string
    {
        $position = strrpos($reference, '/');

        return $position === false ? $reference : substr($reference, $position + 1);
    }
}
