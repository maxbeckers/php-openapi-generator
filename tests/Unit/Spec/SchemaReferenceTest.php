<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Spec;

use MaxBeckers\OpenApiGenerator\Spec\SchemaReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaReferenceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function componentNames(): iterable
    {
        yield 'plain' => ['#/components/schemas/Pet', 'Pet'];
        yield 'url encoded' => ['#/components/schemas/My%20Pet', 'My Pet'];
        yield 'json pointer escapes' => ['#/components/schemas/a~1b~0c', 'a/b~c'];
    }

    public function testRecognisesComponentSchemaReferences(): void
    {
        self::assertTrue(SchemaReference::isComponentSchema('#/components/schemas/Pet'));
        self::assertFalse(SchemaReference::isComponentSchema('#/components/responses/Pet'));
        self::assertFalse(SchemaReference::isComponentSchema('other.yaml#/components/schemas/Pet'));
    }

    #[DataProvider('componentNames')]
    public function testDecodesComponentName(string $reference, string $expected): void
    {
        self::assertSame($expected, SchemaReference::componentName($reference));
    }

    public function testLastSegmentReturnsRawTailOfReference(): void
    {
        self::assertSame('Pet', SchemaReference::lastSegment('#/components/schemas/Pet'));
        self::assertSame('My%20Pet', SchemaReference::lastSegment('#/components/schemas/My%20Pet'));
        self::assertSame('Pet', SchemaReference::lastSegment('Pet'));
    }
}
