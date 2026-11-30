<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\NullableObjectIntersectionCompatibility;
use PHPUnit\Framework\TestCase;

final class NullableObjectIntersectionCompatibilityTest extends TestCase
{
    public function testOnlyExactObjectPropertyIntersectionsAreReinterpreted(): void
    {
        $candidate = ['type' => ['null'], 'allOf' => [['$ref' => '#/components/schemas/User']], 'description' => 'Author'];
        $document = ['components' => ['schemas' => [
            'User' => ['type' => 'object'],
            'Other' => ['type' => 'string'],
            'Record' => [
                'type' => 'object',
                'properties' => [
                    'valid/name' => $candidate,
                    'constraint' => $candidate + ['not' => ['type' => 'null']],
                    'scalar' => ['type' => ['null'], 'allOf' => [['$ref' => '#/components/schemas/Other']]],
                    'missing' => ['type' => ['null'], 'allOf' => [['$ref' => '#/components/schemas/Missing']]],
                    'extraBranch' => ['type' => ['null'], 'allOf' => [['$ref' => '#/components/schemas/User'], ['type' => 'object']]],
                    'referenceSibling' => ['type' => ['null'], 'allOf' => [['$ref' => '#/components/schemas/User', 'minProperties' => 1]]],
                    'nested' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['author' => $candidate]]],
                ],
                'example' => $candidate,
            ],
        ]]];
        $before = $document;
        $pointers = (new NullableObjectIntersectionCompatibility())->normalize($document);

        self::assertSame([
            '/components/schemas/Record/properties/valid~1name',
            '/components/schemas/Record/properties/nested/items/properties/author',
        ], $pointers);
        $properties = $document['components']['schemas']['Record']['properties'];
        self::assertSame([
            'description' => 'Author',
            'anyOf' => [['$ref' => '#/components/schemas/User'], ['type' => 'null']],
        ], $properties['valid/name']);
        foreach (['constraint', 'scalar', 'missing', 'extraBranch', 'referenceSibling'] as $name) {
            self::assertSame($before['components']['schemas']['Record']['properties'][$name], $properties[$name]);
        }
        self::assertSame($candidate, $document['components']['schemas']['Record']['example']);
    }
}
