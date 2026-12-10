<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\SchemaKeywords;
use PHPUnit\Framework\TestCase;

final class SchemaKeywordsTest extends TestCase
{
    public function testAllowsListedKeywordsAndExtensions(): void
    {
        self::assertTrue(SchemaKeywords::hasOnly(['type' => 'string', 'x-vendor' => true], ['type']));
    }

    public function testRejectsUnlistedKeywords(): void
    {
        self::assertFalse(SchemaKeywords::hasOnly(['type' => 'string', 'format' => 'uuid'], ['type']));
    }
}
