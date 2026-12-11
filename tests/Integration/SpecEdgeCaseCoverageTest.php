<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\SchemaKind;
use MaxBeckers\OpenApiGenerator\Generator\SchemaResolver;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Closure;
use DateTime;
use InvalidArgumentException;

final class SpecEdgeCaseCoverageTest extends TestCase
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

    /**
     * @return iterable<string, array{string, GenerationTarget}>
     */
    public static function unsupportedRequestContentTypes(): iterable
    {
        foreach ([
            'xml' => '/upload/form',
            'nested form object' => '/upload/form-nested',
        ] as $contentType => $path) {
            foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
                yield $contentType . ' ' . $target->value => [$path, $target];
            }
        }
    }

    public function testOpenApi31ModelsAliasesOperationsAndResponsesGenerateAndRun(): void
    {
        $config = $this->makeConfig();
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);
        $this->registerAutoloader($config->modelNamespace, 'Model');
        $this->registerAutoloader($config->apiNamespace, 'Api');

        self::assertFileExists($output . '/Model/Record.php');
        self::assertFileExists($output . '/Model/RecordMap.php');
        self::assertFileExists($output . '/Model/Combined.php');
        self::assertFileExists($output . '/Model/Schema9Events.php');
        self::assertFileExists($output . '/Model/Class_.php');
        self::assertFileDoesNotExist($output . '/Api/AuditApiClient.php');
        self::assertFileDoesNotExist($output . '/Model/RecordId.php');
        self::assertFileDoesNotExist($output . '/Model/RecordIds.php');

        $recordSource = (string) file_get_contents($output . '/Model/Record.php');
        self::assertStringContainsString('?string $note', $recordSource);
        self::assertStringContainsString('float $score', $recordSource);
        self::assertStringContainsString('string $fixed', $recordSource);
        self::assertStringContainsString('RecordProfile $profile', $recordSource);
        $profileSource = (string) file_get_contents($output . '/Model/RecordProfile.php');
        self::assertStringContainsString('RecordProfileAliases::fromArray($item)', $profileSource);
        self::assertStringContainsString('$this->score <= 1', $recordSource);
        self::assertStringContainsString('$this->score >= 10', $recordSource);

        $recordClass = $config->modelNamespace . '\\Record';
        $record = $recordClass::fromArray([
            'id' => 'r-1',
            'createdAt' => '2026-04-05',
            'status' => 'open',
            'note' => null,
            'score' => 5.5,
            'fixed' => 'locked',
            'profile' => ['aliases' => [['value' => 'primary']]],
        ]);
        self::assertSame('2026-04-05', $record->createdAt->format('Y-m-d'));
        self::assertSame('open', $record->status->value);
        self::assertSame('locked', $record->fixed);
        self::assertSame('primary', $record->profile->aliases[0]->value);
        self::assertSame('locked', $record->toArray()['fixed']);
        self::assertSame([], $record->validate());
        self::assertNotEmpty($recordClass::fromArray([
            'id' => 'r-2',
            'createdAt' => '2026-04-05',
            'status' => 'open',
            'score' => 5.5,
            'fixed' => 'changed',
        ])->validate());
        self::assertNull($record->note);

        $mapClass = $config->modelNamespace . '\\RecordMap';
        self::assertSame(
            ['attempts' => 3],
            $mapClass::fromArray(['attempts' => 3])->toArray(),
        );

        $combinedClass = $config->modelNamespace . '\\Combined';
        $combined = $combinedClass::fromArray([
            'baseName' => 'base',
            'extraName' => 'extra',
            'combinedName' => 'combined',
        ]);
        self::assertSame('extra', $combined->extraName);
        self::assertSame('combined', $combined->combinedName);

        $schema9Class = $config->modelNamespace . '\\Schema9Events';
        self::assertSame('legacy', $schema9Class::fromArray(['9-code' => 'legacy'])->value9Code);
        $reservedClass = $config->modelNamespace . '\\Class_';
        $reserved = $reservedClass::fromArray(['class' => 'reserved', 'legacy-name' => 'special']);
        self::assertSame('reserved', $reserved->class_);
        self::assertSame('special', $reserved->legacyName);

        $recordsApi = (string) file_get_contents($output . '/Api/RecordsApiClient.php');
        self::assertStringContainsString('function updateRecord(', $recordsApi);
        self::assertStringContainsString('function getRecordsRecordId(', $recordsApi);
        self::assertStringContainsString('function updateRecord(string $recordId, ?int $page, RecordInput $body): Record', $recordsApi);
        self::assertStringContainsString('?RecordState $state', $recordsApi);
        self::assertStringContainsString('?NullableState $nullableState', $recordsApi);
        self::assertStringContainsString('Priority $priority', $recordsApi);
        self::assertStringContainsString('$default_', $recordsApi);
        self::assertStringContainsString('@deprecated', $recordsApi);
        self::assertStringContainsString('@param ?string $default_ (deprecated: "default")', $recordsApi);
        self::assertStringContainsString('function getCombined(', $recordsApi);
        self::assertStringContainsString('function match_(', $recordsApi);
        self::assertStringContainsString('function uploadJson(', $recordsApi);
        self::assertStringContainsString(': ?Record', $recordsApi);

        $defaultApi = (string) file_get_contents($output . '/Api/DefaultApiClient.php');
        self::assertStringContainsString('function getUnlabelled()', $defaultApi);
        self::assertStringContainsString(': string', $defaultApi);

        $aliasesApi = (string) file_get_contents($output . '/Api/AliasesApiClient.php');
        self::assertStringContainsString('function listRecordIds()', $aliasesApi);
        self::assertStringContainsString('): array', $aliasesApi);

        $clientNamespace = $config->apiNamespace;
        $clientClass = $clientNamespace . '\\RecordsApiClient';
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = [$method, $url];

            return new MockResponse(
                '{"id":"r-1","createdAt":"2026-04-05","status":"open","fixed":"locked"}',
                ['http_code' => 200],
            );
        });
        $apiClient = new $clientClass($httpClient, 'https://edge.example.test');
        $enumClass = $config->modelNamespace . '\\RecordState';
        $nullableEnumClass = $config->modelNamespace . '\\NullableState';
        $priorityClass = $config->modelNamespace . '\\Priority';
        $apiClient->getRecordsRecordId(
            'r-1',
            3,
            $enumClass::fromArray('open'),
            $nullableEnumClass::fromArray('published'),
            $priorityClass::fromArray(2),
            'match',
        );
        self::assertSame('GET', $requests[0][0]);
        self::assertSame(
            'https://edge.example.test/records/r-1?page=3&state=open&nullableState=published&priority=2&default=match',
            $requests[0][1],
        );

        $defaultClass = $clientNamespace . '\\DefaultApiClient';
        $defaultClient = new $defaultClass(
            new MockHttpClient(static fn (): MockResponse => new MockResponse('"r-99"')),
            'https://edge.example.test',
        );
        self::assertSame('r-99', $defaultClient->getUnlabelled());

        $aliasesClass = $clientNamespace . '\\AliasesApiClient';
        $aliasesClient = new $aliasesClass(new MockHttpClient([
            new MockResponse('["r-1","r-2"]'),
            new MockResponse('{"attempts":3}'),
        ]), 'https://edge.example.test');
        self::assertSame(['r-1', 'r-2'], $aliasesClient->listRecordIds());
        self::assertSame(['attempts' => 3], $aliasesClient->getRecordMap()->toArray());
    }

    public function testNullableEnumsMapThroughOperationsAndEnabledValidation(): void
    {
        $config = $this->makeConfig('nullable-enums.yaml');
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->validateClientRequest = true;
        $config->validateClientResponse = true;
        $config->omitNullsInToArray = false;
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);
        $this->registerAutoloader($config->modelNamespace, 'Model');
        $this->registerAutoloader($config->apiNamespace, 'Api');

        $payloadSource = (string) file_get_contents($output . '/Model/NullablePayload.php');
        self::assertStringContainsString('?NullableString $requiredString', $payloadSource);
        self::assertStringContainsString('?NullableInteger $requiredInteger', $payloadSource);
        $apiSource = (string) file_get_contents($output . '/Api/NullableApiClient.php');
        self::assertStringContainsString('function getNullableState(?NullableString $state): ?NullableString', $apiSource);

        $requestBody = null;
        $stateResponses = 0;
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestBody, &$stateResponses): MockResponse {
            if ($method === 'POST') {
                $requestBody = json_decode((string) $options['body'], true, flags: JSON_THROW_ON_ERROR);

                return new MockResponse(
                    '{"requiredString":null,"requiredInteger":1,"requiredInlineInteger":null,"optionalString":null,"defaultNull":null,"defaultedInlineString":null}',
                    ['http_code' => 200],
                );
            }

            ++$stateResponses;

            return new MockResponse($stateResponses === 1 ? '"sent"' : 'null', ['http_code' => 200]);
        });
        $clientClass = $config->apiNamespace . '\\NullableApiClient';
        $client = new $clientClass($httpClient, 'https://nullable.example.test');
        $payloadClass = $config->modelNamespace . '\\NullablePayload';
        $payload = $payloadClass::fromArray([
            'requiredString' => null,
            'requiredInteger' => 2,
            'requiredInlineInteger' => null,
            'optionalString' => 'sent',
            'defaultNull' => null,
            'defaultedInlineString' => null,
        ]);
        $response = $client->echoPayload($payload);

        self::assertSame([
            'requiredString' => null,
            'requiredInteger' => 2,
            'requiredInlineInteger' => null,
            'optionalString' => 'sent',
            'defaultNull' => null,
            'defaultedInlineString' => null,
        ], $requestBody);
        self::assertNull($response->requiredString);
        self::assertSame(1, $response->requiredInteger->value);
        $enumClass = $config->modelNamespace . '\\NullableString';
        self::assertSame('sent', $client->getNullableState($enumClass::fromArray('queued'))->value);
        self::assertNull($client->getNullableState(null));
    }

    public function testNamingConfigurationAndPhpDocSwitchAreApplied(): void
    {
        $config = $this->makeConfig();
        $config->classPrefix = 'Edge';
        $config->enumSuffix = 'Enum';
        $config->interfaceSuffix = 'Contract';
        $config->generatePhpDoc = false;
        $config->sortPropertiesByRequired = false;
        $config->dateClass = DateTime::class;
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);

        self::assertFileExists($output . '/Model/EdgeRecord.php');
        self::assertFileExists($output . '/Model/EdgeRecordStateEnum.php');
        self::assertFileExists($output . '/Model/EdgeChoice.php');
        $record = (string) file_get_contents($output . '/Model/EdgeRecord.php');
        self::assertStringContainsString('\\DateTime $createdAt', $record);
        self::assertStringNotContainsString('Optional note', $record);
        $sortCheck = (string) file_get_contents($output . '/Model/EdgeSortCheck.php');
        $toArrayStart = strpos($sortCheck, 'public function toArray(): array');
        $toRequestArrayStart = strpos($sortCheck, 'public function toRequestArray(): array', $toArrayStart);
        self::assertNotFalse($toArrayStart);
        self::assertNotFalse($toRequestArrayStart);
        $toArray = substr($sortCheck, $toArrayStart, $toRequestArrayStart - $toArrayStart);
        self::assertLessThan(
            strpos($toArray, '$data[\'requiredSecond\']'),
            strpos($toArray, '$data[\'optionalFirst\']'),
            'sortPropertiesByRequired=false should preserve schema property order.',
        );
    }

    public function testConfiguredReservedWordSuffixIsUsedInGeneratedPhp(): void
    {
        $config = $this->makeConfig();
        $config->reservedWordSuffix = 'Value';
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);

        self::assertFileExists($output . '/Model/ClassValue.php');
        $reserved = (string) file_get_contents($output . '/Model/ClassValue.php');
        self::assertStringContainsString('$classValue', $reserved);
        $records = (string) file_get_contents($output . '/Api/RecordsApiClient.php');
        self::assertStringContainsString('$defaultValue', $records);
        self::assertStringContainsString('function matchValue(', $records);
    }

    public function testOperationParameterOverridesPathLevelParameter(): void
    {
        $config = $this->makeConfig();
        $config->generationTarget = GenerationTarget::Server;
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->validateServerRequest = true;
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);

        $interface = (string) file_get_contents($output . '/Api/RecordsApiInterface.php');
        self::assertStringContainsString('?int $page', $interface);
        self::assertStringContainsString('@param ?string $default_ (deprecated: "default")', $interface);
        self::assertStringContainsString('@deprecated', $interface);
        $spec = (new OpenApiLoader())->loadFile(self::FIXTURES_DIR . '/spec-edge-cases.yaml');
        $parameters = array_values(array_filter(
            $spec->paths['/records/{recordId}']->get->parameters,
            static fn ($parameter): bool => $parameter->name === 'page',
        ));
        self::assertCount(1, $parameters);
        self::assertSame(2, $parameters[0]->schema->minimum);
    }

    public function testNormalizedSchemaNameCollisionsGenerateDistinctClasses(): void
    {
        $config = $this->makeConfig('name-collisions.yaml');
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);

        $files = glob($output . '/Model/UserId*.php') ?: [];
        self::assertCount(2, $files);
        $this->assertAllGeneratedFilesLint($output);
    }

    public function testNormalizedPropertyNameCollisionsRoundTripDistinctValues(): void
    {
        $config = $this->makeConfig('property-name-collisions.yaml');
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);
        $this->registerAutoloader($config->modelNamespace, 'Model');

        $modelClass = $config->modelNamespace . '\\CollisionRecord';
        $model = $modelClass::fromArray([
            'record-id' => 'dash',
            'record_id' => 'underscore',
            'class' => 'reserved',
            'class_' => 'already-suffixed',
        ]);
        self::assertSame([
            'record-id' => 'dash',
            'record_id' => 'underscore',
            'class' => 'reserved',
            'class_' => 'already-suffixed',
        ], $model->toArray());
    }

    public function testGeneratedNameCollisionsPreserveReactionValuesAndInlineReferences(): void
    {
        $config = $this->makeConfig('generated-name-collisions.yaml');
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);
        $this->registerAutoloader($config->modelNamespace, 'Model');
        $this->registerAutoloader($config->apiNamespace, 'Api');

        $reactionClass = $config->modelNamespace . '\\Reaction';
        $reaction = $reactionClass::fromArray(['+1' => 'positive', '-1' => 'negative']);
        self::assertSame(['+1' => 'positive', '-1' => 'negative'], $reaction->toArray());

        $conditionFiles = glob($output . '/Model/RepositoryRulesetConditions*.php') ?: [];
        self::assertCount(2, $conditionFiles);
        self::assertFileExists($output . '/Model/RepositoryRulesetConditions.php');
        self::assertFileExists($output . '/Model/RepositoryRulesetConditionsInline.php');
        self::assertSame('positive', $reaction->plus1);
        self::assertSame('negative', $reaction->minus1);
        $rulesetClass = $config->modelNamespace . '\\RepositoryRuleset';
        $ruleset = $rulesetClass::fromArray(['conditions' => ['ref_name' => 'main']]);
        self::assertSame(['conditions' => ['ref_name' => 'main']], $ruleset->toArray());

        $apiClass = $config->apiNamespace . '\\DefaultApiClient';
        $api = new $apiClass(
            new MockHttpClient(new MockResponse('{"separate":"from-api"}')),
            'https://collision.example.test',
        );
        self::assertSame(['separate' => 'from-api'], $api->getConditions()->toArray());
    }

    public function testCollisionsAcrossInheritanceReservedTypesAndDiscriminatorItemsRoundTrip(): void
    {
        $config = $this->makeConfig('generated-name-collisions.yaml');
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);
        $this->registerAutoloader($config->modelNamespace, 'Model');
        $naming = new NamingStrategy($config);
        $spec = (new OpenApiLoader())->loadFile(self::FIXTURES_DIR . '/generated-name-collisions.yaml');
        (new SchemaResolver($naming))->resolve($spec->components);

        $class = $config->modelNamespace . '\\ExtendedReaction';
        $payload = ['+1' => 'inherited', '-1' => 'own'];
        $instance = $class::fromArray($payload);
        self::assertSame($payload, $instance->toArray());
        self::assertSame([], $instance->validate());

        $class = $config->modelNamespace . '\\InlineRoot';
        self::assertSame(['child' => ['inline' => 'inline']], $class::fromArray(['child' => ['inline' => 'inline']])->toArray());
        $class = $config->modelNamespace . '\\InlineRootChild';
        self::assertSame(['named' => 'component'], $class::fromArray(['named' => 'component'])->toArray());

        $class = $config->modelNamespace . '\\' . $naming->generatedSchemaName('string', SchemaKind::Object);
        $payload = ['this' => 'reserved', 'this_' => 'escaped'];
        self::assertSame($payload, $class::fromArray($payload)->toArray());

        $payload = ['items' => [
            ['kind' => 'first', 'firstValue' => 'one'],
            ['kind' => 'second', 'secondValue' => 'two'],
        ]];
        foreach (['ItemHolder', 'NullableItemHolder'] as $name) {
            $class = $config->modelNamespace . '\\' . $name;
            $instance = $class::fromArray($payload);
            self::assertSame($payload, $instance->toArray());
            self::assertNotSame($instance->items[0]::class, $instance->items[1]::class);
            $sparse = $class::fromArray(['items' => [4 => $payload['items'][0], 9 => $payload['items'][1]]]);
            self::assertSame($payload, $sparse->toArray());
            self::assertTrue(array_is_list($sparse->items));
        }
    }

    public function testCollidingEnumNamesMapThroughParametersRequestsAndResponses(): void
    {
        $config = $this->makeConfig('generated-name-collisions.yaml');
        $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->registerAutoloader($config->modelNamespace, 'Model');
        $this->registerAutoloader($config->apiNamespace, 'Api');
        $naming = new NamingStrategy($config);
        $spec = (new OpenApiLoader())->loadFile(self::FIXTURES_DIR . '/generated-name-collisions.yaml');
        (new SchemaResolver($naming))->resolve($spec->components);
        $queryClass = $config->modelNamespace . '\\' . $naming->generatedSchemaName('state-name', SchemaKind::Enum);
        $bodyClass = $config->modelNamespace . '\\StateRequest';
        $apiClass = $config->apiNamespace . '\\DefaultApiClient';
        $api = new $apiClass(
            new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
                self::assertSame('POST', $method);
                self::assertSame('https://collision.example.test/state?state=ready', $url);
                self::assertSame('{"state":"queued"}', $options['body']);

                return new MockResponse('"sent"');
            }),
            'https://collision.example.test',
        );
        self::assertSame($queryClass::fromArray('sent'), $api->echoState(
            $queryClass::fromArray('ready'),
            $bodyClass::fromArray(['state' => 'queued']),
        ));
    }

    public function testReadableCrossFileNamesAndExplicitOverridesRoundTrip(): void
    {
        $config = $this->makeConfig('readable-name-collisions/openapi.yaml');
        $output = $this->generateCode($config, self::FIXTURES_DIR, false);
        $this->assertAllGeneratedFilesLint($output);
        $this->registerAutoloader($config->modelNamespace, 'Model');
        foreach (['User', 'CustomersUser', 'AdministrationUser', 'DomainIdentity', 'IdentityProfile'] as $name) {
            self::assertFileExists($output . '/Model/' . $name . '.php');
        }
        $class = $config->modelNamespace . '\\Directory';
        $payload = ['customer' => ['kind' => 'customer', 'customerId' => 'one'], 'administrator' => ['kind' => 'administrator', 'administratorId' => 'two']];
        $directory = $class::fromArray($payload);
        self::assertSame($payload, $directory->toArray());
        self::assertSame($config->modelNamespace . '\\CustomersUser', $directory->customer::class);
        self::assertSame($config->modelNamespace . '\\AdministrationUser', $directory->administrator::class);
        $class = $config->modelNamespace . '\\DomainIdentity';
        $payload = ['record-id' => 'external', 'record_id' => 'database', 'details' => ['label' => 'profile']];
        $identity = $class::fromArray($payload);
        self::assertSame('external', $identity->externalRecordId);
        self::assertSame('database', $identity->databaseRecordId);
        self::assertSame('profile', $identity->profile->label);
        self::assertSame($payload, $identity->toArray());
        $class = $config->modelNamespace . '\\Principal';
        $principal = $class::fromArray(['kind' => 'customer', 'customerId' => 'three']);
        self::assertSame($config->modelNamespace . '\\CustomersUser', $principal::class);
        self::assertSame(['kind' => 'customer', 'customerId' => 'three'], $principal->toArray());
    }

    public function testNormalizedOperationNameCollisionsFailWithAnActionableMessage(): void
    {
        $config = $this->makeConfig('operation-name-collisions.yaml');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('both normalize to PHP method "getRecord"');
        $this->generateCode($config, self::FIXTURES_DIR, false);
    }

    #[DataProvider('unsupportedRequestContentTypes')]
    public function testUnsupportedRequestBodiesAreRejectedInsteadOfMisgenerated(
        string $path,
        GenerationTarget $target,
    ): void {
        $config = $this->makeConfig('unsupported-request-content.yaml');
        $config->generationTarget = $target;
        $config->includePaths = [$path];
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('has no generated body encoder');
        $this->generateCode($config, self::FIXTURES_DIR, false);
    }

    private function makeConfig(string $specFile = 'spec-edge-cases.yaml'): GeneratorConfig
    {
        $suffix = bin2hex(random_bytes(5));
        $config = new GeneratorConfig();
        $config->specFile = $specFile;
        $config->modelNamespace = 'Generated\\Edge' . $suffix . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = 'Generated\\Edge' . $suffix . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = GenerationTarget::Client;
        $config->generateFromArray = true;
        $config->generateToArray = true;
        $config->phpVersion = '8.2';

        return $config;
    }

    private function registerAutoloader(string $namespace, string $directory): void
    {
        $prefix = $namespace . '\\';
        $baseDirectory = $this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . $directory;
        $loader = static function (string $class) use ($prefix, $baseDirectory): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $path = $baseDirectory . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        };
        spl_autoload_register($loader);
        $this->autoloaders[] = $loader;
    }
}
