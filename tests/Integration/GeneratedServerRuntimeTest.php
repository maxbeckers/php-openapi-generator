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

/**
 * Executes generated Symfony and Laravel controller actions with real framework request objects.
 */
final class GeneratedServerRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const FIXTURES_DIR = __DIR__ . '/../Fixtures';

    private ?\Closure $autoloader = null;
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

    /** @return iterable<string, array{FrameworkTarget, bool}> */
    public static function frameworksAndTypedResponses(): iterable
    {
        foreach ([false, true] as $typed) {
            foreach (self::frameworks() as $name => [$framework]) {
                yield $name . ($typed ? '-typed' : '-untyped') => [$framework, $typed];
            }
        }
    }

    #[DataProvider('frameworksAndTypedResponses')]
    public function testJsonResponseObjectShapes(FrameworkTarget $framework, bool $typed): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml', api: 'Objects', typedResponses: $typed);
        $empty = $this->namespace . '\\Model\\EmptyObject';
        $container = $this->namespace . '\\Model\\Container';
        $state = $this->namespace . '\\Model\\State';
        $booleanState = $this->namespace . '\\Model\\BooleanState';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $cases = [
            ['getEmpty', '/empty', $empty::fromArray([]), '{}'],
            ['getObjects', '/objects', [$empty::fromArray([])], '[{}]'],
            ['getObjects', '/objects', [], '[]'],
            ['getNested', '/nested', $container::fromArray(['child' => [], 'children' => [[]], 'empty_array' => []]), '{"child":{},"children":[{}],"empty_array":[]}'],
            ['getState', '/state', $state::fromArray('ready'), '"ready"'],
            ['getBooleanState', '/boolean-state', $booleanState::fromArray(false), 'false'],
            ['getBooleanStates', '/boolean-states', [$booleanState::fromArray(false), $booleanState::fromArray(true)], '[false,true]'],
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
        self::assertInstanceOf(\DateTimeImmutable::class, $arguments[8]);
        self::assertSame('2026-01-02 00:00:00', $arguments[8]->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-02T03:04:05+00:00', $arguments[9]->format(\DateTimeInterface::RFC3339));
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

        foreach (['metadata=other', 'metadata=null&metadata%5Bk%5D=value', 'metadata=null&metadata=null'] as $query) {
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
            'Content-Type' => 'application/vnd.widget+json',
        ]);
        $controller->results['fetchWidget'] = $apiResponse;

        $response = $this->call($controller, 'fetchWidget', '/widgets/{id}', Request::create('/widgets/w1'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('created', $response->headers->get('X-Variant'));
        self::assertSame('application/vnd.widget+json', $response->headers->get('Content-Type'));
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
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('Undocumented success status 202', $exception->getMessage());
        }
        $controller->results['fetchWidget'] = new $responseClass(304, null);
        $this->expectException(\UnexpectedValueException::class);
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
        self::assertSame('2026-03-04T05:06:07+02:00', $since->format(\DateTimeInterface::RFC3339));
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
            $framework, [], ValidationStrategy::NativeMethod, fixture: 'openai-live-model-id.yaml', api: 'Live',
        );
        $response = $this->call($controller, 'acceptCall', '/live/calls/accept', $this->jsonRequest(
            '/live/calls/accept', 'POST', '{"model":"custom-live"}',
        ));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('custom-live', $controller->calls['acceptCall'][0]->model);
        $this->expectException(UnprocessableEntityHttpException::class);
        $this->call($controller, 'acceptCall', '/live/calls/accept', $this->jsonRequest(
            '/live/calls/accept', 'POST', '{"model":""}',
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
                '/files', 'POST', ['purpose' => 'batch', 'expires_after' => $value], [],
                ['file' => new UploadedFile($file, 'input.jsonl', 'application/octet-stream', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            );
            $response = $this->call($controller, 'uploadFile', '/files', $request('{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}'));
            self::assertSame(204, $response->getStatusCode());
            $body = $controller->calls['uploadFile'][0];
            self::assertSame('file bytes', $body->file);
            self::assertSame('{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}', json_encode($body->expiresAfter->toRequestArray(), JSON_THROW_ON_ERROR));
            $emptyDetails = Request::create(
                '/files', 'POST', ['purpose' => 'batch', 'details' => '{}'], [],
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
    public function testOpenAiFileUploadJsonPartWithDefaultPresence(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'openai-files-multipart.yaml', api: 'Files');
        $file = tempnam(sys_get_temp_dir(), 'openapi-file-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFfile");
        try {
            $request = static fn (array $fields): Request => Request::create(
                '/files', 'POST', $fields, [],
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

    #[DataProvider('frameworks')]
    public function testMultipartScalarFieldsAreParsed(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'multipart-scalar-fields.yaml', api: 'Audio');
        $file = tempnam(sys_get_temp_dir(), 'openapi-audio-');
        self::assertNotFalse($file);
        file_put_contents($file, "\x00\xFFaudio");
        try {
            $response = $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                '/audio/translations', 'POST',
                ['model' => 'custom-whisper', 'prompt' => 'hello', 'response_format' => 'text', 'temperature' => '0.5', 'count' => '7', 'enabled' => 'false', 'weights' => ['1.5', '2.5']],
                [], ['file' => new UploadedFile($file, 'audio.mp3', 'audio/mpeg', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            $body = $controller->calls['createTranslation'][0];
            $minimal = $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                '/audio/translations', 'POST', ['model' => 'whisper-1'], [],
                ['file' => new UploadedFile($file, 'audio.mp3', 'audio/mpeg', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            $minimalBody = $controller->calls['createTranslation'][0];
            $empty = $this->call($controller, 'createTranslation', '/audio/translations', Request::create(
                '/audio/translations', 'POST', ['model' => ''], [],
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
                    '/audio/translations', 'POST', ['model' => 'whisper-1', $name => $value],
                    [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
                ));
                self::fail('Invalid multipart scalar was accepted: ' . $name);
            } catch (BadRequestHttpException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testJsonAndMultipartRequestsSelectParser(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::NativeMethod, fixture: 'json-multipart-request.yaml', api: 'Containers');
        $path = '/containers/c1/files';
        $response = $this->call($controller, 'createContainerFile', '/containers/{container_id}/files', Request::create(
            $path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"file_id":"file-1"}',
        ));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('file-1', $controller->calls['createContainerFile'][1]->fileId);
        $empty = $this->call($controller, 'createContainerFile', '/containers/{container_id}/files', Request::create(
            $path, 'POST', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        ));
        self::assertSame(204, $empty->getStatusCode());
        self::assertNull($controller->calls['createContainerFile'][1]->fileId);
        $optionalRequest = Request::create('/optional', 'POST');
        $optionalRequest->headers->remove('Content-Type');
        self::assertSame(204, $this->call($controller, 'optionalUpload', '/optional', $optionalRequest)->getStatusCode());
        self::assertNull($controller->calls['optionalUpload'][0]);
        self::assertSame(204, $this->call($controller, 'optionalUpload', '/optional', Request::create(
            '/optional', 'POST', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        ))->getStatusCode());
        self::assertNotNull($controller->calls['optionalUpload'][0]);
        try {
            $this->call($controller, 'requiredUpload', '/required', Request::create(
                '/required', 'POST', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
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
                $path, 'POST', [], [], ['file' => new UploadedFile($file, 'data.bin', 'application/octet-stream', null, true)],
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
                    $path, 'POST', [], [], [], ['CONTENT_TYPE' => $type], $content,
                ));
                self::fail('Expected invalid request to be rejected.');
            } catch (BadRequestHttpException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('frameworks')]
    public function testMultipartRejectsMissingRequiredFields(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'request-representations.yaml');
        $request = Request::create(
            '/uploads', 'POST', ['purpose' => 'fine-tune'], [], [],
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
                '/uploads', 'POST', [], [],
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
                '/uploads', 'POST', ['purpose' => ''], [],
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
                '/uploads', 'POST', ['purpose' => 'fine-tune'], [],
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
        $controller->results['renderRaw'] = new $responseClass(200, '<p>Hello</p>', ['X-CommonMarker-Version' => '1']);
        $request = Request::create('/markdown/raw', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'Hello');
        $response = $this->call($controller, 'renderRaw', '/markdown/raw', $request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<p>Hello</p>', $response->getContent());
        self::assertSame('1', $response->headers->get('X-CommonMarker-Version'));
        $controller->results['renderRaw'] = new $responseClass(304, null, ['ETag' => '"abc"']);
        $response = $this->call($controller, 'renderRaw', '/markdown/raw', $request);
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame('"abc"', $response->headers->get('ETag'));
        $controller->results['renderRaw'] = new $responseClass(304, 'invalid');
        $this->expectException(\UnexpectedValueException::class);
        $this->call($controller, 'renderRaw', '/markdown/raw', $request);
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
            '/markdown/raw', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/x-markdown'], 'Hello',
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
            ['downloadImage', '/image', ['Content-Type' => 'application/json']],
            ['downloadImage', '/image', ['Content-Type' => ['image/png', 'image/jpeg']]],
        ] as [$operation, $path, $headers]) {
            $controller->results[$operation] = new $responseClass(200, 'bytes', $headers);
            try {
                $this->call($controller, $operation, $path, Request::create($path));
                self::fail('Invalid wildcard response Content-Type was accepted.');
            } catch (\UnexpectedValueException $exception) {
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
        $this->expectException(\UnexpectedValueException::class);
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
        $this->expectException(\UnexpectedValueException::class);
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
        $cases = [
            ['getCommit', '/commit', 200, $commit::fromArray(['id' => 'ab']), 'application/json', '{"id":"ab"}'],
            ['getCommit', '/commit', 200, "diff\x00\xFF", 'application/vnd.github.diff', "diff\x00\xFF"],
            ['getCommit', '/commit', 200, 'patch', 'application/vnd.github.patch', 'patch'],
            ['download', '/download', 200, 'quoted "value"', 'application/json', '"quoted \\"value\\""'],
            ['download', '/download', 200, "PK\x00\xFF", 'application/zip', "PK\x00\xFF"],
            ['getStars', '/stars', 200, [$commit::fromArray(['id' => 'ab'])], 'application/json', '[{"id":"ab"}]'],
            ['getStars', '/stars', 200, [$star::fromArray([])], 'application/vnd.github.v3.star+json', '[{}]'],
            ['getAnalysis', '/analysis', 200, (object) [], 'application/sarif+json', '{}'],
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
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('without content', $exception->getMessage());
        }
        foreach ([
            ['getCommit', '/commit', 'bytes', []],
            ['getCommit', '/commit', 'bytes', ['Content-Type' => 'application/json']],
            ['getCommit', '/commit', $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/vnd.github.diff']],
            ['getStars', '/stars', [$commit::fromArray(['id' => 'ab'])], ['Content-Type' => 'application/vnd.github.v3.star+json']],
            ['getStars', '/stars', [2 => $star::fromArray([])], ['Content-Type' => 'application/vnd.github.v3.star+json']],
            ['getAnalysis', '/analysis', [], ['Content-Type' => 'application/sarif+json']],
            ['download', '/download', 'bytes', ['Content-Type' => ['application/zip', 'application/json']]],
        ] as [$operation, $path, $body, $headers]) {
            $controller->results[$operation] = new $responseClass(200, $body, $headers);
            try {
                $this->call($controller, $operation, $path, Request::create($path));
                self::fail('Incompatible response alternative was accepted.');
            } catch (\UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $controller->results['getError'] = new $responseClass(400, $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/problem+json']);
        try {
            $this->call($controller, 'getError', '/error', Request::create('/error'));
            self::fail('A mismatched error model was accepted.');
        } catch (\UnexpectedValueException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        $controller->results['getCommit'] = new $responseClass(200, $commit::fromArray(['id' => 'x']), ['Content-Type' => 'application/json']);
        $this->expectException(\InvalidArgumentException::class);
        $this->call($controller, 'getCommit', '/commit', Request::create('/commit'));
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
            } catch (\UnexpectedValueException) {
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
        $this->expectException(\InvalidArgumentException::class);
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
            $this->expectException(\InvalidArgumentException::class);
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
            } catch (\UnexpectedValueException $exception) {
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
    public function testTypedJsonErrorWithoutSuccessResponse(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], fixture: 'server-success-media-alternatives.yaml', api: 'Responses', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $star = $this->namespace . '\\Model\\Star';
        $controller->results['getErrorOnly'] = new $responseClass(400, $star::fromArray(['name' => 'example']), ['Content-Type' => 'application/problem+json']);

        $response = $this->call($controller, 'getErrorOnly', '/error-only', Request::create('/error-only'));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['name' => 'example'], json_decode((string) $response->getContent(), true));

        $controller->results['getErrorOnly'] = new $responseClass(400, 'not a model', ['Content-Type' => 'application/problem+json']);
        $this->expectException(\UnexpectedValueException::class);
        $this->call($controller, 'getErrorOnly', '/error-only', Request::create('/error-only'));
    }

    #[DataProvider('requestValidationStrategies')]
    public function testTypedJsonErrorsValidateModelsForBodylessSuccess(FrameworkTarget $framework, ValidationStrategy $strategy): void
    {
        $controller = $this->createController($framework, [], $strategy, fixture: 'server-success-media-alternatives.yaml', api: 'Responses', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $commit = $this->namespace . '\\Model\\Commit';
        $controller->results['getError'] = new $responseClass(400, $commit::fromArray(['id' => 'x']), ['Content-Type' => 'application/json']);
        $this->expectException(\InvalidArgumentException::class);
        $this->call($controller, 'getError', '/error', Request::create('/error'));
    }

    #[DataProvider('requestValidationStrategies')]
    public function testInvalidRequestPayloadsAreRejectedAsUnprocessable(FrameworkTarget $framework, ValidationStrategy $strategy): void
    {
        $controller = $this->createController($framework, ['createWidget' => ['id' => 'w1', 'name' => 'Gizmo']], $strategy);

        foreach (['{"name":"x"}', '{}'] as $content) {
            try {
                $this->call($controller, 'createWidget', '/widgets', $this->jsonRequest('/widgets', 'POST', $content));
                self::fail('Expected an unprocessable entity exception for ' . $content);
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame(422, $exception->getStatusCode());
                self::assertInstanceOf(\InvalidArgumentException::class, $exception->getPrevious());
                self::assertStringContainsString('name', $exception->getMessage());
            }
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
            $this->expectException(\InvalidArgumentException::class);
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
        } catch (\InvalidArgumentException $exception) {
            self::assertNotInstanceOf(HttpExceptionInterface::class, $exception);
            self::assertStringContainsString('name', $exception->getMessage());
        }
    }

    #[DataProvider('frameworks')]
    public function testDefaultOperationStubsThrowBadMethodCall(FrameworkTarget $framework): void
    {
        $controller = $this->createController($framework, [], ValidationStrategy::None, false);

        $this->expectException(\BadMethodCallException::class);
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

    private function enum(string $name, string $value): \BackedEnum
    {
        /** @var class-string<\BackedEnum> $class */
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
        $interface = new \ReflectionClass($this->namespace . '\\Api\\' . $api . 'ApiInterface');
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

    private function renderType(?\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionUnionType) {
            return implode('|', array_map(fn (\ReflectionType $inner): string => $this->renderType($inner), $type->getTypes()));
        }

        if (!$type instanceof \ReflectionNamedType) {
            return (string) $type;
        }

        $name = $type->isBuiltin() ? $type->getName() : '\\' . $type->getName();
        if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null') {
            return '?' . $name;
        }

        return $name;
    }
}
