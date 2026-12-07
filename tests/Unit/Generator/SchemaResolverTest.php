<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Unit\Generator;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\SchemaKind;
use MaxBeckers\OpenApiGenerator\Generator\SchemaResolver;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Spec\Components;
use MaxBeckers\OpenApiGenerator\Spec\Discriminator;
use MaxBeckers\OpenApiGenerator\Spec\Schema;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

class SchemaResolverTest extends TestCase
{
    private SchemaResolver $resolver;

    protected function setUp(): void
    {
        $config = new GeneratorConfig();
        $naming = new NamingStrategy($config);
        $this->resolver = new SchemaResolver($naming);
    }

    // -------------------------------------------------------------------------
    // Basic classification
    // -------------------------------------------------------------------------

    public function testSchemaAndHoistedNamesAreIndependentOfTraversalOrder(): void
    {
        $resolve = static function (bool $reverse): array {
            $properties = [
                'first-name' => ['type' => 'object', 'properties' => ['first' => ['type' => 'string']]],
                'first_name' => ['type' => 'object', 'properties' => ['second' => ['type' => 'string']]],
            ];
            $schemas = [
                'root' => ['type' => 'object', 'properties' => $reverse ? array_reverse($properties, true) : $properties],
                'rootFirstName' => ['type' => 'object'],
                'root-first-name' => ['type' => 'object'],
            ];
            $loader = new OpenApiLoader();
            $spec = $loader->load(['components' => ['schemas' => $reverse ? array_reverse($schemas, true) : $schemas]]);
            $naming = new NamingStrategy(new GeneratorConfig());
            $kinds = (new SchemaResolver($naming))->resolve($spec->components);
            $names = [];
            foreach ($kinds as $name => $kind) {
                $names[$name] = $naming->generatedSchemaName($name, $kind);
            }
            ksort($names);

            return [$names, $spec->components->schemas['root']->properties['first-name']->ref,
                $spec->components->schemas['root']->properties['first_name']->ref];
        };

        self::assertSame($resolve(false), $resolve(true));
        [$names, $first, $second] = $resolve(false);
        self::assertNotSame($first, $second);
        self::assertCount(count($names), array_unique(array_map('strtolower', $names)));
    }

