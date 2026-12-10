<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator\Context;

use MaxBeckers\OpenApiGenerator\Generator\Context\TypeName;
use PHPUnit\Framework\TestCase;

final class TypeNameTest extends TestCase
{
    public function testShortStripsNamespacesFromUnionMembers(): void
    {
        self::assertSame('Pet[]|null', TypeName::short('\\App\\Model\\Pet[]|null'));
        self::assertSame('int', TypeName::short('int'));
    }
}
