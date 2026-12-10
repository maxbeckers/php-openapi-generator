<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\NullableBoundedIntegerUnion;
use PHPUnit\Framework\TestCase;

final class NullableBoundedIntegerUnionTest extends TestCase
{
    public function testPreservesBoundsAndRejectsUnsupportedAssertions(): void
    {
        $schema = ['anyOf' => [['type' => 'integer', 'minimum' => 0, 'maximum' => 3, 'default' => 0], ['type' => 'null']]];
        self::assertSame(
            ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => 3],
            NullableBoundedIntegerUnion::normalize($schema),
        );
        foreach ([
            ['anyOf' => [['type' => 'integer', 'multipleOf' => 2], ['type' => 'null']]],
            ['anyOf' => [['type' => 'integer', 'minimum' => '0'], ['type' => 'null']]],
            ['anyOf' => [['type' => 'integer'], ['type' => 'null']], 'not' => ['const' => 2]],
        ] as $invalid) {
            self::assertSame($invalid, NullableBoundedIntegerUnion::normalize($invalid));
        }
    }
}
