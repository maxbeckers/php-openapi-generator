<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\JsonPointer;
use MaxBeckers\OpenApiGenerator\Loader\ReferenceResolutionException;
use PHPUnit\Framework\TestCase;

final class JsonPointerTest extends TestCase
{
    public function testEvaluatesEscapedObjectKeys(): void
    {
        self::assertSame(
            'value',
            JsonPointer::evaluate(['a/b' => ['x~y' => 'value']], '/a~1b/x~0y', 'spec.yaml', '#/a~1b/x~0y'),
        );
    }

    public function testRejectsInvalidEscapeAndMissingToken(): void
    {
        try {
            JsonPointer::evaluate(['value' => true], '/value~2', 'spec.yaml', '#/value~2');
            self::fail('Expected invalid escape to be rejected.');
        } catch (ReferenceResolutionException $exception) {
            self::assertStringContainsString('Invalid JSON Pointer escape', $exception->getMessage());
        }

        try {
            JsonPointer::evaluate([], '/missing', 'spec.yaml', '#/missing');
            self::fail('Expected missing token to be rejected.');
        } catch (ReferenceResolutionException $exception) {
            self::assertStringContainsString('was not found', $exception->getMessage());
        }
    }

    public function testFindsComponentNamesFromEscapedFragment(): void
    {
        self::assertSame(
            ['schemas', 'A/B~C'],
            JsonPointer::componentFromFragment('/components/schemas/A~1B~0C'),
        );
        self::assertNull(JsonPointer::componentFromFragment('/paths/~1pets'));
        self::assertNull(JsonPointer::componentFromFragment('/components/schemas/A~2B'));
    }

    public function testEncodesPointerToken(): void
    {
        self::assertSame('A~1B~0C', JsonPointer::encodeToken('A/B~C'));
    }
}
