<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Command\GenerateCommand;
use MaxBeckers\OpenApiGenerator\Command\ValidateCommand;
use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\PreflightValidator;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use AllowDynamicProperties;
use FilesystemIterator;

final class PreflightValidationTest extends TestCase
{
    private string $directory;
    private OpenApiService $service;
    private GeneratorConfig $config;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openapi-preflight-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->service = new OpenApiService(new OpenApiLoader(), new FileWriter());
        $this->config = new GeneratorConfig();
        $this->config->specFile = 'spec.json';
        $this->config->outputDir = 'output';
        $this->config->phpVersion = '8.2';
        $this->config->apiNamespace = 'Generated\\Api';
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testMalformedFieldsAreAggregatedAndParentErrorsSuppressChildren(): void
    {
        $spec = $this->spec();
        $spec['info']['title'] = [];
        $spec['paths']['/pets/~active'] = [
            'get' => ['parameters' => 'bad', 'responses' => ['200' => ['content' => ['application/json' => ['schema' => ['minimum' => []]]]]]],
            'post' => 'bad',
        ];
        $spec['components']['schemas']['Bad'] = ['properties' => 'bad', 'required' => [42]];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertSame([
            '/components/schemas/Bad/properties',
            '/components/schemas/Bad/required/0',
            '/info/title',
            '/paths/~1pets~1~0active/get/parameters',
            '/paths/~1pets~1~0active/get/responses/200/content/application~1json/schema/minimum',
            '/paths/~1pets~1~0active/post',
        ], array_column($diagnostics->all(), 'pointer'));
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
    }

