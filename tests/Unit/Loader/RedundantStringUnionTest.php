<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\RedundantStringUnion;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use PHPUnit\Framework\TestCase;

final class RedundantStringUnionTest extends TestCase
{
    public function testEquivalentEnumeratedBranchesAreRemoved(): void
    {
        $schema = [
            'description' => 'Model',
            'x-note' => 'kept',
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'string', 'enum' => ['gpt-live-1', 'é']],
            ],
        ];
        self::assertSame(
            ['description' => 'Model', 'x-note' => 'kept', 'type' => 'string', 'minLength' => 1],
            RedundantStringUnion::normalize($schema),
        );
        $schema['anyOf'][0] = ['type' => 'string'];
        $schema['anyOf'][1]['enum'][] = '';
        self::assertSame(
            ['description' => 'Model', 'x-note' => 'kept', 'type' => 'string'],
            RedundantStringUnion::normalize($schema),
        );
    }

    public function testNonEquivalentOrUnprovenUnionsArePreserved(): void
    {
        $base = [
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'string', 'enum' => ['model']],
            ],
        ];
        $cases = [];
        $cases[] = ['oneOf' => $base['anyOf']];
        $cases[] = $base + ['maxLength' => 10];
        $case = $base;
        $case['anyOf'][1]['enum'] = [''];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][0]['minLength'] = 2;
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1]['enum'] = ['model', null];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1]['pattern'] = '^model';
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1] = ['type' => 'string'];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1]['description'] = [];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][0]['minLength'] = null;
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1]['enum'] = ['name' => 'model'];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1]['readOnly'] = true;
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][0]['writeOnly'] = true;
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][0]['deprecated'] = true;
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1] = ['type' => 'string', 'const' => ''];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1] = ['type' => 'string', 'const' => null];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][1]['const'] = 'model';
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][] = ['type' => 'null', 'readOnly' => true];
        $cases[] = $case;
        $case = $base;
        $case['anyOf'][] = ['type' => 'null'];
        $case['anyOf'][] = ['type' => 'null'];
        $cases[] = $case;
        foreach ($cases as $schema) {
            self::assertSame($schema, RedundantStringUnion::normalize($schema));
        }
    }

    public function testEquivalentConstBranchesAreRemoved(): void
    {
        $schema = [
            'description' => 'Model',
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'string', 'const' => 'dall-e-2'],
                ['type' => 'string', 'enum' => ['gpt-image-1']],
            ],
        ];
        self::assertSame(
            ['description' => 'Model', 'type' => 'string', 'minLength' => 1],
            RedundantStringUnion::normalize($schema),
        );
        $schema['anyOf'][] = ['type' => 'null'];
        self::assertSame(
            ['description' => 'Model', 'type' => ['string', 'null'], 'minLength' => 1],
            RedundantStringUnion::normalize($schema),
        );
    }

    public function testProgrammaticLoadingNormalizesInlineAndComponentSchemas(): void
    {
        $schema = [
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'string', 'enum' => ['model']],
            ],
        ];
        $spec = (new OpenApiLoader())->load([
            'openapi' => '3.1.0',
            'components' => ['schemas' => [
                'ModelId' => $schema,
                'Payload' => ['type' => 'object', 'properties' => ['model' => $schema]],
            ]],
        ]);
        self::assertSame('string', $spec->components->schemas['ModelId']->type);
        self::assertSame(1, $spec->components->schemas['ModelId']->minLength);
        $inline = $spec->components->schemas['Payload']->properties['model'];
        self::assertSame('string', $inline->type);
        self::assertSame(1, $inline->minLength);
        self::assertSame([], $inline->anyOf);
    }
}
