<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\RequiredPropertyUnion;
use PHPUnit\Framework\TestCase;

final class RequiredPropertyUnionTest extends TestCase
{
    public function testOnlySafeRequiredPropertyAlternativesMatch(): void
    {
        $schema = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'anyOf' => [['required' => ['a']], ['required' => ['b']]],
        ];
        self::assertTrue(RequiredPropertyUnion::matches($schema));

        $unsafe = [];
        $unsafe[] = array_replace($schema, ['additionalProperties' => true]);
        $unsafe[] = array_replace($schema, ['oneOf' => [['required' => ['a']]]]);
        $unsafe[] = array_replace($schema, ['not' => ['required' => ['a', 'b']]]);
        $unsafe[] = array_replace($schema, ['anyOf' => [['required' => ['a'], 'type' => 'object'], ['required' => ['b']]]]);
        $unsafe[] = array_replace($schema, ['anyOf' => [['required' => ['unknown']], ['required' => ['b']]]]);
        $unsafe[] = array_replace($schema, ['anyOf' => [['required' => []], ['required' => ['b']]]]);
        foreach ([
            ['type' => ['string', 'null']],
            ['type' => 'string', 'nullable' => true],
            ['type' => 'string', 'default' => 'x'],
            ['type' => 'string', 'readOnly' => true],
            ['type' => 'string', 'writeOnly' => true],
            ['$ref' => '#/components/schemas/A'],
            ['type' => 'string', 'oneOf' => [['type' => 'string']]],
        ] as $property) {
            $candidate = $schema;
            $candidate['properties']['a'] = $property;
            $unsafe[] = $candidate;
        }
        foreach ($unsafe as $candidate) {
            self::assertFalse(RequiredPropertyUnion::matches($candidate));
        }
    }
}