    public function testOpenApi31IgnoresNullableOnRefSiblings(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas'] = [
            'Text' => ['type' => 'string'],
            'Pet' => ['type' => 'object'],
            'Direct' => ['$ref' => '#/components/schemas/Text', 'nullable' => true],
            'Intersected' => ['allOf' => [['$ref' => '#/components/schemas/Text'], ['nullable' => true]]],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertSame([], array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'feature.ref-sibling',
        )));
        self::assertFalse($diagnostics->hasErrors());
    }

    public function testOpenApi30ReferenceSiblingsFollowReferenceReplacementSemantics(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['BaseName'] = ['type' => 'string', 'minLength' => 3];
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            '$ref' => '#/components/schemas/BaseName',
            'minLength' => 1,
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.ref-sibling', array_column($diagnostics->all(), 'code'));
    }

    public function testOpenApi31ObjectTypeRefSiblingDoesNotRelaxNonObjectReference(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas'] = [
            'Text' => ['type' => 'string'],
            'Pet' => ['type' => 'object'],
            'InvalidObject' => ['$ref' => '#/components/schemas/Text', 'type' => 'object'],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testNullableScalarAnyOfIntersectionsAreSupported(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Pet']['properties']['value'] = [
            'allOf' => [
                ['anyOf' => [['type' => 'integer', 'minimum' => 0], ['type' => 'null']]],
                ['type' => 'integer'],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testInheritedNullableReferenceIntersectionsRequireExplicitCompatibility(): void
    {
        $this->config->specFile = 'nullable-reference-union.yaml';
        copy(dirname(__DIR__) . '/Fixtures/nullable-reference-union.yaml', $this->directory . DIRECTORY_SEPARATOR . $this->config->specFile);
        $this->config->allowNullableObjectIntersection = false;
        $strict = $this->service->validate($this->config, $this->directory);
        self::assertContains('schema.intersection-unsatisfiable', array_column($strict->all(), 'code'));

        $this->config->allowNullableObjectIntersection = true;
        $compatible = $this->service->validate($this->config, $this->directory);
        self::assertFalse($compatible->hasErrors(), implode("\n", array_map('strval', $compatible->all())));
        self::assertNotContains('schema.nullable-object-compatibility', array_column($compatible->all(), 'code'));
        self::assertContains('feature.unsupported', array_column($compatible->all(), 'code'));
    }

    public function testArrayItemUnionIsPreservedInsideObjectPropertyIntersection(): void
    {
        $this->config->specFile = 'array-item-union-intersection.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        copy(
            dirname(__DIR__) . '/Fixtures/array-item-union-intersection.yaml',
            $this->directory . DIRECTORY_SEPARATOR . $this->config->specFile,
        );

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testRepeatedEquivalentObjectArrayItemsAreSupportedInIntersections(): void
    {
        $this->config->specFile = 'identical-object-array-items-intersection.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        copy(
            dirname(__DIR__) . '/Fixtures/identical-object-array-items-intersection.yaml',
            $this->directory . DIRECTORY_SEPARATOR . $this->config->specFile,
        );

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testScalarUnionsAndEmptyItemIntersectionsAreSupportedInObjectIntersections(): void
    {
        $this->config->specFile = 'fork-repository-intersection.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        copy(
            dirname(__DIR__) . '/Fixtures/fork-repository-intersection.yaml',
            $this->directory . DIRECTORY_SEPARATOR . $this->config->specFile,
        );

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
        self::assertNotContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testEmptyItemIntersectionWithPositiveMinimumArraySizeIsRejected(): void
    {
        $fixture = dirname(__DIR__) . '/Fixtures/fork-repository-intersection.yaml';
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray((string) file_get_contents($fixture));
        $spec['components']['schemas']['Forkee']['allOf'][1]['properties']['topics']['minItems'] = 1;
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testOverlappingOneOfBranchesRemainUnsupportedAfterIntersection(): void
    {
        $fixture = dirname(__DIR__) . '/Fixtures/fork-repository-intersection.yaml';
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray((string) file_get_contents($fixture));
        $spec['components']['schemas']['Forkee']['allOf'][0]['properties']['created_at']['oneOf'] = [
            ['type' => 'integer'],
            ['type' => 'number'],
        ];
        $spec['components']['schemas']['Forkee']['allOf'][1]['properties']['created_at'] = ['type' => 'number'];
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testUnsatisfiableArrayItemEnumsAreNotReducedToEmptyArrays(): void
    {
        $fixture = dirname(__DIR__) . '/Fixtures/fork-repository-intersection.yaml';
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray((string) file_get_contents($fixture));
        $spec['components']['schemas']['Forkee']['allOf'][0]['properties']['topics']['items'] = [
            'type' => 'string',
            'enum' => ['base'],
        ];
        $spec['components']['schemas']['Forkee']['allOf'][1]['properties']['topics']['items'] = [
            'type' => 'string',
            'enum' => ['child'],
        ];
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('feature.intersection', array_column($diagnostics->all(), 'code'));
        self::assertNotContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testClosedBaseAndNotConstraintsAreSupportedForAlignedObjectIntersection(): void
    {
        $this->config->specFile = 'closed-object-allof-intersection.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        copy(
            dirname(__DIR__) . '/Fixtures/closed-object-allof-intersection.yaml',
            $this->directory . DIRECTORY_SEPARATOR . $this->config->specFile,
        );

        $diagnostics = $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures');

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testClosedBaseRejectsAllOfBranchesThatAddProperties(): void
    {
        $fixture = dirname(__DIR__) . '/Fixtures/closed-object-allof-intersection.yaml';
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray((string) file_get_contents($fixture));
        $spec['components']['schemas']['AssistantMessage']['allOf'][1]['properties']['extra'] = ['type' => 'string'];
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testUnsupportedParameterSerializationIsReportedBeforeGeneration(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['parameters'] = [
            [
                'name' => 'filter',
                'in' => 'query',
                'style' => 'form',
                'schema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string']],
                ],
            ],
            [
                'name' => 'tags',
                'in' => 'query',
                'style' => 'spaceDelimited',
                'explode' => true,
                'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        $serializationDiagnostics = array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'parameter.serialization',
        ));

        self::assertCount(1, $serializationDiagnostics);
        self::assertTrue($diagnostics->hasErrors());
        self::assertStringContainsString('style=spaceDelimited', $serializationDiagnostics[0]->message);
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
    }

    public function testExplodedObjectQueryFieldsCannotCollideWithOtherParameters(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Filter'] = [
            'type' => 'object',
            'properties' => ['term' => ['type' => 'string']],
        ];
        $spec['paths']['/pets']['get']['parameters'] = [
            [
                'name' => 'filter',
                'in' => 'query',
                'style' => 'form',
                'explode' => true,
                'schema' => ['$ref' => '#/components/schemas/Filter'],
            ],
            [
                'name' => 'term',
                'in' => 'query',
                'schema' => ['type' => 'string'],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('parameter.query-field-collision', array_column($diagnostics->all(), 'code'));
        self::assertTrue($diagnostics->hasErrors());
    }

    public function testQueryStringMapSupportRejectsUnrepresentableShapes(): void
    {
        $base = [
            'type' => 'object',
            'additionalProperties' => ['type' => 'string', 'minLength' => 0, 'maxLength' => 512],
            'propertyNames' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            'minProperties' => 0,
            'maxProperties' => 16,
        ];
        $parameter = ['name' => 'metadata', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'schema' => $base];
        $invalid = [];
        $invalid[] = array_replace($parameter, ['required' => true]);
        $invalid[] = array_replace($parameter, ['allowReserved' => true]);
        $invalid[] = array_replace($parameter, ['style' => 'form']);
        foreach ([
            ['nullable' => true],
            ['propertyNames' => ['type' => 'string', 'pattern' => '^x']],
            ['additionalProperties' => ['type' => 'object']],
            ['additionalProperties' => ['type' => 'string', 'pattern' => '^x']],
            ['maxProperties' => -1],
            ['maxProperties' => 1, 'minProperties' => 2],
            ['minProperties' => 1],
        ] as $changes) {
            $invalid[] = array_replace($parameter, ['schema' => array_replace($base, $changes)]);
        }

        foreach ([$parameter, ...$invalid] as $index => $candidate) {
            $spec = $this->spec();
            $spec['paths']['/pets']['get']['parameters'] = [$candidate];
            $this->writeSpec($spec);
            $diagnostics = $this->service->validate($this->config, $this->directory);
            $codes = array_column($diagnostics->all(), 'code');
            if ($index === 0) {
                self::assertNotContains('parameter.serialization', $codes);
            } else {
                self::assertTrue($diagnostics->hasErrors(), 'Case ' . $index);
                if ($index !== 8) {
                    self::assertContains('parameter.serialization', $codes, 'Case ' . $index);
                }
            }
        }
    }

    public function testNullableDeepObjectStringMapSupportsExplicitNullConvention(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['parameters'] = [[
            'name' => 'metadata',
            'in' => 'query',
            'style' => 'deepObject',
            'explode' => true,
            'schema' => [
                'type' => ['object', 'null'],
                'additionalProperties' => ['type' => 'string'],
                'minProperties' => 0,
            ],
        ]];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertNotContains('parameter.serialization', array_column($diagnostics->all(), 'code'));
        self::assertFalse($diagnostics->hasErrors());
    }

    public function testQueryMapHelperNameIsReservedForClientsAndControllers(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['operationId'] = 'validateQueryMap';
        $this->writeSpec($spec);
        foreach ([
            [GenerationTarget::Client, FrameworkTarget::Symfony],
            [GenerationTarget::Server, FrameworkTarget::Symfony],
            [GenerationTarget::Server, FrameworkTarget::Laravel],
        ] as [$target, $framework]) {
            $this->config->generationTarget = $target;
            $this->config->frameworkTarget = $framework;
            self::assertContains('name.reserved-method', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
    }

    public function testMultiSegmentExtensionRejectsUnsupportedParameterShapes(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets/{id}'] = $spec['paths']['/pets'];
        unset($spec['paths']['/pets']);
        $parameter = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'x-multi-segment' => true];
        foreach ([
            $parameter,
            array_replace($parameter, ['x-multi-segment' => 'true']),
            array_replace($parameter, ['in' => 'query']),
            array_replace($parameter, ['schema' => ['type' => 'integer']]),
            array_replace($parameter, ['schema' => ['type' => 'string', 'format' => 'date']]),
        ] as $index => $candidate) {
            $spec['paths']['/pets/{id}']['get']['parameters'] = [$candidate];
            $this->writeSpec($spec);
            $diagnostics = $this->service->validate($this->config, $this->directory);
            $pointers = array_column($diagnostics->all(), 'pointer');
            $pointer = '/paths/~1pets~1{id}/get/parameters/0/x-multi-segment';
            if ($index === 0 || $index === 2) {
                self::assertNotContains($pointer, $pointers);
            } else {
                self::assertContains($pointer, $pointers);
            }
        }
        $spec['paths']['/pets/{id}/{other}'] = $spec['paths']['/pets/{id}'];
        unset($spec['paths']['/pets/{id}']);
        $spec['paths']['/pets/{id}/{other}']['get']['parameters'] = [$parameter];
        $this->writeSpec($spec);
        self::assertContains('/paths/~1pets~1{id}~1{other}/get/parameters/0/x-multi-segment', array_column($this->service->validate($this->config, $this->directory)->all(), 'pointer'));
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['operationId'] = 'encodeMultiSegmentPath';
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertContains('name.reserved-method', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testTypedResponseHelperNamesAreReservedForControllers(): void
    {
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->typedResponses = true;
        foreach (['responseAlternativeMediaType', 'encodeResponseAlternative'] as $name) {
            $spec = $this->spec();
            $spec['paths']['/pets']['get']['operationId'] = $name;
            $this->writeSpec($spec);
            foreach ([FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15] as $framework) {
                $this->config->frameworkTarget = $framework;
                self::assertContains('name.reserved-method', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            }
        }
    }

    public function testPsr15RejectsAmbiguousPathsAndIncompatibleConfiguration(): void
    {
        $this->config->frameworkTarget = FrameworkTarget::Psr15;
        $this->config->generateFromArray = false;
        $this->config->validationStrategy = ValidationStrategy::LaravelValidation;
        $this->config->validateServerRequest = true;
        $spec = $this->spec();
        $spec['paths']['/pets/{id}'] = $spec['paths']['/pets'];
        $spec['paths']['/pets/{name}'] = $spec['paths']['/pets'];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        $codes = array_column($diagnostics->all(), 'code');
        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('config.psr15-mapping', $codes);
        self::assertContains('config.validation-incompatible', $codes);
        $this->config->generateFromArray = true;
        $this->config->validationStrategy = ValidationStrategy::None;
        $this->config->validateServerRequest = false;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains('route.ambiguous', array_column($diagnostics->all(), 'code'));
    }

    public function testMultipartJsonObjectRequiresSupportedSchemaAndPresencePreservingValidation(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['requestBody'] = [
            'required' => true,
            'content' => [
                'multipart/form-data' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'policy' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => ['seconds' => ['type' => 'integer']],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $schema = &$spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['schema']['properties']['policy'];
        unset($schema['additionalProperties']);
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $schema['required'] = ['seconds'];
        $this->writeSpec($spec);
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($schema['required']);
        $schema['additionalProperties'] = false;
        $schema['properties']['seconds']['type'] = 'array';
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $schema['properties']['seconds']['type'] = 'integer';
        $spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['encoding'] = ['policy' => ['contentType' => 'text/plain']];
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['encoding'] = ['policy' => ['contentType' => 'application/json']];
        $this->writeSpec($spec);
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['encoding']['policy']['style'] = 'form';
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testNullableMultipartScalarsRequireExplicitJsonPartsAndSentinelPresence(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $this->config->specFile = 'multipart-nullable-json-scalars.yaml';
        $fixtures = dirname(__DIR__) . '/Fixtures';
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $this->config->validationStrategy = ValidationStrategy::NativeMethod;
            $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->propertyPresenceMode = PropertyPresenceMode::Null;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $this->config->validationStrategy = ValidationStrategy::None;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        }

        $spec = (new YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-nullable-json-scalars.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $encoding = &$spec['paths']['/values']['post']['requestBody']['content']['multipart/form-data']['encoding']['text'];
        $property = &$spec['components']['schemas']['Values']['properties']['text'];
        foreach ([
            ['encoding' => [], 'property' => ['type' => ['string', 'null']]],
            ['encoding' => ['contentType' => 'text/plain'], 'property' => ['type' => ['string', 'null']]],
            ['encoding' => ['contentType' => 'application/json'], 'property' => ['type' => 'string']],
            ['encoding' => ['contentType' => 'application/json; charset=utf-8'], 'property' => ['type' => 'string']],
            ['encoding' => ['contentType' => 'application/problem+json'], 'property' => ['type' => 'string']],
            ['encoding' => ['contentType' => 'application/json'], 'property' => ['type' => 'array', 'minItems' => 1, 'x-php-multipart-array' => 'bracketed', 'items' => ['type' => 'string']]],
            ['encoding' => [], 'property' => ['type' => 'string', 'nullable' => true]],
            ['encoding' => ['contentType' => 'application/json', 'style' => 'form'], 'property' => ['type' => ['string', 'null']]],
            ['encoding' => ['contentType' => 'application/json'], 'property' => ['type' => ['integer', 'null'], 'minimum' => 0]],
        ] as $invalid) {
            $encoding = $invalid['encoding'];
            $property = $invalid['property'];
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
        $encoding = ['contentType' => 'application/json'];
        $property = ['type' => ['string', 'null']];
        $spec['components']['schemas']['Values']['required'][] = 'text';
        $this->writeSpec($spec);
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        array_pop($spec['components']['schemas']['Values']['required']);
        $spec['components']['schemas']['Values']['properties']['bad.name'] = $property;
        $spec['paths']['/values']['post']['requestBody']['content']['multipart/form-data']['encoding']['bad.name'] = $encoding;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['components']['schemas']['Values']['properties']['bad.name'], $spec['paths']['/values']['post']['requestBody']['content']['multipart/form-data']['encoding']['bad.name']);
        foreach (['generateFromArray', 'generateToArray'] as $setting) {
            $this->config->$setting = false;
            $this->writeSpec($spec);
            self::assertTrue($this->service->validate($this->config, $this->directory)->hasErrors());
            $this->config->$setting = true;
        }
    }

    public function testNullableMultipartJsonEnumRequiresRequestValidation(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-nullable-json-enum.yaml';
        $this->config->apiNamespace = 'Generated\\Api';
        $this->config->apiOutputDir = 'Api';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
            $this->config->$setting = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = true;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        }

        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-nullable-json-enum.yaml'),
        );
        $this->config->specFile = 'spec.json';
        foreach ([['url'], [null], ['url', null, 1]] as $values) {
            $spec['components']['schemas']['ImageRequest']['properties']['response_format']['enum'] = $values;
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
    }

    public function testAssumedNullableMultipartJsonRequiresOptInAndRespectsDeclaredEncoding(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-assumed-json-enum.yaml';
        $this->config->enumUnknownDefault = EnumUnknownDefault::Throw;
        $this->config->apiNamespace = 'Generated\\Api';
        $this->config->apiOutputDir = 'Api';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $this->config->validateClientRequest = true;
        $this->config->validateServerRequest = true;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $this->config->assumeJsonMultipartNullableScalars = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->assumeJsonMultipartNullableScalars = true;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->enumUnknownDefault = EnumUnknownDefault::Null;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->enumUnknownDefault = EnumUnknownDefault::Throw;
            $this->config->propertyPresenceMode = PropertyPresenceMode::Null;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
            $this->config->$setting = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = true;
        }

        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-assumed-json-enum.yaml'),
        );
        $spec['paths']['/images']['post']['requestBody']['content']['multipart/form-data']['encoding'] = [
            'response_format' => ['contentType' => 'text/plain'],
        ];
        $this->config->specFile = 'spec.json';
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
        unset($spec['paths']['/images']['post']['requestBody']['content']['multipart/form-data']['encoding']);
        $spec['components']['schemas']['ImageRequest']['properties']['output_format']['anyOf'][0]['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testOpenApi30NullableMultipartJsonScalarRequiresExplicitNullableType(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-nullable-json-scalars-30.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->propertyPresenceMode = PropertyPresenceMode::Null;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
            $this->config->validationStrategy = ValidationStrategy::None;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        }
        $original = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-nullable-json-scalars-30.yaml'),
        );
        $this->config->specFile = 'spec.json';
        foreach ([
            ['openapi' => '3.1.0', 'property' => ['type' => 'string', 'nullable' => true]],
            ['openapi' => '3.0.3', 'property' => ['type' => 'string', 'nullable' => false]],
            ['openapi' => '3.0.3', 'property' => ['nullable' => true]],
            ['openapi' => '3.0.3', 'property' => ['type' => 'string', 'nullable' => true, 'enum' => ['x', null]]],
            ['openapi' => '3.0.3', 'property' => ['type' => 'string', 'nullable' => true, 'format' => 'binary']],
            ['openapi' => '3.0.3', 'property' => ['type' => 'string', 'nullable' => true, 'pattern' => '^x']],
        ] as $case) {
            $spec = $original;
            $spec['openapi'] = $case['openapi'];
            if ($case['openapi'] === '3.1.0') {
                foreach ($spec['components']['schemas'] as &$schema) {
                    foreach ($schema['properties'] as &$property) {
                        if (($property['nullable'] ?? false) === true) {
                            $property['type'] = [$property['type'], 'null'];
                            unset($property['nullable']);
                        }
                    }
                    unset($property);
                }
                unset($schema);
            }
            $spec['components']['schemas']['Values']['properties']['text'] = $case['property'];
            $this->writeSpec($spec);
            foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
                $this->config->generationTarget = $target;
                self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            }
        }
        foreach (['multipart-nullable-json-bounds-30.yaml', 'multipart-nullable-json-string-bounds-30.yaml'] as $fixture) {
            $this->config->specFile = $fixture;
            foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
                $this->config->generationTarget = $target;
                $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
                $this->config->$setting = false;
                self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
                $this->config->$setting = true;
                self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
                $this->config->$setting = false;
            }
        }
    }

    public function testDistinctJsonMultipartRequestSelectionRequiresSupportedModels(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'distinct-json-multipart.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        }
        $original = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/distinct-json-multipart.yaml'),
        );
        $this->config->specFile = 'spec.json';
        foreach (['inline', 'nested', 'open', 'open-multipart', 'nullable', 'alias', 'json-encoding', 'unsupported-multipart', 'extra-media', 'json-assertion', 'multipart-assertion', 'multipart-readonly', 'multipart-ref-readonly'] as $case) {
            $spec = $original;
            $content = &$spec['paths']['/videos']['post']['requestBody']['content'];
            if ($case === 'inline') {
                $content['application/json']['schema'] = $spec['components']['schemas']['VideoReference'];
            } elseif ($case === 'nested') {
                $spec['components']['schemas']['VideoReference']['properties']['id'] = ['type' => 'object'];
            } elseif ($case === 'open') {
                unset($spec['components']['schemas']['VideoReference']['additionalProperties']);
            } elseif ($case === 'open-multipart') {
                unset($spec['components']['schemas']['VideoUpload']['additionalProperties']);
            } elseif ($case === 'nullable') {
                $spec['components']['schemas']['VideoReference']['type'] = ['object', 'null'];
            } elseif ($case === 'alias') {
                $spec['components']['schemas']['Alias'] = ['$ref' => '#/components/schemas/VideoReference'];
                $content['application/json']['schema']['$ref'] = '#/components/schemas/Alias';
            } elseif ($case === 'json-encoding') {
                $content['application/json']['encoding'] = ['id' => ['contentType' => 'application/json']];
            } elseif ($case === 'unsupported-multipart') {
                $spec['components']['schemas']['VideoUpload']['properties']['file'] = ['oneOf' => [['type' => 'string', 'format' => 'binary'], ['$ref' => '#/components/schemas/VideoReference']]];
            } elseif ($case === 'json-assertion') {
                $spec['components']['schemas']['VideoReference']['minProperties'] = 1;
            } elseif ($case === 'multipart-assertion') {
                $spec['components']['schemas']['VideoUpload']['maxProperties'] = 1;
            } elseif ($case === 'multipart-readonly') {
                $spec['components']['schemas']['VideoUpload']['properties']['caption']['readOnly'] = true;
            } elseif ($case === 'multipart-ref-readonly') {
                $spec['components']['schemas']['ReadOnlyCaption'] = ['type' => 'string', 'readOnly' => true];
                $spec['components']['schemas']['VideoUpload']['properties']['caption'] = ['$ref' => '#/components/schemas/ReadOnlyCaption'];
            } else {
                $content['text/plain'] = ['schema' => ['type' => 'string']];
            }
            $this->writeSpec($spec);
            foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
                $this->config->generationTarget = $target;
                $diagnostics = array_column($this->service->validate($this->config, $this->directory)->all(), 'code');
                if ($case === 'unsupported-multipart'
                    && $target === GenerationTarget::Client
                    && $this->config->httpClient === HttpClientAdapter::SymfonyHttpClient
                ) {
                    self::assertNotContains('representation.request', $diagnostics, $case);
                } else {
                    self::assertContains('representation.request', $diagnostics, $case);
                }
            }
            unset($content);
        }
        $this->config->specFile = 'distinct-json-multipart.yaml';
        foreach (['generateFromArray', 'generateToArray'] as $setting) {
            $this->config->$setting = false;
            self::assertTrue($this->service->validate($this->config, $fixtures)->hasErrors());
            $this->config->$setting = true;
        }
    }

    public function testImageReferenceSelectionSupportsAllClientsWithValidatedMultipartOptions(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-image-reference-selection.yaml';
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $this->config->symfonyRawMultipart = true;
        $this->config->assumeBracketedMultipartObjects = true;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->enumUnknownDefault = EnumUnknownDefault::Throw;
        $this->config->validateClientRequest = true;
        $this->config->validateServerRequest = true;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
            $this->config->$setting = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = true;
            foreach (['raw', 'presence', 'validation', 'enum', 'object-opt-in'] as $setting) {
                $config = clone $this->config;
                if ($setting === 'raw') {
                    $config->symfonyRawMultipart = false;
                } elseif ($setting === 'presence') {
                    $config->propertyPresenceMode = PropertyPresenceMode::Null;
                } elseif ($setting === 'validation') {
                    $config->validationStrategy = ValidationStrategy::None;
                } elseif ($setting === 'enum') {
                    $config->enumUnknownDefault = EnumUnknownDefault::Null;
                } elseif ($setting === 'object-opt-in') {
                    $config->assumeBracketedMultipartObjects = false;
                } elseif ($target === GenerationTarget::Server) {
                    $config->frameworkTarget = FrameworkTarget::Laravel;
                }
                self::assertContains('representation.request', array_column($this->service->validate($config, $fixtures)->all(), 'code'), $setting);
            }
            if ($target === GenerationTarget::Client) {
                foreach ([HttpClientAdapter::Guzzle, HttpClientAdapter::Psr18] as $adapter) {
                    $config = clone $this->config;
                    $config->httpClient = $adapter;
                    self::assertNotContains(
                        'representation.request',
                        array_column($this->service->validate($config, $fixtures)->all(), 'code'),
                        $adapter->value,
                    );
                }
            }
        }
        $original = (new YamlParser())->parsePlainArray((string) file_get_contents($fixtures . '/multipart-image-reference-selection.yaml'));
        $this->config->specFile = 'spec.json';
        foreach (['missing-not', 'extra-assertion', 'different-required', 'unknown-field', 'unsupported-union', 'union-assertion', 'unsupported-oneof', 'svg-extra', 'svg-required', 'svg-encoding', 'svg-unsafe'] as $case) {
            $spec = $original;
            $reference = &$spec['components']['schemas']['ImageReference'];
            if ($case === 'missing-not') {
                unset($reference['not']);
            } elseif ($case === 'extra-assertion') {
                $reference['anyOf'][0]['minProperties'] = 1;
            } elseif ($case === 'different-required') {
                $reference['not']['required'] = ['image_url', 'other'];
            } elseif ($case === 'unknown-field') {
                $reference['anyOf'][0]['required'] = ['other'];
            } elseif ($case === 'unsupported-union') {
                $spec['components']['schemas']['ImageEditJson']['properties']['size']['anyOf'][] = ['type' => 'integer'];
            } elseif ($case === 'union-assertion') {
                $spec['components']['schemas']['ImageEditJson']['properties']['count']['not'] = ['const' => 3];
            } elseif ($case === 'unsupported-oneof') {
                $spec['components']['schemas']['SvgReasoning']['properties']['effort']['oneOf'][] = ['type' => 'string'];
            } elseif ($case === 'svg-extra') {
                $spec['components']['schemas']['SvgParam']['properties']['extra'] = ['type' => 'string'];
            } elseif ($case === 'svg-required') {
                $spec['components']['schemas']['SvgParam']['required'] = ['model'];
            } elseif ($case === 'svg-encoding') {
                $content = &$spec['paths']['/edits']['post']['requestBody']['content']['multipart/form-data'];
                $content['encoding'] = ['svg' => ['contentType' => 'application/json']];
                unset($content);
            } else {
                $spec['components']['schemas']['ImageEditUpload']['properties']['unsafe-name'] = ['type' => 'string'];
            }
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'), $case);
            unset($reference);
        }
        $onlySvg = $original;
        unset($onlySvg['paths']['/edits']['post']['requestBody']['content']['application/json']);
        $onlySvg['components']['schemas']['ImageEditUpload']['properties']['image'] = ['type' => 'string', 'format' => 'binary'];
        $this->config->generationTarget = GenerationTarget::Server;
        $this->writeSpec($onlySvg);
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $onlySvg['components']['schemas']['ImageEditUpload']['properties']['unsafe-name'] = ['type' => 'string'];
        $this->writeSpec($onlySvg);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testMultipartBinaryObjectChoiceIsSupportedByAllClients(): void
    {
        $this->config->specFile = 'multipart-binary-object-choice.yaml';
        $this->config->generationTarget = GenerationTarget::Client;

        foreach (HttpClientAdapter::cases() as $adapter) {
            $this->config->httpClient = $adapter;
            $diagnostics = array_column(
                $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
                'code',
            );
            self::assertNotContains('representation.request', $diagnostics, $adapter->value);
        }

        $this->config->generationTarget = GenerationTarget::Server;
        foreach ([FrameworkTarget::Symfony, FrameworkTarget::Laravel] as $framework) {
            $this->config->frameworkTarget = $framework;
            $diagnostics = array_column(
                $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
                'code',
            );
            self::assertNotContains('representation.request', $diagnostics, $framework->value);
        }
    }

    public function testMultipartAnyOfBinaryFileChoiceIsSupportedByAllClients(): void
    {
        $this->config->specFile = 'multipart-anyof-single-or-array-file.yaml';

        foreach (GenerationTarget::cases() as $target) {
            $this->config->generationTarget = $target;
            foreach (HttpClientAdapter::cases() as $adapter) {
                $this->config->httpClient = $adapter;
                $diagnostics = array_column(
                    $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
                    'code',
                );
                if ($target === GenerationTarget::Client) {
                    self::assertNotContains('representation.request', $diagnostics, $target->value . ':' . $adapter->value);
                } else {
                    self::assertContains('representation.request', $diagnostics, $target->value . ':' . $adapter->value);
                }
            }
        }
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->symfonyRawMultipart = true;
        self::assertNotContains('representation.request', array_column(
            $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
            'code',
        ));
        $this->config->frameworkTarget = FrameworkTarget::Laravel;
        self::assertNotContains('representation.request', array_column(
            $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
            'code',
        ));
        $this->config->frameworkTarget = FrameworkTarget::Psr15;
        $this->config->symfonyRawMultipart = false;
        self::assertNotContains('representation.request', array_column(
            $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
            'code',
        ));
        $this->config->symfonyRawMultipartMaxBytes = 0;
        self::assertContains('config.invalid', array_column(
            $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(),
            'code',
        ));
    }

    public function testDiscriminatedMultipartUnionCanBeSelectedBesideDistinctJsonModel(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'discriminated-json-multipart.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;

        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $diagnostics = $this->service->validate($this->config, $fixtures);
            self::assertNotContains(
                'representation.request',
                array_column($diagnostics->all(), 'code'),
                implode("\n", array_map('strval', $diagnostics->all())),
            );
        }
    }

    public function testSdpAndMultipartRequestSelectionRequiresSupportedRepresentations(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-sdp-selection.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        }
        $original = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-sdp-selection.yaml'),
        );
        $this->config->specFile = 'spec.json';
        foreach (['optional', 'constrained-sdp', 'inline-multipart', 'unsupported-part', 'extra-media',
            'composed-nullable', 'composed-assertion', 'composed-multiple', 'composed-non-json',
            'composed-alias', 'composed-inferred-object', 'composed-open-subclass', 'composed-readonly',
        ] as $case) {
            $spec = $original;
            $body = &$spec['paths']['/calls']['post']['requestBody'];
            if ($case === 'optional') {
                $body['required'] = false;
            } elseif ($case === 'constrained-sdp') {
                $body['content']['application/sdp']['schema']['minLength'] = 1;
            } elseif ($case === 'inline-multipart') {
                $body['content']['multipart/form-data']['schema'] = $spec['components']['schemas']['Call'];
            } elseif ($case === 'unsupported-part') {
                $spec['components']['schemas']['Call']['properties']['sdp']['type'] = ['string', 'null'];
            } elseif ($case === 'extra-media') {
                $body['content']['text/plain'] = ['schema' => ['type' => 'string']];
            } elseif ($case === 'composed-nullable') {
                $spec['components']['schemas']['Call']['properties']['composed']['nullable'] = true;
            } elseif ($case === 'composed-assertion') {
                $spec['components']['schemas']['Call']['properties']['composed']['minProperties'] = 1;
            } elseif ($case === 'composed-multiple') {
                $spec['components']['schemas']['Call']['properties']['composed']['allOf'][] = ['type' => 'object'];
            } elseif ($case === 'composed-alias') {
                $spec['components']['schemas']['Alias'] = ['$ref' => '#/components/schemas/ComposedSession'];
                $spec['components']['schemas']['Call']['properties']['composed']['allOf'][0]['$ref'] = '#/components/schemas/Alias';
            } elseif ($case === 'composed-inferred-object') {
                unset($spec['components']['schemas']['ComposedSession']['type']);
            } elseif ($case === 'composed-open-subclass') {
                $spec['components']['schemas']['Child'] = ['allOf' => [['$ref' => '#/components/schemas/OpenSession']]];
            } elseif ($case === 'composed-readonly') {
                $spec['components']['schemas']['Call']['properties']['composed']['readOnly'] = true;
            } else {
                $body['content']['multipart/form-data']['encoding']['composed']['contentType'] = 'text/plain';
            }
            $this->writeSpec($spec);
            foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
                $this->config->generationTarget = $target;
                self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'), $case);
            }
            unset($body);
        }
    }

    public function testNullableMultipartJsonNumericBoundsRequireRequestValidation(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-nullable-json-bounds.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
            $this->config->$setting = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = true;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = false;
        }
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-nullable-json-bounds.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $this->config->validateServerRequest = true;
        $count = &$spec['components']['schemas']['Values']['properties']['count'];
        foreach ([
            ['type' => ['integer', 'null'], 'exclusiveMinimum' => 0],
            ['type' => ['integer', 'null'], 'multipleOf' => 2],
            ['type' => ['string', 'null'], 'pattern' => '^a'],
            ['type' => ['integer', 'null'], 'minLength' => 1],
            ['type' => ['boolean', 'null'], 'minimum' => 0],
        ] as $unsupported) {
            $count = $unsupported;
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
    }

    public function testNullableMultipartJsonStringBoundsRequireRequestValidation(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-nullable-json-string-bounds.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
            $this->config->$setting = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = true;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = false;
        }
    }

    public function testMultipartOpenObjectWithSubclassRemainsUnsupported(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Policy'] = [
            'type' => 'object',
            'required' => ['seconds'],
            'properties' => ['seconds' => ['type' => 'integer']],
        ];
        $spec['components']['schemas']['SpecialPolicy'] = [
            'allOf' => [['$ref' => '#/components/schemas/Policy'], ['type' => 'object', 'properties' => ['extra' => ['type' => 'string']]]],
        ];
        $spec['paths']['/pets']['get']['requestBody'] = [
            'content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object', 'properties' => ['policy' => ['$ref' => '#/components/schemas/Policy']]],
            ]],
        ];
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['components']['schemas']['SpecialPolicy']);
        $this->writeSpec($spec);
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->generateConstructor = false;
        self::assertTrue($this->service->validate($this->config, $this->directory)->hasErrors());
    }

    public function testOpenAiFilesMultipartSupportsOpenObjectsWithDefaultPresence(): void
    {
        $this->config->specFile = 'openai-files-multipart.yaml';
        $fixtures = dirname(__DIR__) . '/Fixtures';
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            foreach (ValidationStrategy::cases() as $strategy) {
                $this->config->validationStrategy = $strategy;
                self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            }
            $this->config->validationStrategy = ValidationStrategy::NativeMethod;
            foreach (['generateFromArray', 'generateToArray', 'generateConstructor'] as $setting) {
                $this->config->$setting = false;
                self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
                $this->config->$setting = true;
            }
        }
    }

    public function testBinaryFileArraysRequireExplicitBracketedEncodingAndNonEmptyLists(): void
    {
        $spec = $this->spec();
        $field = ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'format' => 'binary']];
        $spec['paths']['/pets']['get']['requestBody'] = [
            'content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object', 'properties' => ['files' => $field]],
            ]],
        ];
        $schema = &$spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['schema']['properties']['files'];
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            unset($schema['x-php-multipart-array']);
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            $schema['x-php-multipart-array'] = 'bracketed';
            $this->writeSpec($spec);
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            $schema['minItems'] = 0;
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            $schema['minItems'] = 1;
            $schema['items']['nullable'] = true;
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            unset($schema['items']['nullable']);
        }
    }

    public function testMultipartScalarArraysRequireBracketedEncodingForServers(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['requestBody'] = [
            'content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object', 'properties' => [
                    'values' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer']],
                ]],
            ]],
        ];
        $schema = &$spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['schema']['properties']['values'];
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));

        $schema['x-php-multipart-array'] = 'bracketed';
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $this->writeSpec($spec);
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            $schema['minItems'] = 0;
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            $schema['minItems'] = 1;
            $schema['items']['nullable'] = true;
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            unset($schema['items']['nullable']);
            $schema['x-php-multipart-array'] = 'other';
            $this->writeSpec($spec);
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
            $schema['x-php-multipart-array'] = 'bracketed';
        }
    }

    public function testNullableMultipartStringObjectUnionRequiresMatchingOptIn(): void
    {
        $this->config->autoEnableSymfonyCompatibility = false;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'multipart-repeated-scalars.yaml';
        $this->config->apiNamespace = 'Generated\\Api';
        $this->config->apiOutputDir = 'Api';
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->validateClientRequest = true;
        $this->config->validateServerRequest = true;
        $this->config->symfonyRawMultipart = true;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $this->config->assumeJsonMultipartNullableUnions = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->assumeJsonMultipartNullableUnions = true;
            self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $setting = $target === GenerationTarget::Client ? 'validateClientRequest' : 'validateServerRequest';
            $this->config->$setting = false;
            self::assertContains('representation.request', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
            $this->config->$setting = true;
        }
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/multipart-repeated-scalars.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $spec['paths']['/transcriptions']['post']['requestBody']['content']['multipart/form-data']['encoding'] = [
            'chunking_strategy' => ['contentType' => 'text/plain'],
        ];
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/transcriptions']['post']['requestBody']['content']['multipart/form-data']['encoding']);
        $spec['components']['schemas']['VadConfig']['additionalProperties'] = true;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testSymfonyRawMultipartScalarArraysRequireOptInAndSafeNames(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['requestBody'] = [
            'content' => ['multipart/form-data' => [
                'schema' => ['type' => 'object', 'properties' => [
                    'values' => ['type' => 'array', 'default' => ['x'], 'items' => ['type' => 'string']],
                ]],
            ]],
        ];
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->symfonyRawMultipart = true;
        self::assertNotContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->propertyPresenceMode = PropertyPresenceMode::Null;
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $properties = &$spec['paths']['/pets']['get']['requestBody']['content']['multipart/form-data']['schema']['properties'];
        $properties['unsafe-name'] = ['type' => 'string'];
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($properties['unsafe-name']);
        $properties['values']['items']['nullable'] = true;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testRequestMediaAlternativesAndUnsupportedMultipartEncodingAreBlocking(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['requestBody'] = [
            'required' => true,
            'content' => [
                'text/plain' => ['schema' => ['type' => 'string']],
                'multipart/form-data' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => ['file' => ['type' => 'string', 'format' => 'binary']],
                    ],
                    'encoding' => [
                        'file' => ['headers' => ['Content-Disposition' => ['schema' => ['type' => 'string']]]],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertCount(
            2,
            array_filter(
                $diagnostics->all(),
                static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.request',
            ),
        );
        self::assertCount(
            1,
            array_filter(
                $diagnostics->all(),
                static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.request'
                    && str_contains($diagnostic->pointer, '/multipart~1form-data'),
            ),
        );
        self::assertTrue($diagnostics->hasErrors());
    }

    public function testStreamingAndAmbiguousServerResponsesRemainExplicitlyUnsupported(): void
    {
        $this->config->generationTarget = GenerationTarget::Server;
        $spec = $this->spec();
        $spec['paths']['/stream'] = [
            'get' => [
                'responses' => [
                    '200' => [
                        'description' => 'Event stream',
                        'content' => ['text/event-stream' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ];
        $spec['paths']['/raw'] = [
            'get' => [
                'responses' => [
                    '200' => [
                        'description' => 'Text response',
                        'content' => ['text/plain' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ];
        $spec['paths']['/alternatives'] = [
            'get' => [
                'responses' => [
                    '200' => [
                        'description' => 'Multiple representations',
                        'content' => [
                            'text/plain' => ['schema' => ['type' => 'string']],
                            'text/html' => ['schema' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        $responseDiagnostics = array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.response',
        ));

        self::assertCount(3, $responseDiagnostics);
        $messages = implode(' ', array_column($responseDiagnostics, 'message'));
        self::assertStringContainsString('streaming response API', $messages);
        self::assertStringContainsString('serialize response bodies as JSON', $messages);
        self::assertNotContains('/paths/~1raw/get/responses/200/content/text~1plain', array_column($responseDiagnostics, 'pointer'));
    }

    public function testSseIsSupportedByAllTypedClients(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $this->config->typedResponses = true;
        $spec = $this->spec();
        $spec['paths']['/events'] = [
            'get' => [
                'responses' => [
                    '200' => [
                        'description' => 'Event stream',
                        'content' => ['text/event-stream' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains(
            '/paths/~1events/get/responses/200/content/text~1event-stream',
            array_column($diagnostics->all(), 'pointer'),
        );

        foreach (HttpClientAdapter::cases() as $adapter) {
            $this->config->httpClient = $adapter;
            $diagnostics = $this->service->validate($this->config, $this->directory);
            self::assertNotContains(
                '/paths/~1events/get/responses/200/content/text~1event-stream',
                array_column($diagnostics->all(), 'pointer'),
                $adapter->value,
            );
        }

        $this->config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $this->config->typedResponses = false;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains(
            '/paths/~1events/get/responses/200/content/text~1event-stream',
            array_column($diagnostics->all(), 'pointer'),
        );
    }

    public function testSseServerIsSupportedWithTypedFrameworkResponses(): void
    {
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->typedResponses = true;
        $spec = $this->spec();
        $spec['paths']['/events'] = [
            'get' => [
                'responses' => [
                    '200' => [
                        'description' => 'Event stream',
                        'content' => ['text/event-stream' => ['schema' => ['type' => 'string']]],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains(
            '/paths/~1events/get/responses/200/content/text~1event-stream',
            array_column($diagnostics->all(), 'pointer'),
        );

        $spec['paths']['/events']['get']['responses']['200']['content']['application/json'] = [
            'schema' => ['$ref' => '#/components/schemas/ComposedPet'],
        ];
        $spec['components']['schemas']['ComposedPet'] = [
            'allOf' => [
                ['$ref' => '#/components/schemas/Pet'],
                [
                    'type' => 'object',
                    'properties' => ['cursor' => ['type' => 'string']],
                ],
            ],
        ];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains(
            '/paths/~1events/get/responses/200/content/text~1event-stream',
            array_column($diagnostics->all(), 'pointer'),
        );

        $this->config->generateToArray = false;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains(
            '/paths/~1events/get/responses/200/content/text~1event-stream',
            array_column($diagnostics->all(), 'pointer'),
        );
        $this->config->generateToArray = true;

        foreach ([FrameworkTarget::Laravel, FrameworkTarget::Psr15] as $framework) {
            $this->config->frameworkTarget = $framework;
            $diagnostics = $this->service->validate($this->config, $this->directory);
            self::assertNotContains(
                '/paths/~1events/get/responses/200/content/text~1event-stream',
                array_column($diagnostics->all(), 'pointer'),
                $framework->value,
            );
        }

        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->typedResponses = false;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains(
            '/paths/~1events/get/responses/200/content/text~1event-stream',
            array_column($diagnostics->all(), 'pointer'),
        );
    }

    public function testClientModelAndRawSuccessAlternativesAreSupportedButServerAlternativesRemainUnsupported(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['responses']['200']['content'] = [
            'application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
            'text/plain' => ['schema' => ['type' => 'string']],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains('representation.response', array_column($diagnostics->all(), 'code'));

        $this->config->generateFromArray = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->generateFromArray = true;
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));

        $this->config->generationTarget = GenerationTarget::Client;
        $spec['paths']['/pets']['get']['responses']['201'] = [
            'description' => 'Another success body',
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]],
        ];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/pets']['get']['responses']['201']);
        $spec['paths']['/pets']['get']['responses']['200']['content']['text/plain']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testClientModelArraySuccessAlternativesAreSupported(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->specFile = 'client-success-array-media-alternatives.yaml';
        $diagnostics = $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures');

        self::assertNotContains('representation.response', array_column($diagnostics->all(), 'code'));
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));

        $this->config->generateFromArray = false;
        self::assertContains(
            'representation.response',
            array_column($this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(), 'code'),
        );
        $this->config->generateFromArray = true;

        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/client-success-array-media-alternatives.yaml'),
        );
        $spec['paths']['/user/starred']['get']['responses']['200']['content']['application/vnd.github.v3.star+json']['schema']['minItems'] = 1;
        $this->config->specFile = 'spec.json';
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testClientModelAndOpenJsonObjectSuccessAlternativesAreSupported(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $this->config->specFile = 'client-success-open-json-alternatives.yaml';
        $diagnostics = $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures');

        self::assertNotContains('representation.response', array_column($diagnostics->all(), 'code'));
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
    }

    public function testClientStringSuccessAlternativesRequireUnconstrainedSchemas(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->generateFromArray = false;
        $this->config->specFile = 'client-string-success-alternatives.yaml';
        $diagnostics = $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures');
        self::assertNotContains('representation.response', array_column($diagnostics->all(), 'code'));
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));

        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/client-string-success-alternatives.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $spec['paths']['/skills/{id}/content']['get']['responses']['200']['content']['application/json']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/skills/{id}/content']['get']['responses']['200']['content']['application/json']['schema']['minLength']);
        $spec['paths']['/skills/{id}/content']['get']['responses']['201'] = [
            'description' => 'Another success body',
            'content' => ['application/json' => ['schema' => ['type' => 'string']]],
        ];
        $this->writeSpec($spec);
        self::assertFalse($this->service->validate($this->config, $this->directory)->hasErrors());
        $spec['paths']['/skills/{id}/content']['get']['responses']['201']['content']['application/json']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testMatchingJsonAndMultipartObjectRequestsAreSupported(): void
    {
        $this->config->specFile = 'json-multipart-request.yaml';
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $diagnostics = $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures');
            self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        }
        $this->config->generateFromArray = false;
        self::assertContains('representation.request', array_column($this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(), 'code'));
        $this->config->generateFromArray = true;
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/json-multipart-request.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $spec['components']['schemas']['CreateContainerFileBody']['nullable'] = true;
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['components']['schemas']['CreateContainerFileBody']['nullable']);
        $spec['paths']['/containers/{container_id}/files']['post']['requestBody']['content']['application/json']['encoding'] = ['file_id' => ['contentType' => 'text/plain']];
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/containers/{container_id}/files']['post']['requestBody']['content']['application/json']['encoding']);
        $spec['components']['schemas']['OtherBody'] = ['type' => 'object', 'properties' => ['file_id' => ['type' => 'string']]];
        $spec['paths']['/containers/{container_id}/files']['post']['requestBody']['content']['multipart/form-data']['schema']['$ref'] = '#/components/schemas/OtherBody';
        $this->writeSpec($spec);
        self::assertContains('representation.request', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testServerErrorAlternativesRequireTypedResponsesAndPlainSchemas(): void
    {
        $this->config->specFile = 'server-error-media-alternatives.yaml';
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->typedResponses = true;
        $diagnostics = $this->service->validate($this->config, dirname(__DIR__) . '/Fixtures');
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->typedResponses = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, dirname(__DIR__) . '/Fixtures')->all(), 'code'));
        $this->config->typedResponses = true;
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/server-error-media-alternatives.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $spec['components']['schemas']['Problem']['type'] = ['object', 'null'];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec['components']['schemas']['Problem']['type'] = 'object';
        $spec['paths']['/translate']['post']['responses']['401']['content']['text/plain']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testObjectSuffixedVendorMediaAlternativesAreInferredWhenEnabled(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'custom-json-media-alternatives.yaml';
        $this->config->autoEnableSymfonyCompatibility = true;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $this->config->typedResponses = true;
            $diagnostics = $this->service->validate($this->config, $fixtures);
            self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
            self::assertSame([], $diagnostics->all());
        }
        $this->config->jsonResponseMediaTypes = ['Application/Vnd.Example.Object'];
        $this->config->generationTarget = GenerationTarget::Client;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->typedResponses = true;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->typedResponses = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));

        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/custom-json-media-alternatives.yaml'),
        );
        $spec['paths']['/content']['get']['responses']['200']['content']['application/vnd.other.object']
            = $spec['paths']['/content']['get']['responses']['200']['content']['application/vnd.example.object'];
        unset($spec['paths']['/content']['get']['responses']['200']['content']['application/vnd.example.object']);
        $this->config->jsonResponseMediaTypes = [];
        $this->config->specFile = 'spec.json';
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec['paths']['/content']['get']['responses']['200']['content']['application/vnd.other.custom']
            = $spec['paths']['/content']['get']['responses']['200']['content']['application/vnd.other.object'];
        unset($spec['paths']['/content']['get']['responses']['200']['content']['application/vnd.other.object']);
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->typedResponses = true;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testCustomJsonMediaTypeConfigurationRejectsInvalidValues(): void
    {
        foreach (['application/*', 'text/event-stream', 'application/example; charset=utf-8', '', 42] as $type) {
            $this->config->jsonResponseMediaTypes = [$type];
            $diagnostics = new DiagnosticBag();
            (new PreflightValidator())->validateConfig($this->config, $diagnostics);
            self::assertTrue($diagnostics->hasErrors());
            self::assertContains('config.json-response-media-type', array_column($diagnostics->all(), 'code'));
        }
    }

    public function testResponseMediaRangesRejectPartialWildcards(): void
    {
        $spec = $this->spec();
        $response = $spec['paths']['/pets']['get']['responses']['200'];
        $response['content']['application/*+json'] = $response['content']['application/json'];
        unset($response['content']['application/json']);
        $spec['paths']['/pets']['get']['responses']['200'] = $response;
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $diagnostics = $this->service->validate($this->config, $this->directory);
            self::assertContains('representation.response', array_column($diagnostics->all(), 'code'));
        }
    }

    public function testMultipleSuccessStatusesWithStringAlternativesRequireTypedServers(): void
    {
        $this->config->specFile = 'status-string-media-alternatives.yaml';
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertFalse($this->service->validate($this->config, $fixtures)->hasErrors());
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedResponses = true;
        self::assertFalse($this->service->validate($this->config, $fixtures)->hasErrors());
        $this->config->generateToArray = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->generateToArray = true;
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->generateFromArray = false;
        self::assertFalse($this->service->validate($this->config, $fixtures)->hasErrors());
        $this->config->generateFromArray = true;
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/status-string-media-alternatives.yaml'),
        );
        $original = $spec;
        $spec['paths']['/document']['get']['responses']['201']['content']['text/event-stream'] = ['schema' => ['type' => 'string']];
        $this->config->specFile = 'spec.json';
        $this->config->httpClient = HttpClientAdapter::Guzzle;
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $messages = implode("\n", array_map('strval', $this->service->validate($this->config, $this->directory)->all()));
            if ($target === GenerationTarget::Client) {
                self::assertStringNotContainsString('streaming', $messages);
            } else {
                self::assertStringContainsString('streaming', $messages);
            }
        }
        $this->config->generationTarget = GenerationTarget::Server;
        $spec = $original;
        $spec['paths']['/document']['get']['responses']['201']['content']['application/json']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec = $original;
        $spec['paths']['/document']['get']['responses']['202']['content']['application/octet-stream']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
        $spec = $original;
        $this->config->generationTarget = GenerationTarget::Server;
        $spec['paths']['/document']['get']['responses']['208'] = [
            'description' => 'A structured response',
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Record']]],
        ];
        $spec['components']['schemas']['Record'] = ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]];
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertFalse($this->service->validate($this->config, $this->directory)->hasErrors());
        }
        $spec['components']['schemas']['Record']['type'] = ['object', 'null'];
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
        $spec = $original;
        $spec['paths']['/document']['get']['responses']['206']['content']['application/octet-stream']['schema']['maxLength'] = 1;
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
    }

    public function testStatusSpecificModelStringResponsesRequireSupportedConfigurations(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'status-model-string-responses.yaml';
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertFalse($this->service->validate($this->config, $fixtures)->hasErrors());
        $this->config->generateFromArray = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->generateFromArray = true;
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedResponses = true;
        self::assertFalse($this->service->validate($this->config, $fixtures)->hasErrors());
        $this->config->generateToArray = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->generateToArray = true;
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/status-model-string-responses.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $spec['paths']['/records']['head'] = $spec['paths']['/records']['get'];
        unset($spec['paths']['/records']['get']);
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testRawAudioAlternativesRequireTypedServersAndSupportSymfonyStreaming(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'openai-audio-raw-responses.yaml';
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedResponses = true;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->generationTarget = GenerationTarget::Client;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->generationTarget = GenerationTarget::Server;
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/openai-audio-raw-responses.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $original = $spec;
        $spec['paths']['/speech']['post']['responses']['200']['content']['text/event-stream'] = ['schema' => ['type' => 'string']];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->frameworkTarget = FrameworkTarget::None;
        $spec = $original;
        $spec['paths']['/speech']['post']['responses']['200']['content']['audio/wav']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec = $original;
        $spec['paths']['/speech']['post']['responses']['200']['content']['audio/*'] = ['schema' => ['type' => 'string', 'format' => 'binary']];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec = $original;
        $spec['paths']['/speech']['post']['responses']['201'] = $spec['paths']['/speech']['post']['responses']['200'];
        $this->writeSpec($spec);
        self::assertFalse($this->service->validate($this->config, $this->directory)->hasErrors());
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertFalse($this->service->validate($this->config, $this->directory)->hasErrors());
        $spec = $original;
        $spec['paths']['/raw']['get']['responses']['200']['content']['text/plain']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec = $original;
        $spec['paths']['/raw']['get']['responses']['200']['content']['text/event-stream'] = ['schema' => ['type' => 'string']];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testServerSuccessAlternativesRequireTypedResponsesAndSupportedSchemas(): void
    {
        $this->config->specFile = 'server-success-media-alternatives.yaml';
        $this->config->generationTarget = GenerationTarget::Server;
        $fixtures = dirname(__DIR__) . '/Fixtures';
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedResponses = true;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->generateToArray = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->generateToArray = true;
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/server-success-media-alternatives.yaml'),
        );
        $this->config->specFile = 'spec.json';
        foreach ([
            ['type' => 'string', 'minLength' => 1],
            ['type' => ['string', 'null']],
            ['type' => 'string', 'pattern' => '^x'],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ] as $schema) {
            $spec['paths']['/commit']['get']['responses']['200']['content']['application/vnd.github.diff']['schema'] = $schema;
            $this->writeSpec($spec);
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/server-success-media-alternatives.yaml'),
        );
        $spec['components']['schemas']['Commit']['type'] = ['object', 'null'];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/server-success-media-alternatives.yaml'),
        );
        $spec['paths']['/commit']['get']['responses']['201'] = $spec['paths']['/commit']['get']['responses']['200'];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/commit']['get']['responses']['201']);
        $spec['paths']['/commit']['head'] = $spec['paths']['/commit']['get'];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/commit']['head']);
        $spec['paths']['/commit']['get']['responses']['200']['content']['text/event-stream'] = ['schema' => ['type' => 'string']];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testInlineJsonUnionAlternativesRemainRestrictedAndClientStreamingIsSupported(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'openai-inline-audio-text-success.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            $this->config->typedResponses = true;
            $diagnostics = $this->service->validate($this->config, $fixtures);
            self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        }
        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/openai-inline-audio-text-success.yaml'),
        );
        $this->config->specFile = 'spec.json';
        $original = $spec;
        $spec['paths']['/transcriptions']['post']['responses']['200']['content']['text/event-stream'] = ['schema' => ['type' => 'string']];
        $this->writeSpec($spec);
        $this->config->httpClient = HttpClientAdapter::Guzzle;
        $this->config->generationTarget = GenerationTarget::Client;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        $this->config->generationTarget = GenerationTarget::Server;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        $messages = implode("\n", array_map('strval', $diagnostics->all()));
        self::assertStringContainsString('text~1event-stream', $messages);
        self::assertStringContainsString('streaming', $messages);
        foreach ([
            ['type' => ['object', 'null']],
            ['minProperties' => 1],
            ['anyOf' => [['type' => 'object']]],
            ['oneOf' => [['type' => 'array']]],
            ['oneOf' => [['$ref' => '#/components/schemas/Text', 'minProperties' => 1]]],
            ['oneOf' => [['$ref' => '#/components/schemas/%54ext']]],
        ] as $changes) {
            $spec = $original;
            $schema = &$spec['paths']['/translations']['post']['responses']['200']['content']['application/json']['schema'];
            $schema = array_replace($schema, $changes);
            unset($schema);
            $this->writeSpec($spec);
            foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
                $this->config->generationTarget = $target;
                $diagnostics = $this->service->validate($this->config, $this->directory);
                self::assertContains(
                    'representation.response',
                    array_column($diagnostics->all(), 'code'),
                    json_encode($changes, JSON_THROW_ON_ERROR) . ' ' . $target->value . ' ' . implode("\n", array_map('strval', $diagnostics->all())),
                );
            }
        }
        $spec = $original;
        $spec['components']['schemas']['Text']['type'] = ['object', 'null'];
        $this->writeSpec($spec);
        foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
            $this->config->generationTarget = $target;
            self::assertContains(
                'representation.response',
                array_column($this->service->validate($this->config, $this->directory)->all(), 'code'),
            );
        }
    }

    public function testJsonUnionCanBeSelectedAlongsidePlainTextSuccess(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $this->config->specFile = 'openai-audio-text-success.yaml';
        $this->config->generationTarget = GenerationTarget::Client;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));

        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->typedResponses = true;
        $diagnostics = $this->service->validate($this->config, $fixtures);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
    }

    public function testMixedErrorRepresentationsAreSupportedForClients(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['responses']['400'] = [
            'description' => 'Error',
            'content' => [
                'application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
                'text/plain' => ['schema' => ['type' => 'string']],
            ],
        ];
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->typedErrorResponses = true;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $spec['paths']['/pets']['get']['responses']['400']['content'] = array_reverse(
            $spec['paths']['/pets']['get']['responses']['400']['content'],
            true,
        );
        $this->writeSpec($spec);
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));

        $this->config->generationTarget = GenerationTarget::Client;
        $spec['paths']['/pets']['get']['responses']['400']['content']['text/plain']['schema']['minLength'] = 1;
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->typedErrorResponses = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        unset($spec['paths']['/pets']['get']['responses']['400']['content']['text/plain']['schema']['minLength']);
        $spec['paths']['/pets']['get']['responses']['400']['content']['text/event-stream'] = ['schema' => ['type' => 'string']];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testRawServerErrorsRequireTypedResponsesAndUnconstrainedExactStatuses(): void
    {
        $spec = $this->spec();
        $raw = ['description' => 'Error', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]];
        $spec['paths']['/pets']['get']['responses']['500'] = $raw;
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        $this->config->typedResponses = true;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        foreach ([
            ['500', ['schema' => ['type' => 'string', 'minLength' => 1]], 'text/plain'],
            ['500', ['schema' => ['type' => 'string', 'enum' => ['failure']]], 'text/plain'],
            ['500', ['schema' => ['type' => ['string', 'null']]], 'text/plain'],
            ['500', ['schema' => ['type' => 'string']], 'text/event-stream'],
            ['500', ['schema' => ['type' => 'string']], 'text/*'],
            ['5XX', ['schema' => ['type' => 'string']], 'text/plain'],
            ['default', ['schema' => ['type' => 'string']], 'text/plain'],
        ] as [$status, $media, $contentType]) {
            $spec['paths']['/pets']['get']['responses'] = [
                '200' => ['description' => 'OK'],
                $status => ['description' => 'Error', 'content' => [$contentType => $media]],
            ];
            $this->writeSpec($spec);
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'), $status . ' ' . $contentType);
        }
        $spec = $this->spec();
        $spec['paths']['/pets']['head'] = ['responses' => ['500' => $raw]];
        $this->writeSpec($spec);
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
    }

    public function testTypedErrorAlternativesDoNotPermitOtherResponseShapes(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->typedErrorResponses = true;
        $json = ['schema' => ['$ref' => '#/components/schemas/Pet']];
        $text = ['schema' => ['type' => 'string']];

        foreach ([
            ['302', ['application/json' => $json, 'text/plain' => $text]],
            ['4XX', ['application/json' => $json, 'text/plain' => $text]],
            ['default', ['application/json' => $json, 'text/plain' => $text]],
            ['400', ['application/json' => $json, 'text/*' => $text]],
            ['400', ['application/json' => $json, 'text/event-stream' => $text]],
            ['400', ['application/json' => $json, 'application/problem+json' => $text]],
            ['400', ['application/json' => $json, 'text/plain' => ['schema' => ['type' => 'string', 'nullable' => true]]]],
        ] as [$status, $content]) {
            $spec = $this->spec();
            $spec['paths']['/pets']['get']['responses'] = [
                $status => ['description' => 'Response', 'content' => $content],
            ];
            $this->writeSpec($spec);
            self::assertContains(
                'representation.response',
                array_column($this->service->validate($this->config, $this->directory)->all(), 'code'),
                'Unsupported response alternatives must not be accepted for status ' . $status,
            );
        }
    }

    public function testHeterogeneousSuccessRepresentationsRequireTypedServerResponses(): void
    {
        $this->config->specFile = 'heterogeneous-array-object-response.yaml';
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->frameworkTarget = FrameworkTarget::Symfony;
        $this->config->generateFromArray = true;
        $this->config->generateToArray = true;
        $this->config->jsonResponseMediaTypes = ['application/vnd.example.object'];

        $fixtures = __DIR__ . '/../Fixtures';
        $this->config->typedResponses = false;
        $untypedDiagnostics = $this->service->validate($this->config, $fixtures);
        $representationErrors = array_values(array_filter(
            $untypedDiagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.response',
        ));
        self::assertCount(1, $representationErrors);
        self::assertStringContainsString('Alternative response representations must declare the same schema.', $representationErrors[0]->message);
        self::assertSame('/paths/~1content/get/responses/200/content/application~1vnd.example.object', $representationErrors[0]->pointer);

        $this->config->typedResponses = true;
        $typedDiagnostics = $this->service->validate($this->config, $fixtures);
        self::assertNotContains('representation.response', array_column($typedDiagnostics->all(), 'code'));
    }

    public function testDistinctJsonErrorAlternativesSupportTypedAndUntypedClientErrors(): void
    {
        $this->config->specFile = 'github-json-error-alternatives.yaml';
        $fixtures = __DIR__ . '/../Fixtures';
        $this->config->generationTarget = GenerationTarget::Client;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedErrorResponses = true;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->generateFromArray = false;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->generateFromArray = true;
        $this->config->typedErrorResponses = false;
        $this->config->generationTarget = GenerationTarget::Server;
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedResponses = true;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
    }

    public function testDistinctJsonAlternativesRejectAmbiguousAndUnsupportedShapes(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $first = ['schema' => ['$ref' => '#/components/schemas/Pet']];
        $second = ['schema' => ['type' => 'string']];
        foreach ([
            ['200', ['application/json' => $first, 'application/problem+json' => $second]],
            ['4XX', ['application/json' => $first, 'application/problem+json' => $second]],
            ['default', ['application/json' => $first, 'application/problem+json' => $second]],
            ['400', ['application/json' => $first, 'application/problem+json' => $second, 'application/scim+json' => $second]],
            ['400', ['application/json' => $first, 'APPLICATION/JSON' => $second]],
            ['400', ['application/json' => $first, 'application/*+json' => $second]],
        ] as [$status, $content]) {
            $spec = $this->spec();
            $spec['paths']['/pets']['get']['responses'] = [
                $status => ['description' => 'Response', 'content' => $content],
            ];
            $this->writeSpec($spec);
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
    }

    public function testTypedDistinctJsonAlternativesRejectNonObjectModels(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->typedErrorResponses = true;
        foreach ([
            ['type' => 'string'],
            ['$ref' => '#/components/schemas/State'],
            ['type' => 'object', 'properties' => ['detail' => ['type' => 'string']]],
        ] as $second) {
            $spec = $this->spec();
            $spec['components']['schemas']['State'] = ['type' => 'string', 'enum' => ['bad']];
            $spec['paths']['/pets']['get']['responses']['400'] = [
                'description' => 'Error',
                'content' => [
                    'application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
                    'application/problem+json' => ['schema' => $second],
                ],
            ];
            $this->writeSpec($spec);
            self::assertContains('representation.response', array_column($this->service->validate($this->config, $this->directory)->all(), 'code'));
        }
    }

    public function testRequiredPropertyUnionUsesValidatedWrapperAcrossConfigurations(): void
    {
        $this->config->specFile = 'required-property-union.yaml';
        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $fixtures = __DIR__ . '/../Fixtures';
        self::assertNotContains('feature.composition-branch', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        self::assertNotContains('feature.composition-branch', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->validationStrategy = ValidationStrategy::None;
        self::assertNotContains('feature.composition-branch', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
    }

    public function testRawResponseWithDeclaredHeadersRequiresTypedResponses(): void
    {
        $this->config->generationTarget = GenerationTarget::Server;
        $spec = $this->spec();
        $spec['paths']['/raw']['get']['responses']['201'] = [
            'description' => 'Created',
            'headers' => ['Location' => ['schema' => ['type' => 'string']]],
            'content' => ['application/sdp' => ['schema' => ['type' => 'string']]],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains('representation.response', array_column($diagnostics->all(), 'code'));
        $this->config->typedResponses = true;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains('representation.response', array_column($diagnostics->all(), 'code'));
    }

    public function testSymfonyAutomaticallyEnablesMultipartAndStreamingCompatibility(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        self::assertFalse($this->config->autoEnableSymfonyCompatibility);
        self::assertFalse($this->config->allowNullableObjectIntersection);
        $this->config->autoEnableSymfonyCompatibility = true;
        $this->config->strictSpecValidation = true;
        $spec = $this->spec();
        $spec['components']['schemas']['Upload'] = [
            'type' => 'object',
            'properties' => [
                'file' => ['type' => 'string', 'format' => 'binary'],
                'label' => ['type' => ['string', 'null']],
            ],
            'required' => ['file'],
        ];
        $spec['paths']['/upload']['post'] = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'multipart/form-data' => ['schema' => ['$ref' => '#/components/schemas/Upload']],
                ],
            ],
            'responses' => [
                '200' => [
                    'description' => 'JSON or event stream',
                    'content' => [
                        'application/json' => ['schema' => ['type' => 'object']],
                        'text/event-stream' => ['schema' => ['type' => 'string']],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        self::assertTrue($this->config->typedResponses);
        self::assertSame(PropertyPresenceMode::Sentinel, $this->config->propertyPresenceMode);
        self::assertSame(ValidationStrategy::NativeMethod, $this->config->validationStrategy);
        self::assertTrue($this->config->assumeJsonMultipartNullableScalars);
        self::assertTrue($this->config->symfonyRawMultipart);
        self::assertSame([], $diagnostics->all());
    }

    public function testClientCompatibilityIsOptInForEveryAdapterAndDoesNotAffectServers(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        foreach (HttpClientAdapter::cases() as $adapter) {
            $config = new GeneratorConfig();
            $config->specFile = 'multipart-assumed-json-enum.yaml';
            $config->generationTarget = GenerationTarget::Client;
            $config->httpClient = $adapter;
            self::assertFalse($config->autoEnableClientCompatibility);
            self::assertTrue($this->service->validate($config, $fixtures)->hasErrors());

            if ($adapter !== HttpClientAdapter::SymfonyHttpClient) {
                $config->autoEnableSymfonyCompatibility = true;
                self::assertTrue($this->service->validate($config, $fixtures)->hasErrors());
                self::assertFalse($config->assumeJsonMultipartNullableScalars);
                $config->autoEnableSymfonyCompatibility = false;
            }
            $config->autoEnableClientCompatibility = true;
            $diagnostics = $this->service->validate($config, $fixtures);
            self::assertSame([], $diagnostics->all(), $adapter->value);
            self::assertSame(PropertyPresenceMode::Sentinel, $config->propertyPresenceMode);
            self::assertSame(ValidationStrategy::NativeMethod, $config->validationStrategy);
            self::assertTrue($config->assumeJsonMultipartNullableScalars);
            self::assertTrue($config->validateClientRequest);
            self::assertTrue($config->validateClientResponse);

            $responseConfig = new GeneratorConfig();
            $responseConfig->specFile = 'custom-json-media-alternatives.yaml';
            $responseConfig->generationTarget = GenerationTarget::Client;
            $responseConfig->httpClient = $adapter;
            $responseConfig->autoEnableClientCompatibility = true;
            $diagnostics = $this->service->validate($responseConfig, $fixtures);
            self::assertSame([], $diagnostics->all(), $adapter->value);
            self::assertTrue($responseConfig->typedResponses);
            self::assertContains('application/vnd.example.object', $responseConfig->jsonResponseMediaTypes);
        }

        $server = new GeneratorConfig();
        $server->specFile = 'custom-json-media-alternatives.yaml';
        $server->generationTarget = GenerationTarget::Server;
        $server->frameworkTarget = FrameworkTarget::Symfony;
        $server->strictSpecValidation = true;
        $withoutOptIn = $this->service->validate($server, $fixtures);
        $server->autoEnableClientCompatibility = true;
        $withOptIn = $this->service->validate($server, $fixtures);
        self::assertEquals($withoutOptIn->all(), $withOptIn->all());
        self::assertFalse($server->typedResponses);
        self::assertSame([], $server->jsonResponseMediaTypes);
    }

    public function testServerCompatibilityIsOptInForEveryAdapterAndDoesNotAffectClients(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        foreach ([FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15] as $framework) {
            $config = new GeneratorConfig();
            $config->specFile = 'multipart-assumed-json-enum.yaml';
            $config->generationTarget = GenerationTarget::Server;
            $config->frameworkTarget = $framework;
            $config->strictSpecValidation = true;
            self::assertFalse($config->autoEnableServerCompatibility);
            self::assertTrue($this->service->validate($config, $fixtures)->hasErrors());
            if ($framework !== FrameworkTarget::Symfony) {
                $config->autoEnableSymfonyCompatibility = true;
                self::assertTrue($this->service->validate($config, $fixtures)->hasErrors());
                self::assertFalse($config->assumeJsonMultipartNullableScalars);
                $config->autoEnableSymfonyCompatibility = false;
            }
            $config->autoEnableServerCompatibility = true;
            $diagnostics = $this->service->validate($config, $fixtures);
            self::assertSame([], $diagnostics->all(), $framework->value);
            self::assertSame(PropertyPresenceMode::Sentinel, $config->propertyPresenceMode);
            self::assertSame(ValidationStrategy::NativeMethod, $config->validationStrategy);
            self::assertTrue($config->assumeJsonMultipartNullableScalars);
            self::assertTrue($config->validateServerRequest);
            self::assertTrue($config->validateServerResponse);
            self::assertSame($framework !== FrameworkTarget::Psr15, $config->symfonyRawMultipart);

            $responseConfig = new GeneratorConfig();
            $responseConfig->specFile = 'custom-json-media-alternatives.yaml';
            $responseConfig->generationTarget = GenerationTarget::Server;
            $responseConfig->frameworkTarget = $framework;
            $responseConfig->autoEnableServerCompatibility = true;
            $diagnostics = $this->service->validate($responseConfig, $fixtures);
            self::assertSame([], $diagnostics->all(), $framework->value);
            self::assertTrue($responseConfig->typedResponses);
            self::assertContains('application/vnd.example.object', $responseConfig->jsonResponseMediaTypes);
        }

        $client = new GeneratorConfig();
        $client->specFile = 'multipart-assumed-json-enum.yaml';
        $client->generationTarget = GenerationTarget::Client;
        $withoutOptIn = $this->service->validate($client, $fixtures);
        $client->autoEnableServerCompatibility = true;
        $withOptIn = $this->service->validate($client, $fixtures);
        self::assertEquals($withoutOptIn->all(), $withOptIn->all());
        self::assertFalse($client->assumeJsonMultipartNullableScalars);
        self::assertFalse($client->typedResponses);

        $contracts = new GeneratorConfig();
        $contracts->specFile = 'multipart-assumed-json-enum.yaml';
        $contracts->generationTarget = GenerationTarget::Server;
        $contracts->frameworkTarget = FrameworkTarget::None;
        $contracts->autoEnableServerCompatibility = true;
        $this->service->validate($contracts, $fixtures);
        self::assertFalse($contracts->assumeJsonMultipartNullableScalars);
        self::assertSame(ValidationStrategy::None, $contracts->validationStrategy);
    }

    public function testWildcardBinaryServerResponsesRequireTypedResponsesAndUnconstrainedSchema(): void
    {
        $this->config->generationTarget = GenerationTarget::Server;
        $this->config->specFile = 'wildcard-binary-response.yaml';
        $fixtures = dirname(__DIR__) . '/Fixtures';
        self::assertContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));
        $this->config->typedResponses = true;
        self::assertNotContains('representation.response', array_column($this->service->validate($this->config, $fixtures)->all(), 'code'));

        $spec = (new \MaxBeckers\YamlParser\YamlParser())->parsePlainArray(
            (string) file_get_contents($fixtures . '/wildcard-binary-response.yaml'),
        );
        $this->config->specFile = 'spec.json';
        foreach ([
            ['type' => 'string'],
            ['type' => 'string', 'format' => 'binary', 'minLength' => 1],
            ['type' => 'string', 'format' => 'binary', 'pattern' => '^x'],
            ['type' => ['string', 'null'], 'format' => 'binary'],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ] as $schema) {
            $spec['paths']['/file']['get']['responses']['200']['content']['*/*']['schema'] = $schema;
            $this->writeSpec($spec);
            $pointers = array_column(array_filter(
                $this->service->validate($this->config, $this->directory)->all(),
                static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.response',
            ), 'pointer');
            self::assertContains('/paths/~1file/get/responses/200/content/*~1*', $pointers);
        }
    }

    public function testRawResponseSelectionRejectsUnrepresentableCases(): void
    {
        $this->config->generationTarget = GenerationTarget::Server;
        $spec = $this->spec();
        $spec['paths']['/wildcard']['get']['responses']['200'] = [
            'description' => 'Wildcard',
            'content' => ['*/*' => ['schema' => ['type' => 'string']]],
        ];
        $spec['paths']['/constrained']['get']['responses']['200'] = [
            'description' => 'Constrained text',
            'content' => ['text/plain' => ['schema' => ['type' => 'string', 'minLength' => 1]]],
        ];
        $spec['paths']['/variants']['get']['responses'] = [
            '200' => ['description' => 'Text', 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]],
            '201' => ['description' => 'JSON', 'content' => ['application/json' => ['schema' => ['type' => 'string']]]],
        ];
        $spec['paths']['/head']['head']['responses']['200'] = [
            'description' => 'HEAD response',
            'content' => ['text/plain' => ['schema' => ['type' => 'string']]],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        $pointers = array_column(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.response',
        ), 'pointer');
        self::assertContains('/paths/~1wildcard/get/responses/200/content/*~1*', $pointers);
        self::assertContains('/paths/~1constrained/get/responses/200/content/text~1plain', $pointers);
        self::assertContains('/paths/~1variants/get/responses/200/content/text~1plain', $pointers);
        self::assertContains('/paths/~1head/head/responses/200/content/text~1plain', $pointers);
    }

    public function testGenerationDoesNotChangeExistingFilesOnInvalidInput(): void
    {
        $this->writeSpec($this->spec());
        $this->service->generate($this->config, $this->directory);
        $model = $this->directory . DIRECTORY_SEPARATOR . 'output' . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Pet.php';
        $before = file_get_contents($model);
        $spec = $this->spec();
        $spec['components']['schemas']['Pet']['properties'] = 'bad';
        $this->writeSpec($spec);

        try {
            $this->service->generate($this->config, $this->directory);
            self::fail('Invalid input must fail.');
        } catch (ValidationException $exception) {
            self::assertTrue($exception->diagnostics->hasErrors());
            self::assertSame($before, file_get_contents($model));
        }
    }

    public function testNumericPropertyNamesProduceDiagnosticsInsteadOfTypeErrors(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Pet']['properties'] = [
            '123' => ['type' => 'object', 'enum' => [false]],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('/components/schemas/Pet/properties/123/enum/0', array_column($diagnostics->all(), 'pointer'));
        self::assertContains('representation.enum', array_column($diagnostics->all(), 'code'));
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
    }

    public function testReferenceAnnotationsReachGeneratedPropertyDocumentation(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Child'] = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $spec['components']['schemas']['Pet']['properties']['child'] = [
            '$ref' => '#/components/schemas/Child',
            'description' => 'Forward to **/payments**.',
            'readOnly' => true,
        ];
        $this->writeSpec($spec);
        $this->config->strictSpecValidation = true;

        $diagnostics = $this->service->generate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        $model = file_get_contents($this->directory . '/output/Model/Pet.php');
        self::assertStringContainsString('Forward to ** /payments**.', $model);
        self::assertStringContainsString('?Child $child', $model);
    }

    public function testConflictingReferenceSiblingTypesAreRejectedAsUnsatisfiable(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['ShortName'] = ['type' => 'string', 'maxLength' => 3];
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            '$ref' => '#/components/schemas/ShortName',
            'type' => 'integer',
            'maxLength' => 9,
        ];
        $this->writeSpec($spec);
        $this->config->strictSpecValidation = false;

        try {
            $this->service->generate($this->config, $this->directory);
            self::fail('Conflicting constraint intersections must not be silently ignored.');
        } catch (ValidationException $exception) {
            self::assertTrue($exception->diagnostics->hasErrors());
            self::assertContains('schema.intersection-unsatisfiable', array_column($exception->diagnostics->all(), 'code'));
            self::assertNotContains('reference.invalid', array_column($exception->diagnostics->all(), 'code'));
            self::assertContains('/components/schemas/Pet/properties/name/maxLength', array_column($exception->diagnostics->all(), 'pointer'));
            self::assertContains('/components/schemas/Pet/properties/name/type', array_column($exception->diagnostics->all(), 'pointer'));
            self::assertDirectoryDoesNotExist($this->directory . '/output');
        }
    }

    public function testMalformedSchemaReferenceSiblingsAreValidated(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Pet']['properties']['child'] = [
            '$ref' => '#/components/schemas/Pet',
            'description' => [],
            'properties' => 'invalid',
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('/components/schemas/Pet/properties/child/description', array_column($diagnostics->all(), 'pointer'));
        self::assertContains('/components/schemas/Pet/properties/child/properties', array_column($diagnostics->all(), 'pointer'));
    }

    public function testExternalUnionBranchStructureIsValidatedBeforeSimplification(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Pet']['properties']['name'] = ['$ref' => './model.json'];
        file_put_contents($this->directory . '/model.json', json_encode([
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'string', 'enum' => ['model'], 'description' => []],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertContains('structure.type', array_column($diagnostics->all(), 'code'));
        self::assertContains('/anyOf/1/description', array_column($diagnostics->all(), 'pointer'));
    }

    public function testInlineUnionStructureAndNonEquivalentBranchesRemainVisible(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'string', 'enum' => ['model'], 'readOnly' => 'invalid'],
            ],
        ];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains('/components/schemas/Pet/properties/name/anyOf/1/readOnly', array_column($diagnostics->all(), 'pointer'));

        $spec['components']['schemas']['Pet']['properties']['name']['anyOf'][1] = ['type' => 'string', 'enum' => ['model'], 'pattern' => '^model$'];
        $this->writeSpec($spec);
        $loader = new OpenApiLoader();
        $loaded = $loader->loadFile($this->directory . '/spec.json');
        self::assertCount(2, $loaded->components->schemas['Pet']->properties['name']->anyOf);
    }

    public function testExternalReferenceScalarIntersectionsAreSupported(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            '$ref' => './name.json',
            'maxLength' => 9,
        ];
        file_put_contents($this->directory . '/name.json', '{"type":"string","maxLength":3}');
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
        self::assertNotContains('reference.invalid', array_column($diagnostics->all(), 'code'));
    }

    public function testReusableParameterScalarReferenceSiblingsAreSupported(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Name'] = ['type' => 'string', 'minLength' => 3];
        $spec['components']['parameters']['Name'] = [
            'name' => 'name',
            'in' => 'query',
            'schema' => ['$ref' => '#/components/schemas/Name', 'minLength' => 1],
        ];
        $spec['paths']['/pets']['get']['parameters'] = [['$ref' => '#/components/parameters/Name']];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.ref-sibling', array_column($diagnostics->all(), 'code'));
    }

    public function testIntegerMultipleOfIntersectionsAreCombined(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Count'] = ['type' => 'integer', 'multipleOf' => 6];
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            '$ref' => '#/components/schemas/Count',
            'multipleOf' => 8,
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.ref-sibling', array_column($diagnostics->all(), 'code'));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['Count']['multipleOf'] = 0.5;
        $spec['components']['schemas']['Pet']['properties']['name']['multipleOf'] = 0.2;
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('feature.ref-sibling', array_column($diagnostics->all(), 'code'));
    }

    public function testObjectAndNullOnlyIntersectionIsReportedAsUnsatisfiable(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['SimpleUser'] = [
            'type' => 'object',
            'properties' => ['login' => ['type' => 'string']],
        ];
        $spec['components']['schemas']['Pet']['properties']['archived_by'] = [
            'type' => ['null'],
            'allOf' => [['$ref' => '#/components/schemas/SimpleUser']],
        ];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        $matching = array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->pointer === '/components/schemas/Pet/properties/archived_by',
        ));
        self::assertContains('schema.intersection-unsatisfiable', array_column($matching, 'code'));
        self::assertNotContains('feature.intersection', array_column($matching, 'code'));

        $this->config->allowNullableObjectIntersection = true;
        $diagnostics = $this->service->validate($this->config, $this->directory);
        $matching = array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->pointer === '/components/schemas/Pet/properties/archived_by',
        ));
        self::assertNotContains('schema.intersection-unsatisfiable', array_column($matching, 'code'));
        self::assertSame([], $matching);

        $spec['components']['schemas']['Pet']['properties']['archived_by']['not'] = ['type' => 'null'];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
        unset($spec['components']['schemas']['Pet']['properties']['archived_by']['not']);
        $this->config->allowNullableObjectIntersection = false;
        $spec['components']['schemas']['Pet']['properties']['archived_by']['type'] = ['object', 'null'];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testIntersectionTypeContradictionsAccountForNumericSubtypesAndNullable30(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Numeric'] = [
            'allOf' => [['type' => 'number'], ['type' => 'integer']],
        ];
        $spec['components']['schemas']['NullableObject'] = [
            'allOf' => [['type' => 'object', 'nullable' => true], ['type' => 'string', 'nullable' => true]],
        ];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testNullableIntegerAndNumberIntersectionRemainsSatisfiable(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['NullableNumeric'] = [
            'allOf' => [
                ['type' => ['integer', 'null'], 'enum' => [1]],
                ['type' => ['number', 'null'], 'enum' => [1]],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertNotContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testNullOnlyScalarIntersectionIsSatisfiable(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['NullOnly'] = [
            'allOf' => [
                ['type' => ['string', 'null']],
                ['type' => 'null'],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertNotContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testNullableObjectIntersectionIsSupported(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Card'] = [
            'type' => 'object',
            'properties' => [
                'creator' => [
                    'allOf' => [
                        [
                            'type' => ['object', 'null'],
                            'properties' => ['login' => ['type' => 'string']],
                            'required' => ['login'],
                        ],
                        [
                            'type' => ['object', 'null'],
                            'properties' => ['id' => ['type' => 'integer']],
                            'required' => ['id'],
                        ],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));
    }

    public function testNullableNumericIntersectionDoesNotAllowNullWhenOnlyOneBranchIsNullable(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['NullableNumeric'] = [
            'allOf' => [
                ['type' => ['integer', 'null'], 'enum' => [null]],
                ['type' => 'number', 'enum' => [null]],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testUnsatisfiableEnumAndStringBoundsAreRejected(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['BaseName'] = [
            'type' => 'string',
            'minLength' => 4,
            'enum' => ['alpha'],
        ];
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            '$ref' => '#/components/schemas/BaseName',
            'maxLength' => 2,
            'enum' => ['beta'],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
        self::assertContains('/components/schemas/Pet/properties/name', array_column($diagnostics->all(), 'pointer'));
    }

    public function testEnumValuesConflictingWithTheirTypeOrBoundsAreRejected(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['TooShort'] = [
            'type' => 'string',
            'minLength' => 5,
            'enum' => ['abc'],
        ];
        $spec['components']['schemas']['Pet']['properties']['name'] = [
            '$ref' => '#/components/schemas/TooShort',
            'maxLength' => 10,
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['TooShort'] = ['type' => 'string', 'enum' => [3]];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testArrayConstraintIntersectionsAreSupportedAndImpossibleBoundsAreRejected(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['ArrayBase'] = [
            'type' => 'array',
            'minItems' => 1,
            'items' => ['type' => 'string', 'minLength' => 2],
        ];
        $spec['components']['schemas']['ArrayConstrained'] = [
            'allOf' => [
                ['$ref' => '#/components/schemas/ArrayBase'],
                ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string', 'maxLength' => 8]],
            ],
        ];
        $spec['components']['schemas']['ObjectArrayBase'] = [
            'type' => 'array',
            'items' => ['type' => 'object', 'properties' => ['first' => ['type' => 'string']]],
        ];
        $spec['components']['schemas']['ObjectArrayConstrained'] = [
            'allOf' => [
                ['$ref' => '#/components/schemas/ObjectArrayBase'],
                ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['second' => ['type' => 'string']]]],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['ArrayConstrained']['allOf'][1]['maxItems'] = 0;
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testNestedObjectPropertyIntersectionsAreSupportedWhenTheirFieldsAreSupported(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['NestedChild'] = [
            'type' => 'object',
            'properties' => ['first' => ['type' => 'string', 'minLength' => 2]],
        ];
        $spec['components']['schemas']['NestedConstrained'] = [
            'type' => 'object',
            'properties' => [
                'child' => [
                    'allOf' => [
                        ['$ref' => '#/components/schemas/NestedChild'],
                        ['type' => 'object', 'properties' => ['second' => ['type' => 'string']]],
                    ],
                ],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['NestedConstrained']['properties']['child']['allOf'][1]['properties']['first'] = [
            'type' => 'string',
            'maxLength' => 1,
        ];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testOneOfAndAnyOfReferenceSiblingsRemainBlockingIntersections(): void
    {
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $spec = $this->spec();
            $spec['openapi'] = '3.1.0';
            $spec['components']['schemas']['BaseName'] = ['type' => 'string'];
            $spec['components']['schemas']['Pet']['properties']['name'] = [
                '$ref' => '#/components/schemas/BaseName',
                $keyword => [['type' => 'string']],
            ];
            $this->writeSpec($spec);

            $diagnostics = $this->service->validate($this->config, $this->directory);

            self::assertTrue($diagnostics->hasErrors(), $keyword . ' reference siblings must not be silently discarded.');
            self::assertContains('feature.ref-sibling', array_column($diagnostics->all(), 'code'));
        }
    }

    public function testRecursiveScalarIntersectionsRemainBlockingInsteadOfRecursing(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Recursive'] = [
            'allOf' => [
                ['$ref' => '#/components/schemas/Recursive'],
                ['type' => 'string', 'maxLength' => 3],
            ],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('feature.ref-sibling', array_column($diagnostics->all(), 'code'));
        self::assertNotContains('reference.invalid', array_column($diagnostics->all(), 'code'));
    }

    public function testMissingReferencesAreAggregated(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['MissingLocal'] = ['$ref' => '#/components/schemas/Missing'];
        $spec['components']['schemas']['MissingFile'] = ['$ref' => 'missing.json#/components/schemas/Missing'];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertCount(2, $diagnostics->all());
        self::assertSame(['reference.invalid', 'reference.invalid'], array_column($diagnostics->all(), 'code'));
        self::assertStringContainsString('was not found', (string) $diagnostics->all()[1]);
        self::assertStringContainsString('Referenced OpenAPI file not found', (string) $diagnostics->all()[0]);
    }

    public function testExternalFieldDiagnosticsPointToTheOriginalDocumentAndFragment(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'models.json', json_encode([
            'definitions' => ['Pet' => ['type' => 'object', 'properties' => ['id' => ['minimum' => []]]]],
        ], JSON_THROW_ON_ERROR));
        $spec = $this->spec();
        $spec['components']['schemas']['Pet'] = ['$ref' => 'models.json#/definitions/Pet'];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertCount(1, $diagnostics->all());
        $diagnostic = $diagnostics->all()[0];
        self::assertSame(realpath($this->directory . DIRECTORY_SEPARATOR . 'models.json'), $diagnostic->document);
        self::assertSame('/definitions/Pet/properties/id/minimum', $diagnostic->pointer);
    }

    public function testNestedExternalReferenceFailureUsesItsOriginalPointer(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'models.json', json_encode([
            'definitions' => ['Pet' => ['type' => 'object', 'properties' => ['id' => ['$ref' => '#/missing']]]],
        ], JSON_THROW_ON_ERROR));
        $spec = $this->spec();
        $spec['components']['schemas']['Pet'] = ['$ref' => 'models.json#/definitions/Pet'];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertCount(1, $diagnostics->all());
        self::assertSame(realpath($this->directory . DIRECTORY_SEPARATOR . 'models.json'), $diagnostics->all()[0]->document);
        self::assertSame('/definitions/Pet/properties/id/$ref', $diagnostics->all()[0]->pointer);
    }

    public function testCompatibilityChecksWarnByDefaultAndBlockWhenStrict(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '2.0';
        $spec['components']['schemas']['Pet']['not'] = ['type' => 'string'];
        $this->writeSpec($spec);
        $this->config->phpVersion = '8.1';

        $diagnostics = $this->service->generate($this->config, $this->directory);
        self::assertFalse($diagnostics->hasErrors());
        self::assertSame(['warning'], array_values(array_unique(array_column($diagnostics->all(), 'severity'))));
        self::assertContains('openapi.version', array_column($diagnostics->all(), 'code'));
        self::assertContains('feature.unsupported', array_column($diagnostics->all(), 'code'));

        $this->config->setStrictSpecValidation(true);
        self::assertTrue($this->service->validate($this->config, $this->directory)->hasErrors());
    }

    public function testOpenApi32UnsupportedFeaturesBlockEvenWithoutStrictMode(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.2.0';
        $spec['$self'] = 'https://example.test/api';
        $spec['components']['schemas']['Pet']['discriminator'] = ['propertyName' => 'kind', 'defaultMapping' => 'Pet'];
        $spec['paths']['/pets']['additionalOperations'] = ['CUSTOM' => ['responses' => ['204' => ['description' => 'OK']]]];
        $spec['paths']['/pets']['get']['parameters'] = [['name' => 'query', 'in' => 'querystring', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]];
        $media = &$spec['paths']['/pets']['get']['responses']['200']['content']['application/json'];
        $media['itemSchema'] = ['type' => 'string'];
        $media['itemEncoding'] = [];
        $media['prefixEncoding'] = [];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertTrue($diagnostics->hasErrors());
        self::assertSame([
            '/$self',
            '/components/schemas/Pet/discriminator/defaultMapping',
            '/paths/~1pets/additionalOperations',
            '/paths/~1pets/get/parameters/0/in',
            '/paths/~1pets/get/responses/200/content/application~1json/itemEncoding',
            '/paths/~1pets/get/responses/200/content/application~1json/itemSchema',
            '/paths/~1pets/get/responses/200/content/application~1json/prefixEncoding',
        ], array_column($diagnostics->all(), 'pointer'));
        self::assertSame(['feature.openapi32'], array_values(array_unique(array_column($diagnostics->all(), 'code'))));
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
    }

    public function testOpenApi32ReferenceSiblingAnnotationsAndExampleDataRemainSupported(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.2.0';
        $spec['components']['schemas']['Alias'] = [
            '$ref' => '#/components/schemas/Pet',
            'description' => 'Alias',
            'example' => ['defaultMapping' => 'data', 'itemSchema' => ['in' => 'querystring']],
        ];
        $this->writeSpec($spec);
        $this->config->strictSpecValidation = true;

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
    }

    public function testOpenApi32RejectsSelfInExternalDocuments(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'models.json', json_encode([
            '$self' => 'https://example.test/models',
            'schemas' => ['Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
        ], JSON_THROW_ON_ERROR));
        $spec = $this->spec();
        $spec['openapi'] = '3.2.0';
        $spec['components']['schemas']['Pet'] = ['$ref' => 'models.json#/schemas/Pet'];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertTrue($diagnostics->hasErrors());
        self::assertStringContainsString('OpenAPI 3.2 $self is not supported', implode("\n", array_map('strval', $diagnostics->all())));
    }

    public function testOpenApi32SequentialMediaAreNotMisinterpretedAsBufferedStrings(): void
    {
        foreach (['application/jsonl', 'application/x-ndjson', 'application/json-seq', 'application/geo+json-seq', 'text/event-stream', 'multipart/mixed'] as $type) {
            $spec = $this->spec();
            $spec['openapi'] = '3.2.0';
            $spec['paths']['/pets']['get']['responses']['200']['content'] = [$type => ['schema' => ['type' => 'string']]];
            $this->writeSpec($spec);
            $diagnostics = $this->service->validate($this->config, $this->directory);
            self::assertTrue($diagnostics->hasErrors(), $type);
            self::assertContains('feature.openapi32', array_column($diagnostics->all(), 'code'), $type);
        }
    }

    public function testOpenApi32TagMetadataTypesAreValidated(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.2.0';
        $spec['tags'] = [['name' => 'Pets', 'parent' => [], 'kind' => true]];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertTrue($diagnostics->hasErrors());
        self::assertSame(['/tags/0/kind', '/tags/0/parent'], array_column($diagnostics->all(), 'pointer'));
    }

    public function testAdvancedSchemaDiagnosticsDependOnRuntimeValidationStrategy(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Pet']['not'] = ['type' => 'string'];
        $spec['components']['schemas']['Pet']['if'] = ['properties' => ['kind' => ['const' => 'strict']]];
        $spec['components']['schemas']['Pet']['then'] = ['required' => ['kind']];
        $spec['components']['schemas']['Pet']['else'] = ['required' => ['kind']];
        $spec['components']['schemas']['Pet']['oneOf'] = [
            ['$ref' => '#/components/schemas/AdvancedBranchA'],
            ['$ref' => '#/components/schemas/AdvancedBranchB'],
        ];
        $spec['components']['schemas']['Pet']['anyOf'] = [
            ['$ref' => '#/components/schemas/AdvancedBranchA'],
            ['$ref' => '#/components/schemas/AdvancedBranchB'],
        ];
        $spec['components']['schemas']['AdvancedBranchA'] = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];
        $spec['components']['schemas']['AdvancedBranchB'] = ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]];
        $this->writeSpec($spec);

        $this->config->validationStrategy = ValidationStrategy::NativeMethod;
        $nativeDiagnostics = $this->service->validate($this->config, $this->directory);
        $advancedDiagnostics = array_filter(
            $nativeDiagnostics->all(),
            static fn ($diagnostic): bool => str_contains($diagnostic->pointer, '/not')
                || str_contains($diagnostic->pointer, '/if')
                || str_contains($diagnostic->pointer, '/then')
                || str_contains($diagnostic->pointer, '/else')
                || str_contains($diagnostic->pointer, '/oneOf')
                || str_contains($diagnostic->pointer, '/anyOf'),
        );
        self::assertSame([], array_values($advancedDiagnostics));

        $this->config->validationStrategy = ValidationStrategy::SymfonyConstraints;
        $otherStrategyDiagnostics = $this->service->validate($this->config, $this->directory);
        self::assertContains('feature.unsupported', array_column($otherStrategyDiagnostics->all(), 'code'));
    }

    public function testCapabilityChecksRespectFiltersButStructureChecksDoNot(): void
    {
        $spec = $this->spec();
        $spec['paths']['/bad'] = ['post' => [
            'operationId' => 'bad',
            'requestBody' => ['content' => ['application/x-www-form-urlencoded' => ['schema' => ['type' => 'string']]]],
            'responses' => ['204' => ['description' => 'Done']],
        ]];
        $this->writeSpec($spec);
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->strictSpecValidation = true;
        self::assertTrue($this->service->validate($this->config, $this->directory)->hasErrors());

        $this->config->excludePaths = ['/bad'];
        self::assertFalse($this->service->validate($this->config, $this->directory)->hasErrors());

        $spec['paths']['/bad']['post']['parameters'] = false;
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertTrue($diagnostics->hasErrors());
        self::assertSame('/paths/~1bad/post/parameters', $diagnostics->all()[0]->pointer);
    }

    public function testSchemaAndPropertyNameCollisionsAreResolvedWhileOperationCollisionsRemainErrors(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['pet'] = ['type' => 'object'];
        $spec['components']['schemas']['Pet']['properties'] = ['a-b' => ['type' => 'string'], 'a_b' => ['type' => 'string']];
        $spec['paths']['/also-pets'] = ['get' => ['operationId' => 'listPets', 'responses' => ['204' => ['description' => 'Done']]]];
        $this->writeSpec($spec);

        $codes = array_column($this->service->validate($this->config, $this->directory)->all(), 'code');
        self::assertNotContains('name.schema-collision', $codes);
        self::assertNotContains('name.property-collision', $codes);
        self::assertContains('name.operation-collision', $codes);
    }

    public function testApiTagNameCollisionsAreResolvedBeforeGeneration(): void
    {
        $spec = $this->spec();
        $spec['paths']['/also-pets']['get']['tags'] = ['Segmenting Contacts'];
        $spec['paths']['/also-pets']['get']['operationId'] = 'listOtherPets';
        $spec['paths']['/pets']['get']['tags'] = ['segmenting contacts'];
        $this->writeSpec($spec);

        $codes = array_column($this->service->validate($this->config, $this->directory)->all(), 'code');
        self::assertNotContains('name.api-collision', $codes);
    }

    public function testInlineNameCollisionIsResolvedBeforeGeneration(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Pet']['properties']['address'] = ['type' => 'object'];
        $spec['components']['schemas']['PetAddress'] = ['type' => 'object'];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertNotContains('name.schema-collision', array_column($diagnostics->all(), 'code'));
        self::assertFalse($diagnostics->hasErrors());
    }

    public function testModelOnlyGenerationDoesNotCheckApiRepresentations(): void
    {
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['requestBody'] = ['content' => ['text/plain' => ['schema' => ['type' => 'string']]]];
        $this->writeSpec($spec);
        $this->config->apiNamespace = '';
        $this->config->strictSpecValidation = true;

        self::assertFalse($this->service->validate($this->config, $this->directory)->hasErrors());
    }

    public function testMalformedFilterEntriesFailBeforeFiltering(): void
    {
        $this->writeSpec($this->spec());
        // @phpstan-ignore-next-line Deliberately violate the PHPDoc shape to test runtime configuration diagnostics.
        $this->config->includePaths = [42];

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertSame('config.type', $diagnostics->all()[0]->code);
        self::assertSame('/includePaths/0', $diagnostics->all()[0]->pointer);
    }

    public function testUnknownDynamicConfigOptionsAreDiagnosed(): void
    {
        $config = new #[AllowDynamicProperties] class () extends GeneratorConfig {
        };
        // @phpstan-ignore-next-line Deliberately misspell an option to exercise typo diagnostics.
        $config->generteFromArray = false;
        $diagnostics = new DiagnosticBag();
        (new PreflightValidator())->validateConfig($config, $diagnostics);

        self::assertSame('config.unknown-option', $diagnostics->all()[0]->code);
        self::assertSame('warning', $diagnostics->all()[0]->severity);

        $config->strictSpecValidation = true;
        $diagnostics = new DiagnosticBag();
        (new PreflightValidator())->validateConfig($config, $diagnostics);
        self::assertTrue($diagnostics->hasErrors());
    }

    public function testSentinelPresenceRequiresHydrationAndSerialization(): void
    {
        $config = new GeneratorConfig();
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $config->generateToArray = false;
        $diagnostics = new DiagnosticBag();

        (new PreflightValidator())->validateConfig($config, $diagnostics);

        self::assertTrue($diagnostics->hasErrors());
        self::assertSame('config.property-presence-mapping', $diagnostics->all()[0]->code);
    }

    public function testSentinelPresenceRejectsSymfonyPropertyConstraints(): void
    {
        $config = new GeneratorConfig();
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $config->validationStrategy = ValidationStrategy::SymfonyConstraints;
        $diagnostics = new DiagnosticBag();

        (new PreflightValidator())->validateConfig($config, $diagnostics);

        self::assertSame('config.property-presence-validation', $diagnostics->all()[0]->code);
    }

    public function testBooleanSchemasAreReportedAsUnsupportedNotMalformed(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Anything'] = true;
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertSame('feature.boolean-schema', $diagnostics->all()[0]->code);
        self::assertTrue($diagnostics->hasErrors());
    }

    public function testScalarAndContainerTypeUnionsAreAcceptedButAmbiguousContainersAreBlocked(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '3.1.0';
        $spec['components']['schemas']['Pet']['properties'] = [
            'scalar' => ['type' => ['string', 'integer', 'number', 'boolean', 'null']],
            'listOrString' => ['type' => ['array', 'string'], 'items' => ['type' => 'integer']],
            'objectOrString' => ['type' => ['object', 'string']],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertFalse($diagnostics->hasErrors());
        self::assertNotContains('feature.type-union', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['Pet']['properties']['ambiguous'] = ['type' => ['array', 'object']];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('feature.type-union', array_column($diagnostics->all(), 'code'));
        self::assertContains('/components/schemas/Pet/properties/ambiguous/type', array_column($diagnostics->all(), 'pointer'));
    }

    public function testEnumBackingTypesAndCaseCollisionsAreDiagnosed(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['Enum'] = ['enum' => ['a-b', 'a_b', 1, []]];
        $this->writeSpec($spec);

        $codes = array_column($this->service->validate($this->config, $this->directory)->all(), 'code');

        self::assertContains('name.enum-collision', $codes);
        self::assertCount(2, array_filter($codes, static fn (string $code): bool => $code === 'representation.enum'));
    }

    public function testBooleanEnumsAreSupportedAndObjectEnumsRemainRejected(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['BooleanEnum'] = ['type' => 'boolean', 'enum' => [false]];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));

        $spec['components']['schemas']['ObjectEnum'] = [
            'type' => 'object',
            'enum' => [['enabled' => false]],
        ];
        $this->writeSpec($spec);
        $codes = array_column($this->service->validate($this->config, $this->directory)->all(), 'code');
        self::assertContains('representation.enum', $codes);
    }

    public function testNullableObjectAllOfPreservesIntersectionNullability(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Object intersections', 'version' => '1.0.0'],
            'paths' => [],
            'components' => ['schemas' => [
                'NullableBase' => [
                    'type' => 'object',
                    'nullable' => true,
                    'properties' => ['id' => ['type' => 'string']],
                ],
                'Combined' => ['allOf' => [
                    ['$ref' => '#/components/schemas/NullableBase'],
                    ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string']]],
                ]],
            ]],
        ];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['NullableOnly'] = ['allOf' => [
            ['$ref' => '#/components/schemas/NullableBase'],
            ['type' => 'object', 'nullable' => true, 'properties' => ['name' => ['type' => 'string']]],
        ]];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertFalse($diagnostics->hasErrors(), implode("\n", array_map('strval', $diagnostics->all())));
        self::assertNotContains('feature.intersection', array_column($diagnostics->all(), 'code'));

        $spec['components']['schemas']['NullableOnly'] = ['allOf' => [
            ['$ref' => '#/components/schemas/NullableBase'],
            ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        ]];
        $this->writeSpec($spec);
        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('schema.intersection-unsatisfiable', array_column($diagnostics->all(), 'code'));
    }

    public function testSymbolsInSharedNamespacesCannotCollideEvenInDifferentDirectories(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['DefaultApiClient'] = ['type' => 'object'];
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->apiNamespace = $this->config->modelNamespace;
        $this->config->apiOutputDir = 'Api';
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('name.symbol-collision', array_column($diagnostics->all(), 'code'));
    }

    public function testReferencedBodyAndInheritedParameterDiagnosticsHaveRealPointers(): void
    {
        $spec = $this->spec();
        $spec['components']['requestBodies']['Upload'] = ['content' => ['application/x-www-form-urlencoded' => ['schema' => ['type' => 'string']]]];
        $spec['paths']['/pets']['parameters'] = [['name' => 'id', 'in' => 'path', 'required' => false]];
        $spec['paths']['/pets']['get']['requestBody'] = ['$ref' => '#/components/requestBodies/Upload'];
        $this->writeSpec($spec);

        $pointers = array_column($this->service->validate($this->config, $this->directory)->all(), 'pointer');

        self::assertContains('/components/requestBodies/Upload/content/application~1x-www-form-urlencoded', $pointers);
        self::assertContains('/paths/~1pets/parameters/0/required', $pointers);
    }

    public function testFileCollisionDoesNotOverwriteModels(): void
    {
        $spec = $this->spec();
        $spec['components']['schemas']['DefaultApiClient'] = ['type' => 'object'];
        $this->config->generationTarget = GenerationTarget::Client;
        $this->config->apiOutputDir = 'Model';
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('name.file-collision', array_column($diagnostics->all(), 'code'));
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
    }

    public function testValidateCommandSharesOverridesAndDoesNotCreateOutput(): void
    {
        $this->writeSpec($this->spec());
        $this->writeConfig();
        $tester = new CommandTester(new ValidateCommand());

        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => $this->directory . DIRECTORY_SEPARATOR . 'config.php', '--target' => 'client', '--http-client' => 'psr18', '--strict' => true]));
        self::assertStringContainsString('Validation passed.', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
    }

    public function testCommandsReportStrictFailuresAndWarnings(): void
    {
        $spec = $this->spec();
        $spec['openapi'] = '9.0.0';
        $this->writeSpec($spec);
        $this->writeConfig();
        $options = ['--config' => $this->directory . DIRECTORY_SEPARATOR . 'config.php'];

        $validate = new CommandTester(new ValidateCommand());
        self::assertSame(Command::FAILURE, $validate->execute($options + ['--strict' => true]));
        self::assertStringContainsString('openapi.version', $validate->getDisplay());
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');

        $generate = new CommandTester(new GenerateCommand());
        self::assertSame(Command::SUCCESS, $generate->execute($options));
        self::assertStringContainsString('[warning] openapi.version', $generate->getDisplay());
    }

    public function testDiagnosticOrderingDeduplicationAndUnknownProvenance(): void
    {
        $diagnostics = new DiagnosticBag();
        $diagnostic = new Diagnostic('test.code', 'error', '/a', 'Invalid.', 'Fix it.');
        $diagnostics->add($diagnostic);
        $diagnostics->add($diagnostic);

        self::assertCount(1, $diagnostics->all());
        self::assertStringContainsString('original source unavailable', (string) $diagnostic);
    }

    /** @return array<string, mixed> */
    private function spec(): array
    {
        return [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Test', 'version' => '1.0'],
            'components' => ['schemas' => ['Pet' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]]],
            'paths' => ['/pets' => ['get' => ['operationId' => 'listPets', 'responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']]]]]]]],
        ];
    }

    /** @param array<string, mixed> $spec */
    private function writeSpec(array $spec): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'spec.json', json_encode($spec, JSON_THROW_ON_ERROR));
    }

    private function writeConfig(): void
    {
        file_put_contents($this->directory . DIRECTORY_SEPARATOR . 'config.php', '<?php
            $config = new \MaxBeckers\OpenApiGenerator\Config\GeneratorConfig();
            $config->specFile = "spec.json";
            $config->outputDir = "output";
            return $config;
        ');
    }

    private function removeDirectory(string $directory): void
    {
        foreach (new FilesystemIterator($directory) as $entry) {
            if ($entry->isDir()) {
                $this->removeDirectory($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
