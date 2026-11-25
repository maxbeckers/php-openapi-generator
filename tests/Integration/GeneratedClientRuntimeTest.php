<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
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

/**
 * Executes generated API clients against fake transports for every HTTP client adapter.
 */
final class GeneratedClientRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const FIXTURES_DIR = __DIR__ . '/../Fixtures';
    private const BASE_URL = 'https://api.example.test/v1/';
    private const JSON = ['Content-Type' => 'application/json'];

    private ?\Closure $autoloader = null;
    private string $namespace;

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $requests = [];

    /** @var list<array{int, array<string, string>, string}> */
    private array $responses = [];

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

    public function testNormalizedApiTagCollisionsGenerateDistinctClientClasses(): void
    {
        $adapter = HttpClientAdapter::Guzzle;
        $this->generateClient($adapter, ValidationStrategy::None, fixture: 'api-tag-name-collisions.yaml');
        $clientFiles = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->generatedCodeOutputDir, \FilesystemIterator::SKIP_DOTS),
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
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('application/zip', $exception->getMessage());
        }
        self::assertCount(1, $this->requests);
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
            new \DateTimeImmutable('2026-01-02 12:30:00'),
            new \DateTimeImmutable('2026-01-02T03:04:05+00:00'),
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

        $this->expectException(\RuntimeException::class);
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
            self::assertStringContainsString("name=\"labels\"\r\nContent-Type: text/plain\r\n\r\n" . $label . "\r\n", $request['body']);
        }
        self::assertStringEndsWith('--' . explode('=', $request['headers']['content-type'])[1] . "--\r\n", $request['body']);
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
        self::assertStringContainsString("Content-Disposition: form-data; name=\"labels\"\r\nContent-Type: text/plain\r\n\r\ntraining\r\n", $request['body']);
        self::assertStringContainsString("Content-Disposition: form-data; name=\"labels\"\r\nContent-Type: text/plain\r\n\r\nprivate\r\n", $request['body']);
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
        } catch (\UnexpectedValueException) {
            self::assertTrue(true);
        }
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
        } catch (\UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type is required', $exception->getMessage());
        }

        $this->queueResponse(404, ['Content-Type' => 'application/problem+json; charset=utf-8'], '{"title":"Missing","status":404}');
        try {
            $client->getVendorJson();
            self::fail('Expected a typed vendor-JSON API exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame($this->model('Problem'), $exception->payload::class);
            self::assertSame('Missing', $exception->payload->title);
        }

        $this->queueResponse(404, ['Content-Type' => 'text/plain'], 'plain error');
        try {
            $client->getTextError();
            self::fail('Expected a text API exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('plain error', $exception->payload);
            self::assertSame('plain error', $exception->responseBody);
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

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(sprintf('API operation "getWidget" failed with HTTP status %d.', $status));

        $client->getWidget('w1', null, null, null, null, null, null, null, null, null, 'req', null, 's');
    }

    #[DataProvider('adapters')]
    public function testErrorStatusesThrowForVoidOperations(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter);
        $this->queueResponse(500, [], '');

        $this->expectException(\RuntimeException::class);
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

        $this->expectException(\UnexpectedValueException::class);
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
        } catch (\InvalidArgumentException $exception) {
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

        $this->expectException(\InvalidArgumentException::class);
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
            new \DateTimeImmutable('2026-03-04 23:59:59'),
            $this->enum('WidgetStatus', 'active'),
            new \DateTimeImmutable('2026-03-04T05:06:07+02:00'),
            new \DateTimeImmutable('2026-01-31 10:00:00'),
        );
        $client->getReport(new \DateTimeImmutable('2026-03-05'), $this->enum('WidgetStatus', 'archived'), null, null);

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
                'getReport' => $client->getReport(new \DateTimeImmutable('2026-01-01'), $this->enum('WidgetStatus', 'active'), null, null),
                'createWidget' => $client->createWidget(($this->model('WidgetInput'))::fromArray(['name' => 'Gizmo'])),
            };
            self::fail('Expected an API exception.');
        } catch (\RuntimeException $exception) {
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
    public function testTypedErrorPayloadFallsBackForNonJsonBodies(HttpClientAdapter $adapter): void
    {
        $client = $this->createClient($adapter, typedErrors: true);
        $this->queueResponse(404, ['Content-Type' => 'text/plain'], 'not found');

        try {
            $client->getWidget('w1', null, null, null, null, null, null, null, null, null, 'req', null, 's');
            self::fail('Expected an API exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame($this->namespace . '\\Api\\Exception\\NotFoundException', $exception::class);
            self::assertSame('not found', $exception->payload);
            self::assertSame('not found', $exception->responseBody);
        }
    }

    /**
     * @param array<string, string> $headers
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
     * @return array{int, array<string, string>, string}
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
            HttpClientAdapter::Psr18 => in_array($api, ['Widgets', 'Union', 'Presence', 'Archives', 'Records'], true)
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
                $headerLines[] = $name . ': ' . $value;
            }

            return new MockResponse($body, ['http_code' => $status, 'response_headers' => $headerLines]);
        });
    }

    private function guzzleClient(): GuzzleClient
    {
        $this->guzzleHandler = new MockHandler();
        $stack = HandlerStack::create($this->guzzleHandler);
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

    private function enum(string $name, string $value): \BackedEnum
    {
        /** @var class-string<\BackedEnum> $class */
        $class = $this->model($name);

        return $class::from($value);
    }

    private function generateClient(
        HttpClientAdapter $adapter,
        ValidationStrategy $strategy,
        bool $typedErrors = false,
        bool $generateSecuritySchemes = true,
        string $fixture = 'client-runtime.yaml',
        bool $sentinel = false,
        bool $typedResponses = false,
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
