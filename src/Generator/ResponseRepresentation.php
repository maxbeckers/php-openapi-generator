<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Generator;

final class ResponseRepresentation
{
    public static function normalize(string $mediaType): string
    {
        return strtolower(trim(explode(';', $mediaType, 2)[0]));
    }

    public static function kind(string $mediaType): string
    {
        $normalized = self::normalize($mediaType);
        if ($normalized === 'application/json'
            || (str_starts_with($normalized, 'application/') && str_ends_with($normalized, '+json'))
        ) {
            return 'json';
        }

        if ($normalized === 'text/event-stream') {
            return 'stream';
        }

        return str_starts_with($normalized, 'text/') ? 'text' : 'binary';
    }
}
