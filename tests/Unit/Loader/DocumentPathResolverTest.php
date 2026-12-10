<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use InvalidArgumentException;
use MaxBeckers\OpenApiGenerator\Loader\DocumentPathResolver;
use MaxBeckers\OpenApiGenerator\Loader\ReferenceResolutionException;
use PHPUnit\Framework\TestCase;

final class DocumentPathResolverTest extends TestCase
{
    public function testResolvesRelativeDocumentPathAgainstBaseDirectory(): void
    {
        $path = __FILE__;
        $resolver = new DocumentPathResolver();

        self::assertSame(
            realpath($path),
            $resolver->canonicalPath(basename($path), dirname($path), dirname($path)),
        );
    }

    public function testRejectsReferencedPathOutsideRoot(): void
    {
        $resolver = new DocumentPathResolver();

        $this->expectException(ReferenceResolutionException::class);
        $this->expectExceptionMessage('outside the root document directory');

        $resolver->canonicalPath(__FILE__, null, sys_get_temp_dir());
    }

    public function testCanAllowReferencesOutsideRoot(): void
    {
        $resolver = new DocumentPathResolver(true);

        self::assertSame(realpath(__FILE__), $resolver->canonicalPath(__FILE__, null, sys_get_temp_dir()));
    }

    public function testUsesRootSpecificMissingFileException(): void
    {
        $resolver = new DocumentPathResolver();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('OpenAPI spec file not found');

        $resolver->canonicalPath(__DIR__ . '\\missing-openapi.yaml', null, null, true);
    }
}
