<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Support;

final class FilePath
{
    /**
     * Resolves a relative path against a base directory; absolute paths (Unix or Windows drive) stay unchanged.
     */
    public static function resolve(string $path, string $baseDir): string
    {
        if ($path === '' || $path[0] === '/' || (strlen($path) > 1 && $path[1] === ':')) {
            return $path;
        }

        return rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . $path;
    }
}