    public function testScalarSchemaClassifiedAsAlias(): void
    {
        $components = new Components();
        $components->schemas['UserId'] = $this->makeSchema(type: 'string');

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Alias, $kinds['UserId']);
    }

    public function testExplicitClassNamesAreExactAndTakePriorityOverAutomaticNames(): void
    {
        $config = new GeneratorConfig();
        $config->classPrefix = 'Api';
        $config->classSuffix = 'Dto';
        $naming = new NamingStrategy($config);
        $components = new Components();
        $components->schemas['source'] = $this->makeObjectSchema(['id']);
        $components->schemas['source']->extensions['x-php-class-name'] = 'ApiOtherDto';
        $components->schemas['Other'] = $this->makeObjectSchema(['name']);
        (new SchemaResolver($naming))->resolve($components);
        self::assertSame('ApiOtherDto', $naming->generatedSchemaName('source', SchemaKind::Object));
        self::assertNotSame('ApiOtherDto', $naming->generatedSchemaName('Other', SchemaKind::Object));
    }

    public function testCaseInsensitiveExplicitClassNameConflictsAreRejected(): void
    {
        $naming = new NamingStrategy(new GeneratorConfig());
        $components = new Components();
        foreach (['First' => 'DomainUser', 'Second' => 'domainuser'] as $name => $override) {
            $components->schemas[$name] = $this->makeObjectSchema(['id']);
            $components->schemas[$name]->extensions['x-php-class-name'] = $override;
        }
        $this->expectException(InvalidArgumentException::class);
        (new SchemaResolver($naming))->resolve($components);
    }

    public function testInlineAlternativesDoNotRenameExistingNamedTypes(): void
    {
        $spec = (new OpenApiLoader())->load(['components' => ['schemas' => [
            'Root' => ['type' => 'object', 'properties' => ['child' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]]]],
            'RootChild' => ['type' => 'object'],
            'RootChildInline' => ['type' => 'object'],
        ]]]);
        $naming = new NamingStrategy(new GeneratorConfig());
        $kinds = (new SchemaResolver($naming))->resolve($spec->components);
        self::assertSame('RootChild', $naming->generatedSchemaName('RootChild', SchemaKind::Object));
        self::assertSame('RootChildInline', $naming->generatedSchemaName('RootChildInline', SchemaKind::Object));
        $names = [];
        foreach ($kinds as $name => $kind) {
            $names[] = $naming->generatedSchemaName($name, $kind);
        }
        self::assertCount(count($names), array_unique(array_map('strtolower', $names)));
    }

    public function testTopLevelRefClassifiedAsAlias(): void
    {
        $components = new Components();
        $schema = new Schema();
        $schema->ref = '#/components/schemas/Address';
        $components->schemas['HomeAddress'] = $schema;
        $components->schemas['Address'] = $this->makeObjectSchema(['street']);

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Alias, $kinds['HomeAddress']);
    }

    public function testObjectSchemaClassifiedAsObject(): void
    {
        $components = new Components();
        $components->schemas['Address'] = $this->makeObjectSchema(['street', 'city']);

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Object, $kinds['Address']);
    }

    public function testEnumSchemaClassifiedAsEnum(): void
    {
        $components = new Components();
        $components->schemas['Color'] = $this->makeEnumSchema(['red', 'green', 'blue']);

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Enum, $kinds['Color']);
    }

    public function testIntegerEnumClassifiedAsEnum(): void
    {
        $components = new Components();
        $components->schemas['Priority'] = $this->makeEnumSchema([1, 2, 3], 'integer');

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Enum, $kinds['Priority']);
    }

    public function testArraySchemaClassifiedAsAlias(): void
    {
        $components = new Components();
        $items = new Schema();
        $items->ref = '#/components/schemas/Pet';
        $schema = new Schema();
        $schema->type = 'array';
        $schema->items = $items;
        $components->schemas['Pet'] = $this->makeObjectSchema(['id', 'name']);
        $components->schemas['Pets'] = $schema;

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Alias, $kinds['Pets']);
    }

    // -------------------------------------------------------------------------
    // allOf (extend pattern)
    // -------------------------------------------------------------------------

    public function testAllOfClassifiedAsObject(): void
    {
        $components = new Components();
        $components->schemas['Base'] = $this->makeObjectSchema(['id']);
        $components->schemas['Extended'] = $this->makeAllOfSchema(
            refName: 'Base',
            extraProps: ['name'],
        );

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Object, $kinds['Extended']);
    }

    // -------------------------------------------------------------------------
    // oneOf with discriminator → Object (concrete base class)
    // -------------------------------------------------------------------------

    public function testOneOfWithDiscriminatorClassifiedAsObject(): void
    {
        $components = new Components();
        $components->schemas['Dog'] = $this->makeObjectSchema(['type', 'breed']);
        $components->schemas['Cat'] = $this->makeObjectSchema(['type', 'indoor']);
        $components->schemas['Animal'] = $this->makeOneOfDiscriminatorSchema(
            refs: ['#/components/schemas/Dog', '#/components/schemas/Cat'],
            discriminatorProperty: 'type',
        );

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Object, $kinds['Animal']);
    }

    // -------------------------------------------------------------------------
    // Inline object hoisting
    // -------------------------------------------------------------------------

    public function testInlineObjectPropertyIsHoisted(): void
    {
        $components = new Components();

        $inlineAddress = new Schema();
        $inlineAddress->type = 'object';
        $inlineAddress->properties['line1'] = $this->makeSchema(type: 'string');

        $order = new Schema();
        $order->type = 'object';
        $order->properties['address'] = $inlineAddress;

        $components->schemas['Order'] = $order;

        $this->resolver->resolve($components);

        // Hoisted schema should now be in components->schemas
        self::assertArrayHasKey('OrderAddress', $components->schemas);
    }

    public function testHoistedInlineSchemaIsClassifiedAsObject(): void
    {
        $components = new Components();

        $inlineAddress = new Schema();
        $inlineAddress->type = 'object';
        $inlineAddress->properties['line1'] = $this->makeSchema(type: 'string');

        $order = new Schema();
        $order->type = 'object';
        $order->properties['address'] = $inlineAddress;

        $components->schemas['Order'] = $order;

        $kinds = $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Object, $kinds['OrderAddress']);
    }

    public function testNonInlineRefPropertyIsNotHoisted(): void
    {
        $components = new Components();

        $refProp = new Schema();
        $refProp->ref = '#/components/schemas/Address';

        $order = new Schema();
        $order->type = 'object';
        $order->properties['address'] = $refProp;

        $components->schemas['Address'] = $this->makeObjectSchema(['street']);
        $components->schemas['Order'] = $order;

        $this->resolver->resolve($components);

        // No extra hoisted key beyond what was there
        self::assertArrayNotHasKey('OrderAddress', $components->schemas);
    }

    // -------------------------------------------------------------------------
    // Circular reference detection
    // -------------------------------------------------------------------------

    public function testCircularDirectRefDetected(): void
    {
        $components = new Components();

        $parent = new Schema();
        $parent->ref = '#/components/schemas/Node';

        $node = new Schema();
        $node->type = 'object';
        $node->properties['value'] = $this->makeSchema(type: 'string');
        $node->properties['parent'] = $parent;

        $components->schemas['Node'] = $node;

        $this->resolver->resolve($components);

        self::assertContains('parent', $this->resolver->getCircularProperties('Node'));
    }

    public function testCircularArrayRefDetected(): void
    {
        $components = new Components();

        $itemRef = new Schema();
        $itemRef->ref = '#/components/schemas/Node';

        $children = new Schema();
        $children->type = 'array';
        $children->items = $itemRef;

        $node = new Schema();
        $node->type = 'object';
        $node->properties['value'] = $this->makeSchema(type: 'string');
        $node->properties['children'] = $children;

        $components->schemas['Node'] = $node;

        $this->resolver->resolve($components);

        self::assertContains('children', $this->resolver->getCircularProperties('Node'));
    }

    public function testNonCircularPropertyNotMarked(): void
    {
        $components = new Components();
        $components->schemas['Tag'] = $this->makeObjectSchema(['id', 'name']);
        $components->schemas['Pet'] = $this->makeObjectSchemaWithRef(['name'], ['tag' => 'Tag']);

        $this->resolver->resolve($components);

        self::assertNotContains('tag', $this->resolver->getCircularProperties('Pet'));
    }

    // -------------------------------------------------------------------------
    // getKind helper
    // -------------------------------------------------------------------------

    public function testGetKindAfterResolve(): void
    {
        $components = new Components();
        $components->schemas['Color'] = $this->makeEnumSchema(['red', 'green']);
        $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Enum, $this->resolver->getKind('Color'));
    }

    public function testGetKindForUnknownReturnsAlias(): void
    {
        $components = new Components();
        $this->resolver->resolve($components);

        self::assertSame(SchemaKind::Alias, $this->resolver->getKind('NonExistent'));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeSchema(string $type): Schema
    {
        $s = new Schema();
        $s->type = $type;

        return $s;
    }

    /** @param string[] $propertyNames */
    private function makeObjectSchema(array $propertyNames): Schema
    {
        $s = new Schema();
        $s->type = 'object';
        foreach ($propertyNames as $name) {
            $s->properties[$name] = $this->makeSchema('string');
        }

        return $s;
    }

    /**
     * @param string[] $scalarProps
     * @param array<string, string> $refProps map of propName => schemaName
     */
    private function makeObjectSchemaWithRef(array $scalarProps, array $refProps): Schema
    {
        $s = $this->makeObjectSchema($scalarProps);
        foreach ($refProps as $propName => $schemaName) {
            $ref = new Schema();
            $ref->ref = '#/components/schemas/' . $schemaName;
            $s->properties[$propName] = $ref;
        }

        return $s;
    }

    /** @param array<int, int|string> $values */
    private function makeEnumSchema(array $values, string $type = 'string'): Schema
    {
        $s = new Schema();
        $s->type = $type;
        $s->enum = $values;

        return $s;
    }

    /** @param string[] $extraProps */
    private function makeAllOfSchema(string $refName, array $extraProps): Schema
    {
        $ref = new Schema();
        $ref->ref = '#/components/schemas/' . $refName;

        $extra = new Schema();
        $extra->type = 'object';
        foreach ($extraProps as $name) {
            $extra->properties[$name] = $this->makeSchema('string');
        }

        $s = new Schema();
        $s->allOf = [$ref, $extra];

        return $s;
    }

    /** @param string[] $refs */
    private function makeOneOfDiscriminatorSchema(array $refs, string $discriminatorProperty): Schema
    {
        $members = array_map(static function (string $refStr): Schema {
            $s = new Schema();
            $s->ref = $refStr;

            return $s;
        }, $refs);

        $discriminator = new Discriminator();
        $discriminator->propertyName = $discriminatorProperty;

        $s = new Schema();
        $s->oneOf = $members;
        $s->discriminator = $discriminator;

        return $s;
    }
}
