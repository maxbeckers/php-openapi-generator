<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Command\GenerateCommand;
use MaxBeckers\OpenApiGenerator\Command\ValidateCommand;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\PreflightValidator;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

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

        self::assertCount(2, $serializationDiagnostics);
        self::assertTrue($diagnostics->hasErrors());
        self::assertStringContainsString('style=form', $serializationDiagnostics[0]->message);
        self::assertStringContainsString('style=spaceDelimited', $serializationDiagnostics[1]->message);
        self::assertDirectoryDoesNotExist($this->directory . DIRECTORY_SEPARATOR . 'output');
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

    public function testStreamingAndNonJsonServerResponsesRemainExplicitlyUnsupported(): void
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
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        $responseDiagnostics = array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.response',
        ));

        self::assertCount(2, $responseDiagnostics);
        $messages = implode(' ', array_column($responseDiagnostics, 'message'));
        self::assertStringContainsString('streaming response API', $messages);
        self::assertStringContainsString('serialize response bodies as JSON', $messages);
    }

    public function testResponseAlternativesWithDifferentSchemasBlockGeneration(): void
    {
        $this->config->generationTarget = GenerationTarget::Client;
        $spec = $this->spec();
        $spec['paths']['/pets']['get']['responses']['200']['content'] = [
            'application/json' => ['schema' => ['$ref' => '#/components/schemas/Pet']],
            'text/plain' => ['schema' => ['type' => 'string']],
        ];
        $this->writeSpec($spec);

        $diagnostics = $this->service->validate($this->config, $this->directory);
        $responseDiagnostics = array_values(array_filter(
            $diagnostics->all(),
            static fn (Diagnostic $diagnostic): bool => $diagnostic->code === 'representation.response',
        ));

        self::assertCount(1, $responseDiagnostics);
        self::assertStringContainsString('must declare the same schema', $responseDiagnostics[0]->message);
        self::assertTrue($diagnostics->hasErrors());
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
        $config = new #[\AllowDynamicProperties] class () extends GeneratorConfig {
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

    public function testNullableObjectAllOfIsSupportedOnlyWhenIntersectionIsNonNullable(): void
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

        self::assertTrue($diagnostics->hasErrors());
        self::assertContains('feature.intersection', array_column($diagnostics->all(), 'code'));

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
        foreach (new \FilesystemIterator($directory) as $entry) {
            if ($entry->isDir()) {
                $this->removeDirectory($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
