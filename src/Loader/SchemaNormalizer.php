<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

interface SchemaNormalizer
{
    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $schema): array;
}
