<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\NullableBooleanUnion;
use PHPUnit\Framework\TestCase;

final class NullableBooleanUnionTest extends TestCase
{
    public function testSimplifiesOnlyUnconstrainedBooleanAndNullBranches(): void
    {
        $schema = [
            'description' => 'Streaming mode',
            'anyOf' => [['type' => 'boolean', 'default' => false], ['type' => 'null']],
        ];
        self::assertSame(
            ['description' => 'Streaming mode', 'type' => ['boolean', 'null']],
            NullableBooleanUnion::normalize($schema),
        );
        foreach ([
            ['anyOf' => [['type' => 'boolean', 'const' => true], ['type' => 'null']]],
            ['anyOf' => [['type' => 'boolean'], ['type' => 'boolean']]],
            ['anyOf' => [['type' => 'boolean'], ['type' => 'null']], 'not' => ['const' => true]],
            ['anyOf' => [['type' => 'boolean'], ['type' => 'null'], ['type' => 'string']]],
        ] as $unsupported) {
            self::assertSame($unsupported, NullableBooleanUnion::normalize($unsupported));
        }
    }
}
