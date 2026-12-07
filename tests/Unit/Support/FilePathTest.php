<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Support;

use MaxBeckers\OpenApiGenerator\Support\FilePath;
use PHPUnit\Framework\TestCase;

final class FilePathTest extends TestCase
{
    public function testKeepsAbsolutePaths(): void
    {
        self::assertSame('/etc/spec.yaml', FilePath::resolve('/etc/spec.yaml', '/base'));
        self::assertSame('C:\\spec.yaml', FilePath::resolve('C:\\spec.yaml', '/base'));
        self::assertSame('', FilePath::resolve('', '/base'));
    }

    public function testResolvesRelativePathsAgainstBaseDirectory(): void
    {
        self::assertSame('/base' . DIRECTORY_SEPARATOR . 'spec.yaml', FilePath::resolve('spec.yaml', '/base/'));
    }
}
