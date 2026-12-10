<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\NullableReferenceIntersection;
use PHPUnit\Framework\TestCase;

final class NullableReferenceIntersectionTest extends TestCase
{
    public function testOnlyEquivalentPlainReferencesAreAccepted(): void
    {
        $ref = ['$ref' => '#/components/schemas/User'];
        $nullable = ['anyOf' => [$ref, ['type' => 'null']]];
        $components = ['User' => ['type' => 'object'], 'Other' => ['type' => 'object'], 'Text' => ['type' => 'string']];
        self::assertTrue(NullableReferenceIntersection::supportsRaw([$nullable, ['allOf' => [$ref]]], $components));
        self::assertTrue(NullableReferenceIntersection::supportsRaw([$nullable, $nullable + ['description' => 'user']], $components));
        foreach ([
            [$nullable, ['$ref' => '#/components/schemas/Other']],
            [$nullable, $ref + ['minProperties' => 1]],
            [$nullable, ['anyOf' => [$nullable, ['type' => 'null']]]],
            [['anyOf' => [['$ref' => '#/components/schemas/Text'], ['type' => 'null']]], ['$ref' => '#/components/schemas/Text']],
            [$nullable, ['allOf' => [$ref, $ref]]],
        ] as $schemas) {
            self::assertFalse(NullableReferenceIntersection::supportsRaw($schemas, $components));
        }
    }
}
