<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\SourceLocationRegistry;
use PHPUnit\Framework\TestCase;

final class SourceLocationRegistryTest extends TestCase
{
    public function testLocatesNearestRegisteredSourceAndUnmappedPointers(): void
    {
        $registry = new SourceLocationRegistry();
        $registry->reset('/spec/openapi.yaml');
        $registry->record('/components/schemas/User', '/spec/models.yaml', '/components/schemas/Person');

        self::assertSame(
            ['/spec/models.yaml', '/components/schemas/Person/properties/name'],
            $registry->locate('/components/schemas/User/properties/name'),
        );
        self::assertSame(['/spec/openapi.yaml', '/missing/path'], $registry->locate('/missing/path'));
    }

    public function testMovesRegisteredSourceSubtree(): void
    {
        $registry = new SourceLocationRegistry();
        $registry->reset('/spec/openapi.yaml');
        $registry->record('/schemas/User', '/spec/models.yaml', '/schemas/Person');
        $registry->record('/schemas/User/name', '/spec/models.yaml', '/schemas/Person/name');

        $registry->moveSubtree('/schemas/User', '/schemas/User/allOf/0');

        self::assertSame(
            ['/spec/models.yaml', '/schemas/Person/name'],
            $registry->locate('/schemas/User/allOf/0/name'),
        );
        self::assertSame(['/spec/openapi.yaml', '/schemas/User/name'], $registry->locate('/schemas/User/name'));
    }

    public function testMapsBundledSourceBackToRootDocument(): void
    {
        $registry = new SourceLocationRegistry();
        $registry->reset('/spec/openapi.yaml');
        $registry->registerBundleDocument('/virtual/models', 'models/a~b.yaml');
        $registry->record('/components/schemas/User', '/virtual/models', '/components/schemas/User');

        self::assertSame(
            [
                '/spec/openapi.yaml',
                '/x-openapi-generator-bundle/documents/models~1a~0b.yaml/components/schemas/User',
            ],
            $registry->locate('/components/schemas/User'),
        );
    }
}
