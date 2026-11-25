<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\TestCase;

final class GeneratedModelRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const FIXTURES_DIR = __DIR__ . '/../Fixtures';

    /** @var list<\Closure(string): void> */
    private array $autoloaders = [];

    protected function setUp(): void
    {
        $this->initializeGeneratedCodeTestSupport();
    }

    protected function tearDown(): void
    {
        foreach ($this->autoloaders as $autoloader) {
            spl_autoload_unregister($autoloader);
        }
        $this->removeGeneratedCodeOutput();
    }

    public function testRoundTripPreservesDatesArraysNestedObjectsAndAdditionalProperties(): void
    {
        $namespace = $this->generateModels('runtime-models.yaml', static function (GeneratorConfig $config): void {
            $config->typeMapping = ['uuid' => 'string'];
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);

        $input = [
            'name' => 'Ada',
            'identifier' => 'customer-42',
            'createdAt' => '2026-09-29T10:15:30+00:00',
            'birthDate' => '1990-02-03',
            'note' => null,
            'labels' => ['priority', 'verified'],
            'addresses' => [
                ['street' => '1 Main Street', 'city' => 'London'],
                ['street' => '2 High Street', 'city' => 'Oxford'],
            ],
            'metadata' => ['source' => 'import', 'attempts' => '2'],
        ];

        $class = $namespace . '\\RuntimePayload';
        $model = $class::fromArray($input);

        self::assertSame($input['metadata'], $model->metadata->toArray());
        self::assertEqualsCanonicalizing($input, $model->toArray());
        self::assertSame('2026-09-29T10:15:30+00:00', $model->createdAt->format(DATE_ATOM));
        self::assertSame('1990-02-03', $model->birthDate->format('Y-m-d'));
        self::assertCount(2, $model->addresses);
        self::assertSame('London', $model->addresses[0]->city);
    }

    public function testDeclaredStressExamplesRoundTripThroughGeneratedModels(): void
    {
        $namespace = $this->generateModels('corpus-stress.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $fixture = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents(self::FIXTURES_DIR . '/corpus-stress.yaml'),
        );
        $schemas = $fixture['components']['schemas'];

        $record = ($namespace . '\\Record')::fromArray($schemas['Record']['example']);
        self::assertInstanceOf($namespace . '\\Entity', $record);
        self::assertEquals($schemas['Record']['example'], $record->toArray());

        foreach (['CreatedEvent', 'DeletedEvent'] as $name) {
            $example = $schemas[$name]['example'];
            $event = ($namespace . '\\Event')::fromArray($example);
            self::assertInstanceOf($namespace . '\\' . $name, $event);
            self::assertEquals($example, $event->toArray());
        }

        $examples = $fixture['paths']['/records/{id}']['patch']['requestBody']['content']['application/json']['examples'];
        $patchClass = $namespace . '\\RecordPatch';
        foreach (['absent', 'explicitNull'] as $name) {
            $wire = $examples[$name]['value'];
            self::assertSame($wire, $patchClass::fromArray($wire)->toArray());
        }
        self::assertSame(($namespace . '\\UnsetValue')::Value, $patchClass::fromArray($examples['absent']['value'])->note);
        self::assertNull($patchClass::fromArray($examples['explicitNull']['value'])->note);
        $uploadExample = $fixture['paths']['/records/{id}/attachment']['post']['requestBody']['content']['multipart/form-data']['example'];
        self::assertSame($uploadExample, ($namespace . '\\AttachmentUpload')::fromArray($uploadExample)->toArray());
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testScalarSchemaReferencesHydrateSerializeAndValidate(): void
    {
        $namespace = $this->generateModels('scalar-schema-aliases.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Payload';
        $wire = ['identifier' => 'id-123', 'timestamp' => '2026-09-29T10:15:30+00:00', 'value' => ['a' => 1]];
        $model = $class::fromArray($wire);

        self::assertInstanceOf(\DateTimeImmutable::class, $model->timestamp);
        self::assertSame($wire, $model->toArray());
        self::assertSame([], $model->validate());
        self::assertNotEmpty($class::fromArray(array_replace($wire, ['identifier' => 'bad']))->validate());
        $invalidItems = $class::fromArray(array_replace($wire, ['identifiers' => [42, 'id-ok', 'id-ok']]));
        self::assertContains('identifiers.0 must be a string.', $invalidItems->validate());
        self::assertContains('identifiers must contain unique items.', $invalidItems->validate());
        self::assertContains('identifiers must contain at least 1 item(s).', $class::fromArray(array_replace($wire, ['identifiers' => []]))->validate());
        $withTimestampArray = array_replace($wire, ['timestamps' => ['2026-09-29T10:15:30+00:00']]);
        $timestampModel = $class::fromArray($withTimestampArray);
        self::assertInstanceOf(\DateTimeImmutable::class, $timestampModel->timestamps[0]);
        self::assertSame($withTimestampArray, $timestampModel->toArray());
        self::assertSame([], $timestampModel->validate());
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testNullableEnumArraysRespectUnknownValuePolicies(): void
    {
        foreach ([EnumUnknownDefault::Null, EnumUnknownDefault::Throw, EnumUnknownDefault::Raw] as $policy) {
            $namespace = $this->generateModels('nullable-enums.yaml', static function (GeneratorConfig $config) use ($policy): void {
                $config->enumUnknownDefault = $policy;
                $config->validationStrategy = ValidationStrategy::NativeMethod;
            });
            $this->registerModelAutoloader($namespace);
            $class = $namespace . '\\EnumArrays';
            $wire = ['requiredValues' => [null, 'queued'], 'optionalValues' => ['sent', null]];
            $model = $class::fromArray($wire);
            self::assertSame($wire, $model->toArray());
            self::assertSame([], $model->validate());
            try {
                $class::fromArray(['requiredValues' => [], 'nonNullableValues' => [null]]);
                if ($policy !== EnumUnknownDefault::Raw) {
                    self::fail('Null is not permitted for non-nullable enum array items.');
                }
            } catch (\InvalidArgumentException|\ValueError) {
                self::assertNotSame(EnumUnknownDefault::Raw, $policy);
            }

            if ($policy === EnumUnknownDefault::Raw) {
                self::assertNotNull($class::fromArray(['requiredValues' => ['unknown']])->requiredValues[0]);
            } else {
                try {
                    $class::fromArray(['requiredValues' => ['unknown']]);
                    self::fail('Unknown enum array values must be rejected.');
                } catch (\InvalidArgumentException|\ValueError) {
                    self::assertTrue(true);
                }
            }

            $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
            $this->removeGeneratedCodeOutput();
            $this->initializeGeneratedCodeTestSupport();
        }
    }

    public function testBooleanEnumsHydrateAndSerializeAsBooleans(): void
    {
        $namespace = $this->generateModels('boolean-enums.yaml');
        $this->registerModelAutoloader($namespace);

        $payloadClass = $namespace . '\\BooleanEnumPayload';
        $disabled = $namespace . '\\Disabled';
        $state = $namespace . '\\SwitchState';
        $payload = $payloadClass::fromArray(['disabled' => false, 'state' => true]);

        self::assertSame($disabled::FalseValue, $payload->disabled);
        self::assertSame($state::TrueValue, $payload->state);
        self::assertSame(['disabled' => false, 'state' => true], $payload->toArray());
        self::assertSame($payload->toArray(), $payloadClass::fromArray($payload->toArray())->toArray());

        try {
            $payloadClass::fromArray(['disabled' => true, 'state' => true]);
            self::fail('A boolean value outside the enum must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Unknown value for disabled', $exception->getMessage());
        }
    }

    public function testObjectAllOfMergesRequiredPropertiesAndConjunctiveConstraints(): void
    {
        $namespace = $this->generateModels('object-allof-intersections.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\Combined';
        $wire = ['id' => 'id-1', 'shared' => 'value', 'name' => 'example'];
        $model = $class::fromArray($wire);

        self::assertSame($wire, $model->toArray());
        self::assertSame([], $model->validate());
        self::assertContains(
            'shared must have length <= 6.',
            $class::fromArray(['id' => 'id-1', 'shared' => 'too-long', 'name' => 'example'])->validate(),
        );

        try {
            $class::fromArray(['id' => 'id-1', 'shared' => 'value']);
            self::fail('Required properties from allOf branches must be merged.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('name', $exception->getMessage());
        }
    }

    public function testSentinelPresencePreservesAbsentAndExplicitNullValues(): void
    {
        $namespace = $this->generateModels('property-presence.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\PatchPayload';
        $unset = $namespace . '\\UnsetValue';
        $payload = $class::fromArray([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalNullable' => null,
            'optionalNullDefault' => null,
            'optionalArray' => [],
        ]);

        self::assertSame($unset::Value, $payload->optionalValue);
        self::assertSame($unset::Value, $payload->optionalDefault);
        self::assertNull($payload->optionalNullable);
        self::assertNull($payload->optionalNullDefault);
        self::assertSame([], $payload->optionalArray);
        self::assertSame([], $payload->validate());
        self::assertSame([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalNullable' => null,
            'optionalNullDefault' => null,
            'optionalArray' => [],
        ], $payload->toArray());
        self::assertSame($payload->toArray(), $class::fromArray($payload->toArray())->toArray());
        $constructed = new $class(requiredValue: 'required', requiredNullable: null);
        self::assertSame($unset::Value, $constructed->optionalValue);
        self::assertSame($unset::Value, $constructed->optionalNullable);
        self::assertSame($unset::Value, $constructed->optionalDefault);
        self::assertSame($unset::Value, $constructed->optionalNullDefault);

        $explicitDefault = $class::fromArray([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalDefault' => 'server',
        ]);
        self::assertSame('server', $explicitDefault->toArray()['optionalDefault']);
        self::assertContains(
            'optionalValue must have length >= 2.',
            $class::fromArray([
                'requiredValue' => 'required',
                'requiredNullable' => null,
                'optionalValue' => 'x',
            ])->validate(),
        );

        try {
            $class::fromArray(['requiredNullable' => null]);
            self::fail('A missing required property must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('requiredValue', $exception->getMessage());
        }

        try {
            $class::fromArray([
                'requiredValue' => 'required',
                'requiredNullable' => null,
                'optionalValue' => null,
            ]);
            self::fail('Null must not be accepted for an optional non-nullable property.');
        } catch (\TypeError) {
            self::assertTrue(true);
        }
    }

    public function testSentinelFactoryAppliesDefaultsOnlyToMissingOptionalProperties(): void
    {
        $namespace = $this->generateModels('property-presence.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\PatchPayload';
        $unset = $namespace . '\\UnsetValue';
        $input = ['requiredValue' => 'required', 'requiredNullable' => null, 'optionalNullableWithDefault' => null];
        $ordinary = $class::fromArray($input);
        self::assertSame($unset::Value, $ordinary->optionalDefault);
        self::assertSame($unset::Value, $ordinary->optionalState);

        $payload = $class::fromArrayWithDefaults($input);
        self::assertSame($unset::Value, $payload->optionalValue);
        self::assertSame($unset::Value, $payload->optionalArray);
        self::assertNull($payload->optionalNullableWithDefault);
        self::assertSame('queued', $payload->optionalState->value);
        self::assertSame('sent', $payload->optionalStateOverride->value);
        self::assertSame('2026-01-02', $payload->optionalDate->format('Y-m-d'));
        self::assertSame($unset::Value, $payload->optionalChild->childDefault);
        self::assertSame([], $payload->validate());
        self::assertSame([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalDefault' => 'server',
            'optionalNullDefault' => null,
            'optionalNullableWithDefault' => null,
            'optionalBoolean' => false,
            'optionalDate' => '2026-01-02',
            'optionalState' => 'queued',
            'optionalStateOverride' => 'sent',
            'optionalDefaultArray' => ['one', 'two'],
            'optionalChild' => ['label' => 'example'],
        ], $payload->toArray());
        self::assertSame($payload->toArray(), $class::fromArray($payload->toArray())->toArray());

        $overridden = $class::fromArrayWithDefaults([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalDefault' => 'custom',
            'optionalNullableWithDefault' => 'custom',
            'optionalBoolean' => true,
        ]);
        self::assertSame('custom', $overridden->optionalDefault);
        self::assertSame('custom', $overridden->optionalNullableWithDefault);
        self::assertTrue($overridden->optionalBoolean);
        self::assertSame('inner', ($namespace . '\\Child')::fromArrayWithDefaults(['label' => 'nested'])->childDefault);
        $optionalOnly = ($namespace . '\\OptionalOnly')::fromArrayWithDefaults();
        self::assertSame(['enabled' => false], $optionalOnly->toArray());
        self::assertSame($unset::Value, $optionalOnly->note);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required property requiredValue.');
        $class::fromArrayWithDefaults(['requiredNullable' => null]);
    }

    public function testSentinelFactoryAppliesInheritedAndDiscriminatorChildDefaults(): void
    {
        $namespace = $this->generateModels('presence-inheritance.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $base = $namespace . '\\Base';
        $child = $namespace . '\\Child';
        $unset = $namespace . '\\UnsetValue';

        $payload = $base::fromArrayWithDefaults(['kind' => 'child']);
        self::assertInstanceOf($child, $payload);
        self::assertSame($unset::Value, $payload->noDefault);
        self::assertSame(['kind' => 'child', 'baseDefault' => 'base', 'childDefault' => 10], $payload->toArray());
        self::assertSame(
            ['kind' => 'child', 'baseDefault' => 'override', 'childDefault' => 0],
            $child::fromArrayWithDefaults(['kind' => 'child', 'baseDefault' => 'override', 'childDefault' => 0])->toArray(),
        );
    }

    public function testSentinelFactoryAppliesDefaultsAfterUnionBranchSelection(): void
    {
        $namespace = $this->generateModels('presence-union.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $union = $namespace . '\\Message';

        $payload = $union::fromArrayWithDefaults(['text' => 'hello']);
        self::assertInstanceOf($namespace . '\\TextMessage', $payload);
        self::assertSame(['text' => 'hello', 'language' => 'en'], $payload->toArray());
        self::assertSame(
            ['number' => 3, 'unit' => 'kg'],
            $union::fromArrayWithDefaults(['number' => 3, 'unit' => 'kg'])->toArray(),
        );
        $this->expectException(\InvalidArgumentException::class);
        $union::fromArrayWithDefaults(['text' => 'hello', 'number' => 3]);
    }

    public function testNullableValuesAreOmittedOrIncludedAccordingToConfiguration(): void
    {
        foreach ([true, false] as $omitNulls) {
            $namespace = $this->generateModels(
                'feature-test.yaml',
                static function (GeneratorConfig $config) use ($omitNulls): void {
                    $config->omitNullsInToArray = $omitNulls;
                },
            );
            $this->registerModelAutoloader($namespace);

            $orderClass = $namespace . '\\Order';
            $order = $orderClass::fromArray([
                'id' => 'order-1',
                'status' => 'pending',
                'total' => ['amount' => 250, 'currency' => 'USD'],
                'shippingAddress' => null,
                'notes' => null,
            ]);
            $serialized = $order->toArray();

            self::assertSame('pending', $serialized['status']);
            if ($omitNulls) {
                self::assertArrayNotHasKey('shippingAddress', $serialized);
                self::assertArrayNotHasKey('notes', $serialized);
            } else {
                self::assertArrayHasKey('shippingAddress', $serialized);
                self::assertNull($serialized['shippingAddress']);
                self::assertArrayHasKey('notes', $serialized);
                self::assertNull($serialized['notes']);
            }

            $this->removeGeneratedCodeOutput();
            $this->initializeGeneratedCodeTestSupport();
        }
    }

    public function testEnumUnknownValuesFollowAllConfiguredPolicies(): void
    {
        foreach ([
            [EnumUnknownDefault::Null, null],
            [EnumUnknownDefault::Throw, \ValueError::class],
            [EnumUnknownDefault::Raw, 'pending'],
        ] as [$policy, $expected]) {
            $namespace = $this->generateModels(
                'feature-test.yaml',
                static function (GeneratorConfig $config) use ($policy): void {
                    $config->enumUnknownDefault = $policy;
                },
            );
            $this->registerModelAutoloader($namespace);

            $enumClass = $namespace . '\\OrderStatus';
            if ($expected === \ValueError::class) {
                try {
                    $enumClass::fromArray('unknown');
                    self::fail('Throw policy must reject unknown enum values.');
                } catch (\ValueError) {
                    self::assertTrue(true);
                }
            } elseif ($expected === null) {
                self::assertNull($enumClass::fromArray('unknown'));
            } else {
                self::assertSame($expected, $enumClass::fromArray('unknown')->value);
            }

            $this->removeGeneratedCodeOutput();
            $this->initializeGeneratedCodeTestSupport();
        }
    }

    public function testMissingRequiredEnumValueThrowsDuringHydration(): void
    {
        $namespace = $this->generateModels('feature-test.yaml');
        $this->registerModelAutoloader($namespace);

        $orderClass = $namespace . '\\Order';
        $this->expectException(\InvalidArgumentException::class);
        $orderClass::fromArray([
            'id' => 'order-1',
            'total' => ['amount' => 250, 'currency' => 'USD'],
        ]);
    }

    public function testNullableEnumsPreserveNullRequirednessDefaultsAndRoundTrips(): void
    {
        $namespace = $this->generateModels('nullable-enums.yaml', static function (GeneratorConfig $config): void {
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);

        $payloadClass = $namespace . '\\NullablePayload';
        $payload = $payloadClass::fromArray([
            'requiredString' => null,
            'requiredInteger' => 2,
            'requiredInlineInteger' => null,
            'optionalString' => null,
            'defaultNull' => null,
            'defaultedInlineString' => null,
        ]);

        self::assertNull($payload->requiredString);
        self::assertSame(2, $payload->requiredInteger->value);
        self::assertNull($payload->requiredInlineInteger);
        self::assertNull($payload->optionalString);
        self::assertNull($payload->defaultNull);
        self::assertNull($payload->defaultedInlineString);
        self::assertSame([
            'requiredString' => null,
            'requiredInteger' => 2,
            'requiredInlineInteger' => null,
            'optionalString' => null,
            'defaultNull' => null,
            'defaultedInlineString' => null,
        ], $payload->toArray());

        $withoutOptional = $payloadClass::fromArray([
            'requiredString' => 'queued',
            'requiredInteger' => null,
            'requiredInlineInteger' => 3,
        ]);
        self::assertNull($withoutOptional->optionalString);
        self::assertNull($withoutOptional->defaultNull);
        self::assertSame('queued', $withoutOptional->requiredString->value);
        self::assertSame('present', $withoutOptional->defaultedInlineString);
        self::assertSame([
            'requiredString' => 'queued',
            'requiredInteger' => null,
            'requiredInlineInteger' => 3,
            'optionalString' => null,
            'defaultNull' => null,
            'defaultedInlineString' => 'present',
        ], $withoutOptional->toArray());

        try {
            $payloadClass::fromArray(['requiredInteger' => 1, 'requiredInlineInteger' => 3]);
            self::fail('A missing required nullable enum must not be treated as an explicit null.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('requiredString', $exception->getMessage());
        }

        try {
            $payloadClass::fromArray([
                'requiredString' => 'unknown',
                'requiredInteger' => 1,
                'requiredInlineInteger' => 3,
            ]);
            self::fail('An unknown non-null value must not be accepted as an explicit null.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Unknown value for requiredString', $exception->getMessage());
        }
    }

    public function testMultipleSchemaTypesPreserveScalarAndContainerValues(): void
    {
        $namespace = $this->generateModels('type-unions.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\UnionPayload';
        $input = [
            'scalar' => 4.25,
            'nullableScalar' => null,
            'listOrString' => [1, 2],
            'objectOrString' => ['kind' => 'custom'],
            'modelsOrString' => [['label' => 'first']],
        ];
        $model = $class::fromArray($input);

        self::assertSame($input, $model->toArray());
        self::assertSame('first', $model->modelsOrString[0]->label);
        self::assertSame([], $model->validate());

        $model = $class::fromArray([
            'scalar' => 'four',
            'nullableScalar' => 7,
            'listOrString' => 'items',
            'objectOrString' => 'record',
            'modelsOrString' => 'models',
        ]);
        self::assertSame([
            'scalar' => 'four',
            'nullableScalar' => 7,
            'listOrString' => 'items',
            'objectOrString' => 'record',
            'modelsOrString' => 'models',
        ], $model->toArray());

        try {
            $class::fromArray(['scalar' => []]);
            self::fail('Values outside the declared type union must be rejected.');
        } catch (\TypeError) {
            self::assertTrue(true);
        }
    }

    public function testNullOmissionDoesNotDropRequiredNullableEnumProperties(): void
    {
        $namespace = $this->generateModels('nullable-enums.yaml');
        $this->registerModelAutoloader($namespace);

        $payloadClass = $namespace . '\\NullablePayload';
        $payload = $payloadClass::fromArray([
            'requiredString' => null,
            'requiredInteger' => null,
            'requiredInlineInteger' => null,
        ]);

        self::assertArrayHasKey('requiredString', $payload->toArray());
        self::assertNull($payload->toArray()['requiredString']);
        self::assertArrayHasKey('requiredInteger', $payload->toArray());
        self::assertNull($payload->toArray()['requiredInteger']);
        self::assertArrayHasKey('requiredInlineInteger', $payload->toArray());
        self::assertArrayNotHasKey('optionalString', $payload->toArray());
    }

    public function testCompositionAndDiscriminatorModelsExecuteAndRoundTrip(): void
    {
        $namespace = $this->generateModels('composition-test.yaml');
        $this->registerModelAutoloader($namespace);

        $animalClass = $namespace . '\\Animal';
        $dog = $animalClass::fromArray(['type' => 'dog', 'breed' => 'collie']);
        self::assertInstanceOf($namespace . '\\Dog', $dog);
        self::assertSame(['type' => 'dog', 'breed' => 'collie'], $dog->toArray());

        $cat = $animalClass::fromArray(['type' => 'cat', 'indoor' => true]);
        self::assertInstanceOf($namespace . '\\Cat', $cat);
        $unknown = $animalClass::fromArray(['type' => 'bird']);
        self::assertInstanceOf($animalClass, $unknown);

        $addressClass = $namespace . '\\NamedAddress';
        $address = $addressClass::fromArray([
            'street' => '1 Main Street',
            'city' => 'London',
            'label' => 'home',
        ]);
        self::assertSame(
            ['street' => '1 Main Street', 'city' => 'London', 'label' => 'home'],
            $address->toArray(),
        );
    }

    public function testAllOfObjectIntersectionsCombineRequiredProperties(): void
    {
        $namespace = $this->generateModels('composition-test.yaml');
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NamedAddress';
        $constructor = (new \ReflectionClass($class))->getConstructor();
        self::assertNotFalse($constructor);

        $requiredParameters = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            array_filter(
                $constructor->getParameters(),
                static fn (\ReflectionParameter $parameter): bool => !$parameter->isOptional(),
            ),
        );
        self::assertContains('label', $requiredParameters);

        $intersectionNamespace = $this->generateModels('ref-intersections.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($intersectionNamespace);
        $nestedClass = $intersectionNamespace . '\\NestedConstrained';
        $validNested = $nestedClass::fromArray(['nested' => ['first' => 'ok', 'second' => 'yes']]);
        self::assertSame(['nested' => ['second' => 'yes', 'first' => 'ok']], $validNested->toArray());
        self::assertContains(
            'nested.first must have length >= 2.',
            $nestedClass::fromArray(['nested' => ['first' => 'x', 'second' => 'yes']])->validate(),
        );
        self::assertContains(
            'nested.second must have length >= 3.',
            $nestedClass::fromArray(['nested' => ['first' => 'ok', 'second' => 'no']])->validate(),
        );
    }

    public function testReferenceIntersectionValidationEnforcesEveryConjunctiveConstraint(): void
    {
        $namespace = $this->generateModels('ref-intersections.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\Payload';
        $valid = ['name' => 'abcde', 'count' => 20, 'labels' => ['ok'], 'records' => [['first' => 'ok', 'second' => 'yes']]];
        self::assertSame([], $class::fromArray($valid)->validate());
        self::assertSame('yes', $class::fromArray($valid)->records[0]->second);
        $tooShort = $class::fromArray(['name' => 'abc', 'count' => 20])->validate();
        self::assertCount(1, $tooShort);
        self::assertStringContainsString('length >= 4', $tooShort[0]);
        $wrongPattern = $class::fromArray(['name' => 'aBCD', 'count' => 20])->validate();
        self::assertCount(1, $wrongPattern);
        self::assertStringContainsString('match pattern ^[a-z]+$', $wrongPattern[0]);
        $exclusiveBoundary = $class::fromArray(['name' => 'abcde', 'count' => 10])->validate();
        self::assertCount(1, $exclusiveBoundary);
        self::assertStringContainsString('must be > 10', $exclusiveBoundary[0]);
        $tooManyLabels = $class::fromArray(array_replace($valid, ['labels' => ['ok', 'two', 'three']]))->validate();
        self::assertContains('labels must contain at most 2 item(s).', $tooManyLabels);
        $duplicateLabels = $class::fromArray(array_replace($valid, ['labels' => ['ok', 'ok']]))->validate();
        self::assertContains('labels must contain unique items.', $duplicateLabels);
        $tooFewLabels = $class::fromArray(array_replace($valid, ['labels' => []]))->validate();
        self::assertContains('labels must contain at least 1 item(s).', $tooFewLabels);
        $shortLabel = $class::fromArray(array_replace($valid, ['labels' => ['x']]))->validate();
        self::assertContains('labels.0 must have length >= 2.', $shortLabel);
        self::assertContains(
            'count must be a multiple of 10.',
            $class::fromArray(array_replace($valid, ['count' => 22]))->validate(),
        );
        $shortRecord = $class::fromArray(array_replace($valid, ['records' => [['first' => 'x', 'second' => 'yes']]]))->validate();
        self::assertContains('records.0.first must have length >= 2.', $shortRecord);

        $profileClass = $namespace . '\\Profile';
        self::assertSame([], $profileClass::fromArray(['name' => 'Ada', 'label' => 'home'])->validate());
        self::assertContains(
            'name must have length >= 2.',
            $profileClass::fromArray(['name' => 'A', 'label' => 'home'])->validate(),
        );
        self::assertContains(
            'name must have length <= 6.',
            $profileClass::fromArray(['name' => 'Beatrice', 'label' => 'home'])->validate(),
        );
        $profileConstructor = (new \ReflectionClass($profileClass))->getConstructor();
        self::assertNotFalse($profileConstructor);
        $requiredParameters = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            array_filter(
                $profileConstructor->getParameters(),
                static fn (\ReflectionParameter $parameter): bool => !$parameter->isOptional(),
            ),
        );
        self::assertContains('label', $requiredParameters);
    }

    public function testUndiscriminatedCompositionFailsRatherThanSilentlyLosingInput(): void
    {
        $namespace = $this->generateModels('composition-test.yaml');
        $this->registerModelAutoloader($namespace);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No schema branch matched UnlabelledAnimal.');
        ($namespace . '\\UnlabelledAnimal')::fromArray(['type' => 'dog', 'breed' => 'collie']);
    }

    public function testCircularTreeRoundTripsNestedChildren(): void
    {
        $namespace = $this->generateModels('composition-test.yaml');
        $this->registerModelAutoloader($namespace);

        $nodeClass = $namespace . '\\Node';
        $input = [
            'value' => 'root',
            'children' => [
                ['value' => 'child', 'children' => []],
            ],
        ];

        $node = $nodeClass::fromArray($input);
        self::assertSame([
            'value' => 'root',
            'children' => [
                ['value' => 'child', 'children' => []],
            ],
        ], $node->toArray());
        self::assertNull($node->parent);
        self::assertSame('child', $node->children[0]->value);
    }

    public function testDirectionalSerializationFiltersReadOnlyAndWriteOnlyFields(): void
    {
        $namespace = $this->generateModels(
            'read-write-flags.yaml',
            static function (GeneratorConfig $config): void {
                $config->splitReadWriteDtos = true;
            },
        );
        $this->registerModelAutoloader($namespace);

        $accountClass = $namespace . '\\Account';
        $account = $accountClass::fromArray([
            'id' => 17,
            'name' => 'Ada',
            'password' => 'secret-password',
            'nickname' => null,
        ]);

        self::assertSame(['name' => 'Ada', 'password' => 'secret-password'], $account->toRequestArray());
        self::assertSame(['id' => 17, 'name' => 'Ada'], $account->toResponseArray());
        self::assertArrayNotHasKey('id', $accountClass::fromRequestArray([
            'id' => 99,
            'name' => 'Ada',
            'password' => 'secret-password',
        ])->toRequestArray());
        self::assertArrayNotHasKey('password', $accountClass::fromResponseArray([
            'id' => 17,
            'name' => 'Ada',
            'password' => 'should-be-removed',
        ])->toResponseArray());
    }

    public function testBuiltinPluginsTransformValuesAndExposeSensitiveParameterAttribute(): void
    {
        $namespace = $this->generateModels('feature-test.yaml');
        $this->registerModelAutoloader($namespace);

        $pluginClass = $namespace . '\\PluginTestSchema';
        $model = $pluginClass::fromArray([
            'name' => str_repeat('x', 35),
            'password' => 'secret',
        ]);

        self::assertSame(30, strlen($model->name));
        $constructor = new \ReflectionMethod($pluginClass, '__construct');
        $password = $constructor->getParameters()[1];
        self::assertSame(
            [\SensitiveParameter::class],
            array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->getName(), $password->getAttributes()),
        );
    }

    /**
     * @param (\Closure(GeneratorConfig): void)|null $configure
     */
    private function generateModels(string $fixture, ?\Closure $configure = null): string
    {
        $suffix = bin2hex(random_bytes(6));
        $namespace = 'Generated\\Runtime' . $suffix;
        $config = new GeneratorConfig();
        $config->specFile = $fixture;
        $config->outputDir = $this->generatedCodeOutputDir;
        $config->modelNamespace = $namespace;
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = '';
        $config->apiOutputDir = '';
        $config->generationTarget = GenerationTarget::Server;
        $config->generateFromArray = true;
        $config->generateToArray = true;
        $config->phpVersion = '8.2';
        $configure?->__invoke($config);

        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);

        return $namespace;
    }

    private function registerModelAutoloader(string $namespace): void
    {
        $prefix = $namespace . '\\';
        $modelDirectory = $this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . 'Model';
        $loader = static function (string $class) use ($prefix, $modelDirectory): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $relativeClass = substr($class, strlen($prefix));
            $path = $modelDirectory . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        };

        spl_autoload_register($loader);
        $this->autoloaders[] = $loader;
    }
}
