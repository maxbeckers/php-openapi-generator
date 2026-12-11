<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use SensitiveParameter;
use TypeError;
use UnexpectedValueException;
use ValueError;
use stdClass;

final class GeneratedModelRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const FIXTURES_DIR = __DIR__ . '/../Fixtures';

    /** @var list<Closure(string): void> */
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

    public static function openScalarObjectConfigurations(): iterable
    {
        foreach (ValidationStrategy::cases() as $validation) {
            foreach ([PropertyPresenceMode::Null, PropertyPresenceMode::Sentinel] as $presence) {
                if ($validation === ValidationStrategy::SymfonyConstraints && $presence === PropertyPresenceMode::Sentinel) {
                    continue;
                }
                yield $validation->value . '-' . $presence->value => [$validation, $presence];
            }
        }
    }

    /** @return iterable<string, array{PropertyPresenceMode}> */
    public static function unionPresenceModes(): iterable
    {
        yield 'null presence' => [PropertyPresenceMode::Null];
        yield 'sentinel presence' => [PropertyPresenceMode::Sentinel];
    }

    public static function nullableMapPresenceModes(): array
    {
        return [[PropertyPresenceMode::Null], [PropertyPresenceMode::Sentinel]];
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

    public function testOpenAiLiveModelUnionAndReferenceSiblingRoundTrip(): void
    {
        $namespace = $this->generateModels('openai-live-model-id.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\LiveCallAcceptSession';

        foreach (['gpt-live-1', 'custom-model', 'é'] as $modelId) {
            $model = $class::fromArray(['model' => $modelId]);
            self::assertSame(['model' => $modelId], $model->toArray());
            self::assertSame([], $model->validate());
        }
        self::assertContains('model must have length >= 1.', $class::fromArray(['model' => ''])->validate());
    }

    public function testScalarAndInlineObjectUnionHydratesAndPreservesDefault(): void
    {
        $namespace = $this->generateModels('openapi-scalar-object-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $outputClass = $namespace . '\\AudioOutput';
        $unionClass = $namespace . '\\Voice';

        $default = $outputClass::fromArray([]);
        self::assertInstanceOf($unionClass, $default->voice);
        self::assertSame(['voice' => 'alloy'], $default->toArray());

        $scalar = $outputClass::fromArray(['voice' => 'ash']);
        self::assertSame(['voice' => 'ash'], $scalar->toArray());
        self::assertSame([], $scalar->validate());

        $custom = ['voice' => ['id' => 'voice_1234']];
        self::assertSame($custom, $outputClass::fromArray($custom)->toArray());
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testReferencedEnumDefaultUsesItsGeneratedCase(): void
    {
        $namespace = $this->generateModels('enum-reference-default.yaml');
        $this->registerModelAutoloader($namespace);
        $enum = $namespace . '\\CacheTtl';
        $options = $namespace . '\\CacheOptions';
        $overrides = $namespace . '\\CacheOverrides';
        $agentConfig = $namespace . '\\AgentConfig';
        $experimentalConfig = $namespace . '\\ExperimentalConfig';

        $constructed = new $options();
        self::assertSame($enum::Value30m, $constructed->ttl);
        self::assertInstanceOf($overrides, $constructed->overrides);
        self::assertSame(['ttl' => '30m', 'overrides' => []], $constructed->toArray());

        $defaulted = $options::fromArray([]);
        self::assertSame($enum::Value30m, $defaulted->ttl);
        self::assertInstanceOf($overrides, $defaulted->overrides);

        $hydrated = $options::fromArray(['ttl' => '12h', 'overrides' => ['enabled' => true]]);
        self::assertSame($enum::Value12h, $hydrated->ttl);
        self::assertSame(['ttl' => '12h', 'overrides' => ['enabled' => true]], $hydrated->toArray());

        $agent = $agentConfig::fromArray([]);
        self::assertInstanceOf($experimentalConfig, $agent->experimental);
        self::assertFalse($agent->experimental->timeAwareness);
        self::assertSame(['experimental' => ['time_awareness' => false]], $agent->toArray());
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testObjectTypeRefSiblingsPreserveReferencedUnionModels(): void
    {
        $namespace = $this->generateModels('openapi-31-object-ref-sibling.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $choice = $namespace . '\\Choice';

        $input = ['kind' => 'alpha', 'value' => 'selected'];
        $model = $choice::fromArray($input);
        self::assertSame($input, $model->toArray());
        self::assertInstanceOf($namespace . '\\Alpha', $model);
        self::assertSame([], $model->validate());
    }

    public function testUnionWrapperWithDiscriminatorParentValidatesWithoutInheritanceCalls(): void
    {
        $namespace = $this->generateModels('union-wrapper-with-discriminator-parent.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\InnerUnion';
        $model = $class::fromArray(['kind' => 'first']);

        self::assertSame(['kind' => 'first'], $model->toArray());
        self::assertSame([], $model->validate());
        self::assertSame([], $model->validateForRequest());
        self::assertSame([], $model->validateForResponse());
    }

    public function testNestedArrayItemsWithScalarUnionsRemainArrays(): void
    {
        $namespace = $this->generateModels('nested-array-scalar-union.yaml');
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\ProjectView';
        $sortBy = [[123, 'asc'], ['priority', 'desc']];

        self::assertSame(['sort_by' => $sortBy], $class::fromArray(['sort_by' => $sortBy])->toArray());
    }

    public function testNullableObjectReferenceUnionUsesWrapperInsteadOfInvalidInheritance(): void
    {
        $namespace = $this->generateModels('nullable-object-reference-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Conditions';
        $model = $class::fromArray(['kind' => 'first', 'shared' => 'value']);

        self::assertSame(['kind' => 'first', 'shared' => 'value'], $model->toArray());
        self::assertInstanceOf($namespace . '\\FirstCondition', $model->matches[0]);
    }

    public function testGeneratedConstructorPlacesRequiredParametersBeforeOptionalOnes(): void
    {
        $namespace = $this->generateModels('constructor-required-order.yaml');
        $this->registerModelAutoloader($namespace);
        $constructor = new ReflectionMethod($namespace . '\\ModelWithOptionalBeforeRequired', '__construct');
        $parameters = $constructor->getParameters();

        self::assertSame('required', $parameters[0]->getName());
        self::assertSame('optional', $parameters[1]->getName());
        self::assertTrue($parameters[1]->isOptional());
    }

    public function testInheritedNullablePropertiesRemainSafeInRequiredChildModels(): void
    {
        $namespace = $this->generateModels('nullable-inherited-properties.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->allowNullableObjectIntersection = true;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\ArchivedLabel';
        $input = ['archived_by' => ['login' => 'octo']];
        $model = $class::fromArray($input);

        self::assertSame($input, $model->toArray());
        self::assertSame([], $model->validate());
        self::assertSame([], $model->validateForRequest());
        self::assertSame([], $model->validateForResponse());
    }

    public function testNullableNumericIntersectionGeneratesIntegerOrNullProperty(): void
    {
        $namespace = $this->generateModels('nullable-numeric-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NumericPayload';

        self::assertSame(['value' => null], $class::fromArray(['value' => null])->toArray());
        self::assertSame(['value' => 42], $class::fromArray(['value' => 42])->toArray());
        $this->expectException(TypeError::class);
        $class::fromArray(['value' => 42.5]);
    }

    public function testNullableObjectIntersectionPreservesNullAndCombinesObjectBranches(): void
    {
        $namespace = $this->generateModels('nullable-object-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Card';

        self::assertSame(
            ['strictCreator' => ['id' => 7, 'login' => null], 'creator' => null],
            $class::fromArray(['creator' => null, 'strictCreator' => ['id' => 7]])->toArray(),
        );
        self::assertSame(
            [
                'strictCreator' => ['id' => 7, 'login' => null],
                'creator' => ['login' => 'octo', 'id' => 7],
            ],
            $class::fromArray([
                'creator' => ['login' => 'octo', 'id' => 7],
                'strictCreator' => ['id' => 7],
            ])->toArray(),
        );
        self::assertTrue((new ReflectionProperty($class, 'creator'))->getType()->allowsNull());
        self::assertFalse((new ReflectionProperty($class, 'strictCreator'))->getType()->allowsNull());
    }

    public function testClosedBaseAllOfIntersectionRejectsUnknownAndForbiddenValues(): void
    {
        $namespace = $this->generateModels('closed-object-allof-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\AssistantMessage';

        $message = $class::fromArray(['role' => 'assistant', 'content' => 'response']);
        self::assertSame(['role' => 'assistant', 'content' => 'response'], $message->toArray());
        self::assertSame([], $message->validate());
        self::assertNotEmpty($class::fromArray(['id' => 'root', 'role' => 'assistant', 'content' => 'response'])->validate());
        self::assertNotEmpty($class::fromArray(['role' => 'user', 'content' => 'response'])->validate());

        try {
            $class::fromArray(['role' => 'assistant', 'content' => 'response', 'unexpected' => true]);
            self::fail('Closed base schemas must reject undeclared properties during hydration.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Unexpected property unexpected', $exception->getMessage());
        }
    }

    public function testNullOnlyScalarIntersectionGeneratesNullType(): void
    {
        $namespace = $this->generateModels('null-only-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NullPayload';

        self::assertSame(['value' => null], $class::fromArray(['value' => null])->toArray());
        self::assertSame('null', (new ReflectionProperty($class, 'value'))->getType()->getName());
        $this->expectException(TypeError::class);
        $class::fromArray(['value' => 'not null']);
    }

    public function testNullableScalarUnionIntersectionKeepsOnlyTheCommonValues(): void
    {
        $namespace = $this->generateModels('nullable-scalar-union-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->omitNullsInToArray = false;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NumericPayload';

        self::assertSame(
            ['value' => 20, 'nullableChoice' => null],
            $class::fromArray(['value' => 20, 'nullableChoice' => null])->toArray(),
        );
        $validChoice = $class::fromArray(['value' => 10, 'nullableChoice' => 5]);
        self::assertSame(['value' => 10, 'nullableChoice' => 5], $validChoice->toArray());
        self::assertSame([], $validChoice->validate());
        self::assertNotEmpty($class::fromArray(['value' => 21, 'nullableChoice' => 5])->validate());
        self::assertNotEmpty($class::fromArray(['value' => 10, 'nullableChoice' => 6])->validate());
        $valueType = (new ReflectionProperty($class, 'value'))->getType();
        self::assertFalse($valueType->allowsNull());
        self::assertContains('int', array_map(
            static fn (ReflectionType $type): string => $type->getName(),
            $valueType->getTypes(),
        ));
        self::assertSame([], $class::fromArray(['value' => 10, 'nullableChoice' => null])->validate());
        try {
            $class::fromArray(['value' => null]);
            self::fail('Null must not survive intersection with a non-nullable integer schema.');
        } catch (TypeError) {
            self::assertTrue(true);
        }
    }

    public function testOpenApi31IgnoresNullableOnReferenceSiblings(): void
    {
        $namespace = $this->generateModels('openapi-31-nullable-ref-sibling.yaml');
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NullableRefSiblings';
        $directType = (new ReflectionProperty($class, 'direct'))->getType();
        $intersectedType = (new ReflectionProperty($class, 'intersected'))->getType();

        self::assertFalse($directType->allowsNull());
        self::assertFalse($intersectedType->allowsNull());
        self::assertInstanceOf($class, $class::fromArray(['direct' => 'valid', 'intersected' => 'also valid']));
    }

    public function testNullableReferenceUnionHydratesAndPreservesNull(): void
    {
        $namespace = $this->generateModels('nullable-reference-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->allowNullableObjectIntersection = true;
        });
        $this->registerModelAutoloader($namespace);
        $record = $namespace . '\\Record';
        $user = $namespace . '\\User';
        $model = $record::fromResponseArray(['author' => ['login' => 'octocat'], 'publisher' => null]);
        self::assertInstanceOf($user, $model->author);
        self::assertNull($model->publisher);
        self::assertSame(['author' => ['login' => 'octocat'], 'publisher' => null], $model->toResponseArray());
        self::assertSame(['author' => ['login' => 'octocat']], $model->toRequestArray());
        self::assertSame([], $model->validate());
        $null = $record::fromResponseArray(['author' => null]);
        self::assertSame(['author' => null], $null->toResponseArray());
        self::assertSame([], $null->validate());
        self::assertNotEmpty($record::fromResponseArray(['author' => ['login' => '']])->validate());
        self::assertNotEmpty($record::fromResponseArray(['author' => null, 'restricted' => null])->validate());
        self::assertSame('mixed', (new ReflectionProperty($record, 'restricted'))->getType()->getName());
        try {
            $record::fromResponseArray(['author' => 42]);
            self::fail('A nullable model reference must reject non-object, non-null values.');
        } catch (TypeError|UnexpectedValueException) {
            self::assertTrue(true);
        }
        $compatibility = $namespace . '\\CompatibilityRecord';
        foreach ([['author' => null], ['author' => ['login' => 'octocat']]] as $payload) {
            $model = $compatibility::fromResponseArray($payload);
            self::assertSame($payload, $model->toResponseArray());
            self::assertSame([], $model->validate());
        }
    }

    public function testJsonImageEditReferencesPreserveAndValidateExclusiveChoice(): void
    {
        $namespace = $this->generateModels('multipart-svg-model.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->enumUnknownDefault = EnumUnknownDefault::Throw;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\JsonImageEdit';
        foreach ([
            ['prompt' => 'edit', 'images' => [['file_id' => 'file-123']]],
            ['prompt' => 'edit', 'images' => [['image_url' => 'https://example.test/image.png']], 'svg' => ['reasoning' => ['effort' => 'high']]],
        ] as $payload) {
            $model = $class::fromRequestArray($payload);
            self::assertEquals($payload, $model->toRequestArray());
            self::assertSame([], $model->validateForRequest());
        }
        foreach ([
            ['prompt' => 'edit', 'images' => []],
            ['prompt' => 'edit', 'images' => array_fill(0, 17, ['file_id' => 'file-123'])],
            ['prompt' => 'edit', 'images' => [[]]],
            ['prompt' => 'edit', 'images' => [['file_id' => 'file-123', 'image_url' => 'https://example.test/image.png']]],
            ['prompt' => 'edit', 'images' => [['file_id' => 'file-123', 'unexpected' => 'value']]],
        ] as $payload) {
            try {
                self::assertNotEmpty($class::fromRequestArray($payload)->validateForRequest());
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testNullableSvgModelsPreserveNestedValuesAndValidateEffort(): void
    {
        $namespace = $this->generateModels('multipart-svg-model.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->enumUnknownDefault = EnumUnknownDefault::Throw;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\ImageEdit';
        foreach ([
            [],
            ['svg' => null],
            ['svg' => []],
            ['svg' => ['model' => 'author']],
            ['svg' => ['reasoning' => null]],
            ['svg' => ['reasoning' => []]],
            ['svg' => ['model' => 'author', 'reasoning' => ['effort' => 'high']]],
        ] as $payload) {
            $model = $class::fromRequestArray($payload);
            self::assertSame($payload, $model->toRequestArray());
            self::assertSame([], $model->validateForRequest());
        }
        self::assertSame('{"svg":{}}', json_encode($class::fromRequestArray(['svg' => []])->toRequestJsonValue(), JSON_THROW_ON_ERROR));
        self::assertSame('{"svg":{"reasoning":{}}}', json_encode($class::fromRequestArray(['svg' => ['reasoning' => []]])->toRequestJsonValue(), JSON_THROW_ON_ERROR));
        self::assertNotEmpty($class::fromRequestArray(['svg' => ['model' => '']])->validateForRequest());
        try {
            $invalid = $class::fromRequestArray(['svg' => ['reasoning' => ['effort' => 'invalid']]]);
            self::assertNotEmpty($invalid->validateForRequest());
        } catch (InvalidArgumentException|ValueError $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testNullableReferenceIntersectionsInInheritedModels(): void
    {
        $namespace = $this->generateModels('nullable-reference-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $config->allowNullableObjectIntersection = true;
        });
        $this->registerModelAutoloader($namespace);
        $archived = $namespace . '\\ArchivedLabel';
        $unarchived = $namespace . '\\UnarchivedLabel';
        $user = $namespace . '\\User';
        foreach ([$archived, $unarchived] as $class) {
            $payload = ['archived_by' => ['login' => 'octocat']];
            $model = $class::fromResponseArray($payload);
            self::assertInstanceOf($user, $model->archivedBy);
            self::assertSame($payload, $model->toResponseArray());
            self::assertSame($payload, $model->toRequestArray());
            self::assertSame([], $model->validate());
            self::assertNotEmpty($class::fromResponseArray(['archived_by' => ['login' => '']])->validate());
            try {
                $missing = $class::fromResponseArray([]);
                self::assertNotEmpty($missing->validate());
            } catch (TypeError|InvalidArgumentException|UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
        $model = $unarchived::fromResponseArray(['archived_by' => null]);
        self::assertSame(['archived_by' => null], $model->toResponseArray());
        self::assertSame([], $model->validate());
        try {
            $model = $archived::fromResponseArray(['archived_by' => null]);
            self::assertNotEmpty($model->validate());
        } catch (TypeError|InvalidArgumentException|UnexpectedValueException) {
            self::assertTrue(true);
        }
    }

    public function testNullableOpenAiStyleModelIdentifierRoundTrips(): void
    {
        $namespace = $this->generateModels('openai-nullable-model-id.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\ModelRequest';
        foreach (['dall-e-2', 'custom-model', '', null] as $value) {
            $model = $class::fromRequestArray(['model' => $value]);
            self::assertSame(['model' => $value], $model->toRequestArray());
            self::assertSame([], $model->validate());
        }
        try {
            $class::fromRequestArray(['model' => 42]);
            self::fail('Expected non-string model identifier to be rejected.');
        } catch (TypeError|InvalidArgumentException|UnexpectedValueException) {
            self::assertTrue(true);
        }
    }

    public function testInlineTranslationModelUnionRoundTrips(): void
    {
        $namespace = $this->generateModels('multipart-scalar-fields.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\CreateTranslationRequest';

        foreach (['whisper-1', 'gpt-transcribe', 'custom-model', '', 'é'] as $modelId) {
            $model = $class::fromRequestArray(['file' => "\x00\xFFaudio", 'model' => $modelId]);
            self::assertSame($modelId, $model->model);
            self::assertSame("\x00\xFFaudio", $model->toRequestArray()['file']);
            self::assertSame($modelId, $model->toRequestArray()['model']);
            self::assertSame([], $model->validate());
        }
    }

    #[DataProvider('openScalarObjectConfigurations')]
    public function testOpenScalarObjectPreservesAdditionalPropertiesAndAvoidsNameCollisions(
        ValidationStrategy $validation,
        PropertyPresenceMode $presence,
    ): void {
        $namespace = $this->generateModels('multipart-json-object.yaml', static function (GeneratorConfig $config) use ($validation, $presence): void {
            $config->validationStrategy = $validation;
            $config->propertyPresenceMode = $presence;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Collision';
        $object = (object) ['nested' => (object) []];
        $model = $class::fromArray(['additional_properties' => 'known', 'extra' => $object, 'optional' => null]);
        self::assertSame('known', $model->additionalProperties);
        self::assertSame(['extra' => $object, 'optional' => null], $model->additionalProperties2);
        self::assertSame(['extra' => $object, 'optional' => null, 'additional_properties' => 'known'], $model->toArray());
        if ($validation === ValidationStrategy::NativeMethod) {
            self::assertSame([], $model->validate());
        }
        self::assertSame($model->toArray(), $model->toRequestArray());
        self::assertSame($model->toArray(), $model->toResponseArray());
        foreach ([[], ['additional_properties' => null]] as $invalid) {
            try {
                $class::fromArray($invalid);
                self::fail('Required non-null properties must be present.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('additional_properties', $exception->getMessage());
            }
        }
        try {
            new $class('known', ['additional_properties' => 'conflict']);
            self::fail('Declared properties must not be supplied as additional properties.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('additional_properties', $exception->getMessage());
        }
    }

    public function testRequiredPropertyAlternativesPreservePresence(): void
    {
        $namespace = $this->generateModels('required-property-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Update';
        foreach ([['scopes' => []], ['expires_in_seconds' => 3], ['scopes' => ['a'], 'expires_in_seconds' => 3]] as $input) {
            $model = $class::fromRequestArray($input);
            self::assertSame($input, $model->toRequestArray());
            self::assertSame([], $model->validateForRequest());
        }
        self::assertNotEmpty($class::fromRequestArray([])->validateForRequest());
        self::assertNotEmpty($class::fromRequestArray(['expires_in_seconds' => 0])->validateForRequest());
        self::assertNotEmpty($class::fromRequestArray(['scopes' => [42]])->validateForRequest());
        $batch = $namespace . '\\CreateVectorStoreFileBatchRequest';
        foreach ([
            ['file_ids' => ['file-1']],
            ['files' => [['file_id' => 'file-2']]],
            ['file_ids' => ['file-1'], 'files' => [['file_id' => 'file-2']]],
        ] as $input) {
            $model = $batch::fromRequestArray($input);
            self::assertSame($input, $model->toRequestArray());
            self::assertSame([], $model->validateForRequest());
        }
        self::assertNotEmpty($batch::fromRequestArray([])->validateForRequest());
        self::assertNotEmpty($batch::fromRequestArray(['file_ids' => []])->validateForRequest());
        try {
            $batch::fromRequestArray(['files' => [['file_id' => 'file-2', 'unknown' => 1]]]);
            self::fail('Unexpected nested properties must not be discarded.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('unknown', $exception->getMessage());
        }
        $imageReference = $namespace . '\\ImageReference';
        foreach ([['image_url' => 'https://example.test/image.png'], ['file_id' => 'file-1']] as $input) {
            $model = $imageReference::fromRequestArray($input);
            self::assertSame($input, $model->toRequestArray());
            self::assertCount(1, $model->matches);
        }
        foreach ([[], ['image_url' => 'https://example.test/image.png', 'file_id' => 'file-1']] as $invalidInput) {
            try {
                $imageReference::fromRequestArray($invalidInput);
                self::fail('Image references must contain exactly one alternative.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(TypeError::class);
        $class::fromRequestArray(['expires_in_seconds' => null]);
    }

    public function testRequiredPropertyAlternativesUseWrapperWithoutSentinelPresence(): void
    {
        $namespace = $this->generateModels('required-property-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Update';
        $input = ['scopes' => ['read'], 'expires_in_seconds' => 60];
        $model = $class::fromRequestArray($input);
        self::assertSame($input, $model->data);
        self::assertSame($input, $model->toRequestArray());
        self::assertCount(2, $model->matches);
        self::assertSame([], $model->validateForRequest());

        try {
            $class::fromRequestArray([]);
            self::fail('At least one required alternative must be present.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testSharedUnionBranchesUseWrappersAndPreserveAllAnyOfMatches(): void
    {
        $namespace = $this->generateModels('shared-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);

        $input = ['kind' => 'common', 'name' => 'shared'];
        $left = $namespace . '\\LeftChoice';
        $right = $namespace . '\\RightChoice';
        $any = $namespace . '\\AnyChoice';

        $leftModel = $left::fromArray($input);
        $rightModel = $right::fromArray($input);
        self::assertSame($input, $leftModel->toArray());
        self::assertSame($input, $leftModel->toRequestArray());
        self::assertSame($input, $leftModel->toResponseArray());
        self::assertSame($input, $rightModel->toArray());
        self::assertInstanceOf($namespace . '\\Common', $leftModel->matches[0]);
        self::assertInstanceOf($namespace . '\\Common', $rightModel->matches[0]);
        self::assertInstanceOf($namespace . '\\Common', $left::fromArrayWithDefaults($input)->matches[0]);
        self::assertSame('default-name', $left::fromArrayWithDefaults(['kind' => 'common'])->matches[0]->name);
        self::assertSame('shared', $left::fromArrayWithDefaults($input)->matches[0]->name);

        $anyInput = ['kind' => 'common', 'name' => 'shared', 'extra' => 'also matches'];
        $anyModel = $any::fromArray($anyInput);
        self::assertSame($anyInput, $anyModel->toArray());
        self::assertCount(2, $anyModel->matches);
        self::assertInstanceOf($namespace . '\\Common', $anyModel->matches[0]);
        self::assertInstanceOf($namespace . '\\AnyExtra', $anyModel->matches[1]);
        $anyDefaults = $any::fromArrayWithDefaults(['kind' => 'common', 'extra' => 'also matches']);
        self::assertCount(2, $anyDefaults->matches);
        self::assertSame('default-name', $anyDefaults->matches[0]->name);
        self::assertInstanceOf($namespace . '\\AnyExtra', $anyDefaults->matches[1]);

        $wrappedInput = ['kind' => 'beta'];
        $wrappedModel = ($namespace . '\\WrappedAnyChoice')::fromArray($wrappedInput);
        self::assertSame($wrappedInput, $wrappedModel->toArray());
        self::assertInstanceOf($namespace . '\\Beta', $wrappedModel->matches[0]);

        $extendedInput = ['kind' => 'beta', 'stream_id' => 'stream-1'];
        $extendedModel = ($namespace . '\\ExtendedAnyChoice')::fromArray($extendedInput);
        self::assertSame($extendedInput, $extendedModel->toArray());
        self::assertSame($extendedInput, $extendedModel->matches[0]);
        try {
            ($namespace . '\\ExtendedAnyChoice')::fromArray(['kind' => 'beta']);
            self::fail('Each distributed union branch must retain its required object properties.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            ($namespace . '\\AmbiguousChoice')::fromArray($anyInput);
            self::fail('oneOf must reject values that match more than one branch.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $inlineChoice = $namespace . '\\InlineChoice';
        $inlineInput = ['kind' => 'inline', 'value' => 'raw branch'];
        $inlineModel = $inlineChoice::fromArray($inlineInput);
        self::assertSame($inlineInput, $inlineModel->toArray());
        self::assertSame($inlineInput, $inlineModel->matches[0]);
        self::assertSame($inlineInput, $inlineChoice::fromArrayWithDefaults($inlineInput)->matches[0]);

        $referencedInput = ['kind' => 'alpha'];
        $referencedModel = $inlineChoice::fromArray($referencedInput);
        self::assertSame($referencedInput, $referencedModel->toArray());
        self::assertInstanceOf($namespace . '\\Alpha', $referencedModel->matches[0]);

        $inlineAnyInput = ['kind' => 'common'];
        $inlineAnyModel = ($namespace . '\\InlineAnyChoice')::fromArray($inlineAnyInput);
        self::assertSame($inlineAnyInput, $inlineAnyModel->toArray());
        self::assertCount(2, $inlineAnyModel->matches);
        self::assertInstanceOf($namespace . '\\Common', $inlineAnyModel->matches[0]);
        self::assertSame($inlineAnyInput, $inlineAnyModel->matches[1]);
        $inlineAnyDefaults = ($namespace . '\\InlineAnyChoice')::fromArrayWithDefaults($inlineAnyInput);
        self::assertSame('default-name', $inlineAnyDefaults->matches[0]->name);
        self::assertSame($inlineAnyInput, $inlineAnyDefaults->matches[1]);

        $this->expectException(InvalidArgumentException::class);
        $left::fromArray(['kind' => 'unknown']);
    }

    #[DataProvider('unionPresenceModes')]
    public function testAudioResponseUnionMatchingDoesNotSelectTheFirstOverlappingBranch(PropertyPresenceMode $presence): void
    {
        $namespace = $this->generateModels('openai-audio-response-unions.yaml', static function (GeneratorConfig $config) use ($presence): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = $presence;
        });
        $this->registerModelAutoloader($namespace);
        $translation = $namespace . '\\TranslationResponse';
        $transcription = $namespace . '\\TranscriptionResponse';
        $simple = ['text' => 'hello'];
        $verbose = ['text' => 'hello', 'language' => 'english', 'duration' => 1.5, 'segments' => [['text' => 'hello']]];

        $result = $translation::fromResponseArray($simple);
        self::assertSame($simple, $result->toResponseArray());
        self::assertInstanceOf($namespace . '\\TranslationJson', $result->matches[0]);

        foreach ([$verbose, ['language' => 'english'], ['text' => 123]] as $invalid) {
            try {
                $translation::fromResponseArray($invalid);
                self::fail('Translation oneOf must reject zero or multiple matches.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('exactly one', $exception->getMessage());
            }
        }

        $result = $transcription::fromResponseArray($verbose);
        self::assertSame($verbose, $result->toResponseArray());
        self::assertCount(2, $result->matches);
        self::assertInstanceOf($namespace . '\\TranslationJson', $result->matches[0]);
        self::assertInstanceOf($namespace . '\\TranslationVerboseJson', $result->matches[1]);
        $inline = ($namespace . '\\InlineResponse')::fromResponseArray(['message' => 'hello']);
        self::assertSame([['message' => 'hello']], $inline->matches);
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testUnionBranchUniqueItemsUsesJsonValueEquality(): void
    {
        $namespace = $this->generateModels('openai-audio-response-unions.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\UniqueResponse';

        foreach ([
            [1, 1.0],
            [['a' => 1, 'b' => [2]], ['b' => [2.0], 'a' => 1.0]],
        ] as $values) {
            try {
                $class::fromArray(['values' => $values]);
                self::fail('JSON-equal items must not satisfy uniqueItems.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('exactly one', $exception->getMessage());
            }

            $fallback = ['values' => $values, 'text' => 'fallback'];
            self::assertSame($fallback, $class::fromArray($fallback)->toArray());
        }

        foreach ([
            [1, '1', true, null],
            [9007199254740992, 9007199254740993],
            [9007199254740993, 9007199254740992.0],
            [['a' => 1], ['a' => 2]],
            [[1, 2], [2, 1]],
        ] as $values) {
            $input = ['values' => $values];
            self::assertSame($input, $class::fromArray($input)->toArray());
        }
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testUnionBranchNumericConstantsPreserveLargeIntegerPrecision(): void
    {
        $namespace = $this->generateModels('openai-audio-response-unions.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NumericResponse';
        foreach ([9007199254740992, 9007199254740992.0] as $number) {
            $input = ['number' => $number];
            self::assertSame($input, $class::fromArray($input)->toArray());
        }

        try {
            $class::fromArray(['number' => 9007199254740993]);
            self::fail('Distinct large integers must not match the same numeric constant.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('exactly one', $exception->getMessage());
        }

        $fallback = ['number' => 9007199254740993, 'fallback' => true];
        self::assertSame($fallback, $class::fromArray($fallback)->toArray());
    }

    public function testArrayItemUnionSurvivesObjectPropertyIntersection(): void
    {
        $namespace = $this->generateModels('array-item-union-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $wire = [
            'role' => 'user',
            'content' => [
                ['type' => 'input_text', 'text' => 'hello'],
                ['type' => 'input_audio', 'audio' => 'base64'],
            ],
        ];

        $message = ($namespace . '\\UserMessage')::fromArray($wire);

        self::assertSame($wire, $message->toArray());
        self::assertSame([], $message->validate());
        self::assertInstanceOf($namespace . '\\InputText', $message->content[0]);
        self::assertInstanceOf($namespace . '\\InputAudio', $message->content[1]);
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

        self::assertInstanceOf(DateTimeImmutable::class, $model->timestamp);
        self::assertSame($wire, $model->toArray());
        self::assertSame([], $model->validate());
        self::assertNotEmpty($class::fromArray(array_replace($wire, ['identifier' => 'bad']))->validate());
        $invalidItems = $class::fromArray(array_replace($wire, ['identifiers' => [42, 'id-ok', 'id-ok']]));
        self::assertContains('identifiers.0 must be a string.', $invalidItems->validate());
        self::assertContains('identifiers must contain unique items.', $invalidItems->validate());
        self::assertContains('identifiers must contain at least 1 item(s).', $class::fromArray(array_replace($wire, ['identifiers' => []]))->validate());
        $withTimestampArray = array_replace($wire, ['timestamps' => ['2026-09-29T10:15:30+00:00']]);
        $timestampModel = $class::fromArray($withTimestampArray);
        self::assertInstanceOf(DateTimeImmutable::class, $timestampModel->timestamps[0]);
        self::assertSame($withTimestampArray, $timestampModel->toArray());
        self::assertSame([], $timestampModel->validate());
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testScalarAndObjectUnionBranchesRoundTrip(): void
    {
        $namespace = $this->generateModels('scalar-object-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\TranscriptionChunkingStrategy';

        $scalar = $class::fromArray('auto');
        self::assertSame('auto', $scalar->data);
        self::assertSame('auto', $scalar->toArray());
        self::assertSame('auto', $scalar->toRequestArray());
        self::assertSame('auto', $scalar->toResponseArray());
        self::assertSame('auto', $scalar->toResponseJsonValue());
        self::assertSame([], (new $class([], []))->toResponseJsonValue());
        self::assertSame(['auto'], $scalar->matches);
        self::assertSame('auto', $class::fromArrayWithDefaults('auto')->toArray());

        $objectData = ['type' => 'server_vad', 'threshold' => 0.6];
        $object = $class::fromArray($objectData);
        self::assertSame($objectData, $object->toArray());
        self::assertInstanceOf($namespace . '\\VadConfig', $object->matches[0]);
        self::assertSame([], $object->validate());

        foreach (['manual', ['type' => 'server_vad']] as $invalid) {
            try {
                $class::fromArray($invalid);
                self::fail('Union values must match exactly one declared branch.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    public function testScalarAndArrayUnionBranchesRoundTrip(): void
    {
        $namespace = $this->generateModels('scalar-array-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $requestClass = $namespace . '\\Request';
        $unionClass = $namespace . '\\Input';
        $itemClass = $namespace . '\\Item';

        foreach (['Hello', [], [['role' => 'user', 'content' => 'Hello']]] as $input) {
            $request = $requestClass::fromRequestArray(['input' => $input]);
            self::assertInstanceOf($unionClass, $request->input);
            self::assertSame($input, $request->input->toArray());
            self::assertSame(['input' => $input], json_decode(json_encode($request->toRequestJsonValue(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
            self::assertSame([], $request->validateForRequest());
        }

        $item = $itemClass::fromArray(['role' => 'assistant', 'content' => 'Hello']);
        $modelRequest = $requestClass::fromRequestArray(['input' => [$item]]);
        self::assertSame('{"input":[{"role":"assistant","content":"Hello"}]}', json_encode($modelRequest->toRequestJsonValue(), JSON_THROW_ON_ERROR));

        $objectRequest = $requestClass::fromRequestArray(['input' => [['role' => 'user', 'content' => 'Hello', 'options' => new stdClass()]]]);
        self::assertSame('{"input":[{"role":"user","content":"Hello","options":{}}]}', json_encode($objectRequest->toRequestJsonValue(), JSON_THROW_ON_ERROR));

        foreach ([
            null,
            123,
            ['role' => 'user'],
            [['role' => 'system', 'content' => 'Hello']],
            [['role' => 'user']],
            [['role' => 'user', 'content' => 'Hello', 'options' => []]],
        ] as $invalid) {
            try {
                $unionClass::fromArray($invalid);
                self::fail('Union values must match exactly one declared branch.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertNotSame([], (new $unionClass([['role' => 'user']], []))->validateForRequest());
        try {
            ($namespace . '\\AmbiguousInput')::fromArray([['first' => 'a', 'second' => 'b']]);
            self::fail('Overlapping item branches must not match oneOf.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    #[DataProvider('nullableMapPresenceModes')]
    public function testNullableMapUnionHydratesAndPreservesJsonShape(PropertyPresenceMode $mode): void
    {
        $namespace = $this->generateModels('nullable-map-union.yaml', static function (GeneratorConfig $config) use ($mode): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = $mode;
            $config->omitNullsInToArray = false;
        });
        $this->registerModelAutoloader($namespace);
        $recordClass = $namespace . '\\Record';
        $metadataClass = $namespace . '\\Metadata';

        foreach ([[], ['source' => 'import']] as $map) {
            $record = $recordClass::fromResponseArray(['metadata' => $map, 'tool_choice' => 'auto']);
            self::assertInstanceOf($metadataClass, $record->metadata);
            self::assertSame($map, $record->metadata->toArray());
            $json = json_decode(json_encode($record->toResponseJsonValue(), JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $json->metadata);
            self::assertSame($map, get_object_vars($json->metadata));
            self::assertSame([], $record->validateForResponse());
        }
        $null = $recordClass::fromResponseArray(['metadata' => null]);
        self::assertNull($null->metadata);
        $json = json_decode(json_encode($null->toResponseJsonValue(), JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        self::assertObjectHasProperty('metadata', $json);
        self::assertNull($json->metadata);
        self::assertNull($metadataClass::fromArray(null)->toRequestJsonValue());
        self::assertSame('{}', json_encode($metadataClass::fromArray([])->toRequestJsonValue(), JSON_THROW_ON_ERROR));
        $absent = $recordClass::fromResponseArray([]);
        if ($mode === PropertyPresenceMode::Null) {
            self::assertNull($absent->metadata);
        } else {
            self::assertSame($namespace . '\\UnsetValue', get_debug_type($absent->metadata));
        }
        foreach ([['source' => 42], ['not an object']] as $invalid) {
            try {
                $metadataClass::fromArray($invalid);
                self::fail('Metadata must be an object with string values or null.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testScalarEnumAndObjectUnionBranchesRoundTrip(): void
    {
        $namespace = $this->generateModels('nullable-map-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);
        $choice = $namespace . '\\ToolChoice';
        $record = ($namespace . '\\Record')::fromResponseArray(['tool_choice' => 'auto']);
        self::assertInstanceOf($choice, $record->toolChoice);
        self::assertSame('auto', $record->toolChoice->toResponseJsonValue());
        $object = $choice::fromArray(['type' => 'function', 'name' => 'lookup']);
        self::assertInstanceOf($namespace . '\\ToolChoiceFunction', $object->matches[0]);
        foreach (['invalid', ['type' => 'function']] as $invalid) {
            try {
                $choice::fromArray($invalid);
                self::fail('A tool choice must match its declared branches.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testInlineComposedObjectUnionBranchesRoundTrip(): void
    {
        $namespace = $this->generateModels('composed-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\ComposedChoice';

        $composedData = ['kind' => 'composed', 'message' => 'retained as the original object'];
        $composed = $class::fromArray($composedData);
        self::assertSame($composedData, $composed->toArray());
        self::assertSame($composedData, $composed->matches[0]);
        self::assertSame($composedData, $class::fromArrayWithDefaults($composedData)->matches[0]);
        $referencedData = ['kind' => 'direct', 'value' => 'typed branch'];
        $referenced = $class::fromArray($referencedData);
        self::assertSame($referencedData, $referenced->toArray());
        self::assertInstanceOf($namespace . '\\DirectChoice', $referenced->matches[0]);

        try {
            $class::fromArray(['kind' => 'composed']);
            self::fail('Every allOf member must match the composed branch.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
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
            } catch (InvalidArgumentException|ValueError) {
                self::assertNotSame(EnumUnknownDefault::Raw, $policy);
            }

            if ($policy === EnumUnknownDefault::Raw) {
                self::assertNotNull($class::fromArray(['requiredValues' => ['unknown']])->requiredValues[0]);
            } else {
                try {
                    $class::fromArray(['requiredValues' => ['unknown']]);
                    self::fail('Unknown enum array values must be rejected.');
                } catch (InvalidArgumentException|ValueError) {
                    self::assertTrue(true);
                }
            }

            $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
            $this->removeGeneratedCodeOutput();
            $this->initializeGeneratedCodeTestSupport();
        }
    }

    public function testOneOfObjectIntersectionMergesPropertyCountConstraints(): void
    {
        $namespace = $this->generateModels('github-policy-union.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\RepositoryConditions';

        $empty = $class::fromArray([]);
        self::assertSame([], $empty->toArray());
        self::assertSame([], $empty->validate());

        $workflow = ['workflow_path' => ['include' => ['*.yml'], 'exclude' => []]];
        $model = $class::fromArray($workflow);
        self::assertSame($workflow, $model->toArray());
        self::assertSame($workflow, $model->matches[0]);
        self::assertSame([], $model->validate());

        try {
            $class::fromArray($workflow + ['extra' => true]);
            self::fail('The maxProperties constraint must reject extra properties.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('oneOf', $exception->getMessage());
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
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Unknown value for disabled', $exception->getMessage());
        }
    }

    public function testBooleanEnumUnknownPoliciesAndParameterValues(): void
    {
        foreach (EnumUnknownDefault::cases() as $policy) {
            $namespace = $this->generateModels('boolean-enums.yaml', static function (GeneratorConfig $config) use ($policy): void {
                $config->enumUnknownDefault = $policy;
            });
            $this->registerModelAutoloader($namespace);
            $disabled = $namespace . '\\Disabled';
            $state = $namespace . '\\SwitchState';
            self::assertSame($disabled::FalseValue, $disabled::fromArray(false));
            self::assertSame($state::TrueValue, $state::fromArray(true));
            self::assertSame($state::FalseValue, $state::fromParameter('false'));
            self::assertSame($state::TrueValue, $state::fromParameter('true'));
            self::assertNull($disabled::fromParameter('true'));
            self::assertNull($state::fromParameter('1'));

            foreach ([true, 'false'] as $unknown) {
                if ($policy === EnumUnknownDefault::Throw) {
                    try {
                        $disabled::fromArray($unknown);
                        self::fail('Unknown boolean enum values must throw.');
                    } catch (ValueError) {
                        self::assertTrue(true);
                    }
                } elseif ($policy === EnumUnknownDefault::Null) {
                    self::assertNull($disabled::fromArray($unknown));
                } else {
                    self::assertSame($disabled::FalseValue, $disabled::fromArray($unknown));
                }
            }
            $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
            $this->removeGeneratedCodeOutput();
            $this->initializeGeneratedCodeTestSupport();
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
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('name', $exception->getMessage());
        }
    }

    public function testRepeatedEquivalentObjectArrayItemsHydrateAndRoundTrip(): void
    {
        $namespace = $this->generateModels('identical-object-array-items-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\Extended';
        $input = ['labels' => [['name' => 'bug']]];
        $model = $class::fromArray($input);

        self::assertSame($namespace . '\\ExtendedLabels', $model->labels[0]::class);
        self::assertSame($input, $model->toArray());
        self::assertSame([], $model->validate());
    }

    public function testObjectIntersectionReducesScalarUnionsAndRequiresEmptyArrayForEmptyItemSchema(): void
    {
        $namespace = $this->generateModels('fork-repository-intersection.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
        });
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\Forkee';
        $input = [
            'created_at' => '2025-01-02T03:04:05+00:00',
            'pushed_at' => '2025-01-02T03:04:05+00:00',
            'topics' => [],
        ];
        $model = $class::fromArray($input);

        self::assertInstanceOf(DateTimeInterface::class, $model->createdAt);
        self::assertInstanceOf(DateTimeInterface::class, $model->pushedAt);
        self::assertSame($input['created_at'], $model->createdAt->format(DATE_ATOM));
        self::assertSame($input['pushed_at'], $model->pushedAt->format(DATE_ATOM));
        self::assertSame($input, $model->toArray());
        self::assertSame([], $model->validate());

        $invalid = $class::fromArray(array_replace($input, ['topics' => ['php']]));
        self::assertNotSame([], $invalid->validate());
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
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('requiredValue', $exception->getMessage());
        }

        try {
            $class::fromArray([
                'requiredValue' => 'required',
                'requiredNullable' => null,
                'optionalValue' => null,
            ]);
            self::fail('Null must not be accepted for an optional non-nullable property.');
        } catch (TypeError) {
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

        $this->expectException(InvalidArgumentException::class);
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
        $this->expectException(InvalidArgumentException::class);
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
            [EnumUnknownDefault::Throw, ValueError::class],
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
            if ($expected === ValueError::class) {
                try {
                    $enumClass::fromArray('unknown');
                    self::fail('Throw policy must reject unknown enum values.');
                } catch (ValueError) {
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
        $this->expectException(InvalidArgumentException::class);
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
        $constructor = new ReflectionMethod($payloadClass, '__construct');
        $parameters = $constructor->getParameters();
        $defaultNull = array_values(array_filter(
            $parameters,
            static fn (ReflectionParameter $parameter): bool => $parameter->getName() === 'defaultNull',
        ));
        self::assertCount(1, $defaultNull);
        self::assertNull($defaultNull[0]->getDefaultValue());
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
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('requiredString', $exception->getMessage());
        }

        try {
            $payloadClass::fromArray([
                'requiredString' => 'unknown',
                'requiredInteger' => 1,
                'requiredInlineInteger' => 3,
            ]);
            self::fail('An unknown non-null value must not be accepted as an explicit null.');
        } catch (InvalidArgumentException $exception) {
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
        } catch (TypeError) {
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

    public function testSharedDiscriminatedUnionHydratesNestedOutputWithoutDataLoss(): void
    {
        $namespace = $this->generateModels('shared-discriminator-unions.yaml');
        $this->registerModelAutoloader($namespace);
        $first = $namespace . '\\FirstItem';
        $second = $namespace . '\\SecondItem';
        $data = ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]];

        self::assertInstanceOf($namespace . '\\Message', $first::fromResponseArray($data));
        $item = $second::fromResponseArray($data);
        self::assertInstanceOf($namespace . '\\Message', $item->matches[0]);
        $content = $item->matches[0]->content[0];
        self::assertInstanceOf($namespace . '\\Text', $content->matches[0]);
        self::assertSame('Hello', $content->matches[0]->text);
        self::assertSame($data, $item->toResponseArray());
        self::assertSame($data, json_decode(json_encode($item->toResponseJsonValue(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));

        $call = $second::fromResponseArray(['type' => 'function_call', 'name' => 'lookup']);
        self::assertInstanceOf($namespace . '\\Call', $call->matches[0]);
        foreach ([
            ['type' => 'unknown'],
            ['type' => 'message', 'content' => [['type' => 'output_text']]],
        ] as $invalid) {
            try {
                $second::fromResponseArray($invalid);
                self::fail('A shared discriminated union must reject unmatched branches.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        try {
            ($namespace . '\\AmbiguousItem')::fromResponseArray($data);
            self::fail('Overlapping shared discriminator branches must not match oneOf.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('exactly one', $exception->getMessage());
        }
    }

    public function testMappedSharedDiscriminatorSupportsDefaults(): void
    {
        $namespace = $this->generateModels('shared-discriminator-unions.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\SecondItem';
        $data = ['type' => 'function_call', 'name' => 'lookup'];

        $item = $class::fromArrayWithDefaults($data);
        self::assertInstanceOf($namespace . '\\Call', $item->matches[0]);
        self::assertSame($data, $item->toArray());
    }

    public function testMappedDiscriminatorSupportsBranchesWithExistingParent(): void
    {
        $namespace = $this->generateModels('mapped-discriminator-existing-parent.yaml');
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Event';
        $data = ['id' => '42', 'kind' => 'created'];

        $event = $class::fromResponseArray($data);
        self::assertInstanceOf($namespace . '\\Created', $event->matches[0]);
        self::assertInstanceOf($namespace . '\\Base', $event->matches[0]);
        self::assertSame($data, $event->toResponseArray());
    }

    public function testNestedObjectUnionWrappersHydrateAndRoundTrip(): void
    {
        $namespace = $this->generateModels('nested-object-union-wrappers.yaml', static function (GeneratorConfig $config): void {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Outer';

        $nested = $class::fromArrayWithDefaults(['kind' => 'first']);
        self::assertInstanceOf($namespace . '\\Inner', $nested->matches[0]);
        self::assertInstanceOf($namespace . '\\First', $nested->matches[0]->matches[0]);
        self::assertSame(['kind' => 'first'], $nested->toResponseArray());

        $third = $class::fromResponseArray(['kind' => 'third']);
        self::assertInstanceOf($namespace . '\\Third', $third->matches[0]);
        self::assertSame(['kind' => 'third'], $third->toResponseArray());

        $strategyClass = $namespace . '\\RequestStrategy';
        foreach ([['kind' => 'auto'], ['kind' => 'manual', 'size' => 3]] as $data) {
            $strategy = $strategyClass::fromArrayWithDefaults($data);
            self::assertInstanceOf($namespace . '\\Strategy', $strategy->matches[0]);
            self::assertSame($data, $strategy->toRequestArray());
            self::assertSame($data, $strategy->toResponseArray());
        }
        try {
            $strategyClass::fromArray(['kind' => 'manual', 'size' => 0]);
            self::fail('Invalid union branch was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testAllOfObjectIntersectionsCombineRequiredProperties(): void
    {
        $namespace = $this->generateModels('composition-test.yaml');
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\NamedAddress';
        $constructor = (new ReflectionClass($class))->getConstructor();
        self::assertNotFalse($constructor);

        $requiredParameters = array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            array_filter(
                $constructor->getParameters(),
                static fn (ReflectionParameter $parameter): bool => !$parameter->isOptional(),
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
        $profileConstructor = (new ReflectionClass($profileClass))->getConstructor();
        self::assertNotFalse($profileConstructor);
        $requiredParameters = array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            array_filter(
                $profileConstructor->getParameters(),
                static fn (ReflectionParameter $parameter): bool => !$parameter->isOptional(),
            ),
        );
        self::assertContains('label', $requiredParameters);
    }

    public function testUndiscriminatedCompositionPreservesSharedDiscriminatorBranches(): void
    {
        $namespace = $this->generateModels('composition-test.yaml');
        $this->registerModelAutoloader($namespace);

        $class = $namespace . '\\UnlabelledAnimal';
        $data = ['type' => 'dog', 'breed' => 'collie'];
        $animal = $class::fromArray($data);
        self::assertInstanceOf($namespace . '\\Dog', $animal->matches[0]);
        self::assertSame($data, $animal->toArray());

        $this->expectException(InvalidArgumentException::class);
        $class::fromArray(['type' => 'dog']);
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

    public function testDirectionalSerializationTraversesNestedAndInheritedModels(): void
    {
        $namespace = $this->generateModels('nested-directional-models.yaml', static function (GeneratorConfig $config): void {
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        });
        $this->registerModelAutoloader($namespace);
        $class = $namespace . '\\Derived';
        $child = ['name' => 'Ada', 'id' => 17, 'secret' => 'private'];
        $model = $class::fromArray([
            'child' => $child,
            'children' => [$child],
            'base_id' => 'server',
            'base_secret' => 'client',
            'extra' => $child,
        ]);
        self::assertSame([
            'child' => ['name' => 'Ada', 'secret' => 'private'],
            'children' => [['name' => 'Ada', 'secret' => 'private']],
            'base_secret' => 'client',
            'extra' => ['name' => 'Ada', 'secret' => 'private'],
        ], $model->toRequestArray());
        self::assertSame([
            'child' => ['name' => 'Ada', 'id' => 17],
            'children' => [['name' => 'Ada', 'id' => 17]],
            'base_id' => 'server',
            'extra' => ['name' => 'Ada', 'id' => 17],
        ], $model->toResponseArray());
        self::assertSame(
            '{"child":{"name":"Ada","secret":"private"},"children":[{"name":"Ada","secret":"private"}],"base_secret":"client","extra":{"name":"Ada","secret":"private"}}',
            json_encode($model->toRequestJsonValue(), JSON_THROW_ON_ERROR),
        );
        self::assertSame(
            '{"child":{"name":"Ada","id":17},"children":[{"name":"Ada","id":17}],"base_id":"server","extra":{"name":"Ada","id":17}}',
            json_encode($model->toResponseJsonValue(), JSON_THROW_ON_ERROR),
        );
        self::assertSame($child, $model->toArray()['child']);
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
        $constructor = new ReflectionMethod($pluginClass, '__construct');
        $password = $constructor->getParameters()[1];
        self::assertSame(
            [SensitiveParameter::class],
            array_map(static fn (ReflectionAttribute $attribute): string => $attribute->getName(), $password->getAttributes()),
        );
    }

    /**
     * @param (Closure(GeneratorConfig): void)|null $configure
     */
    private function generateModels(string $fixture, ?Closure $configure = null): string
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
