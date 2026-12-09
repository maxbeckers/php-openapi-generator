<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Loader;

use InvalidArgumentException;

final readonly class DocumentPathResolver
{
    public function __construct(private bool $allowReferencesOutsideRoot = false)
    {
    }

    public static function candidatePath(string $path, ?string $baseDirectory): string
    {
        return self::isAbsolutePath($path) || $baseDirectory === null
            ? $path
            : $baseDirectory . DIRECTORY_SEPARATOR . $path;
    }

    public function canonicalPath(
        string $path,
        ?string $baseDirectory,
        ?string $rootDirectory,
        bool $root = false,
    ): string {
        $candidate = self::candidatePath($path, $baseDirectory);
        $canonical = realpath($candidate);

        if ($canonical === false || !is_file($canonical)) {
            if ($root) {
                throw new InvalidArgumentException(sprintf('OpenAPI spec file not found: %s', $path));
            }

            throw new ReferenceResolutionException(sprintf('Referenced OpenAPI file not found: %s', $candidate));
        }

        if (!$root && !$this->allowReferencesOutsideRoot && $rootDirectory !== null
            && !self::isWithinRoot($canonical, $rootDirectory)
        ) {
            throw new ReferenceResolutionException(
                sprintf(
                    'Referenced file "%s" is outside the root document directory "%s".',
                    $canonical,
                    $rootDirectory,
                ),
            );
        }

        return $canonical;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function isWithinRoot(string $path, string $rootDirectory): bool
    {
        $root = rtrim($rootDirectory, '/\\') . DIRECTORY_SEPARATOR;
        $candidate = rtrim($path, '/\\');

        if (DIRECTORY_SEPARATOR === '\\') {
            $root = strtolower($root);
            $candidate = strtolower($candidate);
        }

        return $candidate === rtrim($root, DIRECTORY_SEPARATOR) || str_starts_with($candidate, $root);
    }
}
