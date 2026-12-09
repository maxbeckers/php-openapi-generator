<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\SchemaNormalizerPipeline;
use PHPUnit\Framework\TestCase;

final class SchemaNormalizerPipelineTest extends TestCase
{
    public function testNullableUnionNormalizersAreOptIn(): void
    {
        $schema = [
            'anyOf' => [
                ['type' => 'string', 'enum' => ['low']],
                ['type' => 'null'],
            ],
        ];
        $pipeline = new SchemaNormalizerPipeline();

        self::assertSame($schema, $pipeline->normalize($schema));
        self::assertSame(
            ['type' => ['string', 'null'], 'enum' => ['low', null]],
            $pipeline->normalize($schema, true),
        );
    }
}
