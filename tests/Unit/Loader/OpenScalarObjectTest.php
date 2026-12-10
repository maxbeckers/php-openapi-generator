<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\OpenScalarObject;
use PHPUnit\Framework\TestCase;

final class OpenScalarObjectTest extends TestCase
{
    public function testRecognizesOnlyRequiredOpenScalarObjects(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['anchor' => ['type' => 'string'], 'seconds' => ['type' => 'integer', 'format' => 'int64']],
            'required' => ['anchor', 'seconds'],
        ];
        self::assertTrue(OpenScalarObject::matches($schema));
        self::assertTrue(OpenScalarObject::matches($schema + ['additionalProperties' => true]));
        foreach ([
            ['additionalProperties' => false],
            ['additionalProperties' => ['type' => 'string']],
            ['required' => ['anchor']],
            ['required' => ['anchor', 'anchor']],
            ['maxProperties' => 3],
            ['allOf' => [['type' => 'object']]],
            ['properties' => ['anchor' => ['type' => 'string'], 'seconds' => ['type' => 'array']]],
            ['properties' => ['anchor' => ['type' => 'string', 'readOnly' => true], 'seconds' => ['type' => 'integer']]],
            ['properties' => ['anchor' => ['type' => 'string', 'default' => 'a'], 'seconds' => ['type' => 'integer']]],
            ['properties' => ['anchor' => ['type' => 'string', 'format' => 'date'], 'seconds' => ['type' => 'integer']]],
        ] as $change) {
            self::assertFalse(OpenScalarObject::matches(array_replace($schema, $change)));
        }
    }
}
