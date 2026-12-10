<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Support;

final class IntegerMath
{
    public static function greatestCommonDivisor(int $left, int $right): int
    {
        while ($right !== 0) {
            [$left, $right] = [$right, $left % $right];
        }

        return $left;
    }
}
