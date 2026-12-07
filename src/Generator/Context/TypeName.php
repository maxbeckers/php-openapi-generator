<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator\Context;

final class TypeName
{
    /**
     * Strips namespaces from every member of a PHP union type, e.g. "\App\Pet[]|null" becomes "Pet[]|null".
     */
    public static function short(string $type): string
    {
        return implode('|', array_map(
            static function (string $member): string {
                $parts = explode('\\', $member);

                return (string) end($parts);
            },
            explode('|', $type),
        ));
    }
}
