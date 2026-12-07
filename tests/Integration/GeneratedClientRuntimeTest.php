<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface as PsrClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use BackedEnum;
use Closure;
use DateTimeImmutable;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use UnexpectedValueException;
use ValueError;
use stdClass;

/**
 * Executes generated API clients against fake transports for every HTTP client adapter.
 */
final class GeneratedClientRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const FIXTURES_DIR = __DIR__ . '/../Fixtures';
    private const BASE_URL = 'https://api.example.test/v1/';
    private const JSON = ['Content-Type' => 'application/json'];

    private ?Closure $autoloader = null;
    private string $namespace;

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $requests = [];

    /** @var list<array{int, array<string, string|list<string>>, string}> */
    private array $responses = [];

    /** @var list<array<string, mixed>> */
    private array $guzzleOptions = [];

    private ?MockHandler $guzzleHandler = null;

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
     * @return iterable<string, array{HttpClientAdapter}>
     */
    public static function adapters(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            yield $adapter->value => [$adapter];
        }
    }

    public static function nullableMultipartScalarAdapters(): iterable
    {
        foreach (self::adapters() as $name => [$adapter]) {
            foreach (['multipart-nullable-json-scalars.yaml', 'multipart-nullable-json-scalars-30.yaml'] as $fixture) {
                yield $name . '-' . $fixture => [$adapter, $fixture];
            }

        }
    }

    public static function adaptersAndTypedResponses(): iterable
    {
        foreach (self::adapters() as $name => [$adapter]) {
            foreach ([false, true] as $typed) {
                yield $name . ($typed ? '-typed' : '-untyped') => [$adapter, $typed];
            }
        }
    }

    #[DataProvider('adaptersAndTypedResponses')]
    public function testNestedScalarArrayResponses(HttpClientAdapter $adapter, bool $typed): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'nested-array-responses.yaml', typedResponses: $typed);
        $client = $this->instantiateClient($adapter, api: 'Stats');
        $this->queueResponse(200, self::JSON, '[[1,-2,3],[],[4]]');
        $this->queueResponse(200, self::JSON, '[[[1,2.5],[]],[]]');
        $this->queueResponse(204, [], '');
        $this->queueResponse(200, self::JSON, '[[{"id":7}],[]]');
        $this->queueResponse(200, self::JSON, '[["ready","pending"],[]]');

        $frequency = $client->getFrequency();
        $measurements = $client->getMeasurements();
        $empty = $client->getFrequency();
        $records = $client->getRecords();
        $states = $client->getStates();
        self::assertSame([[1, -2, 3], [], [4]], $typed ? $frequency->body : $frequency);
        self::assertSame([[[1.0, 2.5], []], []], $typed ? $measurements->body : $measurements);
        self::assertNull($typed ? $empty->body : $empty);
        $records = $typed ? $records->body : $records;
        $states = $typed ? $states->body : $states;
        self::assertSame(7, $records[0][0]->toArray()['id']);
        self::assertSame('ready', $states[0][0]->value);
        self::assertSame([], $records[1]);
        self::assertSame([], $states[1]);

        foreach (['[{}]', '[[1,"2"]]', '[[1],null]'] as $body) {
            $this->queueResponse(200, self::JSON, $body);
            try {
                $client->getFrequency();
                self::fail('Invalid nested response must be rejected: ' . $body);
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('getFrequency', $exception->getMessage());
            }
            foreach ([['getRecords', '[[[]]]'], ['getStates', '[["invalid"]]']] as [$method, $body]) {
                $this->queueResponse(200, self::JSON, $body);
                try {
                    $client->$method();
                    self::fail('Invalid nested response must be rejected: ' . $body);
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString($method, $exception->getMessage());
                }
            }
        }
    }

    public static function openApiVersionAdapters(): iterable
    {
        foreach (self::adapters() as $name => [$adapter]) {
            yield $name . '-31' => [$adapter, ''];
            yield $name . '-30' => [$adapter, '-30'];
        }
    }

    public static function multipartOpenObjectAdapters(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            foreach ([ValidationStrategy::None, ValidationStrategy::SymfonyConstraints] as $strategy) {
                yield $adapter->value . '-' . $strategy->value => [$adapter, $strategy];
            }
        }
    }

    public static function composedOpenObjectAdapters(): iterable
    {
        foreach (self::adapters() as $name => [$adapter]) {
            yield 'composed-' . $name => [$adapter, 'openai-files-multipart-composed.yaml'];
        }
    }

    public static function composedOpenObjectAdapterStrategies(): iterable
    {
        foreach (self::multipartOpenObjectAdapters() as $name => [$adapter, $strategy]) {
            yield 'composed-' . $name => [$adapter, $strategy, 'openai-files-multipart-composed.yaml'];
        }
    }

    #[DataProvider('adapters')]
    public function testJsonRequestObjectShapes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml');
        $client = $this->instantiateClient($adapter, api: 'Objects');
        $empty = $this->model('EmptyObject');
        $container = $this->model('Container');
        $state = $this->model('State');
        $booleanState = $this->model('BooleanState');
        for ($i = 0; $i < 7; ++$i) {
            $this->queueResponse(204, [], '');
        }
        $client->postEmpty($empty::fromArray([]));
        $client->postObjects([$empty::fromArray([])]);
        $client->postObjects([]);
        $client->postNested($container::fromArray(['child' => [], 'children' => [[]], 'empty_array' => []]));
        $client->postState($state::fromArray('ready'));
        $client->postBooleanState($booleanState::fromArray(false));
        $client->postBooleanStates([$booleanState::fromArray(false), $booleanState::fromArray(true)]);
        self::assertSame(
            ['{}', '[{}]', '[]', '{"child":{},"children":[{}],"empty_array":[]}', '"ready"', 'false', '[false,true]'],
            array_column($this->requests, 'body'),
        );
    }

    #[DataProvider('adapters')]
    public function testJsonEnumArrayResponses(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml');
        $client = $this->instantiateClient($adapter, api: 'Objects');
        $enum = $this->model('BooleanState');
        $this->queueResponse(200, self::JSON, '[false,true]');
        $this->queueResponse(200, self::JSON, '[null]');
        self::assertSame([$enum::fromArray(false), $enum::fromArray(true)], $client->getBooleanStates());
        $this->expectException(UnexpectedValueException::class);
        $client->getBooleanStates();
    }

    #[DataProvider('adapters')]
    public function testObjectUnionRequestShapes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml');
        $client = $this->instantiateClient($adapter, api: 'Objects');
        $union = $this->model('ObjectUnion');
        $container = $this->model('UnionContainer');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $client->postUnion($union::fromArray([]));
        $client->postUnionContainer($container::fromArray(['child' => [], 'children' => [[], ['value' => 'ok']]]));

        self::assertSame(['{}', '{"child":{},"children":[{},{"value":"ok"}]}'], array_column($this->requests, 'body'));
    }

    #[DataProvider('adapters')]
    public function testSchemaLessJsonRequestAcceptsDifferentJsonValues(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'optional-json-request-bodies.yaml');
        $client = $this->instantiateClient($adapter, api: 'Bodies');
        foreach ([null, 42, 'text', ['value'], (object) []] as $body) {
            $this->queueResponse(204, [], '');
            $client->optionalObject($body);
        }

        self::assertSame(['', '42', '"text"', '["value"]', '{}'], array_column($this->requests, 'body'));
    }

    #[DataProvider('adapters')]
    public function testObjectUnionResponseShapes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml');
        $client = $this->instantiateClient($adapter, api: 'Objects');
        $this->queueResponse(200, self::JSON, '{}');
        $this->queueResponse(200, self::JSON, '{"value":"ok"}');
        $this->queueResponse(200, self::JSON, '[]');
        self::assertSame('{}', json_encode($client->getUnion()->toResponseJsonValue(), JSON_THROW_ON_ERROR));
        self::assertSame('{"value":"ok"}', json_encode($client->getUnion()->toResponseJsonValue(), JSON_THROW_ON_ERROR));
        $this->expectException(UnexpectedValueException::class);
        $client->getUnion();
    }

    #[DataProvider('adapters')]
    public function testInvalidJsonEnumResponseIsReported(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml');
        $client = $this->instantiateClient($adapter, api: 'Objects');
        $this->queueResponse(200, self::JSON, '"not-a-boolean"');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('valid enum response');
        $client->getBooleanState();
    }

    #[DataProvider('adapters')]
    public function testModelResponsesPreserveObjectAndArrayShapes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml');
        $client = $this->instantiateClient($adapter, api: 'Objects');
        $this->queueResponse(200, self::JSON, '{}');
        $this->queueResponse(200, self::JSON, '[]');
        $this->queueResponse(200, self::JSON, '[{}]');
        self::assertInstanceOf($this->model('EmptyObject'), $client->getEmpty());
        self::assertSame([], $client->getObjects());
        self::assertInstanceOf($this->model('EmptyObject'), $client->getObjects()[0]);

        foreach ([
            ['getEmpty', '[]'],
            ['getEmpty', '[{}]'],
            ['getObjects', '{}'],
            ['getObjects', '[[]]'],
            ['getObjects', '[{},[]]'],
        ] as [$method, $body]) {
            $this->queueResponse(200, self::JSON, $body);
            try {
                $client->$method();
                self::fail('Expected an invalid JSON shape to be rejected.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('JSON', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testNestedDirectionalRequestSerialization(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'nested-directional-models.yaml');
        $client = $this->instantiateClient($adapter, api: 'Records');
        $class = $this->model('Derived');
        $child = ['name' => 'Ada', 'id' => 17, 'secret' => 'private'];
        $model = $class::fromArray([
            'child' => $child,
            'children' => [$child],
            'base_id' => 'server',
            'base_secret' => 'client',
            'extra' => $child,
        ]);
        $this->queueResponse(200, self::JSON, json_encode($model->toResponseArray(), JSON_THROW_ON_ERROR));
        $client->createRecord($model);
        $payload = json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['name' => 'Ada', 'secret' => 'private'], $payload['child']);
        self::assertSame([['name' => 'Ada', 'secret' => 'private']], $payload['children']);
        self::assertSame(['name' => 'Ada', 'secret' => 'private'], $payload['extra']);
        self::assertArrayNotHasKey('base_id', $payload);
        self::assertSame('client', $payload['base_secret']);
    }

    public function testNormalizedApiTagCollisionsGenerateDistinctClientClasses(): void
    {
        $adapter = HttpClientAdapter::Guzzle;
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'api-tag-name-collisions.yaml');
        $clientFiles = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->generatedCodeOutputDir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if ($file->isFile()
                && str_ends_with($file->getFilename(), 'Client.php')
                && !str_ends_with($file->getFilename(), 'ClientInterface.php')
            ) {
                $clientFiles[] = $file->getPathname();
            }
        }
        self::assertCount(2, $clientFiles);

        foreach ($clientFiles as $clientFile) {
            $clientClass = $this->namespace . '\\Api\\' . basename($clientFile, '.php');
            self::assertInstanceOf(
                $clientClass,
                new $clientClass($this->guzzleClient(), self::BASE_URL),
            );
        }
    }

    #[DataProvider('adapters')]
    public function testMultipleRequestMediaTypesRequireAndUseAnExplicitSelection(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'multiple-request-media-types.yaml');
        $client = $this->instantiateClient($adapter, api: 'Archives');
        $this->queueResponse(204, [], '');

        $client->uploadArchive('Application/X-Tar; charset=binary', 'archive-1', 'query-value', 'archive-bytes');

        self::assertSame('PUT', $this->requests[0]['method']);
        self::assertSame(
            'https://api.example.test/v1/archives/archive-1?requestMediaType=query-value',
            $this->requests[0]['url'],
        );
        self::assertSame('application/x-tar', $this->requests[0]['headers']['content-type']);
        self::assertSame('archive-bytes', $this->requests[0]['body']);

        try {
            $client->uploadArchive('application/zip', 'archive-1', 'query-value', 'archive-bytes');
            self::fail('Undeclared request media types should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('application/zip', $exception->getMessage());
        }

        self::assertCount(1, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testJsonAndMultipartRequestsSelectWireEncoding(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'json-multipart-request.yaml');
        $client = $this->instantiateClient($adapter, api: 'Containers');
        $model = $this->model('CreateContainerFileBody');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $client->createContainerFile('application/json', 'c1', $model::fromArray(['file_id' => 'file-1']));
        $client->createContainerFile('Multipart/Form-Data; boundary=ignored', 'c1', $model::fromArray(['file' => "\x00\xFFdata"]), ['file' => ['filename' => 'data.bin']]);
        $client->createContainerFile('application/json', 'c1', $model::fromArray([]));
        self::assertSame('application/json', $this->requests[0]['headers']['content-type']);
        self::assertSame(['file_id' => 'file-1'], json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith('multipart/form-data; boundary=', $this->requests[1]['headers']['content-type']);
        self::assertStringContainsString('filename="data.bin"', $this->requests[1]['body']);
        self::assertStringContainsString("\x00\xFFdata", $this->requests[1]['body']);
        self::assertSame('{}', $this->requests[2]['body']);
        $this->queueResponse(204, [], '');
        $client->optionalUpload('application/json', null);
        self::assertSame('', $this->requests[3]['body']);
        try {
            $client->createContainerFile('application/json', 'c1', $model::fromArray(['file_id' => 'file-1']), ['file' => ['filename' => 'data.bin']]);
            self::fail('JSON requests must not silently discard multipart metadata.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Multipart', $exception->getMessage());
        }
        try {
            $client->optionalUpload('application/json', null, ['file' => ['filename' => 'data.bin']]);
            self::fail('JSON requests must not silently discard multipart metadata.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Multipart', $exception->getMessage());
        }
    }

    #[DataProvider('adapters')]
    public function testGitHubRawMarkdownRequestMediaTypes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'github-markdown-raw.yaml');
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $client = $this->instantiateClient($adapter, api: 'Markdown');
        $body = "# Hello **world**\n\x00";

        foreach (['text/plain', 'text/x-markdown'] as $index => $mediaType) {
            $this->queueResponse(204, [], '');
            $client->renderRaw($mediaType, $body);
            self::assertSame('POST', $this->requests[$index]['method']);
            self::assertSame('https://api.example.test/v1/markdown/raw', $this->requests[$index]['url']);
            self::assertSame($mediaType, $this->requests[$index]['headers']['content-type'] ?? null);
            self::assertSame($body, $this->requests[$index]['body']);
        }

        $this->queueResponse(204, [], '');
        $client->renderRaw('text/plain', null);
        self::assertSame('', $this->requests[2]['body']);

        try {
            $client->renderRaw('application/json', $body);
            self::fail('Undeclared request media types should be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('application/json', $exception->getMessage());
        }
        self::assertCount(3, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testTypedServerSentEventResponsesAcrossClientAdapters(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'server-sent-events.yaml',
            typedResponses: true,
        );
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $client = $this->instantiateClient($adapter, api: 'Events');
        $payload = [
            'type' => 'response.output_text.delta',
            'item_id' => 'msg_1',
            'output_index' => 0,
            'content_index' => 0,
            'delta' => 'hello',
            'sequence_number' => 1,
            'logprobs' => [],
        ];
        $this->queueResponse(200, ['Content-Type' => 'text/event-stream; charset=utf-8'], 'data: ' . json_encode($payload, JSON_THROW_ON_ERROR) . "\r\n\r\n");

        $response = $client->streamEvents();
        $streamClass = $this->namespace . '\\Api\\ServerSentEventStream';
        self::assertInstanceOf($streamClass, $response->body);
        if ($adapter === HttpClientAdapter::Guzzle) {
            self::assertTrue($this->guzzleOptions[0]['stream'] ?? false);
        }
        $events = iterator_to_array($response->body, false);
        self::assertCount(1, $events);
        self::assertSame(json_encode($payload, JSON_THROW_ON_ERROR), $events[0]->data);
        $eventClass = $this->model('ResponseTextDeltaEvent');
        $decoded = $events[0]->decodeDataAs($eventClass);
        self::assertSame('hello', $decoded->delta);
        self::assertSame('msg_1', $decoded->itemId);

        $this->queueResponse(200, self::JSON, '{"id":"snapshot","cursor":"c1"}');
        $snapshot = $client->streamEventsOrSnapshot();
        self::assertSame('snapshot', $snapshot->body->id);
        self::assertSame('c1', $snapshot->body->cursor);

        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{}');
        try {
            $client->streamEvents();
            self::fail('An undeclared stream response type must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Expected text/event-stream', $exception->getMessage());
        }

        $this->queueResponse(200, ['Content-Type' => ['text/event-stream', 'application/json']], '');
        try {
            $client->streamEvents();
            self::fail('Ambiguous stream response types must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Multiple response Content-Type values', $exception->getMessage());
        }
        self::assertCount(4, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testArrayRequestBodyIsDocumentedInClientAndInterface(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'array-request-body.yaml');
        foreach (['RecordsApiClient.php', 'RecordsApiClientInterface.php'] as $file) {
            $source = file_get_contents($this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . $file);
            self::assertIsString($source);
            self::assertStringContainsString('@param array<array-key, mixed>|null $body', $source);
            self::assertStringContainsString('function createUnconstrained(mixed $filter, mixed $body)', $source);
            self::assertStringContainsString('function createWithoutSchema(mixed $body)', $source);
        }
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
    }

    #[DataProvider('adapters')]
    public function testOpenApi32QueryMethodSendsBody(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'openapi-32-query.yaml');
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(200, self::JSON, '{"value":"matched"}');

        $input = ($this->model('SearchInput'))::fromArray(['term' => 'example']);
        $result = $client->search($input);

        self::assertSame('matched', $result->value);
        self::assertSame('QUERY', $this->requests[0]['method']);
        self::assertSame('https://api.example.test/v1/search', $this->requests[0]['url']);
        self::assertSame(['term' => 'example'], json_decode($this->requests[0]['body'], true));
    }

    #[DataProvider('adapters')]
    public function testGitHubMultiSegmentPathEncoding(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'github-multi-segment-paths.yaml');
        $client = $this->instantiateClient($adapter, api: 'Repositories');
        foreach (range(1, 4) as $_) {
            $this->queueResponse(204, [], '');
        }
        $client->getContent('some org', 'dir/a b/ü#%.txt');
        $client->getStorageRecords('sha256:abc/part');
        $client->getPlain('a/b');
        $client->getQuery('refs/heads/main');
        self::assertSame('https://api.example.test/v1/repos/some%20org/contents/dir/a%20b/%C3%BC%23%25.txt', $this->requests[0]['url']);
        self::assertSame('https://api.example.test/v1/artifacts/sha256%3Aabc/part/metadata/storage-records', $this->requests[1]['url']);
        self::assertSame('https://api.example.test/v1/plain/a%2Fb', $this->requests[2]['url']);
        self::assertSame('https://api.example.test/v1/query?ref=refs%2Fheads%2Fmain', $this->requests[3]['url']);
        foreach (['', '/a', 'a/', 'a//b', '.', '..', 'a/../b', 'a/./b'] as $invalid) {
            try {
                $client->getContent('owner', $invalid);
                self::fail('Unsafe multi-segment path must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(4, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testRequestLinePathQueryHeadersAndCookiesAreSerialized(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter);
        $this->queueResponse(200, self::JSON, '{"id":"w1","name":"Widget"}');
        $this->queueResponse(200, self::JSON, '{"id":"w2","name":"Widget"}');

        $widget = $client->getWidget(
            'a b/ü',
            true,
            5,
            ['red', 'blue'],
            [1, 2],
            ['big', 'round'],
            ['x', 'y'],
            $this->enum('WidgetStatus', 'archived'),
            new DateTimeImmutable('2026-01-02 12:30:00'),
            new DateTimeImmutable('2026-01-02T03:04:05+00:00'),
            'req-1',
            ['trace-a', 'trace-b'],
            'abc ;=',
        );

        self::assertInstanceOf($this->model('Widget'), $widget);
        self::assertSame('w1', $widget->id);

        $request = $this->requests[0];
        self::assertSame('GET', $request['method']);
        self::assertSame(
            'https://api.example.test/v1/widgets/a%20b%2F%C3%BC'
            . '?includeArchived=true&limit=5&tags=red&tags=blue&ids=1,2&labels=big%20round&codes=x%7Cy'
            . '&status=archived&since=2026-01-02&updatedAfter=2026-01-02T03%3A04%3A05%2B00%3A00',
            $request['url'],
        );
        self::assertSame('req-1', $request['headers']['x-request-id'] ?? null);
        self::assertSame('trace-a,trace-b', $request['headers']['x-trace'] ?? null);
        self::assertSame('session=abc%20%3B%3D', $request['headers']['cookie'] ?? null);

        $client->getWidget('w2', false, null, null, null, null, null, null, null, null, 'req-2', null, 's2');

        $request = $this->requests[1];
        self::assertSame('https://api.example.test/v1/widgets/w2?includeArchived=false', $request['url']);
        self::assertArrayNotHasKey('x-trace', $request['headers']);
        self::assertSame('req-2', $request['headers']['x-request-id'] ?? null);
        self::assertSame('session=s2', $request['headers']['cookie'] ?? null);
    }

    #[DataProvider('adapters')]
    public function testDeepObjectAndAllowReservedQueryParameters(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'parameter-serialization.yaml');
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(204, [], '');

        $filter = ($this->model('Filter'))::fromArray(['term' => 'a b', 'page' => 2]);
        $client->searchWidgets($filter, 'https://example.test/a?b&c=d#frag');

        $deepObjectPrefix = $adapter->value === 'symfony' ? 'filter[' : 'filter%5B';
        $deepObjectSuffix = $adapter->value === 'symfony' ? ']' : '%5D';
        $questionMark = $adapter->value === 'symfony' ? '%3F' : '?';
        self::assertSame(
            'https://api.example.test/v1/search?' . $deepObjectPrefix . 'term' . $deepObjectSuffix . '=a%20b'
            . '&' . $deepObjectPrefix . 'page' . $deepObjectSuffix . '=2'
            . '&query=https://example.test/a' . $questionMark . 'b&c=d%23frag',
            $this->requests[0]['url'],
        );
    }

    #[DataProvider('adapters')]
    public function testExplodedFormObjectQueryParametersAreFlattened(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'parameter-serialization.yaml');
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');

        $filter = ($this->model('Filter'))::fromArray(['term' => 'a b', 'page' => 2]);
        $client->searchFlatWidgets($filter);
        $client->searchFlatWidgets(null);
        $client->searchFlatWidgets(($this->model('Filter'))::fromArray([]));

        self::assertSame(
            'https://api.example.test/v1/search-flat?term=a%20b&page=2',
            $this->requests[0]['url'],
        );
        self::assertSame('https://api.example.test/v1/search-flat', $this->requests[1]['url']);
        self::assertSame('https://api.example.test/v1/search-flat', $this->requests[2]['url']);
    }

    #[DataProvider('adapters')]
    public function testMetadataQueryMapsPreserveValuesAndEnforceBounds(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'openai-metadata-query.yaml');
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(204, [], '');
        $client->listSessions(['k ey' => '', 'topic' => 'a&b', str_repeat('k', 64) => str_repeat('v', 512)], 3);
        $url = $this->requests[0]['url'];
        self::assertStringContainsString('k%20ey', $url);
        self::assertStringContainsString('=a%26b', $url);
        self::assertStringContainsString(str_repeat('k', 64), $url);
        self::assertStringContainsString(str_repeat('v', 512), $url);
        self::assertStringContainsString('limit=3', $url);

        foreach ([
            ['' => 'v'],
            [str_repeat('k', 65) => 'v'],
            ['key' => str_repeat('v', 513)],
            array_fill_keys(array_map(static fn (int $i): string => 'k' . $i, range(1, 17)), 'v'),
            ['key' => 3],
            ['key' => ['nested']],
            ["\xff" => 'v'],
        ] as $invalid) {
            try {
                $client->listSessions($invalid, null);
                self::fail('Expected invalid metadata to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('metadata', $exception->getMessage());
            }
        }
        $this->queueResponse(204, [], '');
        $client->listSessions([], null);
        self::assertSame('https://api.example.test/v1/sessions', $this->requests[1]['url']);
        $this->queueResponse(204, [], '');
        $client->listSessions([str_repeat('é', 64) => str_repeat('é', 512)], null);
        self::assertStringContainsString('%C3%A9', $this->requests[2]['url']);
        $this->queueResponse(204, [], '');
        $client->listSessions(array_fill_keys(array_map(static fn (int $i): string => 'k' . $i, range(1, 16)), ''), null);
        self::assertSame(16, substr_count($this->requests[3]['url'], '='));

        $unsetValue = $this->model('UnsetValue');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $client->listFineTuningJobs($unsetValue::Value);
        $client->listFineTuningJobs(null);
        $client->listFineTuningJobs([]);
        $client->listFineTuningJobs(['k ey' => '']);
        $client->listFineTuningJobs(['' => 'value']);
        self::assertSame('https://api.example.test/v1/fine-tuning/jobs', $this->requests[4]['url']);
        self::assertSame('https://api.example.test/v1/fine-tuning/jobs?metadata=null', $this->requests[5]['url']);
        self::assertSame('https://api.example.test/v1/fine-tuning/jobs', $this->requests[6]['url']);
        self::assertSame('https://api.example.test/v1/fine-tuning/jobs?metadata%5Bk%20ey%5D=', $this->requests[7]['url']);
        self::assertSame('https://api.example.test/v1/fine-tuning/jobs?metadata%5B%5D=value', $this->requests[8]['url']);
    }

    #[DataProvider('adapters')]
    public function testSameWireParameterNameInDifferentLocationsGetsUniqueArguments(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'parameter-name-collisions.yaml');
        $client = $this->instantiateClient($adapter, api: 'Lists');
        $this->queueResponse(204, [], '');

        $client->getList(listIdPath: 'path-1', listIdQuery: 'query-1');

        self::assertSame(
            'https://api.example.test/v1/lists/path-1?list_id=query-1',
            $this->requests[0]['url'],
        );
    }

    #[DataProvider('adapters')]
    public function testBooleanEnumParametersSerializeBooleanWireValues(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'boolean-enums.yaml');
        $client = $this->instantiateClient($adapter, api: 'Flags');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');

        $client->getFlag(
            disabled: ($this->model('Disabled'))::FalseValue,
            state: ($this->model('SwitchState'))::FalseValue,
        );
        $client->getFlag(
            disabled: ($this->model('Disabled'))::FalseValue,
            state: ($this->model('SwitchState'))::TrueValue,
        );

        self::assertSame('https://api.example.test/v1/flags/false?state=false', $this->requests[0]['url']);
        self::assertSame('https://api.example.test/v1/flags/false?state=true', $this->requests[1]['url']);
    }

    #[DataProvider('adapters')]
    public function testTypedResponsesPreserveStatusHeadersAndEmptyBodies(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'typed-response-variants.yaml',
            typedResponses: true,
        );
        $client = $this->instantiateClient($adapter, api: 'Widgets');
        $this->queueResponse(201, ['Content-Type' => 'application/vnd.widget+json', 'X-Variant' => 'created'], '{"id":"w1","name":"Widget"}');
        $this->queueResponse(204, ['X-Empty' => 'yes'], '');

        $created = $client->fetchWidget('w1');
        self::assertSame(201, $created->statusCode);
        self::assertSame('created', array_change_key_case($created->headers, CASE_LOWER)['x-variant'][0]);
        self::assertSame('application/vnd.widget+json', array_change_key_case($created->headers, CASE_LOWER)['content-type'][0]);
        self::assertInstanceOf($this->model('Widget'), $created->body);
        self::assertSame('w1', $created->body->id);

        $empty = $client->fetchWidget('w1');
        self::assertSame(204, $empty->statusCode);
        self::assertNull($empty->body);
        self::assertSame('yes', array_change_key_case($empty->headers, CASE_LOWER)['x-empty'][0]);
    }

    #[DataProvider('adapters')]
    public function testClientSelectsJsonModelAndRawSuccessByResponseMediaType(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'client-success-media-alternatives.yaml',
        );
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"id":"w1","name":"Widget"}');
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.github.diff'], 'diff --git a/file b/file');
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.github.patch'], '--- a/file');

        $widget = $client->fetchWidget('w1');
        self::assertInstanceOf($this->model('Widget'), $widget);
        self::assertSame('w1', $widget->id);
        self::assertSame('Widget', $widget->name);
        self::assertSame('diff --git a/file b/file', $client->fetchWidget('w1'));
        self::assertSame('--- a/file', $client->fetchWidget('w1'));

        $this->queueResponse(200, [], 'ambiguous body');
        $this->expectException(UnexpectedValueException::class);
        $client->fetchWidget('w1');
    }

    #[DataProvider('adapters')]
    public function testCustomJsonVendorMediaTypeDecodesAsJson(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'custom-json-response.yaml',
            typedResponses: true,
            jsonResponseMediaTypes: ['Application/Vnd.Example.Object'],
        );
        $client = $this->instantiateClient($adapter, api: 'Tree');
        $this->queueResponse(
            200,
            ['Content-Type' => 'application/vnd.example.object; charset=utf-8'],
            '{"sha":"tree-sha","tree":[{"path":"README.md"}]}',
        );

        $response = $client->getTree();

        self::assertSame(200, $response->statusCode);
        self::assertInstanceOf($this->model('ContentTree'), $response->body);
        self::assertSame('tree-sha', $response->body->sha);
        self::assertInstanceOf($this->model('ContentTreeTree'), $response->body->tree[0]);
        self::assertSame('README.md', $response->body->tree[0]->path);
        self::assertSame(
            ['application/vnd.example.object; charset=utf-8'],
            array_change_key_case($response->headers, CASE_LOWER)['content-type'],
        );

        $this->queueResponse(200, ['Content-Type' => 'application/vnd.github.raw'], '{"sha":"tree-sha","tree":[]}');
        try {
            $client->getTree();
            self::fail('An undeclared vendor media type was accepted.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }
        foreach (['{', '[]'] as $body) {
            $this->queueResponse(200, ['Content-Type' => 'application/vnd.example.object'], $body);
            try {
                $client->getTree();
                self::fail('An invalid JSON object response was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testCustomJsonMediaAlternativesSelectExactContentType(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'custom-json-media-alternatives.yaml',
            jsonResponseMediaTypes: ['application/vnd.example.object'],
        );
        $client = $this->instantiateClient($adapter, api: 'Content');
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"name":"readme"}');
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.example.object; charset=utf-8'], '{"sha":"tree"}');
        $this->queueResponse(200, [], '{"sha":"tree"}');

        $file = $client->getContent();
        self::assertInstanceOf($this->model('ContentFile'), $file);
        self::assertSame('readme', $file->name);
        $tree = $client->getContent();
        self::assertInstanceOf($this->model('ContentTree'), $tree);
        self::assertSame('tree', $tree->sha);
        $this->expectException(UnexpectedValueException::class);
        $client->getContent();
    }

    #[DataProvider('adapters')]
    public function testClientCompatibilityInfersVendorJsonAndTypedResponses(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'custom-json-media-alternatives.yaml',
            autoEnableClientCompatibility: true,
        );
        $client = $this->instantiateClient($adapter, api: 'Content');
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.example.object'], '{"sha":"tree"}');

        $response = $client->getContent();

        self::assertSame(200, $response->statusCode);
        self::assertInstanceOf($this->model('ContentTree'), $response->body);
        self::assertSame('tree', $response->body->sha);
    }

    #[DataProvider('adapters')]
    public function testHeterogeneousArrayObjectResponseUnionSelectsJsonShape(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::NativeMethod,
            fixture: 'heterogeneous-array-object-response.yaml',
            typedResponses: true,
            jsonResponseMediaTypes: ['application/vnd.example.object'],
        );
        $client = $this->instantiateClient($adapter, api: 'Content');
        $unionClass = $this->model('GetContentResponse200ApplicationJson');

        foreach ([
            ['[]', []],
            ['[{"name":"README.md"}]', [['name' => 'README.md']]],
            ['[{"name":"README.md","metadata":{"empty":{},"list":[]},"tags":[]}]', [['name' => 'README.md', 'metadata' => ['empty' => [], 'list' => []], 'tags' => []]]],
            ['{"type":"file","name":"README.md"}', ['type' => 'file', 'name' => 'README.md']],
            ['{"type":"symlink","target":"README.md"}', ['type' => 'symlink', 'target' => 'README.md']],
            ['{"type":"submodule","name":"repo","sha":"abc"}', ['type' => 'submodule', 'name' => 'repo', 'sha' => 'abc']],
        ] as [$body, $expected]) {
            $this->queueResponse(200, ['Content-Type' => 'application/json'], $body);
            $response = $client->getContent();
            self::assertInstanceOf($this->namespace . '\\Api\\ApiResponse', $response);
            self::assertInstanceOf($unionClass, $response->body);
            self::assertSame($expected, $response->body->data);
            self::assertSame($body, json_encode($response->body->toResponseJsonValue(), JSON_THROW_ON_ERROR));
        }

        $this->queueResponse(200, ['Content-Type' => 'application/vnd.example.object'], '{"sha":"tree"}');
        $tree = $client->getContent();
        self::assertInstanceOf($this->model('ContentTree'), $tree->body);
        self::assertSame('tree', $tree->body->sha);

        $this->queueResponse(200, ['Content-Type' => 'application/json'], '[{}]');
        try {
            $client->getContent();
            self::fail('An invalid directory entry was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        $this->queueResponse(200, ['Content-Type' => 'text/plain'], '[]');
        try {
            $client->getContent();
            self::fail('An undeclared response media type was accepted.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }

        $this->queueResponse(200, [], '[]');
        try {
            $client->getContent();
            self::fail('A response without a declared media type was accepted.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }

        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"type":"file","name":"README.md","target":"README.md"}');
        $this->expectException(InvalidArgumentException::class);
        $client->getContent();
    }

    #[DataProvider('adapters')]
    public function testClientRejectsAmbiguousOneOfResponse(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::NativeMethod,
            fixture: 'ambiguous-oneof-response.yaml',
            typedResponses: true,
        );
        $client = $this->instantiateClient($adapter, api: 'Ambiguous');
        foreach ([
            '{"unknown":"value"}',
            '{"first":"one","second":"two"}',
        ] as $body) {
            $this->queueResponse(200, ['Content-Type' => 'application/json'], $body);
            try {
                $client->getAmbiguous();
                self::fail('A response matching zero or multiple oneOf branches was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('oneOf', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testCustomJsonVendorMediaTypeDecodesTypedErrors(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'custom-json-response.yaml', typedErrors: true, jsonResponseMediaTypes: ['application/vnd.example.object']);
        $client = $this->instantiateClient($adapter, api: 'Tree');
        $this->queueResponse(400, ['Content-Type' => 'application/vnd.example.object; charset=utf-8'], '{"message":"bad"}');

        try {
            $client->getTree();
            self::fail('Expected an API exception.');
        } catch (RuntimeException $exception) {
            $apiException = $this->namespace . '\\Api\\Exception\\ApiException';
            self::assertInstanceOf($apiException, $exception);
            self::assertInstanceOf($this->model('Problem'), $exception->payload);
            self::assertSame('bad', $exception->payload->message);
        }
    }

    #[DataProvider('adapters')]
    public function testStructuredJsonSuffixWorksOutsideApplicationMediaTypes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'structured-json-response.yaml');
        $client = $this->instantiateClient($adapter, api: 'Items');
        $this->queueResponse(200, ['Content-Type' => 'Text/Vnd.Example+Json; charset=utf-8'], '{"name":"example"}');
        self::assertSame('example', $client->getItem()->name);
    }

    #[DataProvider('adapters')]
    public function testJsonResponseModelsAndMediaTypesFollowStatus(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'status-json-media-types.yaml', typedResponses: true, jsonResponseMediaTypes: ['application/vnd.example.queued']);
        $client = $this->instantiateClient($adapter, api: 'Records');
        foreach ([
            [200, 'Existing', 'application/json'],
            [201, 'Created', 'application/vnd.example.created+json'],
            [202, 'Pending', 'text/vnd.example.pending+json'],
            [203, 'Queued', 'application/vnd.example.queued'],
        ] as [$status, $name, $contentType]) {
            $this->queueResponse($status, ['Content-Type' => $contentType . '; charset=utf-8'], '{"id":"example"}');
            $response = $client->getRecord();
            self::assertSame($status, $response->statusCode);
            self::assertInstanceOf($this->model($name), $response->body);
            self::assertSame('example', $response->body->id);
        }
        $this->queueResponse(204, [], '');
        self::assertNull($client->getRecord()->body);
        $this->queueResponse(201, ['Content-Type' => 'text/vnd.example.pending+json'], '{"id":"example"}');
        $this->expectException(UnexpectedValueException::class);
        $client->getRecord();
    }

    #[DataProvider('adapters')]
    public function testStringMediaAlternativesAreSelectedPerSuccessStatus(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'status-string-media-alternatives.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Documents');
        foreach ([
            [200, 'application/json', '"text"', 'text'],
            [200, 'text/plain; charset=utf-8', "text\n", "text\n"],
            [201, 'application/json', '"created"', 'created'],
            [201, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [202, 'text/plain', "accepted\n", "accepted\n"],
            [202, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [203, 'application/json', '"ready"', 'ready'],
            [203, 'application/vnd.example+json', '"ready"', 'ready'],
            [206, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [207, 'application/vnd.example+json', '"single"', 'single'],
        ] as [$status, $type, $body, $expected]) {
            $this->queueResponse($status, ['Content-Type' => $type, 'X-Test' => 'yes'], $body);
            $response = $client->getDocument();
            self::assertSame($status, $response->statusCode);
            self::assertSame($expected, $response->body);
            self::assertSame(['yes'], array_change_key_case($response->headers, CASE_LOWER)['x-test']);
        }
        $this->queueResponse(203, [], '"unambiguous"');
        self::assertSame('unambiguous', $client->getDocument()->body);
        $this->queueResponse(206, [], "\x00\xFF");
        self::assertSame("\x00\xFF", $client->getDocument()->body);
        $this->queueResponse(207, [], '"single"');
        self::assertSame('single', $client->getDocument()->body);
        $this->queueResponse(204, ['Content-Type' => ['application/json', 'text/plain']], '');
        self::assertNull($client->getDocument()->body);
        foreach ([
            ['application/json', 'text/plain'],
            ['application/json', 'application/json'],
        ] as $types) {
            $this->queueResponse(200, ['Content-Type' => $types], '"text"');
            try {
                $client->getDocument();
                self::fail('Duplicate response Content-Type headers must not select a representation.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
        foreach ([[200, [], 'ambiguous'], [202, [], 'ambiguous'], [200, ['Content-Type' => 'application/octet-stream'], 'wrong'], [201, ['Content-Type' => 'text/plain'], 'wrong'], [202, ['Content-Type' => 'application/json'], '"wrong"'], [203, ['Content-Type' => 'text/plain'], 'wrong'], [206, ['Content-Type' => 'application/vnd.example+json'], '"wrong"'], [207, ['Content-Type' => 'application/octet-stream'], 'wrong'], [201, ['Content-Type' => 'application/json'], '{}'], [203, ['Content-Type' => 'application/vnd.example+json'], '{}'], [207, ['Content-Type' => 'application/vnd.example+json'], '{}']] as [$status, $headers, $body]) {
            $this->queueResponse($status, $headers, $body);
            try {
                $client->getDocument();
                self::fail('An invalid response representation was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        foreach ([[200, [], '"single"', 'single'], [201, [], "\x00\xFF", "\x00\xFF"]] as [$status, $headers, $body, $expected]) {
            $this->queueResponse($status, $headers, $body);
            self::assertSame($expected, $client->getSingle()->body);
        }
        $this->queueResponse(201, ['Content-Type' => 'application/json'], '"wrong"');
        $this->expectException(UnexpectedValueException::class);
        $client->getSingle();
    }

    #[DataProvider('adapters')]
    public function testUntypedStringMediaAlternativesAreSelectedPerSuccessStatus(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'status-string-media-alternatives.yaml');
        $client = $this->instantiateClient($adapter, api: 'Documents');
        foreach ([
            [200, 'application/json', '"document"', 'document'],
            [202, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [203, 'application/vnd.example+json', '"ready"', 'ready'],
            [206, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
            [207, 'application/vnd.example+json', '"single"', 'single'],
        ] as [$status, $type, $body, $expected]) {
            $this->queueResponse($status, ['Content-Type' => $type], $body);
            self::assertSame($expected, $client->getDocument());
        }
        $this->queueResponse(204, [], '');
        self::assertNull($client->getDocument());
        $this->queueResponse(200, [], '"single"');
        self::assertSame('single', $client->getSingle());
        $this->queueResponse(201, [], "\x00\xFF");
        self::assertSame("\x00\xFF", $client->getSingle());
        $this->queueResponse(200, ['Content-Type' => ['application/json', 'text/plain']], '"text"');
        try {
            $client->getDocument();
            self::fail('Duplicate response Content-Type headers must not select a representation.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }
    }

    #[DataProvider('adapters')]
    public function testStatusSpecificModelsAndStrings(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'status-model-string-responses.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Records');
        $this->queueResponse(200, [], '{"id":"first"}');
        self::assertInstanceOf($this->model('Record'), $result = $client->getRecord()->body);
        self::assertSame('first', $result->id);
        $this->queueResponse(203, ['Content-Type' => 'application/vnd.example+json'], '{"name":"snapshot"}');
        self::assertInstanceOf($this->model('Snapshot'), $result = $client->getRecord()->body);
        self::assertSame('snapshot', $result->name);
        foreach ([
            [201, 'application/json', '"text"', 'text'],
            [201, 'text/plain', "text\n", "text\n"],
            [202, 'application/octet-stream', "\x00\xFF", "\x00\xFF"],
        ] as [$status, $type, $body, $expected]) {
            $this->queueResponse($status, ['Content-Type' => $type, 'X-Test' => 'ok'], $body);
            $result = $client->getRecord();
            self::assertSame($status, $result->statusCode);
            self::assertSame($expected, $result->body);
            self::assertSame(['ok'], array_change_key_case($result->headers, CASE_LOWER)['x-test']);
        }
        $this->queueResponse(204, ['Content-Type' => ['application/json', 'text/plain']], '');
        self::assertNull($client->getRecord()->body);
        foreach ([
            [200, ['Content-Type' => 'application/vnd.example+json'], '[]'],
            [200, ['Content-Type' => ['application/json', 'text/plain']], '{"id":"first"}'],
            [201, ['Content-Type' => ['application/json', 'text/plain']], '"text"'],
            [200, ['Content-Type' => 'text/plain'], 'wrong'],
            [201, [], 'ambiguous'],
            [201, ['Content-Type' => 'application/json'], '{}'],
            [202, ['Content-Type' => 'application/json'], '"wrong"'],
            [208, ['Content-Type' => 'text/plain'], 'wrong'],
        ] as [$status, $headers, $body]) {
            $this->queueResponse($status, $headers, $body);
            try {
                $client->getRecord();
                self::fail('An invalid response was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.example+json'], '{"id":"INVALID"}');
        $this->expectException(InvalidArgumentException::class);
        $client->getRecord();
    }

    #[DataProvider('adapters')]
    public function testUntypedStatusSpecificModelsAndStrings(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'status-model-string-responses.yaml');
        $client = $this->instantiateClient($adapter, api: 'Records');
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.example+json'], '{"id":"first"}');
        self::assertInstanceOf($this->model('Record'), $client->getRecord());
        $this->queueResponse(202, [], "\x00\xFF");
        self::assertSame("\x00\xFF", $client->getRecord());
        $this->queueResponse(204, [], '');
        self::assertNull($client->getRecord());
    }

    #[DataProvider('adapters')]
    public function testStatusSpecificModelsUseSymfonyResponseValidation(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::SymfonyConstraints, fixture: 'status-model-string-responses.yaml');
        $client = $this->instantiateClient($adapter, api: 'Records');
        $this->queueResponse(202, [], 'bytes');
        self::assertSame('bytes', $client->getRecord());
        $this->queueResponse(200, [], '{"id":"INVALID"}');
        $this->expectException(InvalidArgumentException::class);
        $client->getRecord();
    }

    #[DataProvider('adapters')]
    public function testRawAudioSuccessPreservesBytesAndHeaders(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'openai-audio-raw-responses.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Audio');
        foreach (['application/octet-stream', 'audio/mpeg', 'audio/aac', 'audio/opus', 'audio/flac', 'audio/pcm', 'audio/wav'] as $type) {
            $this->queueResponse(200, ['Content-Type' => $type . '; charset=binary', 'X-Test' => 'yes'], "\x00\xFFaudio");
            $response = $client->createSpeech();
            self::assertSame(200, $response->statusCode);
            self::assertSame("\x00\xFFaudio", $response->body);
            self::assertSame([$type . '; charset=binary'], array_change_key_case($response->headers, CASE_LOWER)['content-type']);
            self::assertSame(['yes'], array_change_key_case($response->headers, CASE_LOWER)['x-test']);
        }
        foreach (['text/plain', 'application/octet-stream'] as $type) {
            $this->queueResponse(200, ['Content-Type' => $type, 'X-Test' => 'raw'], "\x00\xFFdata");
            $response = $client->getRaw();
            self::assertSame("\x00\xFFdata", $response->body);
            self::assertSame(['raw'], array_change_key_case($response->headers, CASE_LOWER)['x-test']);
        }
        $this->queueResponse(200, [], 'ambiguous');
        try {
            $client->getRaw();
            self::fail('Mixed text and binary responses require a Content-Type.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{}');
        $this->expectException(UnexpectedValueException::class);
        $client->createSpeech();
    }

    #[DataProvider('adapters')]
    public function testSuccessContentTypeIsSelectedForItsStatus(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'client-response-status-media.yaml');
        $client = $this->instantiateClient($adapter, api: 'Documents');
        $this->queueResponse(200, ['Content-Type' => 'text/html; charset=utf-8'], '<p>ok</p>');
        self::assertSame('<p>ok</p>', $client->getDocument());

        $this->queueResponse(200, self::JSON, '{"message":"not a document"}');
        $this->expectException(UnexpectedValueException::class);
        $client->getDocument();
    }

    #[DataProvider('adapters')]
    public function testSuccessRejectsJsonMediaDeclaredOnlyForErrors(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'client-response-status-media.yaml');
        $client = $this->instantiateClient($adapter, api: 'Documents');
        $this->queueResponse(200, self::JSON, '{"message":"ok"}');
        self::assertSame('ok', $client->getJsonDocument()->message);

        $this->queueResponse(200, ['Content-Type' => 'application/problem+json'], '{"message":"not a document"}');
        $this->expectException(UnexpectedValueException::class);
        $client->getJsonDocument();
    }

    #[DataProvider('adapters')]
    public function testMediaSelectedModelsRejectJsonArrays(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'client-success-media-alternatives.yaml');
        $client = $this->instantiateClient($adapter);
        foreach (['[]', '[{"id":"w1","name":"Widget"}]'] as $body) {
            $this->queueResponse(200, self::JSON, $body);
            try {
                $client->fetchWidget('w1');
                self::fail('Expected a JSON object response.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('JSON object', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testTypedClientReturnsMediaSelectedBodyAndHeaders(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'client-success-media-alternatives.yaml',
            typedResponses: true,
        );
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(200, ['Content-Type' => 'application/vnd.github.diff', 'X-Page' => '1'], 'diff --git a/file b/file');

        $response = $client->fetchWidget('w1');

        self::assertInstanceOf($this->namespace . '\\Api\\ApiResponse', $response);
        self::assertSame('diff --git a/file b/file', $response->body);
        self::assertSame(['1'], array_change_key_case($response->headers, CASE_LOWER)['x-page']);
    }

    #[DataProvider('adapters')]
    public function testClientHydratesModelArraysBySuccessMediaType(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::NativeMethod,
            fixture: 'client-success-array-media-alternatives.yaml',
            typedResponses: true,
        );
        $client = $this->instantiateClient($adapter, api: 'Activity');
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '[{"id":7,"name":"widget"}]');
        $this->queueResponse(
            200,
            ['Content-Type' => 'application/vnd.github.v3.star+json', 'X-Page' => '2'],
            '[{"starred_at":"2026-11-27T09:00:00Z","repo":{"id":7,"name":"widget"}}]',
        );

        $repositoryResponse = $client->listStarredRepositories();
        $repositories = $repositoryResponse->body;
        self::assertCount(1, $repositories);
        self::assertInstanceOf($this->model('Repository'), $repositories[0]);
        self::assertSame(7, $repositories[0]->id);

        $starredResponse = $client->listStarredRepositories();
        $starred = $starredResponse->body;
        self::assertCount(1, $starred);
        self::assertInstanceOf($this->model('StarredRepository'), $starred[0]);
        self::assertInstanceOf($this->model('Repository'), $starred[0]->repo);
        self::assertSame('2026-11-27T09:00:00+00:00', $starred[0]->starredAt->format(DATE_ATOM));
        self::assertSame(['2'], array_change_key_case($starredResponse->headers, CASE_LOWER)['x-page']);
        $returnDoc = (new ReflectionMethod($client, 'listStarredRepositories'))->getDocComment();
        self::assertIsString($returnDoc);
        self::assertStringContainsString('list<\\' . $this->model('Repository') . '|\\' . $this->model('StarredRepository') . '>', $returnDoc);

        foreach ([
            ['application/json', 'application/vnd.github.v3.star+json'],
            ['application/vnd.github.v3.star+json', 'application/json'],
            ['application/json', 'application/json'],
        ] as $contentTypes) {
            $this->queueResponse(200, ['Content-Type' => $contentTypes], '[]');
            try {
                $client->listStarredRepositories();
                self::fail('Duplicate response Content-Type headers must not select a model array.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
        $this->queueResponse(200, [], '[]');
        try {
            $client->listStarredRepositories();
            self::fail('A response media type is required to select the model array.');
        } catch (UnexpectedValueException) {
            self::assertTrue(true);
        }
        foreach (['{}', '[[]]', '[{"id":7,"name":"widget"},[]]'] as $body) {
            $this->queueResponse(200, self::JSON, $body);
            try {
                $client->listStarredRepositories();
                self::fail('Expected a JSON array of objects.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('JSON', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testClientReturnsOpenJsonObjectBySuccessMediaType(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::NativeMethod,
            fixture: 'client-success-open-json-alternatives.yaml',
        );
        $client = $this->instantiateClient($adapter, api: 'CodeScanning');
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"id":7,"tool":"CodeQL"}');
        $this->queueResponse(200, ['Content-Type' => 'application/sarif+json'], '{"version":"2.1.0","runs":[],"nested":{}}');
        $this->queueResponse(200, ['Content-Type' => 'application/sarif+json'], '{}');
        $this->queueResponse(204, [], '');

        $summary = $client->getAnalysis(7);
        self::assertInstanceOf($this->model('AnalysisSummary'), $summary);
        self::assertSame(7, $summary->id);

        $sarif = $client->getAnalysis(7);
        self::assertInstanceOf(stdClass::class, $sarif);
        self::assertSame('2.1.0', $sarif->version);
        self::assertSame([], $sarif->runs);
        self::assertInstanceOf(stdClass::class, $sarif->nested);

        self::assertInstanceOf(stdClass::class, $client->getAnalysis(7));
        self::assertNull($client->getAnalysis(7));
        foreach (['null', '[]'] as $body) {
            $this->queueResponse(200, ['Content-Type' => 'application/sarif+json'], $body);
            try {
                $client->getAnalysis(7);
                self::fail('Expected a non-object response to be rejected.');
            } catch (UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('adapters')]
    public function testClientDecodesJsonAndBinaryStringSuccessAlternatives(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'client-string-success-alternatives.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Downloads');
        $bytes = "PK\x00\xff";
        $this->queueResponse(200, ['Content-Type' => 'application/zip', 'X-Version' => '1'], $bytes);
        $this->queueResponse(200, ['Content-Type' => 'APPLICATION/JSON; charset=utf-8'], '"hello\nworld"');
        $this->queueResponse(204, [], '');
        $this->queueResponse(200, ['Content-Type' => 'video/mp4'], $bytes);
        $this->queueResponse(200, ['Content-Type' => 'image/webp'], 'image');
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '"preview"');
        $zip = $client->downloadSkill('s1');
        self::assertSame($bytes, $zip->body);
        self::assertSame(['1'], array_change_key_case($zip->headers, CASE_LOWER)['x-version']);
        self::assertSame("hello\nworld", $client->downloadSkill('s1')->body);
        self::assertNull($client->downloadSkill('s1')->body);
        self::assertSame($bytes, $client->downloadVideo('v1')->body);
        self::assertSame('image', $client->downloadVideo('v1')->body);
        self::assertSame('preview', $client->downloadVideo('v1')->body);

        foreach ([
            [[], 'body'],
            [['Content-Type' => 'application/other+json'], '"body"'],
            [['Content-Type' => 'application/json'], '[]'],
            [['Content-Type' => 'application/json'], 'null'],
            [['Content-Type' => 'application/json'], 'not-json'],
        ] as [$headers, $body]) {
            $this->queueResponse(200, $headers, $body);
            try {
                $client->downloadSkill('s1');
                self::fail('Expected an invalid response to be rejected.');
            } catch (UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    #[DataProvider('adapters')]
    public function testGitHubMarkdownTypedNotModifiedResponse(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, typedErrors: true, fixture: 'github-markdown-typed.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Markdown');
        $this->queueResponse(200, ['Content-Type' => 'text/html', 'X-CommonMarker-Version' => '1'], '<p>Hello</p>');
        $this->queueResponse(304, ['ETag' => '"abc"'], '');
        $this->queueResponse(302, ['Location' => '/other'], '');

        $response = $client->renderRaw('text/plain', 'Hello');
        self::assertSame(200, $response->statusCode);
        self::assertSame('<p>Hello</p>', $response->body);
        self::assertSame('1', array_change_key_case($response->headers, CASE_LOWER)['x-commonmarker-version'][0]);
        $response = $client->renderRaw('text/plain', 'Hello');
        self::assertSame(304, $response->statusCode);
        self::assertNull($response->body);
        self::assertSame('"abc"', array_change_key_case($response->headers, CASE_LOWER)['etag'][0]);
        $this->expectException(RuntimeException::class);
        $client->renderRaw('text/plain', 'Hello');
    }

    #[DataProvider('adapters')]
    public function testNotModifiedRequiresDocumentedTypedResponse(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'typed-response-variants.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Widgets');
        $this->queueResponse(304, [], '');
        $this->expectException(RuntimeException::class);
        $client->fetchWidget('w1');
    }

    #[DataProvider('adapters')]
    public function testNotModifiedDoesNotChangeUntypedClientBehavior(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'github-markdown-typed.yaml');
        $client = $this->instantiateClient($adapter, api: 'Markdown');
        $this->queueResponse(304, [], '');
        $this->expectException(RuntimeException::class);
        $client->renderRaw('text/plain', 'Hello');
    }

    #[DataProvider('adapters')]
    public function testTypedResponsesDoNotConvertErrorStatusesIntoSuccessVariants(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'typed-response-variants.yaml',
            typedResponses: true,
        );
        $client = $this->instantiateClient($adapter, api: 'Widgets');
        $this->queueResponse(400, ['Content-Type' => 'application/json'], '{"message":"bad request"}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed with HTTP status 400');
        $client->fetchWidget('w1');
    }

    #[DataProvider('adapters')]
    public function testJsonRequestBodyIsSentWithJsonContentType(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter);
        $this->queueResponse(201, self::JSON, '{"id":"w1","name":"Gizmo"}');

        $input = ($this->model('WidgetInput'))::fromArray(['name' => 'Gizmo', 'color' => 'red']);
        $created = $client->createWidget($input);

        self::assertSame('Gizmo', $created->name);
        $request = $this->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.example.test/v1/widgets', $request['url']);
        self::assertStringStartsWith('application/json', $request['headers']['content-type'] ?? '');
        self::assertSame(['name' => 'Gizmo', 'color' => 'red'], json_decode($request['body'], true));
    }

    #[DataProvider('adapters')]
    public function testRequiredPropertyAlternativesAreValidatedBeforeSending(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'required-property-union.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter);
        $class = $this->model('Update');
        foreach ([['scopes' => []], ['expires_in_seconds' => 3], ['scopes' => ['a'], 'expires_in_seconds' => 3]] as $index => $input) {
            $this->queueResponse(204, [], '');
            $client->update($class::fromArray($input));
            self::assertSame($input, json_decode($this->requests[$index]['body'], true));
        }
        try {
            $client->update($class::fromArray([]));
            self::fail('A request without either property must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('anyOf', $exception->getMessage());
        }
        self::assertCount(3, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testPatchRequestBodyPreservesAbsentAndExplicitNullProperties(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'property-presence.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Presence');
        $payload = ($this->model('PatchPayload'))::fromArray([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalNullable' => null,
        ]);
        $this->queueResponse(204, [], '');

        $client->patchPayload($payload);

        self::assertSame('PATCH', $this->requests[0]['method']);
        self::assertSame(
            [
                'requiredValue' => 'required',
                'requiredNullable' => null,
                'optionalNullable' => null,
            ],
            json_decode($this->requests[0]['body'], true),
        );
    }

    #[DataProvider('adapters')]
    public function testPatchRequestBodyIncludesExplicitlyRequestedDefaults(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'property-presence.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Presence');
        $payload = ($this->model('PatchPayload'))::fromArrayWithDefaults([
            'requiredValue' => 'required',
            'requiredNullable' => null,
            'optionalNullableWithDefault' => null,
        ]);
        $this->queueResponse(204, [], '');

        $client->patchPayload($payload);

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
        ], json_decode($this->requests[0]['body'], true));
    }

    #[DataProvider('adapters')]
    public function testDeclaredStressExamplesAreSentByGeneratedClients(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'corpus-stress.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Records');
        $fixture = (new YamlParser())->parsePlainArray(
            (string) file_get_contents(self::FIXTURES_DIR . '/corpus-stress.yaml'),
        );
        $examples = $fixture['paths']['/records/{id}']['patch']['requestBody']['content']['application/json']['examples'];
        $patchClass = $this->model('RecordPatch');
        foreach (['absent', 'explicitNull'] as $index => $name) {
            $wire = $examples[$name]['value'];
            $this->queueResponse(204, [], '');
            $client->patchRecord('record-1', $patchClass::fromArray($wire));
            self::assertSame('PATCH', $this->requests[$index]['method']);
            self::assertSame('https://api.example.test/v1/records/record-1', $this->requests[$index]['url']);
            self::assertSame($wire, json_decode($this->requests[$index]['body'], true, 512, JSON_THROW_ON_ERROR));
        }

        $wire = $fixture['paths']['/records/{id}/attachment']['post']['requestBody']['content']['multipart/form-data']['example'];
        $wire['file'] = "\x00\xFFexample-bytes";
        $this->queueResponse(204, [], '');
        $client->uploadAttachment('record-1', ($this->model('AttachmentUpload'))::fromArray($wire));
        $request = $this->requests[2];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.example.test/v1/records/record-1/attachment', $request['url']);
        self::assertMatchesRegularExpression('/^multipart\\/form-data; boundary=([-A-Za-z0-9]+)$/', $request['headers']['content-type'] ?? '');
        self::assertStringContainsString('Content-Disposition: form-data; name="file"; filename="file"', $request['body']);
        self::assertStringContainsString("Content-Type: application/pdf\r\n\r\n" . $wire['file'] . "\r\n", $request['body']);
        self::assertStringContainsString("name=\"purpose\"\r\nContent-Type: text/plain\r\n\r\nevidence\r\n", $request['body']);
        foreach ($wire['labels'] as $label) {
            self::assertStringContainsString("name=\"labels[]\"\r\nContent-Type: text/plain\r\n\r\n" . $label . "\r\n", $request['body']);
        }
        self::assertStringEndsWith('--' . explode('=', $request['headers']['content-type'])[1] . "--\r\n", $request['body']);
    }

    #[DataProvider('adapters')]
    public function testOpenAiLiveModelIsSentAndValidated(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'openai-live-model-id.yaml');
        $client = $this->instantiateClient($adapter, api: 'Live');
        $class = $this->model('LiveCallAcceptSession');
        $this->queueResponse(204, [], '');
        $client->acceptCall($class::fromArray(['model' => 'custom-live']));
        self::assertSame(['model' => 'custom-live'], json_decode($this->requests[0]['body'], true));

        try {
            $client->acceptCall($class::fromArray(['model' => '']));
            self::fail('Empty model must fail validation before sending.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('model', $exception->getMessage());
        }
        self::assertCount(1, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testMultipartJsonObjectIsEncoded(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-json-object.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Files');
        $class = $this->model('Upload');
        $this->queueResponse(204, [], '');
        $client->uploadFile($class::fromRequestArray([
            'file' => "\x00\xFFfile",
            'purpose' => 'batch',
            'expires_after' => ['anchor' => 'created_at', 'seconds' => 3600, 'extra' => (object) ['nested' => (object) []], 'values' => [null, 2]],
            'details' => [],
        ]), ['file' => ['filename' => 'input.jsonl']]);
        $body = $this->requests[0]['body'];
        self::assertStringContainsString("name=\"expires_after\"\r\nContent-Type: application/json\r\n\r\n{\"extra\":{\"nested\":{}},\"values\":[null,2],\"anchor\":\"created_at\",\"seconds\":3600}\r\n", $body);
        self::assertStringContainsString("name=\"details\"\r\nContent-Type: application/json\r\n\r\n{}\r\n", $body);
        self::assertStringContainsString("filename=\"input.jsonl\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\xFFfile\r\n", $body);
        $this->queueResponse(204, [], '');
        $client->uploadFile($class::fromRequestArray(['file' => 'file bytes', 'purpose' => 'batch']));
        self::assertStringNotContainsString('name="expires_after"', $this->requests[1]['body']);
        self::assertStringNotContainsString('name="details"', $this->requests[1]['body']);
        try {
            $client->uploadFile($class::fromRequestArray([
                'file' => 'file bytes',
                'purpose' => 'batch',
                'expires_after' => ['anchor' => 'created_at', 'seconds' => 1],
            ]));
            self::fail('Out-of-range expiration was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('seconds', $exception->getMessage());
        }
        self::assertCount(2, $this->requests);
        try {
            $client->uploadFile($class::fromRequestArray([
                'file' => 'file bytes',
                'purpose' => 'batch',
                'expires_after' => ['anchor' => 'created_at', 'seconds' => 3600, 'extra' => "\xFF"],
            ]));
            self::fail('Invalid JSON string was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('expires_after', $exception->getMessage());
        }
        self::assertCount(2, $this->requests);
    }

    public static function nullableMultipartEnumFixtures(): iterable
    {
        yield 'explicit JSON' => ['multipart-nullable-json-enum.yaml', false];
        yield 'assumed JSON' => ['multipart-assumed-json-enum.yaml', true];
    }

    #[DataProvider('nullableMultipartEnumFixtures')]
    public function testSymfonyNullableMultipartJsonEnum(string $fixture, bool $assumeJson): void
    {
        $adapter = HttpClientAdapter::SymfonyHttpClient;
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: $fixture, sentinel: true, assumeJsonMultipartNullableScalars: $assumeJson, strictEnumValues: $assumeJson);
        $client = $this->instantiateClient($adapter, api: 'Images');
        $class = $this->model('ImageRequest');
        foreach ([
            [['image' => 'bytes'], null],
            [['image' => 'bytes', 'response_format' => null], 'null'],
            [['image' => 'bytes', 'response_format' => 'url'], '"url"'],
            [['image' => 'bytes', 'response_format' => 'b64_json'], '"b64_json"'],
        ] as [$values, $expected]) {
            $this->queueResponse(204, [], '');
            $client->createImage($class::fromRequestArray($values));
            $body = $this->requests[array_key_last($this->requests)]['body'];
            if ($expected === null) {
                self::assertStringNotContainsString('name="response_format"', $body);
            } else {
                self::assertStringContainsString("name=\"response_format\"\r\nContent-Type: application/json\r\n\r\n{$expected}\r\n", $body);
            }
        }
        try {
            $client->createImage($class::fromRequestArray(['image' => 'bytes', 'response_format' => 'invalid']));
            self::fail('An invalid enum value was sent.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        self::assertCount(4, $this->requests);
        foreach ([null, 1, 10] as $n) {
            $this->queueResponse(204, [], '');
            $client->createImage($class::fromRequestArray(['image' => 'bytes', 'n' => $n]));
            $encoded = json_encode($n, JSON_THROW_ON_ERROR);
            self::assertStringContainsString("name=\"n\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
        }
        foreach ([0, 11] as $n) {
            try {
                $client->createImage($class::fromRequestArray(['image' => 'bytes', 'n' => $n]));
                self::fail('An out-of-range value was sent.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(7, $this->requests);
        foreach ([null, 'dall-e-2', 'custom-model'] as $model) {
            $this->queueResponse(204, [], '');
            $client->createImage($class::fromRequestArray(['image' => 'bytes', 'model' => $model]));
            $encoded = json_encode($model, JSON_THROW_ON_ERROR);
            self::assertStringContainsString("name=\"model\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
        }
        if ($assumeJson) {
            foreach ([null, 2, 16] as $frameCount) {
                $this->queueResponse(204, [], '');
                $client->createImage($class::fromRequestArray(['image' => 'bytes', 'frame_count' => $frameCount]));
                $encoded = json_encode($frameCount, JSON_THROW_ON_ERROR);
                self::assertStringContainsString("name=\"frame_count\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
            }
            foreach ([null, 'low', 'high'] as $complexity) {
                $this->queueResponse(204, [], '');
                $client->createImage($class::fromRequestArray(['image' => 'bytes', 'complexity' => $complexity]));
                $encoded = json_encode($complexity, JSON_THROW_ON_ERROR);
                self::assertStringContainsString("name=\"complexity\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
            }
            foreach ([null, false, true] as $stream) {
                $this->queueResponse(204, [], '');
                $client->createImage($class::fromRequestArray(['image' => 'bytes', 'stream' => $stream]));
                $encoded = json_encode($stream, JSON_THROW_ON_ERROR);
                self::assertStringContainsString("name=\"stream\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
            }
            foreach ([null, 'png', 'webp'] as $format) {
                $this->queueResponse(204, [], '');
                $client->createImage($class::fromRequestArray(['image' => 'bytes', 'output_format' => $format]));
                $encoded = json_encode($format, JSON_THROW_ON_ERROR);
                self::assertStringContainsString("name=\"output_format\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
            }
            foreach ([null, 0, 3] as $partialImages) {
                $this->queueResponse(204, [], '');
                $client->createImage($class::fromRequestArray(['image' => 'bytes', 'partial_images' => $partialImages]));
                $encoded = json_encode($partialImages, JSON_THROW_ON_ERROR);
                self::assertStringContainsString("name=\"partial_images\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
            }
            foreach (['background' => [null, 'transparent', 'auto'], 'quality' => [null, 'low', 'high']] as $name => $values) {
                foreach ($values as $value) {
                    $this->queueResponse(204, [], '');
                    $client->createImage($class::fromRequestArray(['image' => 'bytes', $name => $value]));
                    $encoded = json_encode($value, JSON_THROW_ON_ERROR);
                    self::assertStringContainsString("name=\"{$name}\"\r\nContent-Type: application/json\r\n\r\n{$encoded}\r\n", $this->requests[array_key_last($this->requests)]['body']);
                }
            }
            foreach ([['frame_count' => 1], ['complexity' => 'invalid'], ['output_format' => 'invalid'], ['partial_images' => 4], ['background' => 'invalid'], ['quality' => 'invalid']] as $invalid) {
                try {
                    $client->createImage($class::fromRequestArray(['image' => 'bytes', ...$invalid]));
                    self::fail('An invalid referenced nullable scalar was sent.');
                } catch (InvalidArgumentException|ValueError $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
        }
    }

    #[DataProvider('adapters')]
    public function testClientCompatibilityInfersNullableMultipartEncoding(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            fixture: 'multipart-assumed-json-enum.yaml',
            autoEnableClientCompatibility: true,
        );
        $client = $this->instantiateClient($adapter, api: 'Images');
        $class = $this->model('ImageRequest');
        $this->queueResponse(204, [], '');
        $client->createImage($class::fromRequestArray(['image' => 'bytes', 'response_format' => null]));

        self::assertStringContainsString(
            "name=\"response_format\"\r\nContent-Type: application/json\r\n\r\nnull\r\n",
            $this->requests[0]['body'],
        );
        $this->queueResponse(204, [], '');
        $client->createImage($class::fromRequestArray(['image' => 'bytes']));
        self::assertStringNotContainsString('name="response_format"', $this->requests[1]['body']);
    }

    #[DataProvider('nullableMultipartScalarAdapters')]
    public function testNullableMultipartJsonScalarsPreserveNullAndOmission(HttpClientAdapter $adapter, string $fixture): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: $fixture, sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Values');
        $class = $this->model('Values');

        $this->queueResponse(204, [], '');
        $client->sendValues($class::fromRequestArray([
            'marker' => 'present',
            'text' => null,
            'count' => null,
            'amount' => null,
            'enabled' => null,
        ]));
        foreach (['text', 'count', 'amount', 'enabled'] as $name) {
            self::assertStringContainsString("name=\"{$name}\"\r\nContent-Type: application/json\r\n\r\nnull\r\n", $this->requests[0]['body']);
        }

        $this->queueResponse(204, [], '');
        $client->sendValues($class::fromRequestArray([
            'marker' => 'present',
            'text' => 'null',
            'count' => 0,
            'amount' => 1.5,
            'enabled' => false,
        ]));
        foreach (['text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false'] as $name => $value) {
            self::assertStringContainsString("name=\"{$name}\"\r\nContent-Type: application/json\r\n\r\n{$value}\r\n", $this->requests[1]['body']);
        }

        $this->queueResponse(204, [], '');
        $client->sendValues($class::fromRequestArray(['marker' => 'present']));
        foreach (['text', 'count', 'amount', 'enabled'] as $name) {
            self::assertStringNotContainsString('name="' . $name . '"', $this->requests[2]['body']);
        }
        $parsed = $this->parseMultipartWithPhp($this->requests);
        self::assertSame(['marker' => 'present', 'text' => 'null', 'count' => 'null', 'amount' => 'null', 'enabled' => 'null'], $parsed[0]);
        self::assertSame(['marker' => 'present', 'text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false'], $parsed[1]);
        self::assertSame(['marker' => 'present'], $parsed[2]);
        try {
            $client->sendValues($class::fromRequestArray(['marker' => 'present', 'text' => "\xFF"]));
            self::fail('Invalid UTF-8 in a JSON part must fail before sending.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('text', $exception->getMessage());
        }
        self::assertCount(3, $this->requests);
    }

    #[DataProvider('nullableMultipartScalarAdapters')]
    public function testNullableJsonScalarsWithJsonMultipartSelection(HttpClientAdapter $adapter, string $fixture): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: $fixture, sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Values');
        $class = $this->model('Values');
        $body = $class::fromRequestArray(['marker' => 'present', 'text' => null]);
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $client->sendEither('application/json', $body);
        $client->sendEither('multipart/form-data', $body);
        self::assertSame(['marker' => 'present', 'text' => null], json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR));
        self::assertStringContainsString("name=\"text\"\r\nContent-Type: application/json\r\n\r\nnull\r\n", $this->requests[1]['body']);
    }

    #[DataProvider('nullableMultipartScalarAdapters')]
    public function testRequiredNullableMultipartJsonScalars(HttpClientAdapter $adapter, string $fixture): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: $fixture, sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Values');
        $class = $this->model('RequiredValues');
        $nulls = ['text' => null, 'count' => null, 'amount' => null, 'enabled' => null];
        $values = ['text' => 'null', 'count' => 0, 'amount' => 1.5, 'enabled' => false];

        foreach ([$nulls, $values] as $body) {
            $this->queueResponse(204, [], '');
            $client->sendRequired($class::fromRequestArray($body));
        }
        $parsed = $this->parseMultipartWithPhp($this->requests);
        self::assertSame(['text' => 'null', 'count' => 'null', 'amount' => 'null', 'enabled' => 'null'], $parsed[0]);
        self::assertSame(['text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false'], $parsed[1]);
        foreach (array_keys($nulls) as $name) {
            $missing = $nulls;
            unset($missing[$name]);
            try {
                $class::fromRequestArray($missing);
                self::fail('A required field was omitted: ' . $name);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }
        self::assertCount(2, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testDistinctJsonMultipartRequestSelection(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'distinct-json-multipart.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Videos');
        $referenceClass = $this->model('VideoReference');
        $uploadClass = $this->model('VideoUpload');
        $reference = $referenceClass::fromRequestArray(['id' => 'video-1']);
        $upload = $uploadClass::fromRequestArray(['file' => "\x00\xFF", 'caption' => 'ok']);
        foreach (['createVideo', 'createRequired'] as $method) {
            $this->queueResponse(204, [], '');
            $this->queueResponse(204, [], '');
            $client->$method('application/json', $reference);
            $client->$method('multipart/form-data', $upload, ['file' => ['filename' => 'video.bin']]);
        }
        foreach ([0, 2] as $index) {
            self::assertSame(['id' => 'video-1'], json_decode($this->requests[$index]['body'], true, 512, JSON_THROW_ON_ERROR));
            self::assertStringContainsString("filename=\"video.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\xFF\r\n", $this->requests[$index + 1]['body']);
        }
        $parsed = $this->parseMultipartWithPhp([$this->requests[1], $this->requests[3]]);
        self::assertSame(['caption' => 'ok'], $parsed[0]);
        self::assertSame($parsed[0], $parsed[1]);
        foreach ([['application/json', $upload], ['multipart/form-data', $reference], ['text/plain', $reference], ['', $reference]] as [$media, $body]) {
            try {
                $client->createVideo($media, $body);
                self::fail('Mismatched media and body accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        try {
            $client->createVideo('application/json', $reference, ['file' => ['filename' => 'x']]);
            self::fail('File metadata accepted for JSON.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        foreach ([$referenceClass::fromRequestArray(['id' => 'x']), $uploadClass::fromRequestArray(['file' => 'data', 'caption' => 'x'])] as $body) {
            try {
                $client->createVideo($body instanceof $referenceClass ? 'application/json' : 'multipart/form-data', $body);
                self::fail('Invalid request accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(4, $this->requests);
        $this->queueResponse(204, [], '');
        $client->createVideo('application/json', null);
        self::assertSame('', $this->requests[4]['body']);
        self::assertArrayNotHasKey('content-type', $this->requests[4]['headers']);
        $emptyReferenceClass = $this->model('EmptyReference');
        $emptyUploadClass = $this->model('EmptyUpload');
        foreach (['createEmpty', 'createEmptyRequired'] as $method) {
            $this->queueResponse(204, [], '');
            $client->$method('application/json', $emptyReferenceClass::fromRequestArray([]));
            self::assertSame('{}', $this->requests[array_key_last($this->requests)]['body']);
            $this->queueResponse(204, [], '');
            $client->$method('multipart/form-data', $emptyUploadClass::fromRequestArray([]));
            $sent = $this->requests[array_key_last($this->requests)];
            self::assertStringStartsWith('multipart/form-data; boundary=', $sent['headers']['content-type']);
            self::assertMatchesRegularExpression('/^--[^\r\n]+--\r\n$/', $sent['body']);
        }

    }

    #[DataProvider('adapters')]
    public function testMultipartBinaryOrObjectPartUsesJsonForObjectAlternative(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-binary-object-choice.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Videos');

        $this->queueResponse(204, [], '');
        $client->createVideo('application/json', $this->model('VideoJsonBody')::fromRequestArray([
            'prompt' => 'A sample video',
            'input_reference' => ['file_id' => 'image-123'],
            'custom' => ['preserved' => true],
        ]));
        self::assertSame(
            ['custom' => ['preserved' => true], 'prompt' => 'A sample video', 'input_reference' => ['file_id' => 'image-123']],
            json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR),
        );

        $this->queueResponse(204, [], '');
        $client->createVideo('multipart/form-data', $this->model('VideoMultipartBody')::fromRequestArray([
            'prompt' => 'A sample video',
            'input_reference' => ['file_id' => 'image-123'],
        ]));
        self::assertStringContainsString(
            "name=\"input_reference\"\r\nContent-Type: application/json\r\n\r\n{\"file_id\":\"image-123\"}\r\n",
            $this->requests[1]['body'],
        );

        $this->queueResponse(204, [], '');
        $client->createVideo(
            'multipart/form-data',
            $this->model('VideoMultipartBody')::fromRequestArray([
                'prompt' => 'A sample video',
                'input_reference' => "\x00\xFFimage-bytes",
            ]),
            ['input_reference' => ['filename' => 'reference.png', 'contentType' => 'image/png']],
        );
        self::assertStringContainsString(
            "name=\"input_reference\"; filename=\"reference.png\"\r\nContent-Type: image/png\r\n\r\n\x00\xFFimage-bytes\r\n",
            $this->requests[2]['body'],
        );

        try {
            $client->createVideo(
                'multipart/form-data',
                $this->model('VideoMultipartBody')::fromRequestArray([
                    'prompt' => 'A sample video',
                    'input_reference' => ['file_id' => 'image-123'],
                ]),
                ['input_reference' => ['filename' => 'reference.png']],
            );
            self::fail('File metadata must not be accepted for the object alternative.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('object alternative', $exception->getMessage());
        }
        self::assertCount(3, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testDiscriminatedMultipartUnionAndDistinctJsonRequestSelection(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'discriminated-json-multipart.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Voices');
        $jsonBody = $this->model('VoicePrompt')::fromRequestArray([
            'type' => 'prompt',
            'name' => 'Warm narrator',
            'prompt' => 'A calm voice.',
            'model' => 'auto',
        ]);
        $multipartModel = $this->model('VoiceRequest');
        $multipartPrompt = $multipartModel::fromRequestArray([
            'type' => 'prompt',
            'name' => 'Warm narrator',
            'prompt' => 'A calm voice.',
            'model' => 'auto',
        ]);
        $multipartConsent = $multipartModel::fromRequestArray([
            'type' => 'audio_sample',
            'name' => 'Warm narrator',
            'audio_sample' => "\x00\xFFaudio",
            'consent' => 'consent-1',
        ]);

        $this->queueResponse(204, [], '');
        $client->createVoice('application/json', $jsonBody);
        self::assertSame(
            ['type' => 'prompt', 'name' => 'Warm narrator', 'prompt' => 'A calm voice.', 'model' => 'auto'],
            json_decode($this->requests[0]['body'], true, 512, JSON_THROW_ON_ERROR),
        );

        $this->queueResponse(204, [], '');
        $client->createVoice('multipart/form-data', $multipartPrompt);
        self::assertStringContainsString('name="prompt"', $this->requests[1]['body']);
        self::assertStringNotContainsString('filename=', $this->requests[1]['body']);

        $this->queueResponse(204, [], '');
        $client->createVoice(
            'multipart/form-data',
            $multipartConsent,
            ['audio_sample' => ['filename' => 'sample.wav', 'contentType' => 'audio/wav']],
        );
        self::assertStringContainsString('name="consent"', $this->requests[2]['body']);
        self::assertStringContainsString(
            "name=\"audio_sample\"; filename=\"sample.wav\"\r\nContent-Type: audio/wav\r\n\r\n\x00\xFFaudio\r\n",
            $this->requests[2]['body'],
        );
        self::assertCount(3, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testSdpAndMultipartRequestSelection(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-sdp-selection.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Calls');
        $class = $this->model('Call');
        $body = $class::fromRequestArray([
            'sdp' => "v=0\r\n", 'session' => ['model' => 'gpt'],
            'composed' => ['model' => 'gpt'], 'file' => "\x00\xFF",
            'complex' => ['nested' => ['model' => 'gpt']],
            'open' => ['model' => 'gpt', 'extra' => (object) ['nested' => (object) []]],
        ]);
        foreach (['createCall', 'createReverse'] as $method) {
            $this->queueResponse(204, [], '');
            $this->queueResponse(204, [], '');
            $client->$method('application/sdp', "v=0\r\n");
            $client->$method('multipart/form-data', $body, ['file' => ['filename' => 'input.bin']]);
        }
        foreach ([0, 2] as $index) {
            self::assertSame('application/sdp', $this->requests[$index]['headers']['content-type']);
            self::assertSame("v=0\r\n", $this->requests[$index]['body']);
            self::assertStringContainsString("name=\"sdp\"\r\nContent-Type: application/sdp\r\n\r\nv=0\r\n", $this->requests[$index + 1]['body']);
            self::assertStringContainsString("name=\"session\"\r\nContent-Type: application/json\r\n\r\n{\"model\":\"gpt\"}\r\n", $this->requests[$index + 1]['body']);
            self::assertStringContainsString("name=\"composed\"\r\nContent-Type: application/json\r\n\r\n{\"model\":\"gpt\"}\r\n", $this->requests[$index + 1]['body']);
            self::assertStringContainsString("name=\"complex\"\r\nContent-Type: application/json\r\n\r\n{\"nested\":{\"model\":\"gpt\"}}\r\n", $this->requests[$index + 1]['body']);
            self::assertStringContainsString("name=\"open\"\r\nContent-Type: application/json\r\n\r\n{\"extra\":{\"nested\":{}},\"model\":\"gpt\"}\r\n", $this->requests[$index + 1]['body']);
            self::assertStringContainsString("filename=\"input.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\xFF\r\n", $this->requests[$index + 1]['body']);
        }
        $parsed = $this->parseMultipartWithPhp([$this->requests[1], $this->requests[3]]);
        self::assertSame([
            'sdp' => "v=0\r\n",
            'session' => '{"model":"gpt"}',
            'composed' => '{"model":"gpt"}',
            'complex' => '{"nested":{"model":"gpt"}}',
            'open' => '{"extra":{"nested":{}},"model":"gpt"}',
        ], $parsed[0]);
        self::assertSame($parsed[0], $parsed[1]);
        foreach ([
            ['application/sdp', $body, []],
            ['application/sdp', 'bytes', ['file' => ['filename' => 'x']]],
            ['multipart/form-data', 'bytes', []],
            ['application/json', 'bytes', []],
        ] as [$media, $value, $files]) {
            try {
                $client->createCall($media, $value, $files);
                self::fail('Invalid media and body combination was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $this->queueResponse(204, [], '');
        $client->createCall('application/sdp', '');
        self::assertSame('', $this->requests[4]['body']);
        try {
            $client->createCall('multipart/form-data', $class::fromRequestArray(['sdp' => 'offer', 'session' => ['model' => 'x']]));
            self::fail('Invalid session was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        try {
            $client->createCall('multipart/form-data', $class::fromRequestArray(['sdp' => 'offer', 'composed' => ['model' => 'x']]));
            self::fail('An invalid composed session was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        self::assertCount(5, $this->requests);
        $emptyClass = $this->model('EmptyCall');
        $this->queueResponse(204, [], '');
        $client->createEmpty('multipart/form-data', $emptyClass::fromRequestArray([]));
        self::assertSame([], $this->parseMultipartWithPhp([$this->requests[5]])[0]);
        $this->queueResponse(204, [], '');
        $client->createCall('multipart/form-data', $class::fromRequestArray(['sdp' => 'offer', 'composed' => []]));
        self::assertSame(['sdp' => 'offer', 'composed' => '{}'], $this->parseMultipartWithPhp([$this->requests[6]])[0]);
    }

    #[DataProvider('openApiVersionAdapters')]
    public function testNullableMultipartJsonStringBounds(HttpClientAdapter $adapter, string $versionSuffix): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-nullable-json-string-bounds' . $versionSuffix . '.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Values');
        $class = $this->model('Values');
        $accent = "\u{00E9}";
        $valid = [
            ['label' => null, 'text' => null],
            ['label' => null],
            ['label' => 'ab', 'text' => 'x'],
            ['label' => $accent . 'ab', 'text' => $accent . 'x'],
            ['label' => '  '],
        ];
        $encoding = mb_internal_encoding();
        try {
            mb_internal_encoding('ISO-8859-1');
            foreach ($valid as $body) {
                $this->queueResponse(204, [], '');
                $client->sendValues($class::fromRequestArray($body));
            }
        } finally {
            mb_internal_encoding($encoding);
        }
        $parsed = $this->parseMultipartWithPhp($this->requests);
        foreach ($valid as $index => $body) {
            $expected = [];
            foreach ($body as $name => $value) {
                $expected[$name] = json_encode($value, JSON_THROW_ON_ERROR);
            }
            self::assertSame($expected, $parsed[$index]);
        }
        foreach ([['label' => 'a'], ['label' => 'abcd'], ['label' => 'ab', 'text' => ''], ['label' => 'ab', 'text' => 'xyz']] as $invalid) {
            try {
                $client->sendValues($class::fromRequestArray($invalid));
                self::fail('An out-of-range string was sent.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        try {
            $class::fromRequestArray([]);
            self::fail('A required field was omitted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('label', $exception->getMessage());
        }
        self::assertCount(count($valid), $this->requests);
        foreach (['application/json', 'multipart/form-data'] as $mediaType) {
            $this->queueResponse(204, [], '');
            $client->sendEither($mediaType, $class::fromRequestArray(['label' => null, 'text' => $accent]));
        }
        self::assertSame(['label' => null, 'text' => $accent], json_decode($this->requests[5]['body'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['label' => 'null', 'text' => '"\\u00e9"'], $this->parseMultipartWithPhp([$this->requests[6]])[0]);
        foreach (['application/json', 'multipart/form-data'] as $mediaType) {
            try {
                $client->sendEither($mediaType, $class::fromRequestArray(['label' => 'x']));
                self::fail('An out-of-range string was sent.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(7, $this->requests);
    }

    #[DataProvider('openApiVersionAdapters')]
    public function testNullableMultipartJsonNumericBounds(HttpClientAdapter $adapter, string $versionSuffix): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-nullable-json-bounds' . $versionSuffix . '.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Values');
        $class = $this->model('Values');
        foreach ([
            ['marker' => 'present', 'count' => null, 'amount' => null],
            ['marker' => 'present', 'count' => 0, 'amount' => -1.0],
            ['marker' => 'present', 'count' => 2, 'amount' => 1.0],
            ['marker' => 'present', 'count' => 1],
        ] as $body) {
            $this->queueResponse(204, [], '');
            $client->sendValues($class::fromRequestArray($body));
        }
        $parsed = $this->parseMultipartWithPhp($this->requests);
        self::assertSame(['marker' => 'present', 'count' => 'null', 'amount' => 'null'], $parsed[0]);
        self::assertSame(['marker' => 'present', 'count' => '0', 'amount' => '-1'], $parsed[1]);
        self::assertSame(['marker' => 'present', 'count' => '2', 'amount' => '1'], $parsed[2]);
        self::assertSame(['marker' => 'present', 'count' => '1'], $parsed[3]);
        foreach ([['count' => -1], ['count' => 3], ['count' => 1, 'amount' => -1.1], ['count' => 1, 'amount' => 1.1]] as $invalid) {
            try {
                $client->sendValues($class::fromRequestArray(['marker' => 'present', ...$invalid]));
                self::fail('An out-of-range value was sent.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(4, $this->requests);
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $body = $class::fromRequestArray(['marker' => 'present', 'count' => 2, 'amount' => null]);
        $client->sendEither('application/json', $body);
        $client->sendEither('multipart/form-data', $body);
        self::assertSame(['marker' => 'present', 'count' => 2, 'amount' => null], json_decode($this->requests[4]['body'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['marker' => 'present', 'count' => '2', 'amount' => 'null'], $this->parseMultipartWithPhp([$this->requests[5]])[0]);
        foreach (['application/json', 'multipart/form-data'] as $mediaType) {
            try {
                $client->sendEither($mediaType, $class::fromRequestArray(['marker' => 'present', 'count' => 3]));
                self::fail('An out-of-range value was sent.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(6, $this->requests);
    }

    #[DataProvider('adapters')]
    #[DataProvider('composedOpenObjectAdapters')]
    public function testOpenAiFileUploadJsonPartWithDefaultPresence(HttpClientAdapter $adapter, string $fixture = 'openai-files-multipart.yaml'): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: $fixture);
        $client = $this->instantiateClient($adapter, api: 'Files');
        $class = $this->model('CreateFileRequest');
        $this->queueResponse(204, [], '');
        $client->createFile($class::fromRequestArray([
            'file' => "\x00\xFFfile",
            'purpose' => 'batch',
            'expires_after' => ['anchor' => 'created_at', 'seconds' => 3600, 'extra' => (object) ['nested' => (object) []], 'values' => [null, 2]],
        ]), ['file' => ['filename' => 'input.jsonl']]);
        self::assertStringContainsString("name=\"expires_after\"\r\nContent-Type: application/json\r\n\r\n{\"extra\":{\"nested\":{}},\"values\":[null,2],\"anchor\":\"created_at\",\"seconds\":3600}\r\n", $this->requests[0]['body']);
        self::assertStringContainsString("filename=\"input.jsonl\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\xFFfile\r\n", $this->requests[0]['body']);

        $this->queueResponse(204, [], '');
        $client->createFile($class::fromRequestArray(['file' => 'data', 'purpose' => 'batch']));
        self::assertStringNotContainsString('name="expires_after"', $this->requests[1]['body']);
        foreach ([['seconds' => 3600], ['anchor' => 'created_at'], ['anchor' => 'created_at', 'seconds' => null], ['anchor' => 'created_at', 'seconds' => 1]] as $invalid) {
            try {
                $client->createFile($class::fromRequestArray(['file' => 'data', 'purpose' => 'batch', 'expires_after' => $invalid]));
                self::fail('Invalid expiration policy must not be sent.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        try {
            $client->createFile($class::fromRequestArray([
                'file' => 'data', 'purpose' => 'batch',
                'expires_after' => ['anchor' => 'created_at', 'seconds' => 3600, 'extra' => "\xFF"],
            ]));
            self::fail('Invalid JSON extras must not be sent.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('expires_after', $exception->getMessage());
        }
        self::assertCount(2, $this->requests);
    }

    #[DataProvider('multipartOpenObjectAdapters')]
    #[DataProvider('composedOpenObjectAdapterStrategies')]
    public function testMultipartOpenJsonObjectWithoutNativeValidation(HttpClientAdapter $adapter, ValidationStrategy $strategy, string $fixture = 'openai-files-multipart.yaml'): void
    {
        $this->generateClient($adapter, $strategy, fixture: $fixture);
        $client = $this->instantiateClient($adapter, api: 'Files');
        $class = $this->model('CreateFileRequest');
        $this->queueResponse(204, [], '');
        $client->createFile($class::fromRequestArray([
            'file' => "\x00\xFFfile",
            'purpose' => 'batch',
            'expires_after' => ['anchor' => 'created_at', 'seconds' => 3600, 'extra' => (object) ['nested' => (object) []], 'values' => [null, 2]],
        ]));
        self::assertStringContainsString("name=\"expires_after\"\r\nContent-Type: application/json\r\n\r\n{\"extra\":{\"nested\":{}},\"values\":[null,2],\"anchor\":\"created_at\",\"seconds\":3600}\r\n", $this->requests[0]['body']);
        foreach ([['seconds' => 3600], ['anchor' => 'created_at'], ['anchor' => 'created_at', 'seconds' => null]] as $invalid) {
            try {
                $client->createFile($class::fromRequestArray(['file' => 'data', 'purpose' => 'batch', 'expires_after' => $invalid]));
                self::fail('A malformed JSON object part was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(1, $this->requests);
        if ($strategy === ValidationStrategy::SymfonyConstraints) {
            $this->expectException(InvalidArgumentException::class);
            $client->createFile($class::fromRequestArray([
                'file' => 'data',
                'purpose' => 'batch',
                'expires_after' => ['anchor' => 'created_at', 'seconds' => 1],
            ]));
        }
    }

    #[DataProvider('adapters')]
    public function testMultipartScalarFieldsAreEncoded(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-scalar-fields.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $class = $this->model('CreateTranslationRequest');
        $this->queueResponse(204, [], '');
        $client->createTranslation($class::fromArray([
            'file' => "\x00\xFFaudio",
            'model' => 'custom-whisper',
            'prompt' => 'hello',
            'response_format' => 'text',
            'temperature' => 0.5,
            'count' => 7,
            'enabled' => false,
            'weights' => [1.5, 2.5],
        ]));

        $request = $this->requests[0];
        self::assertMatchesRegularExpression('/^multipart\/form-data; boundary=([-A-Za-z0-9]+)$/', $request['headers']['content-type'] ?? '');
        self::assertStringContainsString("Content-Type: application/octet-stream\r\n\r\n\x00\xFFaudio\r\n", $request['body']);
        foreach (['model' => 'custom-whisper', 'prompt' => 'hello', 'response_format' => 'text', 'temperature' => '0.5', 'count' => '7', 'enabled' => 'false', 'weights[]' => '1.5'] as $name => $value) {
            self::assertStringContainsString("name=\"{$name}\"\r\nContent-Type: text/plain\r\n\r\n{$value}\r\n", $request['body']);
        }
        self::assertStringContainsString("name=\"weights[]\"\r\nContent-Type: text/plain\r\n\r\n2.5\r\n", $request['body']);
        $this->queueResponse(204, [], '');
        $client->createTranslation($class::fromArray(['file' => 'audio', 'model' => 'whisper-1']));
        self::assertStringContainsString("name=\"model\"\r\nContent-Type: text/plain\r\n\r\nwhisper-1\r\n", $this->requests[1]['body']);
        self::assertStringNotContainsString('name="prompt"', $this->requests[1]['body']);
        self::assertStringNotContainsString('name="weights"', $this->requests[1]['body']);

        $this->queueResponse(204, [], '');
        $client->createTranslation(
            $class::fromArray(['file' => "\x00\xFFaudio", 'model' => 'whisper-1']),
            ['file' => ['filename' => 'voice "one".wav', 'contentType' => 'audio/wav']],
        );
        self::assertStringContainsString('name="file"; filename="voice \\"one\\".wav"', $this->requests[2]['body']);
        self::assertStringContainsString("Content-Type: audio/wav\r\n\r\n\x00\xFFaudio\r\n", $this->requests[2]['body']);

        foreach ([
            ['unknown' => ['filename' => 'x.wav']],
            ['model' => ['filename' => 'x.wav']],
            ['file' => ['filename' => "x\r\nInjected: yes"]],
            ['file' => ['filename' => '']],
            ['file' => ['filename' => 42]],
            ['file' => ['contentType' => "audio/wav\r\nInjected: yes"]],
            ['file' => ['contentType' => 'not-a-media-type']],
            ['file' => ['contentType' => null]],
            ['file' => ['unexpected' => 'value']],
            ['file' => 'invalid'],
        ] as $invalid) {
            try {
                $client->createTranslation($class::fromArray(['file' => 'audio', 'model' => 'whisper-1']), $invalid);
                self::fail('Invalid file metadata must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('multipart', strtolower($exception->getMessage()));
            }
        }

        self::assertCount(3, $this->requests);
        $this->queueResponse(204, [], '');
        $client->createTranslation($class::fromArray(['file' => 'audio', 'model' => '']));
        self::assertStringContainsString("name=\"model\"\r\nContent-Type: text/plain\r\n\r\n\r\n", $this->requests[3]['body']);
    }

    #[DataProvider('adapters')]
    public function testBracketedMultipartScalarArraysRejectEmptyListsWithoutValidation(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'multipart-scalar-fields.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $class = $this->model('CreateTranslationRequest');

        try {
            $client->createTranslation($class::fromArray(['file' => 'audio', 'model' => 'whisper-1', 'weights' => []]));
            self::fail('An empty multipart scalar array must not be sent as an omitted field.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('non-empty list', $exception->getMessage());
        }
        self::assertSame([], $this->requests);
    }

    #[DataProvider('adapters')]
    public function testStandardMultipartScalarArraysUseRepeatedFieldNames(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'multipart-standard-scalar-array.yaml');
        $client = $this->instantiateClient($adapter, api: 'Values');
        $class = $this->model('Values');
        $this->queueResponse(204, [], '');
        $client->sendValues($class::fromArray(['values' => ['first', 'second']]));

        self::assertStringContainsString("name=\"values\"\r\nContent-Type: text/plain\r\n\r\nfirst\r\n", $this->requests[0]['body']);
        self::assertStringContainsString("name=\"values\"\r\nContent-Type: text/plain\r\n\r\nsecond\r\n", $this->requests[0]['body']);
        self::assertStringNotContainsString('name="values[]"', $this->requests[0]['body']);
    }

    #[DataProvider('adapters')]
    public function testBracketedMultipartScalarArraysSurvivePhpFormParsing(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-scalar-fields.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $class = $this->model('CreateTranslationRequest');
        $this->queueResponse(204, [], '');
        $client->createTranslation($class::fromArray([
            'file' => 'audio',
            'model' => 'whisper-1',
            'weights' => [1.5, 2.5],
        ]));

        $parsed = $this->parseMultipartWithPhp($this->requests);
        self::assertSame(['1.5', '2.5'], $parsed[0]['weights']);
        self::assertSame('whisper-1', $parsed[0]['model']);
    }

    #[DataProvider('adapters')]
    public function testMultipartSingleOrArrayBinaryUnion(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-single-or-array-file.yaml');
        $client = $this->instantiateClient($adapter, api: 'Skills');
        $class = $this->model('CreateSkillBody');

        $this->queueResponse(204, [], '');
        $client->createSkill(
            'multipart/form-data',
            $class::fromRequestArray(['files' => ["\x00\xFFfirst", "\x00\xFFsecond"]]),
            ['files' => [['filename' => 'first.txt'], ['filename' => 'second.txt']]],
        );
        self::assertStringContainsString('name="files[]"; filename="first.txt"', $this->requests[0]['body']);
        self::assertStringContainsString('name="files[]"; filename="second.txt"', $this->requests[0]['body']);
        self::assertStringContainsString("\r\n\r\n\x00\xFFfirst\r\n", $this->requests[0]['body']);
        self::assertStringContainsString("\r\n\r\n\x00\xFFsecond\r\n", $this->requests[0]['body']);

        $this->queueResponse(204, [], '');
        $client->createSkill(
            'multipart/form-data',
            $class::fromRequestArray(['files' => "\x00\xFFarchive"]),
            ['files' => ['filename' => 'skill.zip']],
        );
        self::assertStringContainsString('name="files"; filename="skill.zip"', $this->requests[1]['body']);
        self::assertStringContainsString("\r\n\r\n\x00\xFFarchive\r\n", $this->requests[1]['body']);

        $this->queueResponse(204, [], '');
        $client->createSkill('multipart/form-data', $class::fromRequestArray(['files' => []]));
        self::assertStringNotContainsString('name="files', $this->requests[2]['body']);

        $this->queueResponse(204, [], '');
        $client->createSkill('application/json', $class::fromRequestArray(['files' => []]));
        self::assertSame('{"files":[]}', $this->requests[3]['body']);
    }

    #[DataProvider('adapters')]
    public function testMultipartAnyOfBinaryFileAndArrayUsesRepeatedFieldNames(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-anyof-single-or-array-file.yaml');
        $client = $this->instantiateClient($adapter, api: 'Images');
        $class = $this->model('ImageEdit');

        $this->queueResponse(204, [], '');
        $client->editImages($class::fromRequestArray([
            'image' => ["\x00\xFFfirst", "\x00\xFFsecond"],
            'prompt' => 'edit',
        ]), [
            'image' => [
                ['filename' => 'first.png', 'contentType' => 'image/png'],
                ['filename' => 'second.webp', 'contentType' => 'image/webp'],
            ],
        ]);
        self::assertStringContainsString('name="image"; filename="first.png"', $this->requests[0]['body']);
        self::assertStringContainsString('name="image"; filename="second.webp"', $this->requests[0]['body']);
        self::assertStringContainsString("\r\n\r\n\x00\xFFfirst\r\n", $this->requests[0]['body']);
        self::assertStringContainsString("\r\n\r\n\x00\xFFsecond\r\n", $this->requests[0]['body']);
        $this->queueResponse(204, [], '');
        $client->editImages($class::fromRequestArray([
            'image' => "\x00\xFFsingle",
            'prompt' => 'edit',
        ]), ['image' => ['filename' => 'single.png', 'contentType' => 'image/png']]);
        self::assertStringContainsString('name="image"; filename="single.png"', $this->requests[1]['body']);
        self::assertStringContainsString("\r\n\r\n\x00\xFFsingle\r\n", $this->requests[1]['body']);

        try {
            $client->editImages($class::fromRequestArray([
                'image' => array_fill(0, 17, "\x00\xFFfile"),
                'prompt' => 'edit',
            ]), ['image' => array_fill(0, 17, ['filename' => 'image.png'])]);
            self::fail('Image edit file arrays cannot exceed the schema limit.');
        } catch (InvalidArgumentException) {
            self::assertCount(2, $this->requests);
        }

        try {
            $client->editImages($class::fromRequestArray(['image' => []]), ['image' => []]);
            self::fail('Empty multipart file lists cannot be represented.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('non-empty list', $exception->getMessage());
        }
        self::assertCount(2, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testMultipartFileArraysCarryPerFileMetadata(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-file-array.yaml');
        $client = $this->instantiateClient($adapter, api: 'Files');
        $class = $this->model('Upload');
        $body = $class::fromArray(['files' => ["\x00\xFFfirst", 'second'], 'label' => 'batch']);
        $this->queueResponse(204, [], '');
        $client->uploadFiles($body, ['files' => [
            ['filename' => 'first.bin', 'contentType' => 'application/octet-stream'],
            ['filename' => 'second.txt', 'contentType' => 'text/plain'],
        ]]);
        $wire = $this->requests[0]['body'];
        self::assertStringContainsString("name=\"files[]\"; filename=\"first.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n\x00\xFFfirst\r\n", $wire);
        self::assertStringContainsString("name=\"files[]\"; filename=\"second.txt\"\r\nContent-Type: text/plain\r\n\r\nsecond\r\n", $wire);
        self::assertSame(2, substr_count($wire, 'name="files[]"'));
        foreach ([
            ['files' => [['filename' => 'only-one']]],
            ['files' => [['filename' => 'ok'], ['filename' => "bad\r\nheader"]]],
        ] as $invalid) {
            try {
                $client->uploadFiles($body, $invalid);
                self::fail('Invalid file metadata must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('multipart', strtolower($exception->getMessage()));
            }
        }
        self::assertCount(1, $this->requests);
        $this->queueResponse(204, [], '');
        $client->uploadFiles($class::fromArray(['files' => ['only']]));
        self::assertStringContainsString("name=\"files[]\"; filename=\"files\"\r\nContent-Type: application/octet-stream\r\n\r\nonly\r\n", $this->requests[1]['body']);
        foreach ([[], [1 => 'sparse'], ['valid', 42]] as $invalidFiles) {
            try {
                $client->uploadFiles($class::fromArray(['files' => $invalidFiles]));
                self::fail('Invalid file lists must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        self::assertCount(2, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testMultipartMetadataHonorsDeclaredContentTypeAndOptionalBody(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'multipart-file-metadata.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $body = ($this->model('Upload'))::fromArray(['file' => 'audio']);
        $this->queueResponse(204, [], '');
        $client->uploadOptional(null, $body, multipartFiles2: ['file' => ['filename' => 'voice.wav', 'contentType' => 'audio/wav']]);
        self::assertStringContainsString('filename="voice.wav"', $this->requests[0]['body']);
        self::assertStringContainsString("Content-Type: audio/wav\r\n\r\naudio\r\n", $this->requests[0]['body']);

        foreach ([
            [$body, ['file' => ['contentType' => 'audio/mpeg']]],
            [$body, ['optional_file' => ['filename' => 'missing.wav']]],
            [null, ['file' => ['filename' => 'voice.wav']]],
        ] as [$requestBody, $metadata]) {
            try {
                $client->uploadOptional(null, $requestBody, $metadata);
                self::fail('Invalid file metadata must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('multipart', strtolower($exception->getMessage()));
            }
        }
        self::assertCount(1, $this->requests);
        $this->queueResponse(204, [], '');
        $client->uploadOptional(null, null);
        self::assertCount(2, $this->requests);
    }

    #[DataProvider('adapters')]
    public function testRawAndMultipartRequestBodiesAreEncodedForEveryAdapter(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'request-representations.yaml');
        $client = $this->instantiateClient($adapter);

        $this->queueResponse(204, [], '');
        $markdown = "# Binary-safe markdown\n\x00";
        $client->uploadRawMarkdown($markdown);
        self::assertSame('text/markdown', $this->requests[0]['headers']['content-type'] ?? null);
        self::assertSame($markdown, $this->requests[0]['body']);

        $this->queueResponse(204, [], '');
        $binary = "\x00\xFF\x10\x80";
        $client->uploadBinary($binary);
        self::assertSame('application/octet-stream', $this->requests[1]['headers']['content-type'] ?? null);
        self::assertSame($binary, $this->requests[1]['body']);

        $this->queueResponse(204, [], '');
        $upload = ($this->model('MultipartUpload'))::fromArray([
            'file' => $binary,
            'purpose' => 'fine-tune',
            'labels' => ['training', 'private'],
        ]);
        $client->uploadMultipart($upload);

        $request = $this->requests[2];
        self::assertMatchesRegularExpression('/^multipart\\/form-data; boundary=([-A-Za-z0-9]+)$/', $request['headers']['content-type'] ?? '');
        self::assertStringContainsString('Content-Disposition: form-data; name="file"; filename="file"', $request['body']);
        self::assertStringContainsString("Content-Type: application/pdf\r\n\r\n" . $binary . "\r\n", $request['body']);
        self::assertStringContainsString("Content-Disposition: form-data; name=\"purpose\"\r\nContent-Type: text/plain\r\n\r\nfine-tune\r\n", $request['body']);
        self::assertStringContainsString("Content-Disposition: form-data; name=\"labels[]\"\r\nContent-Type: text/plain\r\n\r\ntraining\r\n", $request['body']);
        self::assertStringContainsString("Content-Disposition: form-data; name=\"labels[]\"\r\nContent-Type: text/plain\r\n\r\nprivate\r\n", $request['body']);
        self::assertStringNotContainsString('name="note"', $request['body']);
        self::assertStringEndsWith('--' . explode('=', $request['headers']['content-type'])[1] . "--\r\n", $request['body']);
    }

    #[DataProvider('adapters')]
    public function testUrlEncodedRequestBodiesSerializeScalarsAndRepeatedArrays(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'request-representations.yaml');
        $client = $this->instantiateClient($adapter);
        $this->queueResponse(204, [], '');

        $payload = ($this->model('FormPayload'))::fromArray([
            'title' => 'hello world&+=',
            'count' => 7,
            'enabled' => false,
            'rating' => 1.5,
            'tags' => ['red blue', 'green&gold'],
            'note' => null,
        ]);
        $client->createFormPayload($payload);

        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.example.test/v1/form', $this->requests[0]['url']);
        self::assertSame('application/x-www-form-urlencoded', $this->requests[0]['headers']['content-type'] ?? null);
        self::assertSame(
            'title=hello+world%26%2B%3D&count=7&enabled=false&rating=1.5&tags=red+blue&tags=green%26gold',
            $this->requests[0]['body'],
        );
    }

    #[DataProvider('adapters')]
    public function testScalarTypeUnionsWorkForParametersRequestsAndResponses(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'type-unions.yaml');
        $client = $this->instantiateClient($adapter, api: 'Union');
        $this->queueResponse(200, self::JSON, '12');

        self::assertSame(12, $client->echoUnion(3, 'request'));
        self::assertSame('"request"', $this->requests[0]['body']);
        self::assertStringContainsString('selector=3', $this->requests[0]['url']);

        $this->queueResponse(200, self::JSON, '"response"');
        self::assertSame('response', $client->echoUnion('three', 12));
        self::assertSame('12', $this->requests[1]['body']);

        $this->queueResponse(200, self::JSON, '[]');
        try {
            $client->echoUnion('three', 'request');
            self::fail('Responses outside the declared type union must be rejected.');
        } catch (UnexpectedValueException) {
            self::assertTrue(true);
        }
    }

    #[DataProvider('adapters')]
    public function testTypedScalarUnionResponsesPreserveStatusAndHeaders(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'type-unions.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Union');
        foreach (['12' => 12, '"text"' => 'text', '1.25' => 1.25, 'false' => false, 'null' => null] as $json => $expected) {
            $this->queueResponse(200, ['Content-Type' => 'application/json', 'X-Test' => 'union'], (string) $json);
            $response = $client->echoUnion('selector', 'request');
            self::assertSame(200, $response->statusCode);
            self::assertSame($expected, $response->body);
            self::assertSame(['union'], array_change_key_case($response->headers, CASE_LOWER)['x-test']);
        }
        $this->queueResponse(200, self::JSON, '{}');
        $this->expectException(UnexpectedValueException::class);
        $client->echoUnion('selector', 'request');
    }

    #[DataProvider('adapters')]
    public function testSuccessResponsesAreHydratedByStatusCode(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter);
        $widgetClass = $this->model('Widget');

        $this->queueResponse(200, self::JSON, '[{"id":"w1","name":"One"},{"id":"w2","name":"Two"}]');
        $widgets = $client->listWidgets(['a&b', 'c']);
        self::assertSame('https://api.example.test/v1/widgets?tag=a%26b&tag=c', $this->requests[0]['url']);
        self::assertCount(2, $widgets);
        self::assertContainsOnlyInstancesOf($widgetClass, $widgets);
        self::assertSame('Two', $widgets[1]->name);

        $this->queueResponse(200, self::JSON, '["alpha","beta"]');
        self::assertSame(['alpha', 'beta'], $client->listWidgetNames());

        $body = ($this->model('WidgetInput'))::fromArray(['name' => 'Gizmo']);
        $this->queueResponse(200, self::JSON, '{"id":"w1","name":"Updated"}');
        self::assertSame('Updated', $client->upsertWidget('w1', $body)?->name);
        $this->queueResponse(201, self::JSON, '{"id":"w1","name":"Created"}');
        self::assertSame('Created', $client->upsertWidget('w1', $body)?->name);
        $this->queueResponse(204, [], '');
        self::assertNull($client->upsertWidget('w1', $body));
        self::assertSame('PUT', $this->requests[4]['method']);

        $this->queueResponse(204, [], '');
        $client->deleteWidget('w1');
        self::assertSame('DELETE', $this->requests[5]['method']);
        self::assertSame('https://api.example.test/v1/widgets/w1', $this->requests[5]['url']);

        $this->queueResponse(200, self::JSON, '{"result":"done"}');
        $finished = $client->getJob('j1');
        self::assertInstanceOf($this->model('JobResult'), $finished);
        self::assertSame('done', $finished->result);

        $this->queueResponse(202, self::JSON, '{"progress":40}');
        $pending = $client->getJob('j1');
        self::assertInstanceOf($this->model('JobPending'), $pending);
        self::assertSame(40, $pending->progress);

        $this->queueResponse(200, ['Content-Type' => 'application/problem+json'], '{"ok":true}');
        $pong = $client->ping();
        self::assertInstanceOf($this->model('Pong'), $pong);
        self::assertTrue($pong->ok);
    }

    #[DataProvider('adapters')]
    public function testWildcardBinaryResponsesKeepBytesForEveryContentType(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'wildcard-binary-response.yaml');
        $client = $this->instantiateClient($adapter, api: 'Raw');
        foreach ([
            [['Content-Type' => 'application/json'], '{"raw":true}'],
            [['Content-Type' => 'application/problem+json'], '{"error":"raw"}'],
            [['Content-Type' => 'text/plain'], "text\n"],
            [['Content-Type' => 'application/octet-stream'], "\x00\xFF"],
            [[], '{"without":"header"}'],
        ] as [$headers, $bytes]) {
            $this->queueResponse(200, $headers, $bytes);
            self::assertSame($bytes, $client->downloadFile());
        }
        $this->queueResponse(200, ['Content-Type' => 'Image/PNG; charset=binary'], "\x00\xFF");
        self::assertSame("\x00\xFF", $client->downloadImage());
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"not":"an image"}');
        try {
            $client->downloadImage();
            self::fail('A response outside the declared media range must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }
        foreach ([
            ['application/json', 'text/plain'],
            ['application/json', 'application/json'],
            ['image/png', 'application/json'],
        ] as $contentTypes) {
            $this->queueResponse(200, ['Content-Type' => $contentTypes], '{"raw":true}');
            try {
                $client->downloadFile();
                self::fail('A wildcard response must reject duplicate Content-Type headers.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testTypedWildcardBinaryResponseRejectsDuplicateContentTypes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'wildcard-binary-response.yaml', typedResponses: true);
        $client = $this->instantiateClient($adapter, api: 'Raw');
        $bytes = "\x00\xFFraw";
        $this->queueResponse(200, ['Content-Type' => 'application/json', 'X-Trace' => 'wildcard'], $bytes);
        $result = $client->downloadFile();
        self::assertSame($bytes, $result->body);
        self::assertSame(['wildcard'], array_change_key_case($result->headers, CASE_LOWER)['x-trace']);
        foreach ([
            ['application/json', 'text/plain'],
            ['application/json', 'application/json'],
            ['image/png', 'application/json'],
        ] as $contentTypes) {
            $this->queueResponse(200, ['Content-Type' => $contentTypes], $bytes);
            try {
                $client->downloadFile();
                self::fail('A wildcard response must reject duplicate Content-Type headers.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testVendorJsonTextBinaryAndErrorResponses(HttpClientAdapter $adapter): void
    {
        $this->generateClient(
            $adapter,
            ValidationStrategy::None,
            typedErrors: true,
            fixture: 'response-representations.yaml',
        );
        $client = $this->instantiateClient($adapter);

        $this->queueResponse(200, ['Content-Type' => 'Application/Vnd.Example.Widget+Json; Charset=UTF-8'], '{"id":"w1","name":"Vendor"}');
        $widget = $client->getVendorJson();
        self::assertInstanceOf($this->model('Widget'), $widget);
        self::assertSame('Vendor', $widget->name);
        self::assertSame(
            'application/vnd.example.widget+json, application/problem+json',
            $this->requests[0]['headers']['accept'] ?? null,
        );

        $this->queueResponse(200, ['Content-Type' => 'Text/HTML; Charset=UTF-8'], '<h1>hello</h1>');
        self::assertSame('<h1>hello</h1>', $client->getText());
        self::assertSame('text/html', $this->requests[1]['headers']['accept'] ?? null);

        $this->queueResponse(200, [], '<h1>header omitted</h1>');
        self::assertSame('<h1>header omitted</h1>', $client->getText());

        $binary = "\x00\xFF\x10\x80";
        $this->queueResponse(200, ['Content-Type' => 'application/octet-stream'], $binary);
        self::assertSame($binary, $client->getBinary());
        self::assertSame('application/octet-stream', $this->requests[3]['headers']['accept'] ?? null);

        $this->queueResponse(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'plain value');
        self::assertSame('plain value', $client->getMultiRepresentation());
        self::assertSame('application/json, text/plain', $this->requests[4]['headers']['accept'] ?? null);

        $this->queueResponse(200, [], 'ambiguous');
        try {
            $client->getMultiRepresentation();
            self::fail('An ambiguous response representation requires Content-Type.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type is required', $exception->getMessage());
        }

        $this->queueResponse(404, ['Content-Type' => 'application/problem+json; charset=utf-8'], '{"title":"Missing","status":404}');
        try {
            $client->getVendorJson();
            self::fail('Expected a typed vendor-JSON API exception.');
        } catch (RuntimeException $exception) {
            self::assertSame($this->model('Problem'), $exception->payload::class);
            self::assertSame('Missing', $exception->payload->title);
        }

        $this->queueResponse(404, ['Content-Type' => 'text/plain'], 'plain error');
        try {
            $client->getTextError();
            self::fail('Expected a text API exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('plain error', $exception->payload);
            self::assertSame('plain error', $exception->responseBody);
        }
    }

    #[DataProvider('adapters')]
    public function testInlineJsonUnionAndPlainTextSuccessAlternatives(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'openai-inline-audio-text-success.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $original = $this->model('CreateTranscriptionResponse200ApplicationJson')::fromArray(['original' => 'kept']);
        self::assertSame('kept', $original->original);

        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"text":"hello","duration":1.5}');
        $transcription = $client->createTranscription();
        self::assertInstanceOf($this->model('CreateTranscriptionResponse200ApplicationJson2'), $transcription);
        self::assertCount(2, $transcription->matches);
        self::assertInstanceOf($this->model('Text'), $transcription->matches[0]);
        self::assertInstanceOf($this->model('Detailed'), $transcription->matches[1]);
        self::assertSame(['text' => 'hello', 'duration' => 1.5], $transcription->toResponseArray());
        $this->queueResponse(200, ['Content-Type' => 'text/plain'], 'hello');
        self::assertSame('hello', $client->createTranscription());
        foreach (['{}', '[]'] as $body) {
            $this->queueResponse(200, ['Content-Type' => 'application/json'], $body);
            try {
                $client->createTranscription();
                self::fail('A response must be an object matching at least one anyOf branch.');
            } catch (InvalidArgumentException|UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        foreach ([[], ['Content-Type' => 'application/xml']] as $headers) {
            $this->queueResponse(200, $headers, 'hello');
            try {
                $client->createTranscription();
                self::fail('A response must declare a supported content type.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"text":"hello"}');
        self::assertCount(1, $client->createTranslation()->matches);
        foreach (['{}', '{"text":"hello","duration":1.5}'] as $body) {
            $this->queueResponse(200, ['Content-Type' => 'application/json'], $body);
            try {
                $client->createTranslation();
                self::fail('A oneOf response must match exactly one branch.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('exactly one', $exception->getMessage());
            }
        }
    }

    #[DataProvider('adapters')]
    public function testInlineJsonUnionPreservesSentinelPropertyPresence(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'openai-inline-audio-text-success.yaml', sentinel: true);
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"text":"hello"}');
        $response = $client->createTranscription();
        $unsetValue = $this->model('UnsetValue');
        self::assertSame($unsetValue::Value, $response->matches[0]->language);
        self::assertSame(['text' => 'hello'], $response->toResponseArray());
    }

    public function testInlineJsonUnionMatchesWithoutOptionalValidation(): void
    {
        $adapter = HttpClientAdapter::SymfonyHttpClient;
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'openai-inline-audio-text-success.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"text":"hello","duration":1.5}');
        self::assertCount(2, $client->createTranscription()->matches);
        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"text":"hello","duration":1.5}');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly one');
        $client->createTranslation();
    }

    #[DataProvider('adapters')]
    public function testJsonUnionAndPlainTextSuccessAlternatives(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'openai-audio-text-success.yaml');
        $client = $this->instantiateClient($adapter, api: 'Audio');

        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{"text":"hello","duration":1.5}');
        $transcription = $client->createTranscription();
        self::assertInstanceOf($this->model('TranscriptionJson'), $transcription);
        self::assertCount(2, $transcription->matches);
        self::assertSame(['text' => 'hello', 'duration' => 1.5], $transcription->toArray());

        $this->queueResponse(200, ['Content-Type' => 'text/plain; charset=utf-8'], 'hello');
        self::assertSame('hello', $client->createTranscription());

        $this->queueResponse(200, ['Content-Type' => 'application/json'], '{}');
        try {
            $client->createTranscription();
            self::fail('A JSON body matching no union branch must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('anyOf', $exception->getMessage());
        }

        try {
            $this->model('AmbiguousTranscription')::fromArray(['text' => 'hello', 'duration' => 1.5]);
            self::fail('A oneOf value matching multiple object branches must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('exactly one', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{HttpClientAdapter, int}>
     */
    public static function errorStatuses(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            foreach ([404, 422, 500, 302] as $status) {
                yield $adapter->value . ' ' . $status => [$adapter, $status];
            }
        }
    }

    #[DataProvider('errorStatuses')]
    public function testErrorStatusesThrowInsteadOfHydratingSuccessPayloads(HttpClientAdapter $adapter, int $status): void
    {
        $client = $this->createClient($adapter);
        $this->queueResponse($status, self::JSON, '{"title":"Nope"}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('API operation "getWidget" failed with HTTP status %d.', $status));

        $client->getWidget('w1', null, null, null, null, null, null, null, null, null, 'req', null, 's');
    }

    #[DataProvider('adapters')]
    public function testErrorStatusesThrowForVoidOperations(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter);
        $this->queueResponse(500, [], '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API operation "deleteWidget" failed with HTTP status 500.');

        $client->deleteWidget('w1');
    }

    /**
     * @return iterable<string, array{HttpClientAdapter, string, array<string, string>, string, string}>
     */
    public static function malformedResponses(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            yield $adapter->value . ' invalid json' => [
                $adapter,
                'getWidget',
                self::JSON,
                '{"id":',
                'Invalid JSON response for operation "getWidget"',
            ];
            yield $adapter->value . ' wrong content type' => [
                $adapter,
                'getWidget',
                ['Content-Type' => 'text/html; charset=UTF-8'],
                '<html></html>',
                'Expected a declared response Content-Type for operation "getWidget", got content type "text/html; charset=UTF-8".',
            ];
            yield $adapter->value . ' scalar instead of object' => [
                $adapter,
                'getWidget',
                self::JSON,
                '"text"',
                'Expected a JSON object response for getWidget.',
            ];
            yield $adapter->value . ' object instead of list' => [
                $adapter,
                'listWidgets',
                self::JSON,
                '{"id":"w1","name":"One"}',
                'Expected a JSON array response for listWidgets.',
            ];
            yield $adapter->value . ' wrong list item type' => [
                $adapter,
                'listWidgetNames',
                self::JSON,
                '["ok", 5]',
                'Expected each listWidgetNames response item to be of type string.',
            ];
        }
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('malformedResponses')]
    public function testMalformedResponsesProduceClearErrors(
        HttpClientAdapter $adapter,
        string $operation,
        array $headers,
        string $body,
        string $expectedMessage,
    ): void {
        $client = $this->createClient($adapter);
        $this->queueResponse(200, $headers, $body);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($expectedMessage);

        match ($operation) {
            'getWidget' => $client->getWidget('w1', null, null, null, null, null, null, null, null, null, 'req', null, 's'),
            'listWidgets' => $client->listWidgets(null),
            'listWidgetNames' => $client->listWidgetNames(),
        };
    }

    /**
     * @return iterable<string, array{HttpClientAdapter, ValidationStrategy}>
     */
    public static function validatingAdapters(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            foreach ([ValidationStrategy::NativeMethod, ValidationStrategy::SymfonyConstraints] as $strategy) {
                yield $adapter->value . ' ' . $strategy->value => [$adapter, $strategy];
            }
        }
    }

    #[DataProvider('validatingAdapters')]
    public function testClientRequestValidationRejectsInvalidBodiesBeforeSending(
        HttpClientAdapter $adapter,
        ValidationStrategy $strategy,
    ): void {
        $client = $this->createClient($adapter, $strategy);
        $invalid = ($this->model('WidgetInput'))::fromArray(['name' => 'x']);

        try {
            $client->createWidget($invalid);
            self::fail('Expected request validation to fail.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('name', $exception->getMessage());
        }

        self::assertSame([], $this->requests, 'Invalid requests must not reach the transport.');
    }

    #[DataProvider('validatingAdapters')]
    public function testClientResponseValidationRejectsInvalidPayloads(
        HttpClientAdapter $adapter,
        ValidationStrategy $strategy,
    ): void {
        $client = $this->createClient($adapter, $strategy);
        $this->queueResponse(200, self::JSON, '[{"id":"w1","name":"Valid"}]');
        self::assertCount(1, $client->listWidgets(null));

        $this->queueResponse(200, self::JSON, '[{"id":"w1","name":"x"}]');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/name/');

        $client->listWidgets(null);
    }

    #[DataProvider('adapters')]
    public function testSecuritySchemesAddCredentialsToRequests(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter, credentials: [
            'bearerAuthToken' => 'jwt-token',
            'basicAuthUsername' => 'alice',
            'basicAuthPassword' => 's3cret:pw',
            'queryKey' => 'q key&',
            'cookieKey' => 'c;v',
        ], api: 'Secure');
        for ($i = 0; $i < 7; ++$i) {
            $this->queueResponse(204, [], '');
        }

        $client->getWithBasic();
        $client->getWithHeaderKey();
        $client->getWithQueryKey('x');
        $client->getWithCookieKey();
        $client->getWithAlternatives();
        $client->getWithOptionalAuth();
        $client->getPublic();

        [$basic, $headerKey, $queryKey, $cookieKey, $alternatives, $optional, $public] = $this->requests;
        self::assertSame('Basic ' . base64_encode('alice:s3cret:pw'), $basic['headers']['authorization'] ?? null);
        self::assertArrayNotHasKey('x-api-key', $headerKey['headers'], 'Schemes without credentials are skipped.');
        self::assertArrayNotHasKey('authorization', $headerKey['headers']);
        self::assertSame('https://api.example.test/v1/secure/query-key?q=x&api_key=q%20key%26', $queryKey['url']);
        self::assertSame('auth_token=c%3Bv', $cookieKey['headers']['cookie'] ?? null);
        self::assertArrayNotHasKey('authorization', $alternatives['headers'], 'Incomplete alternatives must not be sent.');
        self::assertSame('Bearer jwt-token', $optional['headers']['authorization'] ?? null);
        self::assertArrayNotHasKey('authorization', $public['headers']);
    }

    #[DataProvider('adapters')]
    public function testSecuritySchemeGenerationCanBeDisabled(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter, api: 'Secure', generateSecuritySchemes: false);
        $this->queueResponse(204, [], '');

        $client->getWithBasic();

        self::assertArrayNotHasKey('authorization', $this->requests[0]['headers']);
        self::assertFileDoesNotExist(
            $this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'ApiCredentials.php',
        );
    }

    #[DataProvider('adapters')]
    public function testSecurityAlternativesAndGlobalRequirements(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter, credentials: [
            'headerKey' => 'key-1',
            'basicAuthUsername' => 'bob',
            'basicAuthPassword' => 'pw',
        ], api: 'Secure');
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');
        $client->getWithAlternatives();
        $client->getWithOptionalAuth();

        self::assertSame('key-1', $this->requests[0]['headers']['x-api-key'] ?? null);
        self::assertSame('Basic ' . base64_encode('bob:pw'), $this->requests[0]['headers']['authorization'] ?? null);
        self::assertArrayNotHasKey('authorization', $this->requests[1]['headers'], 'The anonymous alternative applies.');

        $this->requests = [];
        $oauthClient = $this->instantiateClient($adapter, ['oauthToken' => 'oauth-token'], 'Secure');
        $this->queueResponse(204, [], '');
        $oauthClient->getWithAlternatives();
        self::assertSame('Bearer oauth-token', $this->requests[0]['headers']['authorization'] ?? null);

        $this->requests = [];
        $widgets = $this->instantiateClient($adapter, ['bearerAuthToken' => 'global']);
        $this->queueResponse(204, [], '');
        $this->queueResponse(200, self::JSON, '{"ok":true}');
        $widgets->deleteWidget('w1');
        $widgets->ping();
        self::assertSame('Bearer global', $this->requests[0]['headers']['authorization'] ?? null, 'Global security is inherited.');
        self::assertArrayNotHasKey('authorization', $this->requests[1]['headers'], 'security: [] disables authentication.');
    }

    #[DataProvider('adapters')]
    public function testDateParametersAreFormattedPerLocation(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter);
        $this->queueResponse(204, [], '');
        $this->queueResponse(204, [], '');

        $client->getReport(
            new DateTimeImmutable('2026-03-04 23:59:59'),
            $this->enum('WidgetStatus', 'active'),
            new DateTimeImmutable('2026-03-04T05:06:07+02:00'),
            new DateTimeImmutable('2026-01-31 10:00:00'),
        );
        $client->getReport(new DateTimeImmutable('2026-03-05'), $this->enum('WidgetStatus', 'archived'), null, null);

        self::assertSame('https://api.example.test/v1/reports/2026-03-04/active', $this->requests[0]['url']);
        self::assertSame('2026-03-04T05:06:07+02:00', $this->requests[0]['headers']['x-since'] ?? null);
        self::assertSame('asOf=2026-01-31', $this->requests[0]['headers']['cookie'] ?? null);
        self::assertSame('https://api.example.test/v1/reports/2026-03-05/archived', $this->requests[1]['url']);
        self::assertArrayNotHasKey('x-since', $this->requests[1]['headers']);
        self::assertArrayNotHasKey('cookie', $this->requests[1]['headers']);
    }

    /**
     * @return iterable<string, array{HttpClientAdapter, int, string, string, string, bool}>
     */
    public static function typedErrorStatuses(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            yield $adapter->value . ' documented model' => [$adapter, 404, 'getWidget', 'NotFoundException', '{"title":"Missing"}', true];
            yield $adapter->value . ' without model' => [$adapter, 500, 'getWidget', 'InternalServerErrorException', '{"title":"Boom"}', false];
            yield $adapter->value . ' undocumented status' => [$adapter, 418, 'getWidget', 'ApiException', '{"title":"Teapot"}', false];
            yield $adapter->value . ' range model' => [$adapter, 409, 'getReport', 'ApiException', '{"title":"Conflict"}', true];
            yield $adapter->value . ' default model' => [$adapter, 503, 'getReport', 'ApiException', '{"title":"Later"}', true];
            yield $adapter->value . ' void status class' => [$adapter, 422, 'createWidget', 'UnprocessableEntityException', '', false];
        }
    }

    #[DataProvider('typedErrorStatuses')]
    public function testTypedErrorResponsesThrowStatusSpecificExceptions(
        HttpClientAdapter $adapter,
        int $status,
        string $operation,
        string $exceptionClass,
        string $body,
        bool $expectsModel,
    ): void {
        $client = $this->createClient($adapter, typedErrors: true);
        $this->queueResponse($status, $body === '' ? [] : self::JSON, $body);

        try {
            match ($operation) {
                'getWidget' => $client->getWidget('w1', null, null, null, null, null, null, null, null, null, 'req', null, 's'),
                'getReport' => $client->getReport(new DateTimeImmutable('2026-01-01'), $this->enum('WidgetStatus', 'active'), null, null),
                'createWidget' => $client->createWidget(($this->model('WidgetInput'))::fromArray(['name' => 'Gizmo'])),
            };
            self::fail('Expected an API exception.');
        } catch (RuntimeException $exception) {
            $baseClass = $this->namespace . '\\Api\\Exception\\ApiException';
            self::assertInstanceOf($baseClass, $exception);
            self::assertSame($this->namespace . '\\Api\\Exception\\' . $exceptionClass, $exception::class);
            self::assertSame(sprintf('API operation "%s" failed with HTTP status %d.', $operation, $status), $exception->getMessage());
            self::assertSame($status, $exception->statusCode);
            self::assertSame($status, $exception->getCode());
            self::assertSame($operation, $exception->operationId);
            self::assertSame($body, $exception->responseBody);
            if ($expectsModel) {
                self::assertInstanceOf($this->model('Problem'), $exception->payload);
                self::assertSame(json_decode($body, true)['title'], $exception->payload->title);
            } elseif ($body === '') {
                self::assertNull($exception->payload);
            } else {
                self::assertSame(json_decode($body, true), $exception->payload);
            }
        }
    }

    #[DataProvider('adapters')]
    public function testDefaultErrorsPreserveOpenAiStyleResponseAlternatives(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'openai-error-alternatives.yaml');
        $client = $this->instantiateClient($adapter, api: 'Live');
        foreach ([
            [400, 'application/json', '{"message":"bad"}'],
            [400, 'text/plain; charset=utf-8', "bad\x00request"],
            [403, 'text/plain', 'forbidden'],
            [503, 'application/json', 'invalid JSON'],
            [400, 'text/plain', ''],
        ] as [$status, $contentType, $body]) {
            $this->queueResponse($status, ['Content-Type' => $contentType, 'X-Request-ID' => ['req-123', 'req-456']], $body);
            try {
                $client->createSession();
                self::fail('Expected an API exception.');
            } catch (RuntimeException $exception) {
                self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                self::assertSame($status, $exception->statusCode);
                self::assertSame('createSession', $exception->operationId);
                self::assertSame($body, $exception->responseBody);
                self::assertNull($exception->payload);
                $headers = array_change_key_case($exception->headers, CASE_LOWER);
                self::assertSame([$contentType], $headers['content-type']);
                self::assertSame(['req-123', 'req-456'], $headers['x-request-id']);
            }
        }
        $this->queueResponse(204, [], '');
        self::assertNull($client->createSession());
        $this->queueResponse(500, [], 'health error');
        try {
            $client->checkHealth();
            self::fail('Expected a runtime exception.');
        } catch (RuntimeException $exception) {
            self::assertSame(RuntimeException::class, $exception::class);
        }
    }

    #[DataProvider('adapters')]
    public function testDefaultErrorsPreserveDistinctJsonAlternatives(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, fixture: 'github-json-error-alternatives.yaml');
        $client = $this->instantiateClient($adapter, api: 'Resources');
        foreach ([
            ['application/json', '{"message":"bad"}'],
            ['application/scim+json; charset=utf-8', '{"detail":"bad"}'],
            ['application/scim+json', "invalid\x00json"],
        ] as [$contentType, $body]) {
            $this->queueResponse(400, ['Content-Type' => $contentType, 'X-Request-ID' => ['a', 'b']], $body);
            try {
                $client->getResource();
                self::fail('Expected an API exception.');
            } catch (RuntimeException $exception) {
                self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                self::assertSame(400, $exception->statusCode);
                self::assertSame('getResource', $exception->operationId);
                self::assertSame($body, $exception->responseBody);
                self::assertNull($exception->payload);
                $headers = array_change_key_case($exception->headers, CASE_LOWER);
                self::assertSame([$contentType], $headers['content-type']);
                self::assertSame(['a', 'b'], $headers['x-request-id']);
            }
        }
        $this->queueResponse(204, [], '');
        self::assertNull($client->getResource());
        $this->queueResponse(400, ['Content-Type' => 'application/json'], '{"message":"bad"}');
        try {
            $client->checkHealth();
            self::fail('Expected a runtime exception.');
        } catch (RuntimeException $exception) {
            self::assertSame(RuntimeException::class, $exception::class);
        }
    }

    /** @return iterable<string, array{HttpClientAdapter, ValidationStrategy}> */
    public static function typedJsonErrorAdapters(): iterable
    {
        foreach (HttpClientAdapter::cases() as $adapter) {
            foreach ([ValidationStrategy::None, ValidationStrategy::NativeMethod] as $strategy) {
                yield $adapter->value . '-' . $strategy->value => [$adapter, $strategy];
            }
        }
    }

    #[DataProvider('typedJsonErrorAdapters')]
    public function testTypedErrorsSelectDistinctJsonModelsByMediaType(HttpClientAdapter $adapter, ValidationStrategy $strategy): void
    {
        $this->generateClient($adapter, $strategy, typedErrors: true, fixture: 'github-json-error-alternatives.yaml');
        $client = $this->instantiateClient($adapter, api: 'Resources');
        foreach ([
            ['getResource', 400, 'application/json', '{"message":"bad"}', 'BasicError'],
            ['getResource', 400, 'Application/Scim+Json; charset=utf-8', '{"detail":"bad"}', 'ScimError'],
            ['getReversed', 400, 'application/json', '{"message":"bad"}', 'BasicError'],
            ['getReversed', 400, 'application/scim+json', '{"detail":"bad"}', 'ScimError'],
            ['getResource', 400, 'application/problem+json', '{"message":"bad"}', null],
            ['getResource', 400, '', '{"message":"bad"}', null],
            ['getResource', 400, 'application/json', '{"message":[]}', null],
            ['getResource', 400, 'application/json', 'invalid', null],
            ['getResource', 409, 'application/json', '{"message":"bad"}', 'BasicError'],
            ['getResource', 500, 'application/json', '{"message":"bad"}', 'BasicError'],
        ] as [$method, $status, $contentType, $body, $model]) {
            $headers = ['X-Request-ID' => ['a', 'b']];
            if ($contentType !== '') {
                $headers['Content-Type'] = $contentType;
            }
            $this->queueResponse($status, $headers, $body);
            try {
                $client->$method();
                self::fail('Expected an API exception.');
            } catch (RuntimeException $exception) {
                self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                self::assertSame($status, $exception->statusCode);
                self::assertSame($body, $exception->responseBody);
                $responseHeaders = array_change_key_case($exception->headers, CASE_LOWER);
                self::assertSame(['a', 'b'], $responseHeaders['x-request-id']);
                if ($model !== null) {
                    self::assertInstanceOf($this->model($model), $exception->payload);
                } else {
                    self::assertSame(json_decode($body, true), $exception->payload);
                }
            }
        }
    }

    #[DataProvider('adapters')]
    public function testTypedErrorDoesNotGuessAmbiguousMediaOrHydrateArraysAsObjects(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, typedErrors: true, fixture: 'github-json-error-alternatives.yaml');
        $client = $this->instantiateClient($adapter, api: 'Resources');
        foreach ([
            [400, ['application/json', 'application/scim+json'], '{"message":"bad"}', null],
            [400, ['application/scim+json', 'application/json'], '{"detail":"bad"}', null],
            [400, ['application/json', 'application/json'], '{"message":"bad"}', null],
            [400, ['application/json'], '[]', []],
            [400, ['application/json'], '[{"message":"bad"}]', [['message' => 'bad']]],
            [409, ['application/json'], '[]', []],
            [500, ['application/json'], '[]', []],
            [409, ['application/json', 'text/plain'], '{"message":"bad"}', null],
            [500, ['application/json', 'text/plain'], '{"message":"bad"}', null],
        ] as [$status, $contentTypes, $body, $expectedPayload]) {
            $this->queueResponse($status, ['Content-Type' => $contentTypes, 'X-Request-ID' => 'req-123'], $body);
            try {
                $client->getResource();
                self::fail('Expected an API exception.');
            } catch (RuntimeException $exception) {
                self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                self::assertSame($status, $exception->statusCode);
                self::assertSame($body, $exception->responseBody);
                self::assertSame($expectedPayload, $exception->payload);
                $headers = array_change_key_case($exception->headers, CASE_LOWER);
                self::assertSame($contentTypes, $headers['content-type']);
                self::assertSame(['req-123'], $headers['x-request-id']);
            }
        }
    }

    #[DataProvider('adapters')]
    public function testTypedUnionErrorPreservesJsonObjectAndArrayShapes(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, typedErrors: true, fixture: 'union-json-error.yaml');
        $client = $this->instantiateClient($adapter, api: 'Resources');
        $body = '{"type":"first","metadata":{"empty":{},"list":[]}}';
        foreach (['getResource', 'getAlternatives'] as $method) {
            $this->queueResponse(400, ['Content-Type' => 'application/json'], $body);
            try {
                $client->$method();
                self::fail('Expected an API exception.');
            } catch (RuntimeException $exception) {
                self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                self::assertInstanceOf($this->model('UnionError'), $exception->payload);
                self::assertSame($body, $exception->responseBody);
                self::assertSame($body, json_encode($exception->payload->toResponseJsonValue(), JSON_THROW_ON_ERROR));
            }
        }
    }

    #[DataProvider('adaptersAndTypedResponses')]
    public function testUnionSuccessPreservesNestedJsonShapes(HttpClientAdapter $adapter, bool $typedResponses): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, typedResponses: $typedResponses, fixture: 'union-json-error.yaml');
        $client = $this->instantiateClient($adapter, api: 'Resources');
        $body = '{"type":"first","metadata":{"empty":{},"list":[]}}';

        foreach (['getSuccess', 'getSuccessMedia', 'getSuccessStatus', 'getSuccessStatusMedia'] as $method) {
            $this->queueResponse(200, self::JSON, $body);
            $response = $client->$method();
            $model = $typedResponses ? $response->body : $response;
            self::assertInstanceOf($this->model('UnionError'), $model);
            self::assertSame($body, json_encode($model->toResponseJsonValue(), JSON_THROW_ON_ERROR), $method);
        }
        foreach (['getSuccessArray', 'getSuccessMediaArray', 'getSuccessNestedArray'] as $method) {
            $nested = $method === 'getSuccessNestedArray';
            $this->queueResponse(200, self::JSON, $nested ? '[[' . $body . ']]' : '[' . $body . ']');
            $response = $client->$method();
            $models = $typedResponses ? $response->body : $response;
            $model = $nested ? $models[0][0] : $models[0];
            self::assertInstanceOf($this->model('UnionError'), $model);
            self::assertSame($body, json_encode($model->toResponseJsonValue(), JSON_THROW_ON_ERROR), $method);
        }
    }

    #[DataProvider('adapters')]
    public function testTypedErrorsPreserveOpenAiStyleResponseAlternatives(HttpClientAdapter $adapter): void
    {
        $this->generateClient($adapter, ValidationStrategy::NativeMethod, typedErrors: true, fixture: 'openai-error-alternatives.yaml');
        $client = $this->instantiateClient($adapter, api: 'Live');
        foreach ([
            [400, 'application/json', '{"message":"bad"}', 'Problem'],
            [400, 'text/plain; charset=utf-8', "bad\x00request", null],
            [403, 'application/json', '{"message":"forbidden"}', null],
            [409, 'application/json', '{"message":"conflict"}', 'RangeProblem'],
            [503, 'application/json', '{"message":"later"}', 'DefaultProblem'],
            [400, 'text/plain', '', null],
            [400, 'application/json', 'invalid JSON', null],
        ] as [$status, $contentType, $body, $model]) {
            $this->queueResponse($status, ['Content-Type' => $contentType, 'X-Request-ID' => ['req-123', 'req-456']], $body);
            try {
                $client->createSession();
                self::fail('Expected a typed API exception.');
            } catch (RuntimeException $exception) {
                self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                self::assertSame($status, $exception->statusCode);
                self::assertSame($body, $exception->responseBody);
                $headers = array_change_key_case($exception->headers, CASE_LOWER);
                self::assertSame([$contentType], $headers['content-type']);
                self::assertSame(['req-123', 'req-456'], $headers['x-request-id']);
                if ($model !== null) {
                    self::assertInstanceOf($this->model($model), $exception->payload);
                } elseif ($body === '' || ($contentType === 'application/json' && json_decode($body, true) === null)) {
                    self::assertNull($exception->payload);
                } elseif ($contentType === 'application/json') {
                    self::assertSame(json_decode($body, true), $exception->payload);
                } else {
                    self::assertSame($body, $exception->payload);
                }

                $this->queueResponse(400, [], 'no content type');
                try {
                    $client->createSession();
                    self::fail('Expected a typed API exception.');
                } catch (RuntimeException $exception) {
                    self::assertInstanceOf($this->namespace . '\\Api\\Exception\\ApiException', $exception);
                    self::assertSame('no content type', $exception->responseBody);
                    self::assertNull($exception->payload);
                }
            }
        }
    }

    #[DataProvider('adapters')]
    public function testTypedErrorPayloadFallsBackForNonJsonBodies(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter, typedErrors: true);
        $this->queueResponse(404, ['Content-Type' => 'text/plain'], 'not found');

        try {
            $client->getWidget('w1', null, null, null, null, null, null, null, null, null, 'req', null, 's');
            self::fail('Expected an API exception.');
        } catch (RuntimeException $exception) {
            self::assertSame($this->namespace . '\\Api\\Exception\\NotFoundException', $exception::class);
            self::assertSame('not found', $exception->payload);
            self::assertSame('not found', $exception->responseBody);
        }
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    private function queueResponse(int $status, array $headers, string $body): void
    {
        if ($this->guzzleHandler !== null) {
            $this->guzzleHandler->append(new PsrResponse($status, $headers, $body));

            return;
        }

        $this->responses[] = [$status, $headers, $body];
    }

    /**
     * @return array{int, array<string, string|list<string>>, string}
     */
    private function nextResponse(): array
    {
        $response = array_shift($this->responses);
        self::assertNotNull($response, 'No fake response queued.');

        return $response;
    }

    /**
     * @param array<string, string>|null $credentials named ApiCredentials constructor arguments
     */
    private function createClient(
        HttpClientAdapter $adapter,
        ValidationStrategy $strategy = ValidationStrategy::None,
        bool $typedErrors = false,
        ?array $credentials = null,
        string $api = 'Widgets',
        bool $generateSecuritySchemes = true,
    ): object {
        $this->generateClient($adapter, $strategy, $typedErrors, $generateSecuritySchemes);

        return $this->instantiateClient($adapter, $credentials, $api);
    }

    /**
     * @param array<string, string>|null $credentials named ApiCredentials constructor arguments
     */
    private function instantiateClient(HttpClientAdapter $adapter, ?array $credentials = null, string $api = 'Widgets'): object
    {
        $clientClass = $this->namespace . '\\Api\\' . $api . 'ApiClient';
        $extra = [];
        if ($credentials !== null) {
            $credentialsClass = $this->namespace . '\\Api\\ApiCredentials';
            $extra['credentials'] = new $credentialsClass(...$credentials);
        }

        return match ($adapter) {
            HttpClientAdapter::SymfonyHttpClient => new $clientClass($this->symfonyClient(), self::BASE_URL, ...$extra),
            HttpClientAdapter::Guzzle => new $clientClass($this->guzzleClient(), self::BASE_URL, ...$extra),
            HttpClientAdapter::Psr18 => in_array('streamFactory', array_map(
                static fn (ReflectionParameter $parameter): string => $parameter->getName(),
                (new ReflectionMethod($clientClass, '__construct'))->getParameters(),
            ), true)
                ? new $clientClass($this->psr18Client(), self::BASE_URL, new HttpFactory(), new HttpFactory(), ...$extra)
                : new $clientClass($this->psr18Client(), self::BASE_URL, new HttpFactory(), ...$extra),
        };
    }

    private function symfonyClient(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = [];
            foreach ($options['normalized_headers'] ?? [] as $name => $lines) {
                $headers[strtolower((string) $name)] = implode(', ', array_map(
                    static fn (string $line): string => substr($line, strlen((string) $name) + 2),
                    $lines,
                ));
            }
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => is_string($options['body'] ?? null) ? $options['body'] : '',
            ];

            [$status, $responseHeaders, $body] = $this->nextResponse();
            $headerLines = [];
            foreach ($responseHeaders as $name => $value) {
                foreach ((array) $value as $line) {
                    $headerLines[] = $name . ': ' . $line;
                }
            }

            return new MockResponse($body, ['http_code' => $status, 'response_headers' => $headerLines]);
        });
    }

    private function guzzleClient(): GuzzleClient
    {
        $this->guzzleHandler = new MockHandler();
        $stack = HandlerStack::create($this->guzzleHandler);
        $stack->push(Middleware::tap(function (RequestInterface $request, array $options): void {
            $this->guzzleOptions[] = $options;
        }));
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $this->recordPsrRequest($request);

            return $request;
        }));

        return new GuzzleClient(['handler' => $stack]);
    }

    private function psr18Client(): PsrClientInterface
    {
        $test = $this;

        return new class ($test) implements PsrClientInterface {
            public function __construct(private readonly GeneratedClientRuntimeTest $test)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->test->handlePsrRequest($request);
            }
        };
    }

    /**
     * @internal used by the PSR-18 fake client
     */
    public function handlePsrRequest(RequestInterface $request): ResponseInterface
    {
        $this->recordPsrRequest($request);

        return $this->nextPsrResponse();
    }

    private function recordPsrRequest(RequestInterface $request): void
    {
        $headers = [];
        foreach (array_keys($request->getHeaders()) as $name) {
            $headers[strtolower((string) $name)] = $request->getHeaderLine((string) $name);
        }

        $this->requests[] = [
            'method' => $request->getMethod(),
            'url' => (string) $request->getUri(),
            'headers' => $headers,
            'body' => (string) $request->getBody(),
        ];
    }

    private function nextPsrResponse(): ResponseInterface
    {
        [$status, $headers, $body] = $this->nextResponse();

        return new PsrResponse($status, $headers, $body);
    }

    private function model(string $name): string
    {
        return $this->namespace . '\\Model\\' . $name;
    }

    private function enum(string $name, string $value): BackedEnum
    {
        /** @var class-string<BackedEnum> $class */
        $class = $this->model($name);

        return $class::from($value);
    }

    /**
     * @param list<array{method: string, url: string, headers: array<string, string>, body: string}> $requests
     *
     * @return list<array<string, mixed>>
     */
    private function parseMultipartWithPhp(array $requests): array
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($listener, $errorMessage);
        $address = stream_socket_get_name($listener, false);
        self::assertIsString($address);
        fclose($listener);

        $output = tmpfile();
        self::assertIsResource($output);
        $server = proc_open(
            [PHP_BINARY, '-S', $address, self::FIXTURES_DIR . '/multipart-echo.php'],
            [0 => ['pipe', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($server);
        fclose($pipes[0]);
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 50; ++$attempt) {
                $connection = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
                if ($connection !== false) {
                    fclose($connection);
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            self::assertTrue($ready, 'PHP test server failed to start.');

            $parsed = [];
            foreach ($requests as $request) {
                $context = stream_context_create(['http' => [
                    'method' => 'POST',
                    'header' => 'Content-Type: ' . $request['headers']['content-type'],
                    'content' => $request['body'],
                    'timeout' => 5,
                ]]);
                $response = file_get_contents('http://' . $address . '/', false, $context);
                self::assertIsString($response);
                $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($data);
                $parsed[] = $data;
            }

            return $parsed;
        } finally {
            proc_terminate($server);
            proc_close($server);
            fclose($output);
        }
    }

    private function generateClient(
        HttpClientAdapter $adapter,
        ValidationStrategy $strategy,
        bool $typedErrors = false,
        bool $generateSecuritySchemes = true,
        string $fixture = 'client-runtime.yaml',
        bool $sentinel = false,
        bool $typedResponses = false,
        array $jsonResponseMediaTypes = [],
        bool $assumeJsonMultipartNullableScalars = false,
        bool $strictEnumValues = false,
        bool $autoEnableClientCompatibility = false,
    ): void {
        $this->namespace = 'Generated\\ClientRuntime' . bin2hex(random_bytes(6));
        $validate = $strategy !== ValidationStrategy::None;

        $config = new GeneratorConfig();
        $config->specFile = $fixture;
        $config->modelNamespace = $this->namespace . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = $this->namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = GenerationTarget::Client;
        $config->httpClient = $adapter;
        $config->validationStrategy = $strategy;
        $config->validateClientRequest = $validate;
        $config->validateClientResponse = $validate;
        $config->generateFromArray = true;
        $config->generateToArray = true;
        $config->phpVersion = '8.2';
        $config->typedErrorResponses = $typedErrors;
        $config->typedResponses = $typedResponses;
        $config->jsonResponseMediaTypes = $jsonResponseMediaTypes;
        $config->assumeJsonMultipartNullableScalars = $assumeJsonMultipartNullableScalars;
        $config->autoEnableClientCompatibility = $autoEnableClientCompatibility;
        if ($strictEnumValues) {
            $config->enumUnknownDefault = EnumUnknownDefault::Throw;
        }
        $config->generateSecuritySchemes = $generateSecuritySchemes;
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
    }
}
