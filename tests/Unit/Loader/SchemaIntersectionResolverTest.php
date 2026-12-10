<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Loader;

use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use PHPUnit\Framework\TestCase;

class SchemaIntersectionResolverTest extends TestCase
{
    /** @var string[] */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
    }

    public function testScalarAllOfIntersectionsCombineBoundsEnumsAndPatterns(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'Base' => [
                    'type' => 'string',
                    'minLength' => 2,
                    'maxLength' => 20,
                    'pattern' => '^[a-z]+$',
                    'enum' => ['aaaa', 'aaaaa', 'abcdef'],
                ],
                'Constrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/Base'],
                        [
                            'type' => 'string',
                            'minLength' => 4,
                            'maxLength' => 10,
                            'pattern' => '^[a-z]{4,}$',
                            'enum' => ['aaaaa', 'zzzzzz'],
                        ],
                    ],
                ],
                'NumberBase' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                'NumberConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NumberBase'],
                        [
                            'type' => 'number',
                            'minimum' => 20,
                            'exclusiveMinimum' => true,
                            'maximum' => 80,
                            'exclusiveMaximum' => true,
                        ],
                    ],
                ],
                'MultipleBase' => ['type' => 'integer', 'multipleOf' => 6],
                'MultipleConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/MultipleBase'],
                        ['type' => 'integer', 'multipleOf' => 8],
                    ],
                ],
                'NullableBase' => ['type' => ['string', 'null'], 'maxLength' => 20],
                'NullableConstrained' => [
                    '$ref' => '#/components/schemas/NullableBase',
                    'minLength' => 3,
                ],
                'ArrayBase' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 10,
                    'items' => ['type' => 'string', 'minLength' => 2],
                ],
                'ArrayConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/ArrayBase'],
                        [
                            'type' => 'array',
                            'maxItems' => 4,
                            'uniqueItems' => true,
                            'items' => ['type' => 'string', 'maxLength' => 8],
                        ],
                    ],
                ],
                'ObjectBase' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string', 'minLength' => 2]],
                ],
                'ObjectConstrained' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/ObjectBase'],
                        [
                            'type' => 'object',
                            'required' => ['label'],
                            'properties' => [
                                'name' => ['type' => 'string', 'maxLength' => 6],
                                'label' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ]],
        ]);

        $spec = (new OpenApiLoader())->loadFile($root);
        $string = $spec->components->schemas['Constrained'];
        self::assertSame('string', $string->type);
        self::assertSame(4, $string->minLength);
        self::assertSame(10, $string->maxLength);
        self::assertSame(['aaaaa'], $string->enum);
        self::assertSame(['^[a-z]+$', '^[a-z]{4,}$'], $string->patterns);
        self::assertSame([], $string->allOf);

        $number = $spec->components->schemas['NumberConstrained'];
        self::assertSame('number', $number->type);
        self::assertSame(20, $number->minimum);
        self::assertTrue($number->exclusiveMinimum);
        self::assertSame(80, $number->maximum);
        self::assertTrue($number->exclusiveMaximum);

        $multiple = $spec->components->schemas['MultipleConstrained'];
        self::assertSame('integer', $multiple->type);
        self::assertSame(24, $multiple->multipleOf);
        self::assertSame([], $multiple->allOf);

        $nullable = $spec->components->schemas['NullableConstrained'];
        self::assertSame('string', $nullable->type);
        self::assertTrue($nullable->nullable);
        self::assertSame(3, $nullable->minLength);
        self::assertSame([], $nullable->allOf);

        $array = $spec->components->schemas['ArrayConstrained'];
        self::assertSame('array', $array->type);
        self::assertSame(1, $array->minItems);
        self::assertSame(4, $array->maxItems);
        self::assertTrue($array->uniqueItems);
        self::assertSame(2, $array->items?->minLength);
        self::assertSame(8, $array->items?->maxLength);
        self::assertSame([], $array->allOf);

        $object = $spec->components->schemas['ObjectConstrained'];
        self::assertSame(2, $object->properties['name']->minLength);
        self::assertSame(6, $object->properties['name']->maxLength);
        self::assertSame(['name'], $spec->components->schemas['ObjectBase']->required);
        self::assertSame(['label'], $object->allOf[1]->required);
        self::assertCount(2, $object->allOf);
    }

    public function testOpenApi30NullableIsNotRemovedByAnUnconstrainedIntersectionBranch(): void
    {
        $root = $this->createJsonSpec([
            'components' => ['schemas' => [
                'NullableName' => ['type' => 'string', 'nullable' => true, 'maxLength' => 20],
                'StillNullable' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NullableName'],
                        ['maxLength' => 10],
                    ],
                ],
                'NotNullable' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NullableName'],
                        ['type' => 'string', 'minLength' => 4],
                    ],
                ],
            ]],
        ]);
        $document = json_decode((string) file_get_contents($root), true, 512, JSON_THROW_ON_ERROR);
        $document['openapi'] = '3.0.3';
        $this->write($root, json_encode($document, JSON_THROW_ON_ERROR));

        $spec = (new OpenApiLoader())->loadFile($root);

        self::assertTrue($spec->components->schemas['StillNullable']->nullable);
        self::assertFalse($spec->components->schemas['NotNullable']->nullable);
    }

    /** @param array<string, mixed> $extra */
    private function createJsonSpec(array $extra): string
    {
        $path = $this->createDirectory() . '/openapi.json';
        $contents = json_encode(array_replace([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Test', 'version' => '1.0.0'],
            'paths' => (object) [],
        ], $extra), JSON_THROW_ON_ERROR);
        $this->write($path, $contents);

        return $path;
    }

    private function createDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/openapi-intersection-' . uniqid('', true);
        mkdir($directory);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function write(string $path, string $contents): void
    {
        self::assertNotFalse(file_put_contents($path, $contents));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
