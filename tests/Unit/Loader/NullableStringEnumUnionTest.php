<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\NullableStringEnumUnion;
use PHPUnit\Framework\TestCase;

final class NullableStringEnumUnionTest extends TestCase
{
    public function testSimplifiesOnlyNullableStringEnumBranches(): void
    {
        $schema = [
            'default' => 'auto',
            'anyOf' => [
                ['type' => 'string', 'enum' => ['auto', 'low'], 'default' => 'low', 'x-openai-enum-deprecations' => ['low' => ['message' => 'Retired']]],
                ['type' => 'null'],
            ],
        ];
        self::assertSame([
            'default' => 'auto',
            'type' => ['string', 'null'],
            'enum' => ['auto', 'low', null],
            'x-openai-enum-deprecations' => ['low' => ['message' => 'Retired']],
        ], NullableStringEnumUnion::normalize($schema));
        $reversed = ['anyOf' => [['type' => 'null'], ['type' => 'string', 'enum' => ['low']]]];
        self::assertSame(['type' => ['string', 'null'], 'enum' => ['low', null]], NullableStringEnumUnion::normalize($reversed));
        $branchDefault = ['anyOf' => [['type' => 'string', 'enum' => ['low'], 'default' => 'low'], ['type' => 'null']]];
        self::assertSame(['type' => ['string', 'null'], 'enum' => ['low', null]], NullableStringEnumUnion::normalize($branchDefault));
        foreach ([
            ['anyOf' => [['type' => 'string', 'enum' => []], ['type' => 'null']]],
            ['anyOf' => [['type' => 'string', 'enum' => ['low', null]], ['type' => 'null']]],
            ['anyOf' => [['type' => 'string', 'enum' => ['low'], 'minLength' => 1], ['type' => 'null']]],
            ['anyOf' => [['type' => 'string', 'enum' => ['low'], 'x-other' => true], ['type' => 'null']]],
            ['anyOf' => [['type' => 'string', 'enum' => ['low']], ['type' => 'null']], 'not' => ['const' => 'low']],
        ] as $unsupported) {
            self::assertSame($unsupported, NullableStringEnumUnion::normalize($unsupported));
        }
    }
}
