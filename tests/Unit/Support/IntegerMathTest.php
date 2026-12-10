<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Support;

use MaxBeckers\OpenApiGenerator\Support\IntegerMath;
use PHPUnit\Framework\TestCase;

final class IntegerMathTest extends TestCase
{
    public function testGreatestCommonDivisor(): void
    {
        self::assertSame(6, IntegerMath::greatestCommonDivisor(12, 18));
        self::assertSame(7, IntegerMath::greatestCommonDivisor(7, 0));
        self::assertSame(1, IntegerMath::greatestCommonDivisor(9, 4));
    }
}
