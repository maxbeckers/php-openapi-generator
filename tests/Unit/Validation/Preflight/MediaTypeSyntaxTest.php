<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\MediaTypeSyntax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaTypeSyntaxTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function headerValues(): iterable
    {
        yield 'plain' => ['application/json', true];
        yield 'with parameters' => ['text/plain; charset=utf-8', true];
        yield 'vendor suffix' => ['application/vnd.api+json', true];
        yield 'missing subtype' => ['application', false];
        yield 'header injection' => ["text/plain;\r\nX-Injected: 1", false];
        yield 'control character in parameters' => ["text/plain; a=\x01", false];
    }

    #[DataProvider('headerValues')]
    public function testIsValidHeaderValue(string $type, bool $expected): void
    {
        self::assertSame($expected, MediaTypeSyntax::isValidHeaderValue($type));
    }

    public function testEssenceLowerCasesAndStripsParameters(): void
    {
        self::assertSame('application/json', MediaTypeSyntax::essence(' Application/JSON ; charset=utf-8'));
        self::assertSame('multipart/form-data', MediaTypeSyntax::essence('multipart/form-data'));
    }

    public function testIsJsonAcceptsJsonAndStructuredSuffixes(): void
    {
        self::assertTrue(MediaTypeSyntax::isJson('application/json'));
        self::assertTrue(MediaTypeSyntax::isJson('application/problem+json'));
        self::assertFalse(MediaTypeSyntax::isJson('application/jsonl'));
        self::assertFalse(MediaTypeSyntax::isJson('text/plain'));
    }
}
