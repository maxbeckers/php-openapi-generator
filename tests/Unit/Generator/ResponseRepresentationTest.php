<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator;

use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentation;
use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use PHPUnit\Framework\TestCase;

final class ResponseRepresentationTest extends TestCase
{
    public function testStaticApiUsesStandardMediaTypes(): void
    {
        self::assertSame('json', ResponseRepresentation::kind('text/example+json; charset=utf-8'));
        self::assertSame('binary', ResponseRepresentation::kind('application/vnd.example.object'));
        self::assertSame('stream', ResponseRepresentation::kind('text/event-stream'));
    }

    public function testCustomMediaTypesAreIsolatedPerConfiguration(): void
    {
        $custom = new ResponseRepresentationRules(['Application/Vnd.Example.Object']);
        $default = new ResponseRepresentationRules();

        self::assertSame('json', $custom->kind('application/vnd.example.object; charset=utf-8'));
        self::assertSame('binary', $default->kind('application/vnd.example.object'));
        self::assertSame('binary', ResponseRepresentation::kind('application/vnd.example.object'));
        self::assertSame('binary', $custom->kind('application/vnd.other.object'));
    }
}
