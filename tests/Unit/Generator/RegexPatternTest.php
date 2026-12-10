<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator;

use MaxBeckers\OpenApiGenerator\Generator\RegexPattern;
use PHPUnit\Framework\TestCase;

final class RegexPatternTest extends TestCase
{
    public function testConvertsEcmaScriptUnicodeEscapesToPcre(): void
    {
        $pattern = RegexPattern::toPcre('^[\u0080-\u024F\uD83D\uDE00]$');

        self::assertSame('^[\x{0080}-\x{024F}\x{1F600}]$', $pattern);
        self::assertSame(1, preg_match('~' . $pattern . '~u', "\u{80}"));
        self::assertSame(1, preg_match('~' . $pattern . '~u', "\u{1F600}"));
    }

    public function testLeavesEscapedBackslashUnicodeTextUnchanged(): void
    {
        $pattern = '\\\\u0041';

        self::assertSame($pattern, RegexPattern::toPcre($pattern));
    }
}
