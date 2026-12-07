<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator;

use MaxBeckers\OpenApiGenerator\Generator\ResponseRepresentationRules;
use PHPUnit\Framework\TestCase;

final class ResponseRepresentationTest extends TestCase
{
    public function testDefaultRulesUseStandardMediaTypes(): void
    {
        self::assertSame('json', (new ResponseRepresentationRules())->kind('text/example+json; charset=utf-8'));
        self::assertSame('binary', (new ResponseRepresentationRules())->kind('application/vnd.example.object'));
        self::assertSame('stream', (new ResponseRepresentationRules())->kind('text/event-stream'));
    }

    public function testExplicitCustomMediaTypesAndObjectSuffixInference(): void
    {
        $custom = new ResponseRepresentationRules(['Application/Vnd.Example.Object']);
        $default = new ResponseRepresentationRules();

        self::assertSame('json', $custom->kind('application/vnd.example.object; charset=utf-8'));
        self::assertSame('binary', $default->kind('application/vnd.example.object'));
        self::assertSame('binary', $custom->kind('application/vnd.other.object'));
        self::assertTrue($default->isInferredObjectJson('application/vnd.example.object'));
        self::assertSame('binary', $default->kind('application/vnd.other.custom'));
    }
}
