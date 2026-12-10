<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Validation\Preflight;

use MaxBeckers\OpenApiGenerator\Validation\Preflight\RawNode;
use PHPUnit\Framework\TestCase;

final class RawNodeTest extends TestCase
{
    public function testResolvesReferencePointersAndPreservesExternalReferences(): void
    {
        self::assertSame(
            '/components/schemas/A~1B C',
            RawNode::referencePointer(
                ['$ref' => '#/components/schemas/A~1B%20C'],
                '/schemas/Fallback',
            ),
        );
        self::assertSame(
            '/schemas/Fallback',
            RawNode::referencePointer(
                ['$ref' => '../schemas/common.yaml#/Name'],
                '/schemas/Fallback',
            ),
        );
        self::assertSame('/schemas/Fallback', RawNode::referencePointer([], '/schemas/Fallback'));
    }

    public function testRecognizesOnlyBareComponentSchemaReferences(): void
    {
        self::assertTrue(RawNode::isBareComponentReference(['$ref' => '#/components/schemas/Pet']));
        self::assertFalse(RawNode::isBareComponentReference([
            '$ref' => '#/components/schemas/Pet',
            'description' => 'A pet',
        ]));
        self::assertFalse(RawNode::isBareComponentReference(['$ref' => './common.yaml#/Pet']));
        self::assertFalse(RawNode::isBareComponentReference(['$ref' => 42]));
    }

    public function testDetectsWhetherAComponentReferenceTargetsAnotherReference(): void
    {
        $raw = [
            'components' => [
                'schemas' => [
                    'Alias' => ['$ref' => '#/components/schemas/Pet'],
                    'Pet' => ['type' => 'object'],
                ],
            ],
        ];

        self::assertTrue(RawNode::targetsReference(
            ['$ref' => '#/components/schemas/Alias'],
            $raw,
        ));
        self::assertFalse(RawNode::targetsReference(
            ['$ref' => '#/components/schemas/Pet'],
            $raw,
        ));
        self::assertFalse(RawNode::targetsReference(
            ['$ref' => '#/components/schemas/Missing'],
            $raw,
        ));
    }

    public function testResolvesReferenceChainsAndOverlaysLocalSchemaValues(): void
    {
        $raw = [
            'components' => [
                'schemas' => [
                    'Pet' => ['type' => 'string', 'minLength' => 2],
                    'NamedPet' => ['$ref' => '#/components/schemas/Pet', 'description' => 'Named'],
                ],
            ],
        ];

        self::assertSame(
            ['type' => 'string', 'minLength' => 5, 'description' => 'Named', 'maxLength' => 20],
            RawNode::resolveLocalSchema([
                '$ref' => '#/components/schemas/NamedPet',
                'minLength' => 5,
                'maxLength' => 20,
            ], $raw),
        );
    }

    public function testStopsWhenResolvingCyclesOrReferencesThatCannotBeResolved(): void
    {
        $raw = [
            'components' => [
                'schemas' => [
                    'CycleA' => ['$ref' => '#/components/schemas/CycleB'],
                    'CycleB' => ['$ref' => '#/components/schemas/CycleA'],
                ],
            ],
        ];

        self::assertSame(
            ['$ref' => '#/components/schemas/CycleA'],
            RawNode::resolveLocalSchema(['$ref' => '#/components/schemas/CycleA'], $raw),
        );
        self::assertSame(
            ['$ref' => '#/components/schemas/Missing'],
            RawNode::resolveLocalSchema(['$ref' => '#/components/schemas/Missing'], $raw),
        );
        self::assertSame(
            ['$ref' => '../common.yaml#/Pet'],
            RawNode::resolveLocalSchema(['$ref' => '../common.yaml#/Pet'], $raw),
        );
    }

    public function testTraversesEscapedPointerTokensAndReturnsEmptyForMissingOrScalarNodes(): void
    {
        $raw = [
            'components' => [
                'schemas' => [
                    'A/B~C' => ['type' => 'string'],
                    'Version' => 'v1',
                ],
            ],
        ];

        self::assertSame(
            ['type' => 'string'],
            RawNode::nodeAt($raw, '/components/schemas/A~1B~0C'),
        );
        self::assertSame([], RawNode::nodeAt($raw, '/components/schemas/Version'));
        self::assertSame([], RawNode::nodeAt($raw, '/components/schemas/Unknown'));
    }
}
