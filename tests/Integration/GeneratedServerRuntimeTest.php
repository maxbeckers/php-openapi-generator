<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use Illuminate\Container\Container;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use BackedEnum;
use BadMethodCallException;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use UnexpectedValueException;

/**
 * Executes generated Symfony and Laravel controller actions with real framework request objects.
 */
final class GeneratedServerRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const FIXTURES_DIR = __DIR__ . '/../Fixtures';

    private ?Closure $autoloader = null;
    private string $namespace;
    private FrameworkTarget $framework;

    protected function setUp(): void
    {
        $this->initializeGeneratedCodeTestSupport();
    }

    protected function tearDown(): void
    {
        if ($this->autoloader !== null) {
            spl_autoload_unregister($this->autoloader);
        }
        $this->removeGeneratedCodeOutput();
    }

    /**
     * @return iterable<string, array{FrameworkTarget}>
     */
    public static function frameworks(): iterable
    {
        yield 'symfony' => [FrameworkTarget::Symfony];
        yield 'laravel' => [FrameworkTarget::Laravel];
    }

    public static function nullableMultipartScalarFrameworks(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            foreach (['multipart-nullable-json-scalars.yaml', 'multipart-nullable-json-scalars-30.yaml'] as $fixture) {
                yield $name . '-' . $fixture => [$framework, $fixture];
            }
        }
    }

    public static function openApiVersionFrameworks(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            yield $name . '-31' => [$framework, ''];
            yield $name . '-30' => [$framework, '-30'];
        }
    }

    public static function multipartOpenObjectFrameworks(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            foreach ([ValidationStrategy::None, ValidationStrategy::SymfonyConstraints] as $strategy) {
                yield $name . '-' . $strategy->value => [$framework, $strategy];
            }
        }
        yield 'laravel-laravel_validation' => [FrameworkTarget::Laravel, ValidationStrategy::LaravelValidation];
    }

    public static function composedOpenObjectFrameworks(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            yield 'composed-' . $name => [$framework, 'openai-files-multipart-composed.yaml'];
        }
    }

    public static function composedOpenObjectFrameworkStrategies(): iterable
    {
        foreach (self::multipartOpenObjectFrameworks() as $name => [$framework, $strategy]) {
            yield 'composed-' . $name => [$framework, $strategy, 'openai-files-multipart-composed.yaml'];
        }
    }

    /** @return iterable<string, array{FrameworkTarget, bool}> */
    public static function frameworksAndTypedResponses(): iterable
    {
        foreach ([false, true] as $typed) {
            foreach (self::frameworks() as $name => [$framework]) {
                yield $name . ($typed ? '-typed' : '-untyped') => [$framework, $typed];
            }
        }
    }

    /**
     * @return iterable<string, array{FrameworkTarget, string, array<string, string>, string}>
     */
    public static function invalidRequests(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            yield $name . ' invalid int' => [$framework, '/widgets/w1?limit=five', ['HTTP_X_REQUEST_ID' => 'r'], 'Invalid value for parameter "limit".'];
            yield $name . ' invalid bool' => [$framework, '/widgets/w1?includeArchived=maybe', ['HTTP_X_REQUEST_ID' => 'r'], 'Invalid value for parameter "includeArchived".'];
            yield $name . ' invalid enum' => [$framework, '/widgets/w1?status=deleted', ['HTTP_X_REQUEST_ID' => 'r'], 'Invalid value for parameter "status".'];
            yield $name . ' invalid date' => [$framework, '/widgets/w1?since=02.01.2026', ['HTTP_X_REQUEST_ID' => 'r'], 'Invalid value for parameter "since".'];
            yield $name . ' invalid list item' => [$framework, '/widgets/w1?ids=1,x', ['HTTP_X_REQUEST_ID' => 'r'], 'Invalid value for parameter "ids".'];
            yield $name . ' missing header' => [$framework, '/widgets/w1', [], 'Missing required parameter "X-Request-ID".'];
        }
    }

    public static function nullableMultipartEnumFixtures(): iterable
    {
        yield 'explicit JSON' => ['multipart-nullable-json-enum.yaml', false];
        yield 'assumed JSON' => ['multipart-assumed-json-enum.yaml', true];
    }

    /**
     * @return iterable<string, array{FrameworkTarget, string, string}>
     */
    public static function malformedBodies(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            yield $name . ' missing body' => [$framework, '', 'Request body is required.'];
            yield $name . ' invalid json' => [$framework, '{"name":', 'Request body is not valid JSON.'];
            yield $name . ' scalar json' => [$framework, '"Gizmo"', 'Request body must be a JSON object or array.'];
            yield $name . ' wrong property type' => [$framework, '{"name":5}', 'Invalid request body.'];
        }
    }

    /**
     * @return iterable<string, array{FrameworkTarget, ValidationStrategy}>
     */
    public static function requestValidationStrategies(): iterable
    {
        foreach (self::frameworks() as $name => [$framework]) {
            yield $name . ' native' => [$framework, ValidationStrategy::NativeMethod];
            yield $name . ' symfony constraints' => [$framework, ValidationStrategy::SymfonyConstraints];
        }
    }

    #[DataProvider('frameworks')]
    public function testPathOnlyControllerDeclaresItsResponseAndQueryMapHelpers(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'inline-json-path-only.yaml',
            api: 'Records',
            typedResponses: true,
        );

        self::assertTrue(method_exists($controller, 'contentTypeForStatus'));
        self::assertTrue(method_exists($controller, 'validateQueryMap'));

        $method = new ReflectionMethod($controller, 'parseObjectParameter');
        self::assertSame(['key' => 'value'], $method->invoke($controller, ['key' => 'value'], 'filter', false, null, [], [
            'minProperties' => 1,
            'maxProperties' => 1,
            'minKeyLength' => null,
            'maxKeyLength' => null,
            'minValueLength' => null,
            'maxValueLength' => null,
        ]));
    }

    #[DataProvider('frameworksAndTypedResponses')]
    public function testJsonResponseObjectShapes(FrameworkTarget $framework, bool $typed): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml', api: 'Objects', typedResponses: $typed);
        $empty = $this->namespace . '\\Model\\EmptyObject';
        $container = $this->namespace . '\\Model\\Container';
        $state = $this->namespace . '\\Model\\State';
        $booleanState = $this->namespace . '\\Model\\BooleanState';
        $union = $this->namespace . '\\Model\\ObjectUnion';
        $unionContainer = $this->namespace . '\\Model\\UnionContainer';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $cases = [
            ['getEmpty', '/empty', $empty::fromArray([]), '{}'],
            ['getObjects', '/objects', [$empty::fromArray([])], '[{}]'],
            ['getObjects', '/objects', [], '[]'],
            ['getNested', '/nested', $container::fromArray(['child' => [], 'children' => [[]], 'empty_array' => []]), '{"child":{},"children":[{}],"empty_array":[]}'],
            ['getState', '/state', $state::fromArray('ready'), '"ready"'],
            ['getBooleanState', '/boolean-state', $booleanState::fromArray(false), 'false'],
            ['getBooleanStates', '/boolean-states', [$booleanState::fromArray(false), $booleanState::fromArray(true)], '[false,true]'],
            ['getUnion', '/union', $union::fromArray([]), '{}'],
            ['getUnionContainer', '/union-container', $unionContainer::fromArray(['child' => [], 'children' => [[], ['value' => 'ok']]]), '{"child":{},"children":[{},{"value":"ok"}]}'],
        ];
        foreach ($cases as [$operation, $path, $value, $expected]) {
            $controller->results[$operation] = $typed ? new $responseClass(200, $value) : $value;
            $response = $this->call($controller, $operation, $path, Request::create($path));
            self::assertSame($expected, $response->getContent());
        }
    }

    #[DataProvider('frameworks')]
    public function testJsonEnumAndModelArrayRequests(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml', api: 'Objects');
        $empty = $this->namespace . '\\Model\\EmptyObject';
        $state = $this->namespace . '\\Model\\BooleanState';
        foreach ([
            ['postEmpty', '/empty', '{}'],
            ['postObjects', '/objects', '[{},{"name":"Ada"}]'],
            ['postBooleanState', '/boolean-state', 'false'],
            ['postBooleanStates', '/boolean-states', '[false,true]'],
        ] as [$method, $path, $json]) {
            self::assertSame(204, $this->call($controller, $method, $path, $this->jsonRequest($path, 'POST', $json))->getStatusCode());
        }
        self::assertInstanceOf($empty, $controller->calls['postObjects'][0][0]);
        self::assertSame('Ada', $controller->calls['postObjects'][0][1]->name);
        self::assertSame($state::fromArray(false), $controller->calls['postBooleanState'][0]);
        self::assertSame([$state::fromArray(false), $state::fromArray(true)], $controller->calls['postBooleanStates'][0]);
        try {
            $this->call($controller, 'postObjects', '/objects', $this->jsonRequest('/objects', 'POST', '[{"name":"x"}]'));
            self::fail('Invalid model array items must be validated.');
        } catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException) {
            self::assertTrue(true);
        }
        foreach ([
            ['postEmpty', '/empty', '[]'],
            ['postEmpty', '/empty', '[{"name":"Ada"}]'],
            ['postUnion', '/union', '[]'],
            ['postObjects', '/objects', '{}'],
            ['postObjects', '/objects', '[[]]'],
            ['postBooleanState', '/boolean-state', '"false"'],
            ['postBooleanStates', '/boolean-states', '[null]'],
        ] as [$method, $path, $json]) {
            try {
                $this->call($controller, $method, $path, $this->jsonRequest($path, 'POST', $json));
                self::fail('Invalid JSON body should be rejected.');
            } catch (BadRequestHttpException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testEnumOnlyControllerHydratesBoolean(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'enum-only-request.yaml', api: 'Flags');
        self::assertSame(204, $this->call($controller, 'setFlag', '/flag', $this->jsonRequest('/flag', 'POST', 'false'))->getStatusCode());
        self::assertFalse($controller->calls['setFlag'][0]->toArray());
        $this->expectException(BadRequestHttpException::class);
        $this->call($controller, 'setFlag', '/flag', $this->jsonRequest('/flag', 'POST', 'null'));
    }

    #[DataProvider('frameworks')]
    public function testArrayOnlyControllerValidatesItems(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'array-only-request.yaml', api: 'Lists');
        self::assertSame(204, $this->call($controller, 'postArrayOnly', '/array-only', $this->jsonRequest('/array-only', 'POST', '[{}]'))->getStatusCode());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException::class);
        $this->call($controller, 'postArrayOnly', '/array-only', $this->jsonRequest('/array-only', 'POST', '[{"name":"x"}]'));
    }

    #[DataProvider('frameworks')]
    public function testNestedDirectionalResponseSerialization(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::None, fixture: 'nested-directional-models.yaml', api: 'Records');
        $class = $this->namespace . '\\Model\\Derived';
        $child = ['name' => 'Ada', 'id' => 17, 'secret' => 'private'];
        $model = $class::fromArray([
            'child' => $child,
            'children' => [$child],
            'base_id' => 'server',
            'base_secret' => 'client',
            'extra' => $child,
        ]);
        $controller->results['createRecord'] = $model;
        $request = $this->jsonRequest('/records', 'POST', json_encode($model->toRequestArray(), JSON_THROW_ON_ERROR));
        $response = $this->call($controller, 'createRecord', '/records', $request);
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['name' => 'Ada', 'id' => 17], $payload['child']);
        self::assertSame([['name' => 'Ada', 'id' => 17]], $payload['children']);
        self::assertSame(['name' => 'Ada', 'id' => 17], $payload['extra']);
        self::assertArrayNotHasKey('base_secret', $payload);
        self::assertSame('server', $payload['base_id']);
    }

    #[DataProvider('frameworks')]
    public function testParametersAreReadAndConvertedToDeclaredTypes(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, ['getWidget' => ['id' => 'w1', 'name' => 'Widget']]);

        $response = $this->call($controller, 'getWidget', '/widgets/{widgetId}', Request::create(
            '/widgets/a%20b?includeArchived=true&limit=5&tags=red&tags=blue&ids=1,2&labels=big%20round&codes=x%7Cy'
            . '&status=archived&since=2026-01-02&updatedAfter=2026-01-02T03%3A04%3A05%2B00%3A00',
            'GET',
            [],
            ['session' => 'abc'],
            [],
            ['HTTP_X_REQUEST_ID' => 'req-1', 'HTTP_X_TRACE' => 'trace-a,trace-b'],
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 'w1', 'name' => 'Widget'], json_decode((string) $response->getContent(), true));

        $arguments = $controller->calls['getWidget'];
        self::assertSame('a b', $arguments[0]);
        self::assertTrue($arguments[1]);
        self::assertSame(5, $arguments[2]);
        self::assertSame(['red', 'blue'], $arguments[3]);
        self::assertSame([1, 2], $arguments[4]);
        self::assertSame(['big', 'round'], $arguments[5]);
        self::assertSame(['x', 'y'], $arguments[6]);
        self::assertSame($this->enum('WidgetStatus', 'archived'), $arguments[7]);
        self::assertInstanceOf(DateTimeImmutable::class, $arguments[8]);
        self::assertSame('2026-01-02 00:00:00', $arguments[8]->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-02T03:04:05+00:00', $arguments[9]->format(DateTimeInterface::RFC3339));
        self::assertSame('req-1', $arguments[10]);
        self::assertSame(['trace-a', 'trace-b'], $arguments[11]);
        self::assertSame('abc', $arguments[12]);
    }

    #[DataProvider('frameworks')]
    public function testDeepObjectQueryParametersAreParsedAsObjects(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            fixture: 'parameter-serialization.yaml',
        );
        $request = Request::create(
            '/search?filter%5Bterm%5D=hello&filter%5Bpage%5D=2&query=https%3A%2F%2Fexample.test%2Fa%3Fb%26c%3Dd%23frag',
            'GET',
        );

        $response = $this->call($controller, 'searchWidgets', '/search', $request);

        self::assertSame(204, $response->getStatusCode());
        self::assertInstanceOf($this->namespace . '\\Model\\Filter', $controller->calls['searchWidgets'][0]);
        self::assertSame('hello', $controller->calls['searchWidgets'][0]->term);
        self::assertSame(2, $controller->calls['searchWidgets'][0]->page);
        self::assertSame('https://example.test/a?b&c=d#frag', $controller->calls['searchWidgets'][1]);
    }

    #[DataProvider('frameworks')]
    public function testExplodedFormObjectQueryParametersAreParsedAsObjects(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'parameter-serialization.yaml');
        $request = Request::create('/search-flat?term=hello&page=2', 'GET');

        $response = $this->call($controller, 'searchFlatWidgets', '/search-flat', $request);

        self::assertSame(204, $response->getStatusCode());
        self::assertInstanceOf($this->namespace . '\\Model\\Filter', $controller->calls['searchFlatWidgets'][0]);
        self::assertSame('hello', $controller->calls['searchFlatWidgets'][0]->term);
        self::assertSame(2, $controller->calls['searchFlatWidgets'][0]->page);
        $response = $this->call($controller, 'searchFlatWidgets', '/search-flat', Request::create('/search-flat', 'GET'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame([null], $controller->calls['searchFlatWidgets']);
        try {
            $this->call(
                $controller,
                'searchFlatWidgets',
                '/search-flat',
                Request::create('/search-flat?term=hello&page=2&page=3', 'GET'),
            );
            self::fail('Duplicate exploded object fields must be rejected.');
        } catch (BadRequestHttpException $exception) {
            self::assertStringContainsString('filter', $exception->getMessage());
        }
    }

    #[DataProvider('frameworks')]
    public function testMetadataQueryMapsAreParsedAndValidated(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'openai-metadata-query.yaml');
        $source = file_get_contents($this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'WidgetsApiController.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('if ($strictMap && $key === $name)', $source);
        $response = $this->call($controller, 'listSessions', '/sessions', Request::create('/sessions?metadata%5Bk%20ey%5D=&metadata%5Btopic%5D=a%26b&limit=3'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['k ey' => '', 'topic' => 'a&b'], $controller->calls['listSessions'][0]);
        self::assertSame(3, $controller->calls['listSessions'][1]);
        foreach ([
            'metadata%5B%5D=x',
            'metadata%5B' . str_repeat('k', 65) . '%5D=x',
            'metadata%5Bk%5D=' . str_repeat('v', 513),
            'metadata%5Bk%5D=a&metadata%5Bk%5D=b',
            'metadata=null',
            'metadata%5Bk=x',
            'metadata%5B%FF%5D=x',
            implode('&', array_map(static fn (int $i): string => 'metadata%5Bk' . $i . '%5D=x', range(1, 17))),
        ] as $query) {
            try {
                $this->call($controller, 'listSessions', '/sessions', Request::create('/sessions?' . $query));
                self::fail('Expected invalid metadata to be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('metadata', $exception->getMessage());
            }
        }
        foreach ([null, 'null', ['k' => ['nested']], ['k' => 1], ['' => 'x']] as $invalid) {
            $request = Request::create('/sessions');
            $request->query->replace(['metadata' => $invalid]);
            try {
                $this->call($controller, 'listSessions', '/sessions', $request);
                self::fail('Expected invalid fallback metadata to be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('metadata', $exception->getMessage());
            }
        }
        $request = Request::create('/sessions');
        $request->query->replace(['metadata' => ['0' => '', 'é' => 'é']]);
        self::assertSame(204, $this->call($controller, 'listSessions', '/sessions', $request)->getStatusCode());
        self::assertSame([0 => '', 'é' => 'é'], $controller->calls['listSessions'][0]);
    }

    #[DataProvider('frameworks')]
    public function testNullableMetadataDeepObjectDistinguishesNullAndOmission(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'openai-metadata-query.yaml');

        self::assertSame(204, $this->call($controller, 'listFineTuningJobs', '/fine-tuning/jobs', Request::create('/fine-tuning/jobs'))->getStatusCode());
        $unsetValue = $this->namespace . '\\Model\\UnsetValue';
        self::assertSame($unsetValue::Value, $controller->calls['listFineTuningJobs'][0]);

        self::assertSame(204, $this->call($controller, 'listFineTuningJobs', '/fine-tuning/jobs', Request::create('/fine-tuning/jobs?metadata=null'))->getStatusCode());
        self::assertNull($controller->calls['listFineTuningJobs'][0]);

        self::assertSame(204, $this->call($controller, 'listFineTuningJobs', '/fine-tuning/jobs', Request::create('/fine-tuning/jobs?metadata%5Bk%5D=value'))->getStatusCode());
        self::assertSame(['k' => 'value'], $controller->calls['listFineTuningJobs'][0]);

        self::assertSame(204, $this->call($controller, 'listFineTuningJobs', '/fine-tuning/jobs', Request::create('/fine-tuning/jobs?metadata%5B%5D=value'))->getStatusCode());
        self::assertSame(['' => 'value'], $controller->calls['listFineTuningJobs'][0]);

        foreach (['metadata=other', 'metadata=null&metadata%5Bk%5D=value', 'metadata%5Bk%5D=value&metadata=null', 'metadata=null&metadata=null'] as $query) {
            try {
                $this->call($controller, 'listFineTuningJobs', '/fine-tuning/jobs', Request::create('/fine-tuning/jobs?' . $query));
                self::fail('Invalid nullable metadata encoding should be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('metadata', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testBooleanEnumParametersAreParsedFromWireStrings(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'boolean-enums.yaml', api: 'Flags');
        $response = $this->call($controller, 'getFlag', '/flags/{disabled}', Request::create('/flags/false?state=false'));

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($controller->calls['getFlag'][0]->toArray());
        self::assertFalse($controller->calls['getFlag'][1]->toArray());
    }

    #[DataProvider('frameworks')]
    public function testTypedServerResponsesUseSelectedStatusHeadersAndEmptyVariants(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            fixture: 'typed-response-variants.yaml',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $apiResponse = new $responseClass(201, ($this->namespace . '\\Model\\Widget')::fromArray(['id' => 'w1', 'name' => 'Widget']), [
            'X-Variant' => 'created',
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
        $controller->results['fetchWidget'] = $apiResponse;

        $response = $this->call($controller, 'fetchWidget', '/widgets/{id}', Request::create('/widgets/w1'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('created', $response->headers->get('X-Variant'));
        self::assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame(['id' => 'w1', 'name' => 'Widget'], json_decode((string) $response->getContent(), true));

        $emptyResponse = new $responseClass(204, null, ['X-Empty' => 'yes']);
        $controller->results['fetchWidget'] = $emptyResponse;
        $empty = $this->call($controller, 'fetchWidget', '/widgets/{id}', Request::create('/widgets/w1'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('yes', $empty->headers->get('X-Empty'));
        self::assertSame('', $empty->getContent());

        $controller->results['fetchWidget'] = new $responseClass(202, null);
        try {
            $this->call($controller, 'fetchWidget', '/widgets/{id}', Request::create('/widgets/w1'));
            self::fail('Undocumented success statuses must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Undocumented success status 202', $exception->getMessage());
        }
        $controller->results['fetchWidget'] = new $responseClass(304, null);
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'fetchWidget', '/widgets/{id}', Request::create('/widgets/w1'));
    }

    #[DataProvider('frameworks')]
    public function testScalarTypeUnionsAreParsedAndValidatedForServerRequests(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            ['echoUnion' => 12],
            fixture: 'type-unions.yaml',
            api: 'Union',
        );

        $response = $this->call(
            $controller,
            'echoUnion',
            '/union',
            $this->jsonRequest('/union?selector=3', 'POST', '"request"'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(12, json_decode((string) $response->getContent(), true));
        self::assertSame(['3', 'request'], $controller->calls['echoUnion']);

        try {
            $this->call(
                $controller,
                'echoUnion',
                '/union',
                $this->jsonRequest('/union?selector=3', 'POST', '[]'),
            );
            self::fail('A request body outside its declared type union must be rejected.');
        } catch (BadRequestHttpException $exception) {
            self::assertStringContainsString('does not match the declared schema types', $exception->getMessage());
        }
        self::assertSame(['3', 'request'], $controller->calls['echoUnion']);
    }

    #[DataProvider('frameworks')]
    public function testOptionalJsonBodiesDistinguishOmissionFromNull(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'optional-json-request-bodies.yaml', api: 'Bodies');
        foreach ([
            ['optionalObject', '/object', '', null],
            ['optionalObject', '/object', '{"key":"value"}', ['key' => 'value']],
            ['optionalObject', '/object', 'null', null],
            ['optionalObject', '/object', '42', 42],
            ['optionalString', '/string', '', null],
            ['optionalString', '/string', '"value"', 'value'],
            ['optionalNullable', '/nullable', '', null],
            ['optionalNullable', '/nullable', 'null', null],
            ['optionalAny', '/any', '', null],
            ['optionalAny', '/any', '42', 42],
            ['optionalAny', '/any', 'null', null],
            ['optionalList', '/list', '', null],
            ['optionalList', '/list', '["value"]', ['value']],
            ['integerList', '/integers', '[1,2]', [1, 2]],
            ['numberList', '/numbers', '[1,1.5]', [1, 1.5]],
            ['booleanList', '/booleans', '[true,false]', [true, false]],
        ] as [$operation, $path, $body, $expected]) {
            $response = $this->call($controller, $operation, $path, $this->jsonRequest($path, 'POST', $body));
            self::assertSame(204, $response->getStatusCode());
            self::assertSame([$expected], $controller->calls[$operation]);
        }

        try {
            $this->call($controller, 'optionalString', '/string', $this->jsonRequest('/string', 'POST', 'null'));
            self::fail('Explicit JSON null must not be accepted for a non-nullable body.');
        } catch (BadRequestHttpException $exception) {
            self::assertStringContainsString('does not match the declared schema types', $exception->getMessage());
        }
        self::assertSame(['value'], $controller->calls['optionalString']);

        foreach (['null', '{}', '{"0":"value"}', '[42]'] as $body) {
            try {
                $this->call($controller, 'optionalList', '/list', $this->jsonRequest('/list', 'POST', $body));
                self::fail('An invalid JSON list body must be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
            self::assertSame([['value']], $controller->calls['optionalList']);
        }
        foreach ([
            ['integerList', '/integers', '', [1, 2]],
            ['integerList', '/integers', '[1.5]', [1, 2]],
            ['numberList', '/numbers', '["1"]', [1, 1.5]],
            ['booleanList', '/booleans', '[0]', [true, false]],
        ] as [$operation, $path, $body, $previous]) {
            try {
                $this->call($controller, $operation, $path, $this->jsonRequest($path, 'POST', $body));
                self::fail('An invalid JSON list body must be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
            self::assertSame([$previous], $controller->calls[$operation]);
        }
    }

    #[DataProvider('frameworks')]
    public function testOptionalParametersDefaultToNullAndBracketArraysAreAccepted(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [
            'getWidget' => ['id' => 'w1', 'name' => 'Widget'],
            'listWidgets' => [],
        ]);

        $this->call($controller, 'getWidget', '/widgets/{widgetId}', Request::create(
            '/widgets/w1',
            'GET',
            [],
            ['session' => 's'],
            [],
            ['HTTP_X_REQUEST_ID' => 'req'],
        ));
        self::assertSame(['w1', null, null, null, null, null, null, null, null, null, 'req', null, 's'], $controller->calls['getWidget']);

        $this->call($controller, 'listWidgets', '/widgets', Request::create('/widgets?tag%5B%5D=a&tag%5B%5D=b%26c'));
        self::assertSame([['a', 'b&c']], $controller->calls['listWidgets']);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('invalidRequests')]
    public function testInvalidParametersAreRejectedAsBadRequests(
        FrameworkTarget $framework,
        string $uri,
        array $server,
        string $message,
    ): void {
        $controller = $this->createController($framework, ['getWidget' => ['id' => 'w1', 'name' => 'Widget']]);

        try {
            $this->call($controller, 'getWidget', '/widgets/{widgetId}', Request::create($uri, 'GET', [], ['session' => 's'], [], $server));
            self::fail('Expected a bad request exception.');
        } catch (BadRequestHttpException $exception) {
            self::assertSame($message, $exception->getMessage());
        }

        self::assertArrayNotHasKey('getWidget', $controller->calls);
    }

    #[DataProvider('frameworks')]
    public function testPathHeaderAndCookieDatesAndEnumsAreConverted(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, []);

        $response = $this->call($controller, 'getReport', '/reports/{day}/{kind}', Request::create(
            '/reports/2026-03-04/active',
            'GET',
            [],
            ['asOf' => '2026-01-31'],
            [],
            ['HTTP_X_SINCE' => '2026-03-04T05:06:07+02:00'],
        ));

        self::assertSame(204, $response->getStatusCode());
        [$day, $kind, $since, $asOf] = $controller->calls['getReport'];
        self::assertSame('2026-03-04', $day->format('Y-m-d'));
        self::assertSame($this->enum('WidgetStatus', 'active'), $kind);
        self::assertSame('2026-03-04T05:06:07+02:00', $since->format(DateTimeInterface::RFC3339));
        self::assertSame('2026-01-31', $asOf->format('Y-m-d'));
    }

    #[DataProvider('frameworks')]
    public function testResponsesUseStatusCodesMatchingTheReturnedPayload(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [
            'getJob' => ['JobPending', ['progress' => 40]],
            'listWidgetNames' => ['alpha', 'beta'],
            'ping' => ['Pong', ['ok' => true]],
            'upsertWidget' => null,
        ]);

        $job = $this->call($controller, 'getJob', '/jobs/{jobId}', Request::create('/jobs/j1'));
        self::assertSame(202, $job->getStatusCode());
        self::assertSame(['progress' => 40], json_decode((string) $job->getContent(), true));

        $controller->results['getJob'] = ['JobResult', ['result' => 'done']];
        $finished = $this->call($controller, 'getJob', '/jobs/{jobId}', Request::create('/jobs/j1'));
        self::assertSame(200, $finished->getStatusCode());

        $names = $this->call($controller, 'listWidgetNames', '/widget-names', Request::create('/widget-names'));
        self::assertSame(['alpha', 'beta'], json_decode((string) $names->getContent(), true));

        $pong = $this->call($controller, 'ping', '/ping', Request::create('/ping'));
        self::assertSame(200, $pong->getStatusCode());
        self::assertSame(['ok' => true], json_decode((string) $pong->getContent(), true));

        $upsert = $this->call($controller, 'upsertWidget', '/widgets/{widgetId}', Request::create(
            '/widgets/w1',
            'PUT',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"name":"Gizmo"}',
        ));
        self::assertSame(204, $upsert->getStatusCode());
        self::assertSame('Gizmo', $controller->calls['upsertWidget'][1]->name);
    }

    #[DataProvider('frameworks')]
    public function testJsonRequestBodiesAreHydrated(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, ['createWidget' => ['id' => 'w9', 'name' => 'Gizmo']]);

        $response = $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"Gizmo","color":"red"}'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['id' => 'w9', 'name' => 'Gizmo'], json_decode((string) $response->getContent(), true));
        [$body] = $controller->calls['createWidget'];
        self::assertInstanceOf($this->namespace . '\\Model\\WidgetInput', $body);
        self::assertSame('Gizmo', $body->name);
        self::assertSame('red', $body->color);
    }

    #[DataProvider('frameworks')]
    public function testRequiredPropertyAlternativesAreValidatedByControllers(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'required-property-union.yaml', sentinel: true);
        foreach ([['scopes' => []], ['expires_in_seconds' => 3], ['scopes' => ['a'], 'expires_in_seconds' => 3]] as $input) {
            $response = $this->call($controller, 'update', '/updates', $this->jsonRequest('/updates', 'POST', json_encode($input, JSON_THROW_ON_ERROR)));
            self::assertSame(204, $response->getStatusCode());
            self::assertSame($input, $controller->calls['update'][0]->toRequestArray());
        }
        foreach (['{}', '{"expires_in_seconds":0}'] as $json) {
            try {
                $this->call($controller, 'update', '/updates', $this->jsonRequest('/updates', 'POST', $json));
                self::fail('Invalid request must be rejected.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
            }
        }
        foreach (['{"expires_in_seconds":null}', '{"scopes":[],"unknown":1}'] as $json) {
            try {
                $this->call($controller, 'update', '/updates', $this->jsonRequest('/updates', 'POST', $json));
                self::fail('Invalid input must be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testDeclaredStressRequestsAreHydratedByGeneratedControllers(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'corpus-stress.yaml', api: 'Records', sentinel: true);
        $fixture = (new YamlParser())->parsePlainArray(
            (string) file_get_contents(self::FIXTURES_DIR . '/corpus-stress.yaml'),
        );
        $examples = $fixture['paths']['/records/{id}']['patch']['requestBody']['content']['application/json']['examples'];
        foreach (['absent', 'explicitNull'] as $name) {
            $wire = $examples[$name]['value'];
            $response = $this->call($controller, 'patchRecord', '/records/{id}', $this->jsonRequest(
                '/records/record-1',
                'PATCH',
                json_encode($wire, JSON_THROW_ON_ERROR),
            ));
            self::assertSame(204, $response->getStatusCode());
            self::assertSame('record-1', $controller->calls['patchRecord'][0]);
            $body = $controller->calls['patchRecord'][1];
            self::assertSame($wire, $body->toArray());
            self::assertSame($name === 'absent' ? ($this->namespace . '\\Model\\UnsetValue')::Value : null, $body->note);
        }

        $wire = $fixture['paths']['/records/{id}/attachment']['post']['requestBody']['content']['multipart/form-data']['example'];
        $wire['file'] = "\x00\xFFexample-bytes";
        $temporaryFile = tempnam(sys_get_temp_dir(), 'openapi-stress-');
        self::assertNotFalse($temporaryFile);
        file_put_contents($temporaryFile, $wire['file']);
        try {
            $response = $this->call($controller, 'uploadAttachment', '/records/{id}/attachment', Request::create(
                '/records/record-1/attachment',
                'POST',
                ['purpose' => $wire['purpose'], 'labels' => $wire['labels']],
                [],
                ['file' => new UploadedFile($temporaryFile, 'evidence.pdf', 'application/pdf', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test-boundary'],
            ));
        } finally {
            unlink($temporaryFile);
        }
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('record-1', $controller->calls['uploadAttachment'][0]);
        self::assertSame($wire, $controller->calls['uploadAttachment'][1]->toArray());
    }

    #[DataProvider('frameworks')]
    public function testOpenAiLiveModelIsParsedAndValidated(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'openai-live-model-id.yaml',
            api: 'Live',
        );
        $response = $this->call($controller, 'acceptCall', '/live/calls/accept', $this->jsonRequest(
            '/live/calls/accept',
            'POST',
            '{"model":"custom-live"}',
        ));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('custom-live', $controller->calls['acceptCall'][0]->model);
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->call($controller, 'acceptCall', '/live/calls/accept', $this->jsonRequest(
            '/live/calls/accept',
            'POST',
            '{"model":""}',
        ));
    }

    #[DataProvider('frameworks')]
    public function testMultipartJsonObjectIsParsed(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-json-object.yaml', api: 'Files', sentinel: true);
        $file = tempnam(sys_get_temp_dir(), 'openapi-file-');
        self::assertNotFalse($file);
        file_put_contents($file, 'file bytes');
        try {
            $request = static fn (mixed $value): Request => Request::create(
                '/files',
                'POST',
                ['purpose' => 'batch', 'expires_after' => $value],
                [],
                ['file' => new UploadedFile($file, 'input.jsonl', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            $response = $this->call($controller, 'uploadFile', '/files', $request('{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}'));
            self::assertSame(204, $response->getStatusCode());
            $body = $controller->calls['uploadFile'][0];
            self::assertSame('file bytes', $body->file);
            self::assertSame('{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}', json_encode($body->expiresAfter->toRequestArray(), JSON_THROW_ON_ERROR));
            $emptyDetails = Request::create(
                '/files',
                'POST',
                ['purpose' => 'batch', 'details' => '{}'],
                [],
                ['file' => new UploadedFile($file, 'input.jsonl', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            self::assertSame(204, $this->call($controller, 'uploadFile', '/files', $emptyDetails)->getStatusCode());
            self::assertSame([], $controller->calls['uploadFile'][0]->details->toRequestArray());
            foreach (['bad json', '[]', 'null', ['anchor' => 'created_at'], '{"anchor":"created_at","seconds":null}'] as $invalid) {
                try {
                    $this->call($controller, 'uploadFile', '/files', $request($invalid));
                    self::fail('Invalid JSON part was accepted.');
                } catch (BadRequestHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            try {
                $this->call($controller, 'uploadFile', '/files', $request('{"anchor":"created_at","seconds":1}'));
                self::fail('Out-of-range expiration was accepted.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
            }
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('frameworks')]
    public function testServerCompatibilityInfersRawMultipartHandling(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            fixture: 'multipart-assumed-json-enum.yaml',
            api: 'Images',
            autoEnableServerCompatibility: true,
        );
        $file = tempnam(sys_get_temp_dir(), 'image-');
        self::assertNotFalse($file);
        file_put_contents($file, 'bytes');
        try {
            $request = Request::create(
                '/images',
                'POST',
                ['response_format' => 'null'],
                [],
                ['image' => new UploadedFile($file, 'image.png', 'image/png', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            self::assertSame(204, $this->call($controller, 'createImage', '/images', $request)->getStatusCode());
            self::assertSame(['image' => 'bytes', 'response_format' => null], $controller->calls['createImage'][0]->toRequestArray());
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('frameworks')]
    public function testFrameworkRawMultipartRepeatedFiles(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'multipart-anyof-single-or-array-file.yaml',
            api: 'Images',
            symfonyRawMultipart: true,
        );
        $part = static fn (string $name, string $value, ?string $filename = null): string => "--test-boundary\r\nContent-Disposition: form-data; name=\"{$name}\""
            . ($filename !== null ? "; filename=\"{$filename}\"" : '')
            . "\r\nContent-Type: " . ($filename === null ? 'text/plain' : 'image/png') . "\r\n\r\n"
            . $value . "\r\n";
        $request = static fn (string $body): Request => Request::create(
            '/images',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test-boundary'],
            $body,
        );
        $ending = "--test-boundary--\r\n";
        foreach ([
            [$part('image', "\x00\xFFone\r\n--test-boundaryXYZ", 'one.png') . $ending, "\x00\xFFone\r\n--test-boundaryXYZ"],
            [$part('image', "\x00\xFFone", 'one.png') . $part('image', 'two', 'two.png') . $part('prompt', 'edit') . $ending, ["\x00\xFFone", 'two']],
        ] as [$body, $expected]) {
            self::assertSame(204, $this->call($controller, 'editImages', '/images', $request($body))->getStatusCode());
            self::assertSame($expected, $controller->calls['editImages'][0]->toRequestArray()['image']);
        }
        self::assertSame('edit', $controller->calls['editImages'][0]->toRequestArray()['prompt']);
        $lastBody = $controller->calls['editImages'][0];
        foreach ([
            $part('image', 'one', 'one.png'),
            $part('image', 'one') . $ending,
            $part('image', 'one', 'one.png') . $part('prompt', 'a') . $part('prompt', 'b') . $ending,
            $part('image', 'one', 'one.png') . $part('prompt', 'a', 'not-a-file.png') . $ending,
            str_repeat($part('image', 'x', 'one.png'), 17) . $ending,
            "--test-boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"one.png\"\r\nContent-Disposition: form-data; name=\"image\"\r\n\r\nx\r\n" . $ending,
        ] as $body) {
            try {
                $this->call($controller, 'editImages', '/images', $request($body));
                self::fail('Invalid raw multipart request was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
            self::assertSame($lastBody, $controller->calls['editImages'][0]);
        }
        try {
            $this->call($controller, 'editImages', '/images', Request::create(
                '/images',
                'POST',
                ['prompt' => 'already parsed'],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test-boundary'],
            ));
            self::fail('A request already parsed by PHP was accepted.');
        } catch (BadRequestHttpException $exception) {
            self::assertStringContainsString('enable_post_data_reading', $exception->getMessage());
        }
    }

    public function testSymfonyRawMultipartEnforcesByteLimits(): void
    {
        $part = static fn (string $content): string => "--limit\r\nContent-Disposition: form-data; name=\"image\"; filename=\"image.png\"\r\nContent-Type: image/png\r\n\r\n"
            . $content . "\r\n--limit--\r\n";
        $body = $part('abc');
        $controller = $this->createController(
            FrameworkTarget::Symfony,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'multipart-anyof-single-or-array-file.yaml',
            api: 'Images',
            symfonyRawMultipart: true,
            rawMultipartMaxBytes: strlen($body) + 1,
            rawMultipartMaxFileBytes: 3,
        );
        $request = static fn (string $content): Request => Request::create(
            '/images',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=limit'],
            $content,
        );
        self::assertSame(204, $this->call($controller, 'editImages', '/images', $request($body))->getStatusCode());
        $atLimit = str_replace('filename="image.png"', 'filename="images.png"', $body);
        self::assertSame(strlen($body) + 1, strlen($atLimit));
        self::assertSame(204, $this->call($controller, 'editImages', '/images', $request($atLimit))->getStatusCode());
        $previous = $controller->calls['editImages'][0];
        foreach ([$part('abcd'), $body . 'xx'] as $tooLarge) {
            try {
                $this->call($controller, 'editImages', '/images', $request($tooLarge));
                self::fail('Oversized raw multipart input was accepted.');
            } catch (HttpExceptionInterface $exception) {
                self::assertSame(413, $exception->getStatusCode());
            }
            self::assertSame($previous, $controller->calls['editImages'][0]);
        }
    }

    #[DataProvider('nullableMultipartEnumFixtures')]
    public function testSymfonyNullableMultipartJsonEnum(string $fixture, bool $assumeJson): void
    {
        $controller = $this->createController(FrameworkTarget::Symfony, [], ValidationStrategy::NativeMethod, fixture: $fixture, api: 'Images', sentinel: true, assumeJsonMultipartNullableScalars: $assumeJson, strictEnumValues: $assumeJson);
        $file = tempnam(sys_get_temp_dir(), 'image-');
        self::assertNotFalse($file);
        file_put_contents($file, 'bytes');
        try {
            $request = static fn (array $fields): Request => Request::create(
                '/images',
                'POST',
                $fields,
                [],
                ['image' => new UploadedFile($file, 'image.png', 'image/png', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            foreach ([
                [[], ['image' => 'bytes']],
                [['response_format' => 'null'], ['image' => 'bytes', 'response_format' => null]],
                [['response_format' => '"url"'], ['image' => 'bytes', 'response_format' => 'url']],
                [['response_format' => '"b64_json"'], ['image' => 'bytes', 'response_format' => 'b64_json']],
            ] as [$fields, $expected]) {
                self::assertSame(204, $this->call($controller, 'createImage', '/images', $request($fields))->getStatusCode());
                self::assertSame($expected, $controller->calls['createImage'][0]->toRequestArray());
            }
            $lastBody = $controller->calls['createImage'][0];
            try {
                $this->call($controller, 'createImage', '/images', $request(['response_format' => '"invalid"']));
                self::fail('An invalid enum value was accepted.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
            }
            self::assertSame($lastBody, $controller->calls['createImage'][0]);
            try {
                $this->call($controller, 'createImage', '/images', $request(['response_format' => 'url']));
                self::fail('Malformed JSON was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('response_format', $exception->getMessage());
            }
            self::assertSame($lastBody, $controller->calls['createImage'][0]);
            foreach (['null' => null, '1' => 1, '10' => 10] as $wire => $n) {
                self::assertSame(204, $this->call($controller, 'createImage', '/images', $request(['n' => (string) $wire]))->getStatusCode());
                self::assertSame(['image' => 'bytes', 'n' => $n], $controller->calls['createImage'][0]->toRequestArray());
            }
            foreach (['0', '11'] as $wire) {
                try {
                    $this->call($controller, 'createImage', '/images', $request(['n' => $wire]));
                    self::fail('An out-of-range value was accepted.');
                } catch (UnprocessableEntityHttpException $exception) {
                    self::assertSame(422, $exception->getStatusCode());
                }
            }
            foreach (['null' => null, '"dall-e-2"' => 'dall-e-2', '"custom-model"' => 'custom-model'] as $wire => $model) {
                self::assertSame(204, $this->call($controller, 'createImage', '/images', $request(['model' => $wire]))->getStatusCode());
                self::assertSame(['image' => 'bytes', 'model' => $model], $controller->calls['createImage'][0]->toRequestArray());
            }
            if ($assumeJson) {
                foreach ([
                    ['frame_count', 'null', null],
                    ['frame_count', '2', 2],
                    ['complexity', 'null', null],
                    ['complexity', '"low"', 'low'],
                    ['stream', 'null', null],
                    ['stream', 'false', false],
                    ['stream', 'true', true],
                    ['output_format', 'null', null],
                    ['output_format', '"png"', 'png'],
                    ['partial_images', 'null', null],
                    ['partial_images', '3', 3],
                    ['background', 'null', null],
                    ['background', '"transparent"', 'transparent'],
                    ['quality', 'null', null],
                    ['quality', '"high"', 'high'],
                ] as [$name, $wire, $value]) {
                    self::assertSame(204, $this->call($controller, 'createImage', '/images', $request([$name => $wire]))->getStatusCode());
                    self::assertSame(['image' => 'bytes', $name => $value], $controller->calls['createImage'][0]->toRequestArray());
                }
                foreach ([['frame_count' => '1'], ['complexity' => '"invalid"'], ['output_format' => '"invalid"'], ['partial_images' => '4'], ['background' => '"invalid"'], ['quality' => '"invalid"']] as $invalid) {
                    try {
                        $this->call($controller, 'createImage', '/images', $request($invalid));
                        self::fail('An invalid referenced nullable scalar was accepted.');
                    } catch (BadRequestHttpException|UnprocessableEntityHttpException $exception) {
                        self::assertNotSame('', $exception->getMessage());
                    }
                }
            }
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('nullableMultipartScalarFrameworks')]
    public function testNullableMultipartJsonScalarsPreserveNullAndOmission(FrameworkTarget $framework, string $fixture): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: $fixture, api: 'Values', sentinel: true);
        $request = static fn (array $fields): Request => Request::create(
            '/values',
            'POST',
            ['marker' => 'present', ...$fields],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        self::assertSame(204, $this->call($controller, 'sendValues', '/values', $request([
            'text' => 'null', 'count' => 'null', 'amount' => 'null', 'enabled' => 'null',
        ]))->getStatusCode());
        self::assertSame(['marker' => 'present', 'text' => null, 'count' => null, 'amount' => null, 'enabled' => null], $controller->calls['sendValues'][0]->toRequestArray());
        self::assertSame(204, $this->call($controller, 'sendValues', '/values', $request([
            'text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false',
        ]))->getStatusCode());
        self::assertSame(['marker' => 'present', 'text' => 'null', 'count' => 0, 'amount' => 1.5, 'enabled' => false], $controller->calls['sendValues'][0]->toRequestArray());
        self::assertSame(204, $this->call($controller, 'sendValues', '/values', $request(['text' => '""', 'amount' => '1']))->getStatusCode());
        self::assertSame(['marker' => 'present', 'text' => '', 'amount' => 1.0], $controller->calls['sendValues'][0]->toRequestArray());
        self::assertSame(204, $this->call($controller, 'sendValues', '/values', $request([]))->getStatusCode());
        self::assertSame(['marker' => 'present'], $controller->calls['sendValues'][0]->toRequestArray());
        foreach ([
            ['text', 'plain'], ['text', '[]'], ['text', ['value']], ['count', '"1"'],
            ['count', '1.0'], ['amount', '1e500'], ['enabled', '1'], ['enabled', '"false"'],
        ] as [$name, $value]) {
            try {
                $this->call($controller, 'sendValues', '/values', $request([$name => $value]));
                self::fail('Invalid JSON scalar was accepted: ' . $name);
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }
    }

    #[DataProvider('nullableMultipartScalarFrameworks')]
    public function testNullableJsonScalarsWithJsonMultipartSelection(FrameworkTarget $framework, string $fixture): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: $fixture, api: 'Values', sentinel: true);
        $json = $this->jsonRequest('/both', 'POST', '{"marker":"present","text":null}');
        $multipart = Request::create(
            '/both',
            'POST',
            ['marker' => 'present', 'text' => 'null'],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        foreach ([$json, $multipart] as $request) {
            self::assertSame(204, $this->call($controller, 'sendEither', '/both', $request)->getStatusCode());
            self::assertSame(['marker' => 'present', 'text' => null], $controller->calls['sendEither'][0]->toRequestArray());
        }
    }

    #[DataProvider('nullableMultipartScalarFrameworks')]
    public function testRequiredNullableMultipartJsonScalars(FrameworkTarget $framework, string $fixture): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: $fixture, api: 'Values', sentinel: true);
        $nulls = ['text' => 'null', 'count' => 'null', 'amount' => 'null', 'enabled' => 'null'];
        $values = ['text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false'];
        $request = static fn (array $fields): Request => Request::create(
            '/required',
            'POST',
            $fields,
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        foreach ([
            [$nulls, ['text' => null, 'count' => null, 'amount' => null, 'enabled' => null]],
            [$values, ['text' => 'null', 'count' => 0, 'amount' => 1.5, 'enabled' => false]],
        ] as [$fields, $expected]) {
            self::assertSame(204, $this->call($controller, 'sendRequired', '/required', $request($fields))->getStatusCode());
            self::assertSame($expected, $controller->calls['sendRequired'][0]->toRequestArray());
        }
        foreach (array_keys($nulls) as $name) {
            $missing = $nulls;
            unset($missing[$name]);
            try {
                $this->call($controller, 'sendRequired', '/required', $request($missing));
                self::fail('A required multipart field was omitted: ' . $name);
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }
        foreach (['text' => '[]', 'count' => '"1"', 'amount' => '1e500', 'enabled' => '1'] as $name => $invalid) {
            try {
                $this->call($controller, 'sendRequired', '/required', $request([...$nulls, $name => $invalid]));
                self::fail('An invalid multipart field was accepted: ' . $name);
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testDistinctJsonMultipartRequestSelection(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'distinct-json-multipart.yaml', api: 'Videos', sentinel: true);
        $file = tempnam(sys_get_temp_dir(), 'distinct-upload-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFF");
        try {
            foreach (['/videos' => 'createVideo', '/required' => 'createRequired'] as $path => $method) {
                $json = $this->jsonRequest($path, 'POST', '{"id":"video-1"}');
                self::assertSame(204, $this->call($controller, $method, $path, $json)->getStatusCode());
                self::assertSame($this->namespace . '\\Model\\VideoReference', $controller->calls[$method][0]::class);
                self::assertSame(['id' => 'video-1'], $controller->calls[$method][0]->toRequestArray());
                $multipart = Request::create(
                    $path,
                    'POST',
                    ['caption' => 'ok'],
                    [],
                    ['file' => new UploadedFile($file, 'video.bin', 'application/octet-stream', null, true)],
                    ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
                );
                self::assertSame(204, $this->call($controller, $method, $path, $multipart)->getStatusCode());
                self::assertSame($this->namespace . '\\Model\\VideoUpload', $controller->calls[$method][0]::class);
                self::assertSame(['file' => "\x00\xFF", 'caption' => 'ok'], $controller->calls[$method][0]->toRequestArray());
            }
            $unknown = Request::create(
                '/required',
                'POST',
                ['unknown' => 'x'],
                [],
                ['file' => new UploadedFile($file, 'video.bin', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'createRequired', '/required', $unknown);
                self::fail('An unknown multipart field was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
            $unknownFile = Request::create('/required', 'POST', [], [], [
                'file' => new UploadedFile($file, 'video.bin', 'application/octet-stream', null, true),
                'unknown' => new UploadedFile($file, 'extra.bin', 'application/octet-stream', null, true),
            ], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
            try {
                $this->call($controller, 'createRequired', '/required', $unknownFile);
                self::fail('An unknown multipart upload was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        } finally {
            unlink($file);
        }
        $empty = Request::create('/videos', 'POST');
        $empty->headers->remove('Content-Type');
        self::assertSame(204, $this->call($controller, 'createVideo', '/videos', $empty)->getStatusCode());
        self::assertNull($controller->calls['createVideo'][0]);
        foreach (['/empty' => 'createEmpty', '/empty-required' => 'createEmptyRequired'] as $path => $method) {
            self::assertSame(204, $this->call($controller, $method, $path, $this->jsonRequest($path, 'POST', '{}'))->getStatusCode());
            self::assertSame($this->namespace . '\\Model\\EmptyReference', $controller->calls[$method][0]::class);
            self::assertSame([], $controller->calls[$method][0]->toRequestArray());
            $multipart = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
            self::assertSame(204, $this->call($controller, $method, $path, $multipart)->getStatusCode());
            self::assertSame($this->namespace . '\\Model\\EmptyUpload', $controller->calls[$method][0]::class);
            self::assertSame([], $controller->calls[$method][0]->toRequestArray());
        }
        $emptyRequest = Request::create('/empty', 'POST');
        $emptyRequest->headers->remove('Content-Type');
        self::assertSame(204, $this->call($controller, 'createEmpty', '/empty', $emptyRequest)->getStatusCode());
        self::assertNull($controller->calls['createEmpty'][0]);
        $missingType = Request::create('/required', 'POST', [], [], [], [], '{"id":"video-1"}');
        $missingType->headers->remove('Content-Type');
        foreach ([
            $missingType,
            $this->jsonRequest('/required', 'POST', '[]'),
            $this->jsonRequest('/required', 'POST', '{}'),
            $this->jsonRequest('/required', 'POST', '{"id":"video-1","unknown":{}}'),
            Request::create('/required', 'POST', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/required', 'POST', ['unknown' => 'x'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/required', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'data'),
        ] as $invalid) {
            try {
                $this->call($controller, 'createRequired', '/required', $invalid);
                self::fail('Malformed request accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        try {
            $this->call($controller, 'createRequired', '/required', $this->jsonRequest('/required', 'POST', '{"id":"x"}'));
            self::fail('Invalid JSON model accepted.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    public function testSymfonyMultipartBinaryOrObjectPartIsParsedByRepresentation(): void
    {
        $controller = $this->createController(
            FrameworkTarget::Symfony,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'multipart-binary-object-choice.yaml',
            api: 'Videos',
            sentinel: true,
        );
        $json = $this->jsonRequest('/videos', 'POST', '{"prompt":"A sample video","input_reference":{"file_id":"image-123"},"custom":{"preserved":true}}');
        self::assertSame(204, $this->call($controller, 'createVideo', '/videos', $json)->getStatusCode());
        self::assertSame(
            ['custom' => ['preserved' => true], 'prompt' => 'A sample video', 'input_reference' => ['file_id' => 'image-123']],
            $controller->calls['createVideo'][0]->toRequestArray(),
        );

        $objectPart = Request::create(
            '/videos',
            'POST',
            ['prompt' => 'A sample video', 'input_reference' => '{"file_id":"image-123"}', 'custom' => 'extra'],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        self::assertSame(204, $this->call($controller, 'createVideo', '/videos', $objectPart)->getStatusCode());
        self::assertSame(
            ['custom' => 'extra', 'prompt' => 'A sample video', 'input_reference' => ['file_id' => 'image-123']],
            $controller->calls['createVideo'][0]->toRequestArray(),
        );

        $file = tempnam(sys_get_temp_dir(), 'video-reference-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFimage-bytes");
        try {
            $filePart = Request::create(
                '/videos',
                'POST',
                ['prompt' => 'A sample video'],
                [],
                ['input_reference' => new UploadedFile($file, 'reference.png', 'image/png', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            self::assertSame(204, $this->call($controller, 'createVideo', '/videos', $filePart)->getStatusCode());
            self::assertSame(
                ['prompt' => 'A sample video', 'input_reference' => "\x00\xFFimage-bytes"],
                $controller->calls['createVideo'][0]->toRequestArray(),
            );
            $lastValidCall = $controller->calls['createVideo'];
            $ambiguousPart = Request::create(
                '/videos',
                'POST',
                ['prompt' => 'A sample video', 'input_reference' => '{"file_id":"image-123"}'],
                [],
                ['input_reference' => new UploadedFile($file, 'reference.png', 'image/png', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'createVideo', '/videos', $ambiguousPart);
                self::fail('A multipart field with both alternatives was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('input_reference', $exception->getMessage());
                self::assertSame($lastValidCall, $controller->calls['createVideo']);
            }
            $failedUpload = Request::create(
                '/videos',
                'POST',
                ['prompt' => 'A sample video'],
                [],
                ['input_reference' => new UploadedFile($file, 'reference.png', 'image/png', UPLOAD_ERR_PARTIAL, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'createVideo', '/videos', $failedUpload);
                self::fail('A failed upload was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        } finally {
            unlink($file);
        }

        foreach (['not-json', '[]', 'null', '"image-123"', ['file_id' => 'image-123']] as $invalid) {
            $invalidPart = Request::create(
                '/videos',
                'POST',
                ['prompt' => 'A sample video', 'input_reference' => $invalid],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'createVideo', '/videos', $invalidPart);
                self::fail('An invalid multipart object alternative was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testDiscriminatedMultipartUnionAndDistinctJsonRequestSelection(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'discriminated-json-multipart.yaml',
            api: 'Voices',
            sentinel: true,
        );
        $json = $this->jsonRequest(
            '/voices',
            'POST',
            '{"type":"prompt","name":"Warm narrator","prompt":"A calm voice.","model":"auto"}',
        );
        self::assertSame(204, $this->call($controller, 'createVoice', '/voices', $json)->getStatusCode());
        self::assertSame($this->namespace . '\\Model\\VoicePrompt', $controller->calls['createVoice'][0]::class);
        self::assertSame('auto', $controller->calls['createVoice'][0]->model);

        $multipartPrompt = Request::create('/voices', 'POST', [
            'type' => 'prompt',
            'name' => 'Warm narrator',
            'prompt' => 'A calm voice.',
            'model' => 'auto',
        ], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
        self::assertSame(204, $this->call($controller, 'createVoice', '/voices', $multipartPrompt)->getStatusCode());
        self::assertSame($this->namespace . '\\Model\\VoiceFromPrompt', $controller->calls['createVoice'][0]::class);
        self::assertSame('prompt', $controller->calls['createVoice'][0]->type);

        $file = tempnam(sys_get_temp_dir(), 'voice-sample-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFaudio");
        try {
            $multipartConsent = Request::create('/voices', 'POST', [
                'name' => 'Warm narrator',
                'consent' => 'consent-1',
            ], [], [
                'audio_sample' => new UploadedFile($file, 'sample.wav', 'audio/wav', null, true),
            ], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
            self::assertSame(204, $this->call($controller, 'createVoice', '/voices', $multipartConsent)->getStatusCode());
            self::assertSame($this->namespace . '\\Model\\VoiceFromConsent', $controller->calls['createVoice'][0]::class);
            self::assertSame('audio_sample', $controller->calls['createVoice'][0]->type);
            self::assertSame("\x00\xFFaudio", $controller->calls['createVoice'][0]->toRequestArray()['audio_sample']);
            self::assertSame('consent-1', $controller->calls['createVoice'][0]->toRequestArray()['consent']);
        } finally {
            unlink($file);
        }

        $invalid = Request::create('/voices', 'POST', [
            'type' => 'audio_sample',
            'name' => 'Warm narrator',
        ], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
        try {
            $this->call($controller, 'createVoice', '/voices', $invalid);
            self::fail('A multipart body missing required branch fields was accepted.');
        } catch (BadRequestHttpException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    #[DataProvider('frameworks')]
    public function testSdpAndMultipartRequestSelection(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-sdp-selection.yaml', api: 'Calls', sentinel: true);
        foreach (['/calls' => 'createCall', '/reverse' => 'createReverse'] as $path => $method) {
            $raw = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/sdp'], "v=0\r\n");
            self::assertSame(204, $this->call($controller, $method, $path, $raw)->getStatusCode());
            self::assertSame("v=0\r\n", $controller->calls[$method][0]);
            $multipart = Request::create($path, 'POST', [
                'sdp' => "v=0\r\n", 'session' => '{"model":"gpt"}', 'composed' => '{"model":"gpt"}',
                'open' => '{"model":"gpt","extra":{"nested":{}}}',
            ], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
            self::assertSame(204, $this->call($controller, $method, $path, $multipart)->getStatusCode());
            $request = $controller->calls[$method][0];
            self::assertSame('{"extra":{"nested":{}},"model":"gpt"}', json_encode($request->open->toRequestJsonValue(), JSON_THROW_ON_ERROR));
            $values = $request->toRequestArray();
            unset($values['open']);
            self::assertSame(['sdp' => "v=0\r\n", 'session' => ['model' => 'gpt'], 'composed' => ['model' => 'gpt']], $values);
        }
        $file = tempnam(sys_get_temp_dir(), 'sdp-upload-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFF");
        try {
            $upload = Request::create(
                '/calls',
                'POST',
                ['sdp' => 'offer'],
                [],
                ['file' => new UploadedFile($file, 'input.bin', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            self::assertSame(204, $this->call($controller, 'createCall', '/calls', $upload)->getStatusCode());
            self::assertSame(['sdp' => 'offer', 'file' => "\x00\xFF"], $controller->calls['createCall'][0]->toRequestArray());
        } finally {
            unlink($file);
        }
        self::assertSame(204, $this->call($controller, 'createCall', '/calls', Request::create(
            '/calls',
            'POST',
            ['sdp' => 'offer', 'composed' => '{}'],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        ))->getStatusCode());
        self::assertSame(['sdp' => 'offer', 'composed' => []], $controller->calls['createCall'][0]->toRequestArray());
        $missingType = Request::create('/calls', 'POST', [], [], [], [], 'offer');
        $missingType->headers->remove('Content-Type');
        foreach ([
            $missingType,
            Request::create('/calls', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'offer'),
            Request::create('/calls', 'POST', ['session' => '{"model":"gpt"}'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/calls', 'POST', ['sdp' => 'offer', 'session' => '[]'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/calls', 'POST', ['sdp' => 'offer', 'composed' => '[]'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/calls', 'POST', ['sdp' => 'offer', 'composed' => 'null'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/calls', 'POST', ['sdp' => 'offer', 'composed' => '{"unknown":1}'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
            Request::create('/calls', 'POST', ['sdp' => 'offer', 'open' => '{"extra":{}}'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']),
        ] as $invalid) {
            try {
                $this->call($controller, 'createCall', '/calls', $invalid);
                self::fail('Invalid request was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
            self::assertSame(204, $this->call($controller, 'createCall', '/calls', Request::create(
                '/calls',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/sdp'],
                '',
            ))->getStatusCode());
            self::assertSame('', $controller->calls['createCall'][0]);
            self::assertSame(204, $this->call($controller, 'createEmpty', '/empty', Request::create(
                '/empty',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ))->getStatusCode());
            self::assertSame([], $controller->calls['createEmpty'][0]->toRequestArray());
        }
        try {
            $this->call($controller, 'createCall', '/calls', Request::create(
                '/calls',
                'POST',
                ['sdp' => 'offer', 'session' => '{"model":"x"}'],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            self::fail('Invalid session was accepted.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
        try {
            $this->call($controller, 'createCall', '/calls', Request::create(
                '/calls',
                'POST',
                ['sdp' => 'offer', 'composed' => '{"model":"x"}'],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            self::fail('An invalid composed session was accepted.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    #[DataProvider('openApiVersionFrameworks')]
    public function testNullableMultipartJsonStringBounds(FrameworkTarget $framework, string $versionSuffix): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-nullable-json-string-bounds' . $versionSuffix . '.yaml', api: 'Values', sentinel: true);
        $request = static fn (array $fields): Request => Request::create(
            '/values',
            'POST',
            $fields,
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        $accent = "\u{00E9}";
        foreach ([
            [['label' => 'null', 'text' => 'null'], ['label' => null, 'text' => null]],
            [['label' => 'null'], ['label' => null]],
            [['label' => '"ab"', 'text' => '"x"'], ['label' => 'ab', 'text' => 'x']],
            [['label' => '"\\u00e9ab"', 'text' => '"\\u00e9x"'], ['label' => $accent . 'ab', 'text' => $accent . 'x']],
            [['label' => '"  "'], ['label' => '  ']],
        ] as [$fields, $expected]) {
            self::assertSame(204, $this->call($controller, 'sendValues', '/values', $request($fields))->getStatusCode());
            self::assertSame($expected, $controller->calls['sendValues'][0]->toRequestArray());
        }
        foreach ([['label' => '"a"'], ['label' => '"abcd"'], ['label' => '"ab"', 'text' => '""'], ['label' => '"ab"', 'text' => '"xyz"']] as $fields) {
            try {
                $this->call($controller, 'sendValues', '/values', $request($fields));
                self::fail('An out-of-range string was accepted.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
            }
        }
        foreach ([[], ['label' => '[]'], ['label' => '"ab"', 'text' => '1']] as $fields) {
            try {
                $this->call($controller, 'sendValues', '/values', $request($fields));
                self::fail('A malformed request was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $json = $this->jsonRequest('/both', 'POST', '{"label":null,"text":"\\u00e9"}');
        $multipart = Request::create('/both', 'POST', ['label' => 'null', 'text' => '"\\u00e9"'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
        foreach ([$json, $multipart] as $selectedRequest) {
            self::assertSame(204, $this->call($controller, 'sendEither', '/both', $selectedRequest)->getStatusCode());
            self::assertSame(['label' => null, 'text' => $accent], $controller->calls['sendEither'][0]->toRequestArray());
        }
        try {
            $this->call($controller, 'sendEither', '/both', $this->jsonRequest('/both', 'POST', '{"label":"x"}'));
            self::fail('An out-of-range JSON request was accepted.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    #[DataProvider('openApiVersionFrameworks')]
    public function testNullableMultipartJsonNumericBounds(FrameworkTarget $framework, string $versionSuffix): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-nullable-json-bounds' . $versionSuffix . '.yaml', api: 'Values', sentinel: true);
        $request = static fn (array $fields): Request => Request::create(
            '/values',
            'POST',
            ['marker' => 'present', ...$fields],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        foreach ([
            [['count' => 'null', 'amount' => 'null'], ['marker' => 'present', 'count' => null, 'amount' => null]],
            [['count' => '0', 'amount' => '-1'], ['marker' => 'present', 'count' => 0, 'amount' => -1.0]],
            [['count' => '2', 'amount' => '1'], ['marker' => 'present', 'count' => 2, 'amount' => 1.0]],
            [['count' => '1'], ['marker' => 'present', 'count' => 1]],
        ] as [$fields, $expected]) {
            self::assertSame(204, $this->call($controller, 'sendValues', '/values', $request($fields))->getStatusCode());
            self::assertSame($expected, $controller->calls['sendValues'][0]->toRequestArray());
        }
        foreach ([['count' => '-1'], ['count' => '3'], ['count' => '1', 'amount' => '-1.1'], ['count' => '1', 'amount' => '1.1']] as $invalid) {
            try {
                $this->call($controller, 'sendValues', '/values', $request($invalid));
                self::fail('An out-of-range value was accepted.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
            }
        }
        $json = $this->jsonRequest('/both', 'POST', '{"marker":"present","count":2,"amount":null}');
        $multipart = Request::create('/both', 'POST', ['marker' => 'present', 'count' => '2', 'amount' => 'null'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
        foreach ([$json, $multipart] as $selectedRequest) {
            self::assertSame(204, $this->call($controller, 'sendEither', '/both', $selectedRequest)->getStatusCode());
            self::assertSame(['marker' => 'present', 'count' => 2, 'amount' => null], $controller->calls['sendEither'][0]->toRequestArray());
        }
        try {
            $this->call($controller, 'sendEither', '/both', $this->jsonRequest('/both', 'POST', '{"marker":"present","count":3}'));
            self::fail('An out-of-range JSON request was accepted.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    #[DataProvider('frameworks')]
    #[DataProvider('composedOpenObjectFrameworks')]
    public function testOpenAiFileUploadJsonPartWithDefaultPresence(FrameworkTarget $framework, string $fixture = 'openai-files-multipart.yaml'): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: $fixture, api: 'Files');
        $file = tempnam(sys_get_temp_dir(), 'openapi-file-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFfile");
        try {
            $request = static fn (array $fields): Request => Request::create(
                '/files',
                'POST',
                $fields,
                [],
                ['file' => new UploadedFile($file, 'input.jsonl', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            $policy = '{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}';
            self::assertSame(204, $this->call($controller, 'createFile', '/files', $request(['purpose' => 'batch', 'expires_after' => $policy]))->getStatusCode());
            $body = $controller->calls['createFile'][0];
            self::assertSame("\x00\xFFfile", $body->file);
            self::assertSame('{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}', json_encode($body->expiresAfter->toRequestArray(), JSON_THROW_ON_ERROR));
            self::assertSame(204, $this->call($controller, 'createFile', '/files', $request(['purpose' => 'batch']))->getStatusCode());
            self::assertNull($controller->calls['createFile'][0]->expiresAfter);
            foreach (['[]', 'null', '{}', '{"anchor":"created_at"}', '{"anchor":"created_at","seconds":null}'] as $invalid) {
                try {
                    $this->call($controller, 'createFile', '/files', $request(['purpose' => 'batch', 'expires_after' => $invalid]));
                    self::fail('Invalid expiration policy must be rejected.');
                } catch (BadRequestHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            try {
                $this->call($controller, 'createFile', '/files', $request(['purpose' => 'batch', 'expires_after' => '{"anchor":"created_at","seconds":1}']));
                self::fail('Out-of-range expiration must be rejected.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
            }
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('multipartOpenObjectFrameworks')]
    #[DataProvider('composedOpenObjectFrameworkStrategies')]
    public function testMultipartOpenJsonObjectWithoutNativeValidation(FrameworkTarget $framework, ValidationStrategy $strategy, string $fixture = 'openai-files-multipart.yaml'): void
    {
        $controller = $this->createController($framework, [], $strategy, fixture: $fixture, api: 'Files');
        $file = tempnam(sys_get_temp_dir(), 'openapi-file-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFfile");
        if ($strategy === ValidationStrategy::LaravelValidation) {
            $container = new Container();
            $container->instance('validator', new ValidationFactory(new Translator(new ArrayLoader(), 'en')));
            Facade::setFacadeApplication($container);
        }
        try {
            $request = static fn (string $policy): Request => Request::create(
                '/files',
                'POST',
                ['purpose' => 'batch', 'expires_after' => $policy],
                [],
                ['file' => new UploadedFile($file, 'input.jsonl', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            $policy = '{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}';
            self::assertSame(204, $this->call($controller, 'createFile', '/files', $request($policy))->getStatusCode());
            $body = $controller->calls['createFile'][0];
            self::assertSame("\x00\xFFfile", $body->file);
            self::assertSame('{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}', json_encode($body->expiresAfter->toRequestJsonValue(), JSON_THROW_ON_ERROR));
            foreach (['[]', 'null', '{}', '{"anchor":"created_at"}', '{"anchor":"created_at","seconds":null}'] as $invalid) {
                try {
                    $this->call($controller, 'createFile', '/files', $request($invalid));
                    self::fail('A malformed JSON object part was accepted.');
                } catch (BadRequestHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            if ($strategy === ValidationStrategy::SymfonyConstraints) {
                try {
                    $this->call($controller, 'createFile', '/files', $request('{"anchor":"created_at","seconds":1}'));
                    self::fail('An out-of-range JSON object part was accepted.');
                } catch (UnprocessableEntityHttpException $exception) {
                    self::assertSame(422, $exception->getStatusCode());
                }
            }
            if ($strategy === ValidationStrategy::LaravelValidation) {
                try {
                    $this->call($controller, 'createFile', '/files', $request('{"anchor":"created_at","seconds":1}'));
                    self::fail('An out-of-range JSON object part was accepted.');
                } catch (ValidationException $exception) {
                    self::assertSame(422, $exception->status);
                }
            }
        } finally {
            unlink($file);
            if ($strategy === ValidationStrategy::LaravelValidation) {
                Facade::clearResolvedInstances();
                Facade::setFacadeApplication(null);
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipartScalarFieldsAreParsed(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-scalar-fields.yaml', api: 'Audio');
        $file = tempnam(sys_get_temp_dir(), 'openapi-audio-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFaudio");
        try {
            $response = $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                '/audio/translations',
                'POST',
                ['model' => 'custom-whisper', 'prompt' => 'hello', 'response_format' => 'text', 'temperature' => '0.5', 'count' => '7', 'enabled' => 'false', 'weights' => ['1.5', '2.5']],
                [],
                ['file' => new UploadedFile($file, 'audio.mp3', 'audio/mpeg', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            $body = $controller->calls['createTranslation'][0];
            $minimal = $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                '/audio/translations',
                'POST',
                ['model' => 'whisper-1'],
                [],
                ['file' => new UploadedFile($file, 'audio.mp3', 'audio/mpeg', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            $minimalBody = $controller->calls['createTranslation'][0];
            $empty = $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                '/audio/translations',
                'POST',
                ['model' => ''],
                [],
                ['file' => new UploadedFile($file, 'audio.mp3', 'audio/mpeg', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            self::assertSame('', $controller->calls['createTranslation'][0]->model);
        } finally {
            unlink($file);
        }

        self::assertSame(204, $response->getStatusCode());
        self::assertSame("\x00\xFFaudio", $body->file);
        self::assertSame('custom-whisper', $body->model);
        self::assertSame('text', $body->responseFormat);
        self::assertSame(0.5, $body->temperature);
        self::assertSame(7, $body->count);
        self::assertFalse($body->enabled);
        self::assertSame([1.5, 2.5], $body->weights);
        self::assertSame(204, $minimal->getStatusCode());
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('whisper-1', $minimalBody->model);
        self::assertSame('json', $minimalBody->responseFormat);
        self::assertSame(0.0, $minimalBody->temperature);
        self::assertNull($minimalBody->weights);

        foreach (['temperature' => 'not-a-number', 'count' => '1.5', 'enabled' => 'maybe', 'weights' => ['1.5', 'bad']] as $name => $value) {
            try {
                $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                    '/audio/translations',
                    'POST',
                    ['model' => 'whisper-1', $name => $value],
                    [],
                    [],
                    ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
                ));
                self::fail('Invalid multipart scalar was accepted: ' . $name);
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }
        foreach (['1.5', [], ['first' => '1.5']] as $invalidWeights) {
            try {
                $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                    '/audio/translations',
                    'POST',
                    ['model' => 'whisper-1', 'weights' => $invalidWeights],
                    [],
                    [],
                    ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
                ));
                self::fail('Invalid multipart scalar array was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('weights', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testJsonAndMultipartRequestsSelectParser(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'json-multipart-request.yaml', api: 'Containers');
        $path = '/containers/c1/files';
        $response = $this->call($controller, 'createContainerFile', '/containers/{container_id}/files', Request::create(
            $path,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"file_id":"file-1"}',
        ));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('file-1', $controller->calls['createContainerFile'][1]->fileId);
        $empty = $this->call($controller, 'createContainerFile', '/containers/{container_id}/files', Request::create(
            $path,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        ));
        self::assertSame(204, $empty->getStatusCode());
        self::assertNull($controller->calls['createContainerFile'][1]->fileId);
        $optionalRequest = Request::create('/optional', 'POST');
        $optionalRequest->headers->remove('Content-Type');
        self::assertSame(204, $this->call($controller, 'optionalUpload', '/optional', $optionalRequest)->getStatusCode());
        self::assertNull($controller->calls['optionalUpload'][0]);
        foreach ([
            ['createContainerFile', '/containers/{container_id}/files', $path],
            ['optionalUpload', '/optional', '/optional'],
        ] as [$operation, $route, $requestPath]) {
            $missingContentType = Request::create($requestPath, 'POST', [], [], [], [], '{"file_id":"file-1"}');
            $missingContentType->headers->remove('Content-Type');
            try {
                $this->call($controller, $operation, $route, $missingContentType);
                self::fail('Expected a non-empty request without Content-Type to be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
        self::assertSame(204, $this->call($controller, 'optionalUpload', '/optional', Request::create(
            '/optional',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        ))->getStatusCode());
        self::assertNotNull($controller->calls['optionalUpload'][0]);
        try {
            $this->call($controller, 'requiredUpload', '/required', Request::create(
                '/required',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            self::fail('Expected required multipart field to be rejected.');
        } catch (BadRequestHttpException $exception) {
            self::assertStringContainsString('file_id', $exception->getMessage());
        }

        $file = tempnam(sys_get_temp_dir(), 'openapi-upload-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFdata");
        try {
            $response = $this->call($controller, 'createContainerFile', '/containers/{container_id}/files', Request::create(
                $path,
                'POST',
                [],
                [],
                ['file' => new UploadedFile($file, 'data.bin', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            self::assertSame(204, $response->getStatusCode());
            self::assertSame("\x00\xFFdata", $controller->calls['createContainerFile'][1]->file);
        } finally {
            unlink($file);
        }

        foreach ([['text/plain', '{}'], ['application/json', '[]'], ['application/json', '{'], ['', '{}']] as [$type, $content]) {
            try {
                $this->call($controller, 'createContainerFile', '/containers/{container_id}/files', Request::create(
                    $path,
                    'POST',
                    [],
                    [],
                    [],
                    ['CONTENT_TYPE' => $type],
                    $content,
                ));
                self::fail('Expected invalid request to be rejected.');
            } catch (BadRequestHttpException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipartFileArraysAreParsed(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-file-array.yaml', api: 'Files');
        $first = tempnam(sys_get_temp_dir(), 'openapi-first-');
        $second = tempnam(sys_get_temp_dir(), 'openapi-second-');
        self::assertNotFalse($first);
        self::assertNotFalse($second);
        file_put_contents($first, "\x00\xFFfirst");
        file_put_contents($second, 'second');
        try {
            $files = [
                new UploadedFile($first, 'first.bin', 'application/octet-stream', UPLOAD_ERR_OK, true),
                new UploadedFile($second, 'second.txt', 'text/plain', UPLOAD_ERR_OK, true),
            ];
            $request = Request::create('/uploads', 'POST', ['label' => 'batch'], [], ['files' => $files], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
            self::assertSame(204, $this->call($controller, 'uploadFiles', '/uploads', $request)->getStatusCode());
            self::assertSame(["\x00\xFFfirst", 'second'], $controller->calls['uploadFiles'][0]->files);
            $bad = Request::create('/uploads', 'POST', ['files' => ['not an upload']], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test']);
            try {
                $this->call($controller, 'uploadFiles', '/uploads', $bad);
                self::fail('Expected invalid file list to be rejected.');
            } catch (BadRequestHttpException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        } finally {
            unlink($first);
            unlink($second);
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipartSingleOrArrayBinaryChoiceIsParsed(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-single-or-array-file.yaml', api: 'Skills');
        $bodyClass = $this->namespace . '\\Model\\CreateSkillBody';
        self::assertSame("\x00\xFFarchive", $bodyClass::fromRequestArray(['files' => "\x00\xFFarchive"])->files);
        $first = tempnam(sys_get_temp_dir(), 'openapi-skill-first-');
        $second = tempnam(sys_get_temp_dir(), 'openapi-skill-second-');
        self::assertNotFalse($first);
        self::assertNotFalse($second);
        file_put_contents($first, "\x00\xFFfirst");
        file_put_contents($second, "\x00\xFFsecond");
        try {
            $multipleFiles = [
                new UploadedFile($first, 'first.txt', 'text/plain', UPLOAD_ERR_OK, true),
                new UploadedFile($second, 'second.txt', 'text/plain', UPLOAD_ERR_OK, true),
            ];
            $request = Request::create(
                '/skills',
                'POST',
                ['label' => 'directory'],
                [],
                ['files' => $multipleFiles],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            self::assertSame(204, $this->call($controller, 'createSkill', '/skills', $request)->getStatusCode());
            self::assertSame(["\x00\xFFfirst", "\x00\xFFsecond"], $controller->calls['createSkill'][0]->files);
            $lastValidCall = $controller->calls['createSkill'];
            $request->request->set('files', [2 => 'unexpected']);
            try {
                $this->call($controller, 'createSkill', '/skills', $request);
                self::fail('A multipart file list with a form value was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('files', $exception->getMessage());
                self::assertSame($lastValidCall, $controller->calls['createSkill']);
            }

            $singleFile = new UploadedFile($first, 'skill.zip', 'application/zip', UPLOAD_ERR_OK, true);
            $request = Request::create(
                '/skills',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            $request->files->set('files', $singleFile);
            self::assertSame(204, $this->call($controller, 'createSkill', '/skills', $request)->getStatusCode());
            self::assertSame("\x00\xFFfirst", $controller->calls['createSkill'][0]->files);
            $lastValidCall = $controller->calls['createSkill'];

            $request->request->set('files', 'unexpected');
            try {
                $this->call($controller, 'createSkill', '/skills', $request);
                self::fail('A multipart field with both a form value and a file was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('files', $exception->getMessage());
                self::assertSame($lastValidCall, $controller->calls['createSkill']);
            }

            $request = Request::create(
                '/skills',
                'POST',
                ['label' => 'missing'],
                [],
                [],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'createSkill', '/skills', $request);
                self::fail('A multipart body missing its required file field was accepted.');
            } catch (BadRequestHttpException) {
                self::assertSame($lastValidCall, $controller->calls['createSkill']);
            }

            self::assertSame(
                204,
                $this->call(
                    $controller,
                    'createSkill',
                    '/skills',
                    $this->jsonRequest('/skills', 'POST', '{"files":[]}'),
                )->getStatusCode(),
            );
            self::assertSame([], $controller->calls['createSkill'][0]->files);
        } finally {
            unlink($first);
            unlink($second);
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipartRejectsMissingRequiredFields(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'request-representations.yaml');
        $request = Request::create(
            '/uploads',
            'POST',
            ['purpose' => 'fine-tune'],
            [],
            [],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        );
        try {
            $this->call($controller, 'uploadMultipart', '/uploads', $request);
            self::fail('A multipart body missing its required file was accepted.');
        } catch (BadRequestHttpException $exception) {
            self::assertStringContainsString('file', $exception->getMessage());
        }
        self::assertArrayNotHasKey('uploadMultipart', $controller->calls);
        $file = tempnam(sys_get_temp_dir(), 'openapi-required-upload-');
        self::assertNotFalse($file);
        try {
            $request = Request::create(
                '/uploads',
                'POST',
                [],
                [],
                ['file' => new UploadedFile($file, 'empty.pdf', 'application/pdf', UPLOAD_ERR_OK, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'uploadMultipart', '/uploads', $request);
                self::fail('A multipart body missing its required text field was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('purpose', $exception->getMessage());
            }
            self::assertArrayNotHasKey('uploadMultipart', $controller->calls);

            $request = Request::create(
                '/uploads',
                'POST',
                ['purpose' => ''],
                [],
                ['file' => new UploadedFile($file, 'empty.pdf', 'application/pdf', UPLOAD_ERR_OK, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            self::assertSame(204, $this->call($controller, 'uploadMultipart', '/uploads', $request)->getStatusCode());
            self::assertSame('', $controller->calls['uploadMultipart'][0]->file);
            self::assertSame('', $controller->calls['uploadMultipart'][0]->purpose);
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipartRejectsFailedUploadsEvenWhenTemporaryFileIsReadable(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'request-representations.yaml');
        $file = tempnam(sys_get_temp_dir(), 'openapi-failed-upload-');
        self::assertNotFalse($file);
        file_put_contents($file, 'partial upload');
        try {
            $request = Request::create(
                '/uploads',
                'POST',
                ['purpose' => 'fine-tune'],
                [],
                ['file' => new UploadedFile($file, 'source.pdf', 'application/pdf', UPLOAD_ERR_PARTIAL, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            try {
                $this->call($controller, 'uploadMultipart', '/uploads', $request);
                self::fail('A failed upload was accepted.');
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString('Unable to read uploaded request file.', $exception->getMessage());
            }
            self::assertArrayNotHasKey('uploadMultipart', $controller->calls);
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('frameworks')]
    public function testRawAndMultipartRequestBodiesAreParsed(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'request-representations.yaml');

        $markdown = "# Raw markdown\n\x00";
        $response = $this->call($controller, 'uploadRawMarkdown', '/markdown', Request::create(
            '/markdown',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/markdown'],
            $markdown,
        ));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame($markdown, $controller->calls['uploadRawMarkdown'][0]);

        $binary = "\x00\xFF\x10\x80";
        $response = $this->call($controller, 'uploadBinary', '/binary', Request::create(
            '/binary',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/octet-stream'],
            $binary,
        ));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame($binary, $controller->calls['uploadBinary'][0]);

        $temporaryFile = tempnam(sys_get_temp_dir(), 'openapi-upload-');
        self::assertNotFalse($temporaryFile);
        file_put_contents($temporaryFile, $binary);
        try {
            $response = $this->call($controller, 'uploadMultipart', '/uploads', Request::create(
                '/uploads',
                'POST',
                ['purpose' => 'fine-tune', 'labels' => ['training', 'private']],
                [],
                ['file' => new UploadedFile($temporaryFile, 'source.pdf', 'application/pdf', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test-boundary'],
            ));
        } finally {
            unlink($temporaryFile);
        }

        self::assertSame(204, $response->getStatusCode());
        $body = $controller->calls['uploadMultipart'][0];
        self::assertInstanceOf($this->namespace . '\\Model\\MultipartUpload', $body);
        self::assertSame($binary, $body->file);
        self::assertSame('fine-tune', $body->purpose);
        self::assertSame(['training', 'private'], $body->labels);
    }

    #[DataProvider('frameworks')]
    public function testUrlEncodedRequestBodiesAreParsedAndTyped(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'request-representations.yaml');
        $response = $this->call($controller, 'createFormPayload', '/form', Request::create(
            '/form',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            'title=hello+world%26%2B%3D&count=7&enabled=false&rating=1.5&tags=red+blue&tags=green%26gold',
        ));

        self::assertSame(204, $response->getStatusCode());
        $body = $controller->calls['createFormPayload'][0];
        self::assertInstanceOf($this->namespace . '\\Model\\FormPayload', $body);
        self::assertSame('hello world&+=', $body->title);
        self::assertSame(7, $body->count);
        self::assertFalse($body->enabled);
        self::assertSame(1.5, $body->rating);
        self::assertSame(['red blue', 'green&gold'], $body->tags);

        try {
            $this->call($controller, 'createFormPayload', '/form', Request::create(
                '/form',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
                'title=hello&count=invalid&enabled=true&rating=1.5&tags=one',
            ));
            self::fail('Invalid typed form values should be rejected.');
        } catch (BadRequestHttpException) {
            self::assertTrue(true);
        }
    }

    #[DataProvider('frameworks')]
    public function testGitHubRawMarkdownRequestMediaTypes(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'github-markdown-raw.yaml', api: 'Markdown');
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $body = "# Hello **world**\n\x00";

        foreach (['text/plain', 'text/x-markdown'] as $mediaType) {
            $request = Request::create('/markdown/raw', 'POST', [], [], [], ['CONTENT_TYPE' => $mediaType], $body);
            self::assertSame(204, $this->call($controller, 'renderRaw', '/markdown/raw', $request)->getStatusCode());
            self::assertSame([$body], $controller->calls['renderRaw']);
        }

        $request = Request::create('/markdown/raw', 'POST');
        self::assertSame(204, $this->call($controller, 'renderRaw', '/markdown/raw', $request)->getStatusCode());
        self::assertSame([null], $controller->calls['renderRaw']);

        $request = Request::create('/markdown/raw', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        try {
            $this->call($controller, 'renderRaw', '/markdown/raw', $request);
            self::fail('Undeclared request media types should be rejected.');
        } catch (BadRequestHttpException) {
            self::assertSame([null], $controller->calls['renderRaw']);
        }
    }

    #[DataProvider('frameworks')]
    public function testGitHubMarkdownTypedNotModifiedResponse(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'github-markdown-typed.yaml', api: 'Markdown', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $controller->results['renderRaw'] = new $responseClass(200, '<p>Hello</p>', [
            'Content-Length' => '12',
            'X-CommonMarker-Version' => '1',
        ]);
        $request = Request::create('/markdown/raw', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello');
        $response = $this->call($controller, 'renderRaw', '/markdown/raw', $request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<p>Hello</p>', $response->getContent());
        self::assertSame('12', $response->headers->get('Content-Length'));
        self::assertSame('1', $response->headers->get('X-CommonMarker-Version'));
        $controller->results['renderRaw'] = new $responseClass(304, null, ['ETag' => '"abc"']);
        $response = $this->call($controller, 'renderRaw', '/markdown/raw', $request);
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame('"abc"', $response->headers->get('ETag'));
        $controller->results['renderRaw'] = new $responseClass(304, 'invalid');
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'renderRaw', '/markdown/raw', $request);
    }

    #[DataProvider('frameworks')]
    public function testGitHubMarkdownTypedResponseRejectsWrongMediaType(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'github-markdown-typed.yaml', api: 'Markdown', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $controller->results['renderRaw'] = new $responseClass(200, '<p>Hello</p>', ['Content-Type' => 'application/json']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('incompatible Content-Type');
        $this->call(
            $controller,
            'renderRaw',
            '/markdown/raw',
            Request::create('/markdown/raw', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello'),
        );
    }

    #[DataProvider('frameworks')]
    public function testRawServerResponsesPreserveTextAndBinaryBytes(FrameworkTarget $framework): void
    {
        $bytes = "\x00\xFF\x10binary";
        $html = "<p>Hello</p>\n";
        $controller = $this->createController($framework, [
            'renderRaw' => $html,
            'downloadFile' => $bytes,
            'getZen' => 'Responsive is better than fast',
            'getOctocat' => " /\\_/\\\n( o.o )",
        ], fixture: 'raw-server-responses.yaml', api: 'Raw');
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);

        $rendered = $this->call($controller, 'renderRaw', '/markdown/raw', Request::create(
            '/markdown/raw',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/x-markdown'],
            'Hello',
        ));
        self::assertSame(200, $rendered->getStatusCode());
        self::assertSame('text/html', $rendered->headers->get('Content-Type'));
        self::assertSame($html, $rendered->getContent());
        self::assertSame(['Hello'], $controller->calls['renderRaw']);

        $download = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
        self::assertSame(200, $download->getStatusCode());
        self::assertSame('application/octet-stream', $download->headers->get('Content-Type'));
        self::assertSame($bytes, $download->getContent());

        $controller->results['downloadFile'] = null;
        $empty = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('', $empty->getContent());

        $zen = $this->call($controller, 'getZen', '/zen', Request::create('/zen'));
        self::assertSame('text/plain', $zen->headers->get('Content-Type'));
        self::assertSame('Responsive is better than fast', $zen->getContent());
        $octocat = $this->call($controller, 'getOctocat', '/octocat', Request::create('/octocat?s=hello'));
        self::assertSame('application/octocat-stream', $octocat->headers->get('Content-Type'));
        self::assertSame(" /\\_/\\\n( o.o )", $octocat->getContent());
        self::assertSame(['hello'], $controller->calls['getOctocat']);
    }

    #[DataProvider('frameworks')]
    public function testTypedWildcardBinaryResponsesRequireConcreteContentType(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'wildcard-binary-response.yaml', api: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        foreach (['application/json', 'image/png', 'text/plain'] as $type) {
            $controller->results['downloadFile'] = new $responseClass(200, "\x00\xFF", ['Content-Type' => $type . '; charset=binary']);
            $response = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
            self::assertSame("\x00\xFF", $response->getContent());
            self::assertSame($type . '; charset=binary', $response->headers->get('Content-Type'));
        }
        $controller->results['downloadImage'] = new $responseClass(200, 'image', ['Content-Type' => 'image/png']);
        self::assertSame('image', $this->call($controller, 'downloadImage', '/image', Request::create('/image'))->getContent());
        foreach ([
            ['downloadFile', '/file', []],
            ['downloadFile', '/file', ['Content-Type' => '*/*']],
            ['downloadFile', '/file', ['Content-Type' => []]],
            ['downloadFile', '/file', ['Content-Type' => [1 => 'image/png']]],
            ['downloadFile', '/file', ['Content-Type' => [123]]],
            ['downloadImage', '/image', ['Content-Type' => 'application/json']],
            ['downloadImage', '/image', ['Content-Type' => ['image/png', 'image/jpeg']]],
        ] as [$operation, $path, $headers]) {
            $controller->results[$operation] = new $responseClass(200, 'bytes', $headers);
            try {
                $this->call($controller, $operation, $path, Request::create($path));
                self::fail('Invalid wildcard response Content-Type was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testTypedRawServerResponsesPreserveHeadersAndRejectConflicts(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'raw-server-responses.yaml', api: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $controller->results['downloadFile'] = new $responseClass(200, "\x00\xFF", [
            'content-type' => 'application/octet-stream; charset=binary',
            'X-File' => 'yes',
        ]);
        $response = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
        self::assertSame("\x00\xFF", $response->getContent());
        self::assertSame('application/octet-stream; charset=binary', $response->headers->get('Content-Type'));
        self::assertSame('yes', $response->headers->get('X-File'));

        $controller->results['downloadFile'] = new $responseClass(204, null, ['X-Empty' => 'yes']);
        $response = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame('yes', $response->headers->get('X-Empty'));

        $controller->results['downloadFile'] = new $responseClass(200, 'bytes', ['Content-Type' => 'application/json']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('incompatible Content-Type');
        $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
    }

    #[DataProvider('frameworks')]
    public function testTypedSdpResponsePreservesLocation(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'raw-server-response-headers.yaml', api: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $controller->results['createCall'] = new $responseClass(201, "v=0\r\ns=-\r\n", ['Location' => '/realtime/calls/call_1']);

        $response = $this->call($controller, 'createCall', '/realtime/calls', Request::create('/realtime/calls', 'POST'));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/sdp', $response->headers->get('Content-Type'));
        self::assertSame('/realtime/calls/call_1', $response->headers->get('Location'));
        self::assertSame("v=0\r\ns=-\r\n", $response->getContent());
    }

    #[DataProvider('frameworks')]
    public function testTypedRawServerResponseRejectsNonStringBodies(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'raw-server-responses.yaml', api: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $controller->results['downloadFile'] = new $responseClass(200, 42);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Raw response body must be a string');
        $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
    }

    #[DataProvider('frameworks')]
    public function testTypedServerSuccessAlternativesSelectAndValidateRepresentations(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'server-success-media-alternatives.yaml', api: 'Responses', typedResponses: true);
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $commit = $this->namespace . '\\Model\\Commit';
        $star = $this->namespace . '\\Model\\Star';
        $comparison = $this->namespace . '\\Model\\Comparison';
        $basicError = $this->namespace . '\\Model\\BasicError';
        $cases = [
            ['getCommit', '/commit', 200, $commit::fromArray(['id' => 'ab']), 'application/json', '{"id":"ab"}'],
            ['getCommit', '/commit', 200, "diff\x00\xFF", 'application/vnd.github.diff', "diff\x00\xFF"],
            ['getCommit', '/commit', 200, 'patch', 'application/vnd.github.patch', 'patch'],
            ['getCommit', '/commit', 200, 'abc123', 'application/vnd.github.sha', 'abc123'],
            ['getCompare', '/compare', 200, $comparison::fromArray(['total_commits' => 3]), 'application/json', '{"total_commits":3}'],
            ['getCompare', '/compare', 200, "diff\x00\xFF", 'application/vnd.github.diff', "diff\x00\xFF"],
            ['getCompare', '/compare', 200, 'patch', 'application/vnd.github.patch', 'patch'],
            ['download', '/download', 200, 'quoted "value"', 'application/json', '"quoted \\"value\\""'],
            ['download', '/download', 200, "PK\x00\xFF", 'application/zip', "PK\x00\xFF"],
            ['getStars', '/stars', 200, [$commit::fromArray(['id' => 'ab'])], 'application/json', '[{"id":"ab"}]'],
            ['getStars', '/stars', 200, [$star::fromArray([])], 'application/vnd.github.v3.star+json', '[{}]'],
            ['getAnalysis', '/analysis', 200, (object) [], 'application/sarif+json', '{}'],
            ['getAnalysis', '/analysis', 200, $commit::fromArray(['id' => 'ab']), 'application/json', '{"id":"ab"}'],
            ['getError', '/error', 400, $commit::fromArray(['id' => 'ab']), 'application/json', '{"id":"ab"}'],
            ['getError', '/error', 400, $star::fromArray([]), 'application/problem+json', '{}'],
            ['getError', '/error', 404, $star::fromArray(['name' => 'missing']), 'application/problem+json', '{"name":"missing"}'],
        ];
        foreach ($cases as [$operation, $path, $status, $body, $type, $expected]) {
            $controller->results[$operation] = new $responseClass($status, $body, ['Content-Type' => $type . '; charset=utf-8', 'X-Test' => 'yes']);
            $response = $this->call($controller, $operation, $path, Request::create($path));
            self::assertSame($expected, $response->getContent(), $operation);
            self::assertSame($type . '; charset=utf-8', $response->headers->get('Content-Type'));
            self::assertSame('yes', $response->headers->get('X-Test'));
        }
        $controller->results['download'] = new $responseClass(204, null);
        self::assertSame(204, $this->call($controller, 'download', '/download', Request::create('/download'))->getStatusCode());
        $controller->results['getError'] = new $responseClass(204, null);
        self::assertSame(204, $this->call($controller, 'getError', '/error', Request::create('/error'))->getStatusCode());
        $controller->results['getError'] = new $responseClass(429, null, ['Retry-After' => '5']);
        $response = $this->call($controller, 'getError', '/error', Request::create('/error'));
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame('5', $response->headers->get('Retry-After'));
        $controller->results['getError'] = new $responseClass(429, 'invalid');
        try {
            $this->call($controller, 'getError', '/error', Request::create('/error'));
            self::fail('Bodyless errors must reject a body.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('without content', $exception->getMessage());
        }
        $controller->results['getStars'] = new $responseClass(200, [$commit::fromArray(['id' => 'ab'])], [
            'Content-Type' => 'application/json',
            'Link' => '<https://api.example.test/stars?page=2>; rel="next"',
        ]);
        $response = $this->call($controller, 'getStars', '/stars', Request::create('/stars'));
        self::assertSame('[{"id":"ab"}]', $response->getContent());
        self::assertSame('<https://api.example.test/stars?page=2>; rel="next"', $response->headers->get('Link'));
        $controller->results['getStars'] = new $responseClass(200, [$star::fromArray([])], [
            'Content-Type' => 'application/vnd.github.v3.star+json',
            'Link' => '<https://api.example.test/stars?page=2>; rel="next"',
        ]);
        $response = $this->call($controller, 'getStars', '/stars', Request::create('/stars'));
        self::assertSame('[{}]', $response->getContent());
        self::assertSame('<https://api.example.test/stars?page=2>; rel="next"', $response->headers->get('Link'));
        $controller->results['getStars'] = new $responseClass(304, null, ['Link' => '<https://api.example.test/stars?page=1>; rel="last"']);
        $response = $this->call($controller, 'getStars', '/stars', Request::create('/stars'));
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('<https://api.example.test/stars?page=1>; rel="last"', $response->headers->get('Link'));
        foreach ([401, 403] as $status) {
            $controller->results['getStars'] = new $responseClass($status, $basicError::fromArray(['message' => 'denied']), ['Content-Type' => 'application/json']);
            $response = $this->call($controller, 'getStars', '/stars', Request::create('/stars'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('{"message":"denied"}', $response->getContent());
        }
        foreach ([
            ['getCommit', '/commit', 'bytes', []],
            ['getCommit', '/commit', 'bytes', ['Content-Type' => 'application/json']],
            ['getCommit', '/commit', 'abc123', ['Content-Type' => 'application/json']],
            ['getCompare', '/compare', 42, ['Content-Type' => 'application/vnd.github.diff']],
            ['getCommit', '/commit', $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/vnd.github.diff']],
            ['getCompare', '/compare', $comparison::fromArray(['total_commits' => 3]), ['Content-Type' => 'application/vnd.github.patch']],
            ['getStars', '/stars', [$commit::fromArray(['id' => 'ab'])], ['Content-Type' => 'application/vnd.github.v3.star+json']],
            ['getStars', '/stars', [2 => $star::fromArray([])], ['Content-Type' => 'application/vnd.github.v3.star+json']],
            ['getAnalysis', '/analysis', [], ['Content-Type' => 'application/sarif+json']],
            ['getAnalysis', '/analysis', [], ['Content-Type' => 'application/json']],
            ['download', '/download', 'bytes', ['Content-Type' => ['application/zip', 'application/json']]],
        ] as [$operation, $path, $body, $headers]) {
            $controller->results[$operation] = new $responseClass(200, $body, $headers);
            try {
                $this->call($controller, $operation, $path, Request::create($path));
                self::fail('Incompatible response alternative was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $controller->results['getError'] = new $responseClass(400, $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/problem+json']);
        try {
            $this->call($controller, 'getError', '/error', Request::create('/error'));
            self::fail('A mismatched error model was accepted.');
        } catch (UnexpectedValueException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        $controller->results['getCommit'] = new $responseClass(200, $commit::fromArray(['id' => 'x']), ['Content-Type' => 'application/json']);
        $this->expectException(InvalidArgumentException::class);
        $this->call($controller, 'getCommit', '/commit', Request::create('/commit'));
    }

    #[DataProvider('frameworks')]
    public function testTypedScimErrorAlternativesSelectModelsAndPreserveHeaders(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'github-json-error-alternatives.yaml',
            api: 'Resources',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $basicError = $this->namespace . '\\Model\\BasicError';
        $scimError = $this->namespace . '\\Model\\ScimError';
        $cases = [
            [$basicError::fromArray(['message' => 'bad']), 'application/json', '{"message":"bad"}'],
            [$scimError::fromArray(['detail' => 'invalid']), 'application/scim+json', '{"detail":"invalid"}'],
        ];

        foreach ($cases as [$body, $contentType, $expected]) {
            $controller->results['getReversed'] = new $responseClass(
                400,
                $body,
                ['Content-Type' => $contentType, 'X-Trace' => 'scim-error'],
            );
            $response = $this->call($controller, 'getReversed', '/reversed', Request::create('/reversed'));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame($expected, $response->getContent());
            self::assertSame($contentType, $response->headers->get('Content-Type'));
            self::assertSame('scim-error', $response->headers->get('X-Trace'));
        }

        foreach ([
            [$basicError::fromArray(['message' => 'bad']), 'application/scim+json'],
            [$scimError::fromArray(['detail' => 'invalid']), 'application/json'],
            [$basicError::fromArray(['message' => 'bad']), 'text/plain'],
            [$basicError::fromArray(['message' => 'bad']), null],
        ] as [$body, $contentType]) {
            $headers = $contentType === null ? [] : ['Content-Type' => $contentType];
            $controller->results['getReversed'] = new $responseClass(400, $body, $headers);
            try {
                $this->call($controller, 'getReversed', '/reversed', Request::create('/reversed'));
                self::fail('An incompatible SCIM error representation was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testTypedServerSerializesHeterogeneousArrayObjectResponseUnion(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'heterogeneous-array-object-response.yaml',
            api: 'Content',
            typedResponses: true,
            jsonResponseMediaTypes: ['application/vnd.example.object'],
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $unionClass = $this->namespace . '\\Model\\GetContentResponse200ApplicationJson';
        $treeClass = $this->namespace . '\\Model\\ContentTree';

        foreach ([
            [$unionClass::fromResponseArray([]), 'application/json', '[]'],
            [$unionClass::fromResponseArray([['name' => 'README.md']]), 'application/json', '[{"name":"README.md"}]'],
            [$unionClass::fromResponseArray([['name' => 'README.md', 'metadata' => ['empty' => (object) [], 'list' => []], 'tags' => []]]), 'application/json', '[{"name":"README.md","metadata":{"empty":{},"list":[]},"tags":[]}]'],
            [$unionClass::fromResponseArray(['type' => 'file', 'name' => 'README.md']), 'application/json', '{"type":"file","name":"README.md"}'],
            [$unionClass::fromResponseArray(['type' => 'symlink', 'target' => 'README.md']), 'application/json', '{"type":"symlink","target":"README.md"}'],
            [$unionClass::fromResponseArray(['type' => 'submodule', 'name' => 'repo', 'sha' => 'abc']), 'application/json', '{"type":"submodule","name":"repo","sha":"abc"}'],
            [$treeClass::fromArray(['sha' => 'tree']), 'application/vnd.example.object', '{"sha":"tree"}'],
        ] as [$body, $contentType, $expected]) {
            $controller->results['getContent'] = new $responseClass(
                200,
                $body,
                ['Content-Type' => $contentType, 'X-Trace' => 'contents'],
            );
            $response = $this->call($controller, 'getContent', '/content', Request::create('/content'));
            self::assertSame($expected, $response->getContent());
            self::assertSame($contentType, $response->headers->get('Content-Type'));
            self::assertSame('contents', $response->headers->get('X-Trace'));
        }

        foreach ([
            [['name' => 'README.md', 'unexpected' => true]],
            ['type' => 'file', 'name' => 'README.md', 'target' => 'README.md'],
        ] as $invalidPayload) {
            try {
                $unionClass::fromResponseArray($invalidPayload);
                self::fail('An invalid response branch was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        $controller->results['getContent'] = new $responseClass(
            200,
            new $unionClass([['name' => 'README.md', 'unexpected' => true]], []),
            ['Content-Type' => 'application/json'],
        );
        try {
            $this->call($controller, 'getContent', '/content', Request::create('/content'));
            self::fail('The typed server accepted a response union with an invalid branch.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        foreach ([['Content-Type' => 'application/xml'], []] as $headers) {
            $controller->results['getContent'] = new $responseClass(
                200,
                $unionClass::fromResponseArray([]),
                $headers,
            );
            try {
                $this->call($controller, 'getContent', '/content', Request::create('/content'));
                self::fail('An incompatible or missing response media type was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testServerRejectsAmbiguousOneOfResponse(FrameworkTarget $framework): void
    {
        $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'ambiguous-oneof-response.yaml',
            api: 'Ambiguous',
            typedResponses: true,
        );
        $unionClass = $this->namespace . '\\Model\\AmbiguousResponse';

        foreach ([['unknown' => 'value'], ['first' => 'one', 'second' => 'two']] as $body) {
            try {
                $unionClass::fromResponseArray($body);
                self::fail('A response matching zero or multiple oneOf branches was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('oneOf', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testTypedServerSerializesInlineJsonUnionAndPlainTextAlternatives(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'openai-inline-audio-text-success.yaml',
            api: 'Audio',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $unionClass = $this->namespace . '\\Model\\CreateTranscriptionResponse200ApplicationJson2';
        $translationClass = $this->namespace . '\\Model\\CreateTranslationResponse200ApplicationJson';
        $controller->results['createTranscription'] = new $responseClass(
            200,
            $unionClass::fromArray(['text' => 'hello', 'duration' => 1.5]),
            ['Content-Type' => 'application/json', 'X-Test' => 'yes'],
        );
        $response = $this->call($controller, 'createTranscription', '/transcriptions', Request::create('/transcriptions', 'POST'));
        self::assertSame('{"text":"hello","duration":1.5}', $response->getContent());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame('yes', $response->headers->get('X-Test'));
        $controller->results['createTranscription'] = new $responseClass(200, 'hello', ['Content-Type' => 'text/plain']);
        $response = $this->call($controller, 'createTranscription', '/transcriptions', Request::create('/transcriptions', 'POST'));
        self::assertSame('hello', $response->getContent());
        self::assertSame('text/plain', $response->headers->get('Content-Type'));
        $controller->results['createTranslation'] = new $responseClass(200, $translationClass::fromArray(['text' => 'hello']), ['Content-Type' => 'application/json']);
        $response = $this->call($controller, 'createTranslation', '/translations', Request::create('/translations', 'POST'));
        self::assertSame('{"text":"hello"}', $response->getContent());
        $this->expectException(InvalidArgumentException::class);
        $translationClass::fromArray(['text' => 'hello', 'duration' => 1.5]);
    }

    #[DataProvider('frameworks')]
    public function testTypedServerSerializesJsonUnionAndPlainTextAlternatives(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            ValidationStrategy::NativeMethod,
            fixture: 'openai-audio-text-success.yaml',
            api: 'Audio',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $unionClass = $this->namespace . '\\Model\\TranscriptionJson';
        $json = $unionClass::fromArray(['text' => 'hello', 'duration' => 1.5]);
        $controller->results['createTranscription'] = new $responseClass(
            200,
            $json,
            ['Content-Type' => 'application/json'],
        );
        $response = $this->call($controller, 'createTranscription', '/transcriptions', Request::create('/transcriptions', 'POST'));
        self::assertSame('{"text":"hello","duration":1.5}', $response->getContent());
        self::assertSame('application/json', $response->headers->get('Content-Type'));

        $controller->results['createTranscription'] = new $responseClass(
            200,
            'hello',
            ['Content-Type' => 'text/plain'],
        );
        $response = $this->call($controller, 'createTranscription', '/transcriptions', Request::create('/transcriptions', 'POST'));
        self::assertSame('hello', $response->getContent());
        self::assertSame('text/plain', $response->headers->get('Content-Type'));
    }

    #[DataProvider('frameworks')]
    public function testCustomJsonVendorMediaTypeIsPreservedByTypedServer(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            fixture: 'custom-json-response.yaml',
            api: 'Tree',
            typedResponses: true,
            jsonResponseMediaTypes: ['Application/Vnd.Example.Object'],
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $controller->results['getTree'] = new $responseClass(
            200,
            $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => [['path' => 'README.md']]]),
            ['X-Test' => 'yes'],
        );

        $response = $this->call($controller, 'getTree', '/tree', Request::create('/tree'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/vnd.example.object', $response->headers->get('Content-Type'));
        self::assertSame('yes', $response->headers->get('X-Test'));
        self::assertSame('{"sha":"tree-sha","tree":[{"path":"README.md"}]}', $response->getContent());

        $controller->results['getTree'] = new $responseClass(
            200,
            $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => []]),
            ['Content-Type' => 'Application/Vnd.Example.Object; charset=utf-8'],
        );
        $response = $this->call($controller, 'getTree', '/tree', Request::create('/tree'));
        self::assertSame('Application/Vnd.Example.Object; charset=utf-8', $response->headers->get('Content-Type'));

        $problem = $this->namespace . '\\Model\\Problem';
        $controller->results['getTree'] = new $responseClass(
            400,
            $problem::fromArray(['message' => 'bad']),
            ['Content-Type' => 'application/vnd.example.object'],
        );
        $response = $this->call($controller, 'getTree', '/tree', Request::create('/tree'));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/vnd.example.object', $response->headers->get('Content-Type'));
        self::assertSame('{"message":"bad"}', $response->getContent());

        $controller->results['getTree'] = new $responseClass(
            200,
            $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => []]),
            ['Content-Type' => 'application/json'],
        );
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'getTree', '/tree', Request::create('/tree'));
    }

    #[DataProvider('frameworks')]
    public function testCustomJsonVendorMediaTypeIsUsedByUntypedServer(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'custom-json-response.yaml', api: 'Tree', jsonResponseMediaTypes: ['application/vnd.example.object']);
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $controller->results['getTree'] = $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => []]);
        $response = $this->call($controller, 'getTree', '/tree', Request::create('/tree'));

        self::assertSame('application/vnd.example.object', $response->headers->get('Content-Type'));
        self::assertSame('{"sha":"tree-sha","tree":[]}', $response->getContent());
    }

    #[DataProvider('frameworks')]
    public function testTypedServerSelectsCustomJsonMediaAlternative(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'custom-json-media-alternatives.yaml', api: 'Content', typedResponses: true, jsonResponseMediaTypes: ['application/vnd.example.object']);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $controller->results['getContent'] = new $responseClass(200, $treeClass::fromArray(['sha' => 'tree']), ['Content-Type' => 'application/vnd.example.object']);
        $response = $this->call($controller, 'getContent', '/content', Request::create('/content'));

        self::assertSame('application/vnd.example.object', $response->headers->get('Content-Type'));
        self::assertSame('{"sha":"tree"}', $response->getContent());
        $controller->results['getContent'] = new $responseClass(200, $treeClass::fromArray(['sha' => 'tree']), ['Content-Type' => 'application/json']);
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'getContent', '/content', Request::create('/content'));
    }

    #[DataProvider('frameworks')]
    public function testServerCompatibilityInfersVendorJsonAndTypedResponses(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            fixture: 'custom-json-media-alternatives.yaml',
            api: 'Content',
            autoEnableServerCompatibility: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $controller->results['getContent'] = new $responseClass(200, $treeClass::fromArray(['sha' => 'tree']), ['Content-Type' => 'application/vnd.example.object']);

        $response = $this->call($controller, 'getContent', '/content', Request::create('/content'));

        self::assertSame('application/vnd.example.object', $response->headers->get('Content-Type'));
        self::assertSame('{"sha":"tree"}', $response->getContent());
    }

    #[DataProvider('frameworks')]
    public function testStructuredJsonSuffixPreservesDeclaredContentType(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'structured-json-response.yaml', api: 'Items', typedResponses: true);
        $item = $this->namespace . '\\Model\\Item';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $controller->results['getItem'] = new $responseClass(200, $item::fromArray(['name' => 'example']));
        $response = $this->call($controller, 'getItem', '/item', Request::create('/item'));
        self::assertSame('text/vnd.example+json', $response->headers->get('Content-Type'));
        self::assertSame('{"name":"example"}', $response->getContent());
    }

    #[DataProvider('frameworks')]
    public function testTypedResponsesUseStatusSpecificJsonMediaTypes(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'status-json-media-types.yaml', api: 'Records', typedResponses: true, jsonResponseMediaTypes: ['application/vnd.example.queued']);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        foreach ([
            [200, 'Existing', 'application/json'],
            [201, 'Created', 'application/vnd.example.created+json'],
            [202, 'Pending', 'text/vnd.example.pending+json'],
            [203, 'Queued', 'application/vnd.example.queued'],
        ] as [$status, $name, $contentType]) {
            $model = $this->namespace . '\\Model\\' . $name;
            $controller->results['getRecord'] = new $responseClass($status, $model::fromArray(['id' => 'example']), ['X-Test' => 'yes']);
            $response = $this->call($controller, 'getRecord', '/records', Request::create('/records'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($contentType, $response->headers->get('Content-Type'));
            self::assertSame('yes', $response->headers->get('X-Test'));
            self::assertSame('{"id":"example"}', $response->getContent());
        }
        $created = $this->namespace . '\\Model\\Created';
        $controller->results['getRecord'] = new $responseClass(201, $created::fromArray(['id' => 'example']), ['Content-Type' => 'Application/Vnd.Example.Created+Json; charset=utf-8']);
        $response = $this->call($controller, 'getRecord', '/records', Request::create('/records'));
        self::assertSame('Application/Vnd.Example.Created+Json; charset=utf-8', $response->headers->get('Content-Type'));
        $controller->results['getRecord'] = new $responseClass(204, null);
        self::assertSame('', $this->call($controller, 'getRecord', '/records', Request::create('/records'))->getContent());
        $existing = $this->namespace . '\\Model\\Existing';
        foreach ([$existing::fromArray(['id' => 'example']), null, 'invalid'] as $wrongBody) {
            $controller->results['getRecord'] = new $responseClass(201, $wrongBody);
            try {
                $this->call($controller, 'getRecord', '/records', Request::create('/records'));
                self::fail('A response body must match its documented status.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('response model', $exception->getMessage());
            }
        }
        $controller->results['getRecord'] = new $responseClass(200, $existing::fromArray(['id' => 'example']), ['Content-Type' => 'text/plain']);
        try {
            $this->call($controller, 'getRecord', '/records', Request::create('/records'));
            self::fail('A JSON response must use its declared content type.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }
        $controller->results['getRecord'] = new $responseClass(201, $created::fromArray(['id' => 'example']), ['Content-Type' => 'text/vnd.example.pending+json']);
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'getRecord', '/records', Request::create('/records'));
    }

    #[DataProvider('frameworks')]
    public function testUntypedResponsesUseStatusSpecificJsonMediaTypes(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'status-json-media-types.yaml', api: 'Records', jsonResponseMediaTypes: ['application/vnd.example.queued']);
        foreach ([[200, 'Existing', 'application/json'], [201, 'Created', 'application/vnd.example.created+json'], [202, 'Pending', 'text/vnd.example.pending+json'], [203, 'Queued', 'application/vnd.example.queued']] as [$status, $name, $contentType]) {
            $model = $this->namespace . '\\Model\\' . $name;
            $controller->results['getRecord'] = $model::fromArray(['id' => 'example']);
            $response = $this->call($controller, 'getRecord', '/records', Request::create('/records'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($contentType, $response->headers->get('Content-Type'));
        }
    }

    #[DataProvider('frameworks')]
    public function testTypedStringMediaAlternativesAreSelectedPerStatus(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'status-string-media-alternatives.yaml', api: 'Documents', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        foreach ([
            [200, 'application/json', 'text', '"text"'],
            [200, 'text/plain; charset=utf-8', "text\n", "text\n"],
            [201, 'application/json', 'created', '"created"'],
            [201, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [202, 'text/plain', "accepted\n", "accepted\n"],
            [202, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [203, 'application/json', 'ready', '"ready"'],
            [203, 'application/vnd.example+json', 'ready', '"ready"'],
            [206, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [207, 'application/vnd.example+json', 'single', '"single"'],
        ] as [$status, $type, $body, $expected]) {
            $controller->results['getDocument'] = new $responseClass($status, $body, ['Content-Type' => $type, 'X-Test' => 'yes']);
            $response = $this->call($controller, 'getDocument', '/document', Request::create('/document'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->headers->get('Content-Type'));
            self::assertSame('yes', $response->headers->get('X-Test'));
            self::assertSame($expected, $response->getContent());
        }
        foreach ([[206, "\x00\xFF", 'application/octet-stream', "\x00\xFF"], [207, 'single', 'application/vnd.example+json', '"single"']] as [$status, $body, $type, $expected]) {
            $controller->results['getDocument'] = new $responseClass($status, $body, ['X-Test' => 'yes']);
            $response = $this->call($controller, 'getDocument', '/document', Request::create('/document'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->headers->get('Content-Type'));
            self::assertSame('yes', $response->headers->get('X-Test'));
            self::assertSame($expected, $response->getContent());
        }
        $controller->results['getDocument'] = new $responseClass(204, null);
        self::assertSame('', $this->call($controller, 'getDocument', '/document', Request::create('/document'))->getContent());
        foreach ([[200, 'bytes', []], [202, 'bytes', []], [200, 'bytes', ['Content-Type' => 'application/octet-stream']], [201, 'bytes', ['Content-Type' => 'text/plain']], [202, 'bytes', ['Content-Type' => 'application/json']], [203, 'bytes', ['Content-Type' => 'text/plain']], [206, 'bytes', ['Content-Type' => 'application/vnd.example+json']], [207, 'bytes', ['Content-Type' => 'application/octet-stream']], [201, 42, ['Content-Type' => 'application/json']], [203, 42, ['Content-Type' => 'application/vnd.example+json']], [206, 42, []], [207, 42, []], [200, 'bytes', ['Content-Type' => 'text/plain', 'content-type' => 'text/plain']]] as [$status, $body, $headers]) {
            $controller->results['getDocument'] = new $responseClass($status, $body, $headers);
            try {
                $this->call($controller, 'getDocument', '/document', Request::create('/document'));
                self::fail('An invalid response representation was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        foreach ([[200, 'single', 'application/json', '"single"'], [201, "\x00\xFF", 'application/octet-stream', "\x00\xFF"]] as [$status, $body, $type, $expected]) {
            $controller->results['getSingle'] = new $responseClass($status, $body);
            $response = $this->call($controller, 'getSingle', '/single', Request::create('/single'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->headers->get('Content-Type'));
            self::assertSame($expected, $response->getContent());
        }
        $controller->results['getSingle'] = new $responseClass(201, 'wrong', ['Content-Type' => 'application/json']);
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'getSingle', '/single', Request::create('/single'));
    }

    #[DataProvider('frameworks')]
    public function testStatusSpecificModelsAndStrings(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'status-model-string-responses.yaml', api: 'Records', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Record';
        $snapshot = $this->namespace . '\\Model\\Snapshot';
        foreach ([
            [200, $model::fromArray(['id' => 'first']), [], 'application/vnd.example+json', '{"id":"first"}'],
            [203, $snapshot::fromArray(['name' => 'snapshot']), [], 'application/vnd.example+json', '{"name":"snapshot"}'],
            [201, 'text', ['Content-Type' => 'application/json'], 'application/json', '"text"'],
            [201, "text\n", ['Content-Type' => 'text/plain'], 'text/plain', "text\n"],
            [202, "\x00\xFF", [], 'application/octet-stream', "\x00\xFF"],
        ] as [$status, $body, $headers, $type, $expected]) {
            $headers['X-Test'] = 'ok';
            $controller->results['getRecord'] = new $responseClass($status, $body, $headers);
            $response = $this->call($controller, 'getRecord', '/records', Request::create('/records'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->headers->get('Content-Type'));
            self::assertSame('ok', $response->headers->get('X-Test'));
            self::assertSame($expected, $response->getContent());
        }
        $controller->results['getRecord'] = new $responseClass(204, null);
        self::assertSame('', $this->call($controller, 'getRecord', '/records', Request::create('/records'))->getContent());
        foreach ([[200, 'wrong', []], [203, $model::fromArray(['id' => 'x']), []], [201, 'wrong', []], [201, $model::fromArray(['id' => 'x']), ['Content-Type' => 'text/plain']], [202, 'wrong', ['Content-Type' => 'application/json']]] as [$status, $body, $headers]) {
            $controller->results['getRecord'] = new $responseClass($status, $body, $headers);
            try {
                $this->call($controller, 'getRecord', '/records', Request::create('/records'));
                self::fail('An invalid response was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $controller->results['getRecord'] = new $responseClass(200, $model::fromArray(['id' => 'INVALID']));
        $this->expectException(InvalidArgumentException::class);
        $this->call($controller, 'getRecord', '/records', Request::create('/records'));
    }

    #[DataProvider('frameworks')]
    public function testStatusSpecificModelsUseSymfonyResponseValidation(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::SymfonyConstraints, fixture: 'status-model-string-responses.yaml', api: 'Records', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Record';
        $controller->results['getRecord'] = new $responseClass(202, 'bytes');
        self::assertSame('bytes', $this->call($controller, 'getRecord', '/records', Request::create('/records'))->getContent());
        $controller->results['getRecord'] = new $responseClass(200, $model::fromArray(['id' => 'INVALID']));
        $this->expectException(InvalidArgumentException::class);
        $this->call($controller, 'getRecord', '/records', Request::create('/records'));
    }

    #[DataProvider('frameworks')]
    public function testTypedRawAudioAlternativesPreserveBytesAndHeaders(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'openai-audio-raw-responses.yaml', api: 'Audio', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        foreach (['application/octet-stream', 'audio/mpeg', 'audio/aac', 'audio/opus', 'audio/flac', 'audio/pcm', 'audio/wav'] as $type) {
            $controller->results['createSpeech'] = new $responseClass(200, "\x00\xFFaudio", ['Content-Type' => $type, 'X-Test' => 'yes']);
            $response = $this->call($controller, 'createSpeech', '/speech', Request::create('/speech', 'POST'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame("\x00\xFFaudio", $response->getContent());
            self::assertSame($type, $response->headers->get('Content-Type'));
            self::assertSame('yes', $response->headers->get('X-Test'));
        }
        foreach (['text/plain', 'application/octet-stream'] as $type) {
            $controller->results['getRaw'] = new $responseClass(200, "\x00\xFFdata", ['Content-Type' => $type]);
            $response = $this->call($controller, 'getRaw', '/raw', Request::create('/raw'));
            self::assertSame("\x00\xFFdata", $response->getContent());
            self::assertSame($type, $response->headers->get('Content-Type'));
        }
        foreach ([
            ['bytes', []],
            ['bytes', ['Content-Type' => 'application/json']],
            ['bytes', ['Content-Type' => ['audio/wav', 'audio/mpeg']]],
            [123, ['Content-Type' => 'audio/wav']],
        ] as [$body, $headers]) {
            $controller->results['createSpeech'] = new $responseClass(200, $body, $headers);
            try {
                $this->call($controller, 'createSpeech', '/speech', Request::create('/speech', 'POST'));
                self::fail('Invalid audio response was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testTypedServerErrorAlternativesSelectBodyAndHeaders(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'server-error-media-alternatives.yaml', api: 'Audio', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Problem';
        $controller->results['translate'] = new $responseClass(401, "bad\n", ['Content-Type' => 'text/plain; charset=utf-8', 'X-Reason' => 'auth']);
        $response = $this->call($controller, 'translate', '/translate', Request::create('/translate', 'POST'));
        self::assertSame(401, $response->getStatusCode());
        self::assertSame("bad\n", $response->getContent());
        self::assertSame('auth', $response->headers->get('X-Reason'));
        $controller->results['translate'] = new $responseClass(401, $model::fromArray(['message' => 'bad']), ['Content-Type' => 'application/json']);
        $response = $this->call($controller, 'translate', '/translate', Request::create('/translate', 'POST'));
        self::assertSame(['message' => 'bad'], json_decode((string) $response->getContent(), true));
        $emptyModel = $this->namespace . '\\Model\\EmptyProblem';
        $controller->results['translate'] = new $responseClass(403, $emptyModel::fromArray([]), ['Content-Type' => 'application/json']);
        $response = $this->call($controller, 'translate', '/translate', Request::create('/translate', 'POST'));
        self::assertSame('{}', $response->getContent());
        $controller->results['download'] = new $responseClass(401, $model::fromArray(['message' => 'bad']), ['Content-Type' => 'application/json']);
        self::assertSame(['message' => 'bad'], json_decode((string) $this->call($controller, 'download', '/download', Request::create('/download'))->getContent(), true));
        foreach ([
            new $responseClass(401, 'bad'),
            new $responseClass(401, 'bad', ['Content-Type' => 'application/json']),
            new $responseClass(401, 1, ['Content-Type' => 'text/plain']),
            new $responseClass(401, 'bad', ['Content-Type' => 'text/plain', 'content-type' => 'text/plain']),
            new $responseClass(401, 'bad', ['Content-Type' => ['x' => 'text/plain']]),
            new $responseClass(401, 'bad', ['Content-Type' => 'application/xml']),
        ] as $invalid) {
            $controller->results['translate'] = $invalid;
            try {
                $this->call($controller, 'translate', '/translate', Request::create('/translate', 'POST'));
                self::fail('Expected invalid error representation to be rejected.');
            } catch (UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('requestValidationStrategies')]
    public function testTypedServerErrorModelsAreValidated(FrameworkTarget $framework, ValidationStrategy $strategy): void
    {
        $controller = $this->createController($framework, [], $strategy, fixture: 'server-error-void-alternatives.yaml', api: 'Audio', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Problem';
        $controller->results['translate'] = new $responseClass(401, $model::fromArray(['message' => 'x']), ['Content-Type' => 'application/json']);
        $this->expectException(InvalidArgumentException::class);
        $this->call($controller, 'translate', '/translate', Request::create('/translate', 'POST'));
    }

    public function testLaravelTypedServerErrorModelsAreValidated(): void
    {
        $container = new Container();
        $container->instance('validator', new ValidationFactory(new Translator(new ArrayLoader(), 'en')));
        Facade::setFacadeApplication($container);
        try {
            $controller = $this->createController(FrameworkTarget::Laravel, [], ValidationStrategy::LaravelValidation, fixture: 'server-error-void-alternatives.yaml', api: 'Audio', typedResponses: true);
            $responseClass = $this->namespace . '\\Api\\ApiResponse';
            $model = $this->namespace . '\\Model\\Problem';
            $controller->results['translate'] = new $responseClass(401, $model::fromArray(['message' => 'x']), ['Content-Type' => 'application/json']);
            $this->expectException(InvalidArgumentException::class);
            $this->call($controller, 'translate', '/translate', Request::create('/translate', 'POST'));
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
        }
    }

    #[DataProvider('frameworks')]
    public function testTypedRawServerErrorsPreserveStatusBytesAndHeaders(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'openai-raw-server-errors.yaml', api: 'Live', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        foreach ([
            [500, "failure\n", ['X-Reason' => 'upstream'], 'text/plain'],
            [502, "\x00\xFF", ['content-type' => 'application/octet-stream; charset=binary'], 'application/octet-stream; charset=binary'],
        ] as [$status, $body, $headers, $contentType]) {
            $controller->results['createSession'] = new $responseClass($status, $body, $headers);
            $response = $this->call($controller, 'createSession', '/sessions', Request::create('/sessions', 'POST'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($body, $response->getContent());
            self::assertSame($contentType, $response->headers->get('Content-Type'));
            if ($status === 500) {
                self::assertSame('upstream', $response->headers->get('X-Reason'));
            }
        }
        $sessionClass = $this->namespace . '\\Model\\Session';
        $controller->results['createSession'] = new $responseClass(201, $sessionClass::fromArray(['id' => 's1']));
        $response = $this->call($controller, 'createSession', '/sessions', Request::create('/sessions', 'POST'));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['id' => 's1'], json_decode((string) $response->getContent(), true));
        $controller->results['checkHealth'] = new $responseClass(503, '');
        $response = $this->call($controller, 'checkHealth', '/health', Request::create('/health'));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        $controller->results['checkHealth'] = new $responseClass(204);
        self::assertSame(204, $this->call($controller, 'checkHealth', '/health', Request::create('/health'))->getStatusCode());
        $controller->results['downloadFile'] = new $responseClass(200, "\x00\xFF");
        $response = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertSame("\x00\xFF", $response->getContent());
        $controller->results['downloadFile'] = new $responseClass(500, 'file failed');
        $response = $this->call($controller, 'downloadFile', '/file', Request::create('/file'));
        self::assertSame('text/plain', $response->headers->get('Content-Type'));
        self::assertSame('file failed', $response->getContent());

        foreach ([
            new $responseClass(500, 42),
            new $responseClass(500, 'x', ['Content-Type' => 'application/json']),
            new $responseClass(500, 'x', ['Content-Type' => 'text/plain', 'content-type' => 'text/plain']),
            new $responseClass(501, 'x'),
        ] as $invalid) {
            $controller->results['createSession'] = $invalid;
            try {
                $this->call($controller, 'createSession', '/sessions', Request::create('/sessions', 'POST'));
                self::fail('Expected invalid error response to be rejected.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipleRawRequestMediaTypesAreSelectedFromTheIncomingContentType(FrameworkTarget $framework): void
    {
        $controller = $this->createController(
            $framework,
            [],
            fixture: 'multiple-request-media-types.yaml',
            api: 'Archives',
        );
        $request = Request::create(
            '/archives/archive-1?requestMediaType=query-value',
            'PUT',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-tar'],
            'archive-bytes',
        );

        self::assertSame(
            204,
            $this->call($controller, 'uploadArchive', '/archives/{archiveId}', $request)->getStatusCode(),
        );
        self::assertSame(['archive-1', 'query-value', 'archive-bytes'], $controller->calls['uploadArchive']);

        $invalidRequest = Request::create(
            '/archives/archive-1?requestMediaType=query-value',
            'PUT',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/zip'],
            'archive-bytes',
        );
        try {
            $this->call($controller, 'uploadArchive', '/archives/{archiveId}', $invalidRequest);
            self::fail('Undeclared request media types should be rejected.');
        } catch (BadRequestHttpException) {
            self::assertTrue(true);
        }
    }

    #[DataProvider('frameworks')]
    public function testOptionalRequestBodiesMayBeOmitted(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, ['touchWidget' => ['id' => 'w1', 'name' => 'Widget']]);

        $this->call($controller, 'touchWidget', '/widgets/{widgetId}', $this->jsonRequest('/widgets/w1', 'PATCH', ''));
        self::assertSame(['w1', null], $controller->calls['touchWidget']);

        $this->call($controller, 'touchWidget', '/widgets/{widgetId}', $this->jsonRequest('/widgets/w1', 'PATCH', '{"name":"Gizmo"}'));
        self::assertSame('Gizmo', $controller->calls['touchWidget'][1]->name);
    }

    #[DataProvider('malformedBodies')]
    public function testMalformedRequestBodiesAreRejectedAsBadRequests(FrameworkTarget $framework, string $content, string $message): void
    {
        $controller = $this->createController($framework, []);

        try {
            $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', $content));
            self::fail('Expected a bad request exception.');
        } catch (BadRequestHttpException $exception) {
            self::assertSame($message, $exception->getMessage());
            self::assertSame(400, $exception->getStatusCode());
        }

        self::assertArrayNotHasKey('createWidget', $controller->calls);
    }

    #[DataProvider('frameworks')]
    public function testTypedJsonErrorWithoutSuccessResponse(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'server-success-media-alternatives.yaml', api: 'Responses', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $star = $this->namespace . '\\Model\\Star';
        $controller->results['getErrorOnly'] = new $responseClass(400, $star::fromArray(['name' => 'example']), ['Content-Type' => 'application/problem+json']);

        $response = $this->call($controller, 'getErrorOnly', '/error-only', Request::create('/error-only'));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['name' => 'example'], json_decode((string) $response->getContent(), true));

        $controller->results['getErrorOnly'] = new $responseClass(200, null);
        try {
            $this->call($controller, 'getErrorOnly', '/error-only', Request::create('/error-only'));
            self::fail('An undocumented success response must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Undocumented success status 200', $exception->getMessage());
        }

        $controller->results['getErrorOnly'] = new $responseClass(400, 'not a model', ['Content-Type' => 'application/problem+json']);
        $this->expectException(UnexpectedValueException::class);
        $this->call($controller, 'getErrorOnly', '/error-only', Request::create('/error-only'));
    }

    #[DataProvider('requestValidationStrategies')]
    public function testTypedJsonErrorsValidateModelsForBodylessSuccess(FrameworkTarget $framework, ValidationStrategy $strategy): void
    {
        $controller = $this->createController($framework, [], $strategy, fixture: 'server-success-media-alternatives.yaml', api: 'Responses', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $commit = $this->namespace . '\\Model\\Commit';
        $controller->results['getError'] = new $responseClass(400, $commit::fromArray(['id' => 'x']), ['Content-Type' => 'application/json']);
        $this->expectException(InvalidArgumentException::class);
        $this->call($controller, 'getError', '/error', Request::create('/error'));
    }

    #[DataProvider('requestValidationStrategies')]
    public function testInvalidRequestPayloadsAreRejectedAsUnprocessable(FrameworkTarget $framework, ValidationStrategy $strategy): void
    {
        $controller = $this->createController($framework, ['createWidget' => ['id' => 'w1', 'name' => 'Gizmo']], $strategy);

        try {
            $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"x"}'));
            self::fail('Expected an unprocessable entity exception for a constraint violation.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
            self::assertStringContainsString('name', $exception->getMessage());
        }
        try {
            $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{}'));
            self::fail('Expected a bad request exception for a missing required property.');
        } catch (BadRequestHttpException $exception) {
            self::assertSame(400, $exception->getStatusCode());
            self::assertInstanceOf(InvalidArgumentException::class, $exception->getPrevious());
            self::assertStringContainsString('name', $exception->getMessage());
        }
        self::assertArrayNotHasKey('createWidget', $controller->calls);

        $response = $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"Gizmo"}'));
        self::assertSame(201, $response->getStatusCode());
    }

    public function testLaravelValidationFailuresUseLaravelValidationExceptions(): void
    {
        $container = new Container();
        $container->instance('validator', new ValidationFactory(new Translator(new ArrayLoader(), 'en')));
        Facade::setFacadeApplication($container);

        try {
            $controller = $this->createController(FrameworkTarget::Laravel, ['createWidget' => ['id' => 'w1', 'name' => 'Gizmo']], ValidationStrategy::LaravelValidation);

            try {
                $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"x"}'));
                self::fail('Expected a Laravel validation exception.');
            } catch (ValidationException $exception) {
                self::assertSame(422, $exception->status);
                self::assertArrayHasKey('name', $exception->errors());
            }
            self::assertArrayNotHasKey('createWidget', $controller->calls);

            $response = $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"Gizmo"}'));
            self::assertSame(201, $response->getStatusCode());

            $controller->results['createWidget'] = ['id' => 'w1', 'name' => 'x'];
            $this->expectException(InvalidArgumentException::class);
            $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"Gizmo"}'));
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
        }
    }

    #[DataProvider('requestValidationStrategies')]
    public function testInvalidResponsePayloadsAreReportedAsServerErrors(FrameworkTarget $framework, ValidationStrategy $strategy): void
    {
        $controller = $this->createController($framework, ['getWidget' => ['id' => 'w1', 'name' => 'x']], $strategy);

        try {
            $this->call($controller, 'getWidget', '/widgets/{widgetId}', Request::create('/widgets/w1', 'GET', [], ['session' => 's'], [], ['HTTP_X_REQUEST_ID' => 'r']));
            self::fail('Expected response validation to fail.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotInstanceOf(HttpExceptionInterface::class, $exception);
            self::assertStringContainsString('name', $exception->getMessage());
        }
    }

    #[DataProvider('frameworks')]
    public function testDefaultOperationStubsThrowBadMethodCall(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::None, false);

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('Override createWidget() or createWidgetAction() to implement this operation.');

        $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', '{"name":"Gizmo"}'));
    }

    private function jsonRequest(string $uri, string $method, string $content): Request
    {
        return Request::create($uri, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);
    }

    private function call(object $controller, string $operation, string $routePath, Request $request): Response
    {
        $parameters = $this->matchPath($routePath, $request->getPathInfo());

        if ($this->framework === FrameworkTarget::Laravel) {
            $laravelRequest = LaravelRequest::createFromBase($request);
            $route = new LaravelRoute($request->getMethod(), ltrim($routePath, '/'), []);
            $route->bind($laravelRequest);
            $laravelRequest->setRouteResolver(static fn (): LaravelRoute => $route);
            $request = $laravelRequest;
        } else {
            foreach ($parameters as $name => $value) {
                $request->attributes->set($name, $value);
            }
        }

        $response = $controller->{$operation . 'Action'}($request);
        self::assertInstanceOf(Response::class, $response);

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function matchPath(string $routePath, string $path): array
    {
        $pattern = '#^' . preg_replace('/\\\\\{(\w+)\\\\}/', '(?P<$1>[^/]+)', preg_quote($routePath, '#')) . '$#';
        self::assertSame(1, preg_match($pattern, $path, $matches), 'Request path does not match the route.');

        return array_map('rawurldecode', array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY));
    }

    private function enum(string $name, string $value): BackedEnum
    {
        /** @var class-string<BackedEnum> $class */
        $class = $this->namespace . '\\Model\\' . $name;

        return $class::from($value);
    }

    /**
     * Generates the server code and returns a controller subclass that records arguments and returns canned results.
     *
     * @param array<string, mixed> $results            operationId => array payload, [ModelName, payload] or scalar list
     * @param bool                 $overrideOperations false keeps the generated BadMethodCallException stubs
     */
    private function createController(
        FrameworkTarget $framework,
        array $results,
        ValidationStrategy $strategy = ValidationStrategy::None,
        bool $overrideOperations = true,
        string $fixture = 'client-runtime.yaml',
        string $api = 'Widgets',
        bool $typedResponses = false,
        bool $sentinel = false,
        array $jsonResponseMediaTypes = [],
        bool $assumeJsonMultipartNullableScalars = false,
        bool $symfonyRawMultipart = false,
        bool $strictEnumValues = false,
        int $rawMultipartMaxBytes = 67108864,
        int $rawMultipartMaxFileBytes = 52428800,
        bool $autoEnableServerCompatibility = false,
    ): object {
        $this->framework = $framework;
        $this->namespace = 'Generated\\ServerRuntime' . bin2hex(random_bytes(6));

        $config = new GeneratorConfig();
        $config->specFile = $fixture;
        $config->modelNamespace = $this->namespace . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = $this->namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = GenerationTarget::Server;
        $config->frameworkTarget = $framework;
        $config->generateFromArray = true;
        $config->generateToArray = true;
        $config->phpVersion = '8.2';
        $config->validationStrategy = $strategy;
        $config->validateServerRequest = $strategy !== ValidationStrategy::None;
        $config->validateServerResponse = $strategy !== ValidationStrategy::None;
        $config->typedResponses = $typedResponses;
        $config->autoEnableServerCompatibility = $autoEnableServerCompatibility;
        $config->jsonResponseMediaTypes = $jsonResponseMediaTypes;
        $config->assumeJsonMultipartNullableScalars = $assumeJsonMultipartNullableScalars;
        $config->symfonyRawMultipart = $symfonyRawMultipart;
        if ($strictEnumValues) {
            $config->enumUnknownDefault = EnumUnknownDefault::Throw;
        }
        $config->symfonyRawMultipartMaxBytes = $rawMultipartMaxBytes;
        $config->symfonyRawMultipartMaxFileBytes = $rawMultipartMaxFileBytes;
        if ($sentinel) {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        }

        $outputDir = $this->generateCode($config, self::FIXTURES_DIR, false);

        $prefix = $this->namespace . '\\';
        $this->autoloader = static function (string $class) use ($prefix, $outputDir): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $path = $outputDir . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        };
        spl_autoload_register($this->autoloader);

        $controllerClass = $this->namespace . '\\Api\\' . $api . 'ApiController';
        $interface = new ReflectionClass($this->namespace . '\\Api\\' . $api . 'ApiInterface');
        $methods = [];
        foreach ($overrideOperations ? $interface->getMethods() : [] as $method) {
            $parameters = [];
            foreach ($method->getParameters() as $parameter) {
                $parameters[] = $this->renderType($parameter->getType()) . ' $' . $parameter->getName();
            }
            $returnType = $this->renderType($method->getReturnType());
            $name = $method->getName();
            $body = '$this->calls[' . var_export($name, true) . '] = func_get_args();';
            if ($returnType !== 'void') {
                $body .= ' return $this->result(' . var_export($name, true) . ');';
            }
            $methods[] = sprintf('public function %s(%s): %s { %s }', $name, implode(', ', $parameters), $returnType, $body);
        }

        $testClass = 'RecordingController' . bin2hex(random_bytes(4));
        eval(sprintf(
            'namespace %s\\Api; final class %s extends \\%s {
                public array $calls = [];
                public array $results = [];
                private function result(string $operation): mixed {
                    $result = $this->results[$operation] ?? null;
                    if (is_array($result) && isset($result[0], $result[1]) && is_string($result[0]) && is_array($result[1])) {
                        $class = %s . $result[0];
                        return $class::fromArray($result[1]);
                    }
                    if (is_array($result) && !array_is_list($result)) {
                        return %s::fromArray($result);
                    }
                    return $result;
                }
                %s
            }',
            $this->namespace,
            $testClass,
            $controllerClass,
            var_export($this->namespace . '\\Model\\', true),
            '\\' . $this->namespace . '\\Model\\Widget',
            implode("\n", $methods),
        ));

        $fqcn = $this->namespace . '\\Api\\' . $testClass;
        $controller = new $fqcn();
        $controller->results = $results;

        return $controller;
    }

    private function renderType(?ReflectionType $type): string
    {
        if ($type instanceof ReflectionUnionType) {
            return implode('|', array_map(fn (ReflectionType $inner): string => $this->renderType($inner), $type->getTypes()));
        }

        if (!$type instanceof ReflectionNamedType) {
            return (string) $type;
        }

        $name = $type->isBuiltin() ? $type->getName() : '\\' . $type->getName();
        if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null') {
            return '?' . $name;
        }

        return $name;
    }
}
