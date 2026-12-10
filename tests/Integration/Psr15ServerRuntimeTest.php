<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\UploadedFile;
use GuzzleHttp\Psr7\Utils;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;
use UnitEnum;

final class Psr15ServerRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private ?Closure $autoloader = null;
    private string $namespace;

    public static function multipartObjectValidationStrategies(): iterable
    {
        yield 'none' => [ValidationStrategy::None];
        yield 'symfony' => [ValidationStrategy::SymfonyConstraints];
    }

    public static function composedOpenObjectValidationStrategies(): iterable
    {
        foreach (self::multipartObjectValidationStrategies() as $name => [$strategy]) {
            yield 'composed-' . $name => [$strategy, 'openai-files-multipart-composed.yaml'];
        }
    }

    public static function composedOpenObjectFixtures(): iterable
    {
        yield 'direct' => ['openai-files-multipart.yaml'];
        yield 'composed' => ['openai-files-multipart-composed.yaml'];
    }

    public static function nullableMultipartScalarFixtures(): iterable
    {
        yield 'openapi-31' => ['multipart-nullable-json-scalars.yaml'];
        yield 'openapi-30' => ['multipart-nullable-json-scalars-30.yaml'];
    }

    public static function openApiVersionSuffixes(): iterable
    {
        yield 'openapi-31' => [''];
        yield 'openapi-30' => ['-30'];
    }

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

    public function testRoutingAndRequestAndResponseMapping(): void
    {
        [$router, $widgets] = $this->router();
        $model = $this->namespace . '\\Model\\Widget';
        $widgets->expects(self::once())->method('getWidget')
            ->with('a b', true, 5, ['red', 'blue'], [1, 2], null, null, null, null, null, 'req', null, 'session')
            ->willReturn($model::fromArray(['id' => 'w1', 'name' => 'Widget']));
        $request = new ServerRequest('GET', '/widgets/a%20b?includeArchived=true&limit=5&tags=red&tags=blue&ids=1,2', [
            'X-Request-ID' => 'req',
        ]);
        $response = $router->handle($request->withCookieParams(['session' => 'session']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['id' => 'w1', 'name' => 'Widget'], json_decode((string) $response->getBody(), true));
    }

    public function testGitHubMultiSegmentPathsRouteAndDecode(): void
    {
        [$router, $api] = $this->router(fixture: 'github-multi-segment-paths.yaml', group: 'Repositories');
        $api->expects(self::once())->method('getContent')->with('some org', 'dir/a b/ü#%.txt');
        $api->expects(self::once())->method('getStorageRecords')->with('sha256:abc/part');
        $api->expects(self::once())->method('getPlain')->with('a/b');

        self::assertSame(204, $router->handle(new ServerRequest('GET', '/repos/some%20org/contents/dir/a%20b/%C3%BC%23%25.txt'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/artifacts/sha256%3Aabc/part/metadata/storage-records'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/plain/a%2Fb'))->getStatusCode());
    }

    public function testRoutesWithIndistinguishableTemplatesUseTheirDistinctHttpMethods(): void
    {
        [$router, $api] = $this->router(
            useNotFoundResponses: true,
            fixture: 'psr15-disjoint-method-route-templates.yaml',
            group: 'Attestations',
        );
        $api->expects(self::once())->method('deleteAttestationById')->with('acme', 42);
        $api->expects(self::once())->method('listAttestationsByDigest')->with('acme', 'sha256:abc/part');

        self::assertSame(204, $router->handle(new ServerRequest('DELETE', '/orgs/acme/attestations/42'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/orgs/acme/attestations/sha256:abc/part'))->getStatusCode());
        $response = $router->handle(new ServerRequest('POST', '/orgs/acme/attestations/42'));
        self::assertSame(405, $response->getStatusCode());
        self::assertEqualsCanonicalizing(['DELETE', 'GET'], explode(', ', $response->getHeaderLine('Allow')));
    }

    public function testOptionalJsonBodiesDistinguishOmissionFromNull(): void
    {
        [$router, $api] = $this->router(fixture: 'optional-json-request-bodies.yaml', group: 'Bodies');
        $api->expects(self::exactly(4))->method('optionalObject')->with(self::logicalOr(null, ['key' => 'value'], 42));
        $api->expects(self::exactly(2))->method('optionalString')->with(self::logicalOr(null, 'value'));
        $api->expects(self::exactly(2))->method('optionalNullable')->with(null);
        $api->expects(self::exactly(3))->method('optionalAny')->with(self::logicalOr(null, 42));
        $api->expects(self::exactly(2))->method('optionalList')->with(self::logicalOr(null, ['value']));
        $api->expects(self::once())->method('integerList')->with([1, 2]);
        $api->expects(self::once())->method('numberList')->with([1, 1.5]);
        $api->expects(self::once())->method('booleanList')->with([true, false]);
        foreach ([
            ['/object', ''],
            ['/object', '{"key":"value"}'],
            ['/object', 'null'],
            ['/object', '42'],
            ['/string', ''],
            ['/string', '"value"'],
            ['/nullable', ''],
            ['/nullable', 'null'],
            ['/any', ''],
            ['/any', '42'],
            ['/any', 'null'],
            ['/list', ''],
            ['/list', '["value"]'],
            ['/integers', '[1,2]'],
            ['/numbers', '[1,1.5]'],
            ['/booleans', '[true,false]'],
        ] as [$path, $body]) {
            $response = $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], $body));
            self::assertSame(204, $response->getStatusCode());
        }
        $response = $router->handle(new ServerRequest('POST', '/string', ['Content-Type' => 'application/json'], 'null'));
        self::assertSame(400, $response->getStatusCode());
        foreach (['null', '{}', '{"0":"value"}', '[42]'] as $body) {
            $response = $router->handle(new ServerRequest('POST', '/list', ['Content-Type' => 'application/json'], $body));
            self::assertSame(400, $response->getStatusCode(), $body);
        }
        foreach ([['/integers', ''], ['/integers', '[1.5]'], ['/numbers', '["1"]'], ['/booleans', '[0]']] as [$path, $body]) {
            $response = $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], $body));
            self::assertSame(400, $response->getStatusCode(), $path . ': ' . $body);
        }
    }

    public function testDeepObjectQueryParametersAreParsedAsObjects(): void
    {
        [$router, $widgets] = $this->router(fixture: 'parameter-serialization.yaml');
        $widgets->expects(self::once())->method('searchWidgets')
            ->with(
                self::callback(static fn ($filter): bool => $filter->term === 'hello' && $filter->page === 2),
                'https://example.test/a?b&c=d#frag',
            );

        $response = $router->handle(new ServerRequest(
            'GET',
            '/search?filter%5Bterm%5D=hello&filter%5Bpage%5D=2&query=https%3A%2F%2Fexample.test%2Fa%3Fb%26c%3Dd%23frag',
        ));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testExplodedFormObjectQueryParametersAreParsedAsObjects(): void
    {
        [$router, $widgets] = $this->router(fixture: 'parameter-serialization.yaml');
        $calls = 0;
        $widgets->expects(self::exactly(3))->method('searchFlatWidgets')
            ->with(self::callback(static function ($filter) use (&$calls): bool {
                return $calls++ === 0
                    ? $filter->term === 'hello' && $filter->page === 2
                    : $filter === null;
            }));

        self::assertSame(204, $router->handle(new ServerRequest('GET', '/search-flat?term=hello&page=2'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/search-flat'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/search-flat'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/search-flat?term=hello&page=2&page=3'))->getStatusCode());
    }

    public function testMetadataQueryMapsAreParsedAndValidated(): void
    {
        [$router, $widgets] = $this->router(fixture: 'openai-metadata-query.yaml');
        $source = file_get_contents($this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'Psr15Router.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('if ($strictMap && $key === $name)', $source);
        $widgets->expects(self::exactly(2))->method('listSessions')
            ->willReturnCallback(static function (?array $metadata, ?int $limit): void {
                self::assertContains([$metadata, $limit], [[['k ey' => '', 'topic' => 'a&b'], 3], [[0 => '', 'é' => 'é'], null]]);
            });
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/sessions?metadata%5Bk%20ey%5D=&metadata%5Btopic%5D=a%26b&limit=3'))->getStatusCode());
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
            self::assertSame(400, $router->handle(new ServerRequest('GET', '/sessions?' . $query))->getStatusCode());
        }
        foreach ([null, 'null', ['k' => ['nested']], ['k' => 1], ['' => 'x']] as $invalid) {
            $request = (new ServerRequest('GET', '/sessions'))->withQueryParams(['metadata' => $invalid]);
            self::assertSame(400, $router->handle($request)->getStatusCode());
        }
        $request = (new ServerRequest('GET', '/sessions'))->withQueryParams(['metadata' => ['0' => '', 'é' => 'é']]);
        self::assertSame(204, $router->handle($request)->getStatusCode());
    }

    public function testNullableMetadataDeepObjectDistinguishesNullAndOmission(): void
    {
        [$router, $widgets] = $this->router(fixture: 'openai-metadata-query.yaml');
        $unsetValue = $this->namespace . '\\Model\\UnsetValue';
        $calls = 0;
        $widgets->expects(self::exactly(4))->method('listFineTuningJobs')
            ->with(self::callback(static function ($metadata) use (&$calls, $unsetValue): bool {
                return match ($calls++) {
                    0 => $metadata === $unsetValue::Value,
                    1 => $metadata === null,
                    2 => $metadata === ['k' => 'value'],
                    3 => $metadata === ['' => 'value'],
                    default => false,
                };
            }));

        self::assertSame(204, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata=null'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata%5Bk%5D=value'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata%5B%5D=value'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata=null&metadata%5Bk%5D=value'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata%5Bk%5D=value&metadata=null'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata=null&metadata=null'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/fine-tuning/jobs?metadata=other'))->getStatusCode());
    }

    public function testBooleanEnumParametersAreParsedFromWireStrings(): void
    {
        [$router, $flags] = $this->router(fixture: 'boolean-enums.yaml', group: 'Flags');
        $disabled = $this->namespace . '\\Model\\Disabled';
        $state = $this->namespace . '\\Model\\SwitchState';
        $flags->expects(self::once())->method('getFlag')
            ->with($disabled::FalseValue, $state::FalseValue);

        self::assertSame(204, $router->handle(new ServerRequest('GET', '/flags/false?state=false'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/flags/true?state=false'))->getStatusCode());
    }

    public function testTypedResponsesPreserveVariantStatusHeadersAndEmptyBody(): void
    {
        [$router, $widgets] = $this->router(fixture: 'typed-response-variants.yaml', typedResponses: true);
        $apiResponse = $this->namespace . '\\Api\\ApiResponse';
        $widget = $this->namespace . '\\Model\\Widget';
        $widgets->expects(self::exactly(2))->method('fetchWidget')
            ->with('w1')
            ->willReturn(
                new $apiResponse(201, $widget::fromArray(['id' => 'w1', 'name' => 'Widget']), [
                    'X-Variant' => 'created',
                    'Content-Type' => 'application/json; charset=utf-8',
                ]),
                new $apiResponse(204, null, ['X-Empty' => 'yes']),
            );

        $created = $router->handle(new ServerRequest('GET', '/widgets/w1'));
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('created', $created->getHeaderLine('X-Variant'));
        self::assertSame('application/json; charset=utf-8', $created->getHeaderLine('Content-Type'));
        self::assertSame(['id' => 'w1', 'name' => 'Widget'], json_decode((string) $created->getBody(), true));

        $empty = $router->handle(new ServerRequest('GET', '/widgets/w1'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('yes', $empty->getHeaderLine('X-Empty'));
        self::assertSame('', (string) $empty->getBody());

        $widgets = $this->createMock($this->namespace . '\\Api\\WidgetsApiInterface');
        $widgets->expects(self::exactly(2))->method('fetchWidget')->willReturn(
            new $apiResponse(202, null),
            new $apiResponse(304, null),
        );
        $invalidRouter = new ($this->namespace . '\\Api\\Psr15Router')(new HttpFactory(), $widgets);
        try {
            $invalidRouter->handle(new ServerRequest('GET', '/widgets/w1'));
            self::fail('Undocumented success statuses must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('202', $exception->getMessage());
        }
        $this->expectException(UnexpectedValueException::class);
        $invalidRouter->handle(new ServerRequest('GET', '/widgets/w1'));
    }

    public function testOpenApi32QueryMethodRoutesAndMapsBody(): void
    {
        [$router, $widgets] = $this->router(fixture: 'openapi-32-query.yaml');
        $result = $this->namespace . '\\Model\\SearchResult';
        $widgets->expects(self::once())->method('search')
            ->with(self::callback(static fn ($body): bool => $body->term === 'example'))
            ->willReturn($result::fromArray(['value' => 'matched']));

        $response = $router->handle(new ServerRequest('QUERY', '/search', ['Content-Type' => 'application/json'], '{"term":"example"}'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['value' => 'matched'], json_decode((string) $response->getBody(), true));
    }

    public function testUrlEncodedRequestBodiesAreParsedAndTyped(): void
    {
        [$router, $widgets] = $this->router(fixture: 'request-representations.yaml');
        $widgets->expects(self::once())->method('createFormPayload')->with(self::callback(
            static fn ($body): bool => $body->title === 'hello world&+='
                && $body->count === 7
                && $body->enabled === false
                && $body->rating === 1.5
                && $body->tags === ['red blue', 'green&gold'],
        ));

        $request = new ServerRequest(
            'POST',
            '/form',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'title=hello+world%26%2B%3D&count=7&enabled=false&rating=1.5&tags=red+blue&tags=green%26gold',
        );
        self::assertSame(204, $router->handle($request)->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest(
            'POST',
            '/form',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'title=hello&count=invalid&enabled=true&rating=1.5&tags=one',
        ))->getStatusCode());
    }

    public function testGitHubRawMarkdownRequestMediaTypes(): void
    {
        [$router, $markdown] = $this->router(fixture: 'github-markdown-raw.yaml', group: 'Markdown');
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $body = "# Hello **world**\n\x00";
        $actual = [];
        $markdown->expects(self::exactly(3))->method('renderRaw')
            ->willReturnCallback(static function (?string $value) use (&$actual): void {
                $actual[] = $value;
            });

        foreach (['text/plain', 'text/x-markdown'] as $mediaType) {
            self::assertSame(204, $router->handle(new ServerRequest('POST', '/markdown/raw', ['Content-Type' => $mediaType], $body))->getStatusCode());
        }
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/markdown/raw'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/markdown/raw', ['Content-Type' => 'application/json'], $body))->getStatusCode());
        self::assertSame([$body, $body, null], $actual);
    }

    public function testGitHubMarkdownTypedNotModifiedResponse(): void
    {
        [$router, $markdown] = $this->router(fixture: 'github-markdown-typed.yaml', group: 'Markdown', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $markdown->expects(self::exactly(3))->method('renderRaw')->willReturnOnConsecutiveCalls(
            new $responseClass(200, '<p>Hello</p>', ['Content-Length' => '12', 'X-CommonMarker-Version' => '1']),
            new $responseClass(304, null, ['ETag' => '"abc"']),
            new $responseClass(304, 'invalid'),
        );
        $request = new ServerRequest('POST', '/markdown/raw', ['Content-Type' => 'text/plain'], 'Hello');
        $response = $router->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('<p>Hello</p>', (string) $response->getBody());
        self::assertSame('12', $response->getHeaderLine('Content-Length'));
        self::assertSame('1', $response->getHeaderLine('X-CommonMarker-Version'));
        $response = $router->handle($request);
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('"abc"', $response->getHeaderLine('ETag'));
        $this->expectException(UnexpectedValueException::class);
        $router->handle($request);
    }

    public function testGitHubMarkdownTypedResponseRejectsWrongMediaType(): void
    {
        [$router, $markdown] = $this->router(fixture: 'github-markdown-typed.yaml', group: 'Markdown', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $markdown->expects(self::once())->method('renderRaw')->willReturn(
            new $responseClass(200, '<p>Hello</p>', ['Content-Type' => 'application/json']),
        );
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('incompatible Content-Type');
        $router->handle(new ServerRequest('POST', '/markdown/raw', ['Content-Type' => 'text/plain'], 'Hello'));
    }

    public function testRawServerResponsesPreserveTextAndBinaryBytes(): void
    {
        [$router, $raw] = $this->router(fixture: 'raw-server-responses.yaml', group: 'Raw');
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $raw->expects(self::once())->method('renderRaw')->with('Hello')->willReturn("<p>Hello</p>\n");
        $raw->expects(self::exactly(2))->method('downloadFile')->willReturnOnConsecutiveCalls("\x00\xFF\x10", null);
        $raw->expects(self::once())->method('getZen')->willReturn('Responsive is better than fast');
        $raw->expects(self::once())->method('getOctocat')->with('hello')->willReturn(" /\\_/\\\n( o.o )");

        $rendered = $router->handle(new ServerRequest('POST', '/markdown/raw', ['Content-Type' => 'text/plain'], 'Hello'));
        self::assertSame('text/html', $rendered->getHeaderLine('Content-Type'));
        self::assertSame("<p>Hello</p>\n", (string) $rendered->getBody());
        $file = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame('application/octet-stream', $file->getHeaderLine('Content-Type'));
        self::assertSame("\x00\xFF\x10", (string) $file->getBody());
        $empty = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('', (string) $empty->getBody());
        $zen = $router->handle(new ServerRequest('GET', '/zen'));
        self::assertSame('text/plain', $zen->getHeaderLine('Content-Type'));
        self::assertSame('Responsive is better than fast', (string) $zen->getBody());
        $octocat = $router->handle(new ServerRequest('GET', '/octocat?s=hello'));
        self::assertSame('application/octocat-stream', $octocat->getHeaderLine('Content-Type'));
        self::assertSame(" /\\_/\\\n( o.o )", (string) $octocat->getBody());
    }

    public function testTypedWildcardBinaryResponsesRequireConcreteContentType(): void
    {
        [$router, $raw] = $this->router(fixture: 'wildcard-binary-response.yaml', group: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $raw->expects(self::exactly(7))->method('downloadFile')->willReturnOnConsecutiveCalls(
            new $responseClass(200, '{"raw":true}', ['Content-Type' => 'application/json']),
            new $responseClass(200, "\x00\xFF", ['Content-Type' => 'image/png']),
            new $responseClass(200, 'bytes'),
            new $responseClass(200, 'bytes', ['Content-Type' => '*/*']),
            new $responseClass(200, 'bytes', ['Content-Type' => []]),
            new $responseClass(200, 'bytes', ['Content-Type' => [1 => 'image/png']]),
            new $responseClass(200, 'bytes', ['Content-Type' => [123]]),
        );
        $raw->expects(self::exactly(2))->method('downloadImage')->willReturnOnConsecutiveCalls(
            new $responseClass(200, 'image', ['Content-Type' => 'image/png']),
            new $responseClass(200, 'bytes', ['Content-Type' => 'application/json']),
        );
        $response = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame('{"raw":true}', (string) $response->getBody());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame("\x00\xFF", (string) $router->handle(new ServerRequest('GET', '/file'))->getBody());
        self::assertSame('image', (string) $router->handle(new ServerRequest('GET', '/image'))->getBody());
        foreach (['/file', '/file', '/file', '/file', '/file', '/image'] as $path) {
            try {
                $router->handle(new ServerRequest('GET', $path));
                self::fail('Invalid wildcard response Content-Type was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }
        }
    }

    public function testTypedRawServerResponsesPreserveHeadersAndRejectConflicts(): void
    {
        [$router, $raw] = $this->router(fixture: 'raw-server-responses.yaml', group: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $raw->expects(self::exactly(3))->method('downloadFile')->willReturnOnConsecutiveCalls(
            new $responseClass(200, "\x00\xFF", ['content-type' => 'application/octet-stream; charset=binary', 'X-File' => 'yes']),
            new $responseClass(204, null, ['X-Empty' => 'yes']),
            new $responseClass(200, 'bytes', ['Content-Type' => 'application/json']),
        );
        $response = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame("\x00\xFF", (string) $response->getBody());
        self::assertSame('application/octet-stream; charset=binary', $response->getHeaderLine('Content-Type'));
        self::assertSame('yes', $response->getHeaderLine('X-File'));
        $empty = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('', (string) $empty->getBody());
        self::assertSame('yes', $empty->getHeaderLine('X-Empty'));

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('incompatible Content-Type');
        $router->handle(new ServerRequest('GET', '/file'));
    }

    public function testTypedSdpResponsePreservesLocation(): void
    {
        [$router, $raw] = $this->router(fixture: 'raw-server-response-headers.yaml', group: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $raw->expects(self::once())->method('createCall')->willReturn(
            new $responseClass(201, "v=0\r\ns=-\r\n", ['Location' => '/realtime/calls/call_1']),
        );
        $response = $router->handle(new ServerRequest('POST', '/realtime/calls'));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/sdp', $response->getHeaderLine('Content-Type'));
        self::assertSame('/realtime/calls/call_1', $response->getHeaderLine('Location'));
        self::assertSame("v=0\r\ns=-\r\n", (string) $response->getBody());
    }

    public function testTypedRawServerResponseRejectsNonStringBodies(): void
    {
        [$router, $raw] = $this->router(fixture: 'raw-server-responses.yaml', group: 'Raw', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $raw->expects(self::once())->method('downloadFile')->willReturn(new $responseClass(200, 42));
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Raw response body must be a string');
        $router->handle(new ServerRequest('GET', '/file'));
    }

    public function testTypedServerSuccessAlternativesSelectAndValidateRepresentations(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::NativeMethod, fixture: 'server-success-media-alternatives.yaml', group: 'Responses', typedResponses: true);
        $this->assertAllGeneratedFilesLint($this->generatedCodeOutputDir);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $commit = $this->namespace . '\\Model\\Commit';
        $star = $this->namespace . '\\Model\\Star';
        $api->method('getCommit')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/json']),
            new $responseClass(200, "diff\x00\xFF", ['Content-Type' => 'application/vnd.github.diff']),
            new $responseClass(200, 'patch', ['Content-Type' => 'application/vnd.github.patch']),
            new $responseClass(200, 'abc123', ['Content-Type' => 'application/vnd.github.sha']),
            new $responseClass(200, 'bytes'),
            new $responseClass(200, $commit::fromArray(['id' => 'x']), ['Content-Type' => 'application/json']),
        );
        $comparison = $this->namespace . '\\Model\\Comparison';
        $api->method('getCompare')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $comparison::fromArray(['total_commits' => 3]), ['Content-Type' => 'application/json']),
            new $responseClass(200, "diff\x00\xFF", ['Content-Type' => 'application/vnd.github.diff']),
            new $responseClass(200, 'patch', ['Content-Type' => 'application/vnd.github.patch']),
            new $responseClass(200, 42, ['Content-Type' => 'application/vnd.github.diff']),
            new $responseClass(200, $comparison::fromArray(['total_commits' => 3]), ['Content-Type' => 'application/vnd.github.patch']),
            new $responseClass(200, 42, ['Content-Type' => 'application/vnd.github.diff']),
            new $responseClass(200, $comparison::fromArray(['total_commits' => 3]), ['Content-Type' => 'application/vnd.github.patch']),
        );
        $api->method('download')->willReturnOnConsecutiveCalls(
            new $responseClass(200, 'quoted "value"', ['Content-Type' => 'application/json']),
            new $responseClass(200, "PK\x00\xFF", ['Content-Type' => 'application/zip']),
            new $responseClass(204, null),
        );
        $api->method('getStars')->willReturnOnConsecutiveCalls(
            new $responseClass(200, [$star::fromArray([])], ['Content-Type' => 'application/vnd.github.v3.star+json', 'Link' => '<https://api.example.test/stars?page=2>; rel="next"']),
            new $responseClass(200, [$commit::fromArray(['id' => 'ab'])], ['Content-Type' => 'application/json', 'Link' => '<https://api.example.test/stars?page=2>; rel="next"']),
            new $responseClass(200, [$commit::fromArray(['id' => 'ab'])], ['Content-Type' => 'application/vnd.github.v3.star+json']),
            new $responseClass(304, null, ['Link' => '<https://api.example.test/stars?page=1>; rel="last"']),
            new $responseClass(401, ($this->namespace . '\\Model\\BasicError')::fromArray(['message' => 'denied']), ['Content-Type' => 'application/json']),
            new $responseClass(403, ($this->namespace . '\\Model\\BasicError')::fromArray(['message' => 'denied']), ['Content-Type' => 'application/json']),
        );
        $api->method('getAnalysis')->willReturnOnConsecutiveCalls(
            new $responseClass(200, (object) [], ['Content-Type' => 'application/sarif+json']),
            new $responseClass(200, $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/json']),
            new $responseClass(200, [], ['Content-Type' => 'application/sarif+json']),
            new $responseClass(200, [], ['Content-Type' => 'application/json']),
        );
        $api->method('getError')->willReturnOnConsecutiveCalls(
            new $responseClass(400, $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/json']),
            new $responseClass(400, $star::fromArray([]), ['Content-Type' => 'application/problem+json']),
            new $responseClass(404, $star::fromArray(['name' => 'missing']), ['Content-Type' => 'application/problem+json']),
            new $responseClass(429, null, ['Retry-After' => '5']),
            new $responseClass(429, 'invalid'),
            new $responseClass(400, $commit::fromArray(['id' => 'ab']), ['Content-Type' => 'application/problem+json']),
        );
        foreach ([
            ['/commit', '{"id":"ab"}', 'application/json'],
            ['/commit', "diff\x00\xFF", 'application/vnd.github.diff'],
            ['/commit', 'patch', 'application/vnd.github.patch'],
            ['/commit', 'abc123', 'application/vnd.github.sha'],
            ['/compare', '{"total_commits":3}', 'application/json'],
            ['/compare', "diff\x00\xFF", 'application/vnd.github.diff'],
            ['/compare', 'patch', 'application/vnd.github.patch'],
            ['/download', '"quoted \\"value\\""', 'application/json'],
            ['/download', "PK\x00\xFF", 'application/zip'],
            ['/stars', '[{}]', 'application/vnd.github.v3.star+json'],
            ['/stars', '[{"id":"ab"}]', 'application/json'],
            ['/analysis', '{}', 'application/sarif+json'],
            ['/analysis', '{"id":"ab"}', 'application/json'],
            ['/error', '{"id":"ab"}', 'application/json'],
            ['/error', '{}', 'application/problem+json'],
            ['/error', '{"name":"missing"}', 'application/problem+json'],
        ] as [$path, $body, $type]) {
            $response = $router->handle(new ServerRequest('GET', $path));
            self::assertSame($body, (string) $response->getBody());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
            if ($path === '/stars') {
                self::assertSame('<https://api.example.test/stars?page=2>; rel="next"', $response->getHeaderLine('Link'));
            }
        }
        $response = $router->handle(new ServerRequest('GET', '/error'));
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('5', $response->getHeaderLine('Retry-After'));
        try {
            $router->handle(new ServerRequest('GET', '/error'));
            self::fail('Bodyless errors must reject a body.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('without content', $exception->getMessage());
        }
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/download'))->getStatusCode());
        foreach (['/commit', '/compare', '/compare', '/stars', '/analysis', '/analysis', '/error'] as $path) {
            try {
                $router->handle(new ServerRequest('GET', $path));
                self::fail(sprintf('Incompatible response alternative was accepted for %s.', $path));
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $response = $router->handle(new ServerRequest('GET', '/stars'));
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('<https://api.example.test/stars?page=1>; rel="last"', $response->getHeaderLine('Link'));
        foreach ([401, 403] as $status) {
            $response = $router->handle(new ServerRequest('GET', '/stars'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame('{"message":"denied"}', (string) $response->getBody());
        }
        $this->expectException(InvalidArgumentException::class);
        $router->handle(new ServerRequest('GET', '/commit'));
    }

    public function testTypedScimErrorAlternativesSelectModelsAndPreserveHeaders(): void
    {
        [$router, $api] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'github-json-error-alternatives.yaml',
            group: 'Resources',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $basicError = $this->namespace . '\\Model\\BasicError';
        $scimError = $this->namespace . '\\Model\\ScimError';
        $api->method('getReversed')->willReturnOnConsecutiveCalls(
            new $responseClass(400, $basicError::fromArray(['message' => 'bad']), [
                'Content-Type' => 'application/json',
                'X-Trace' => 'scim-error',
            ]),
            new $responseClass(400, $scimError::fromArray(['detail' => 'invalid']), [
                'Content-Type' => 'application/scim+json',
                'X-Trace' => 'scim-error',
            ]),
            new $responseClass(400, $basicError::fromArray(['message' => 'bad']), ['Content-Type' => 'application/scim+json']),
            new $responseClass(400, $scimError::fromArray(['detail' => 'invalid']), ['Content-Type' => 'application/json']),
            new $responseClass(400, $basicError::fromArray(['message' => 'bad']), ['Content-Type' => 'text/plain']),
            new $responseClass(400, $basicError::fromArray(['message' => 'bad'])),
        );

        foreach ([
            ['{"message":"bad"}', 'application/json'],
            ['{"detail":"invalid"}', 'application/scim+json'],
        ] as [$expected, $contentType]) {
            $response = $router->handle(new ServerRequest('GET', '/reversed'));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame($expected, (string) $response->getBody());
            self::assertSame($contentType, $response->getHeaderLine('Content-Type'));
            self::assertSame('scim-error', $response->getHeaderLine('X-Trace'));
        }

        foreach (['SCIM model under JSON media', 'JSON model under SCIM media', 'wrong media', 'missing media'] as $case) {
            try {
                $router->handle(new ServerRequest('GET', '/reversed'));
                self::fail('Accepted ' . $case . '.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testTypedServerSerializesHeterogeneousArrayObjectResponseUnion(): void
    {
        [$router, $api] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'heterogeneous-array-object-response.yaml',
            group: 'Content',
            typedResponses: true,
            jsonResponseMediaTypes: ['application/vnd.example.object'],
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $unionClass = $this->namespace . '\\Model\\GetContentResponse200ApplicationJson';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $api->method('getContent')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $unionClass::fromResponseArray([]), ['Content-Type' => 'application/json', 'X-Trace' => 'contents']),
            new $responseClass(200, $unionClass::fromResponseArray([['name' => 'README.md']]), ['Content-Type' => 'application/json', 'X-Trace' => 'contents']),
            new $responseClass(200, $unionClass::fromResponseArray([['name' => 'README.md', 'metadata' => ['empty' => (object) [], 'list' => []], 'tags' => []]]), ['Content-Type' => 'application/json', 'X-Trace' => 'contents']),
            new $responseClass(200, $unionClass::fromResponseArray(['type' => 'file', 'name' => 'README.md']), ['Content-Type' => 'application/json', 'X-Trace' => 'contents']),
            new $responseClass(200, $unionClass::fromResponseArray(['type' => 'symlink', 'target' => 'README.md']), ['Content-Type' => 'application/json', 'X-Trace' => 'contents']),
            new $responseClass(200, $unionClass::fromResponseArray(['type' => 'submodule', 'name' => 'repo', 'sha' => 'abc']), ['Content-Type' => 'application/json', 'X-Trace' => 'contents']),
            new $responseClass(200, $treeClass::fromArray(['sha' => 'tree']), ['Content-Type' => 'application/vnd.example.object', 'X-Trace' => 'contents']),
            new $responseClass(200, $unionClass::fromResponseArray([]), ['Content-Type' => 'application/xml']),
            new $responseClass(200, $unionClass::fromResponseArray([]), []),
            new $responseClass(200, new $unionClass([['name' => 'README.md', 'unexpected' => true]], []), ['Content-Type' => 'application/json']),
        );

        foreach ([
            ['[]', 'application/json'],
            ['[{"name":"README.md"}]', 'application/json'],
            ['[{"name":"README.md","metadata":{"empty":{},"list":[]},"tags":[]}]', 'application/json'],
            ['{"type":"file","name":"README.md"}', 'application/json'],
            ['{"type":"symlink","target":"README.md"}', 'application/json'],
            ['{"type":"submodule","name":"repo","sha":"abc"}', 'application/json'],
            ['{"sha":"tree"}', 'application/vnd.example.object'],
        ] as [$body, $contentType]) {
            $response = $router->handle(new ServerRequest('GET', '/content'));
            self::assertSame($body, (string) $response->getBody());
            self::assertSame($contentType, $response->getHeaderLine('Content-Type'));
            self::assertSame('contents', $response->getHeaderLine('X-Trace'));
        }

        foreach (['incorrect', 'missing'] as $mediaTypeFailure) {
            try {
                $router->handle(new ServerRequest('GET', '/content'));
                self::fail('The ' . $mediaTypeFailure . ' response media type was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        try {
            $router->handle(new ServerRequest('GET', '/content'));
            self::fail('The typed server accepted a response union with an invalid branch.');
        } catch (InvalidArgumentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testPsr15ServerRejectsAmbiguousOneOfResponse(): void
    {
        $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'ambiguous-oneof-response.yaml',
            group: 'Ambiguous',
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

    public function testCustomJsonVendorMediaTypeIsPreservedByTypedPsr15Server(): void
    {
        [$router, $api] = $this->router(fixture: 'custom-json-response.yaml', group: 'Tree', typedResponses: true, jsonResponseMediaTypes: ['application/vnd.example.object']);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $problemClass = $this->namespace . '\\Model\\Problem';
        $api->method('getTree')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => [['path' => 'README.md']]]), ['X-Test' => 'yes']),
            new $responseClass(200, $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => []]), ['Content-Type' => 'Application/Vnd.Example.Object; charset=utf-8']),
            new $responseClass(400, $problemClass::fromArray(['message' => 'bad']), ['Content-Type' => 'application/vnd.example.object']),
            new $responseClass(200, $treeClass::fromArray(['sha' => 'tree-sha', 'tree' => []]), ['Content-Type' => 'application/json']),
        );

        $response = $router->handle(new ServerRequest('GET', '/tree'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/vnd.example.object', $response->getHeaderLine('Content-Type'));
        self::assertSame('yes', $response->getHeaderLine('X-Test'));
        self::assertSame('{"sha":"tree-sha","tree":[{"path":"README.md"}]}', (string) $response->getBody());
        $response = $router->handle(new ServerRequest('GET', '/tree'));
        self::assertSame('Application/Vnd.Example.Object; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $response = $router->handle(new ServerRequest('GET', '/tree'));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/vnd.example.object', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"message":"bad"}', (string) $response->getBody());
        $this->expectException(UnexpectedValueException::class);
        $router->handle(new ServerRequest('GET', '/tree'));
    }

    public function testCustomJsonVendorMediaTypeIsUsedByUntypedPsr15Server(): void
    {
        [$router, $api] = $this->router(fixture: 'custom-json-response.yaml', group: 'Tree', jsonResponseMediaTypes: ['application/vnd.example.object']);
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $api->method('getTree')->willReturn($treeClass::fromArray(['sha' => 'tree-sha', 'tree' => []]));
        $response = $router->handle(new ServerRequest('GET', '/tree'));

        self::assertSame('application/vnd.example.object', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"sha":"tree-sha","tree":[]}', (string) $response->getBody());
    }

    public function testTypedPsr15ServerSelectsCustomJsonMediaAlternative(): void
    {
        [$router, $api] = $this->router(fixture: 'custom-json-media-alternatives.yaml', group: 'Content', typedResponses: true, jsonResponseMediaTypes: ['application/vnd.example.object']);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $tree = $treeClass::fromArray(['sha' => 'tree']);
        $api->method('getContent')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $tree, ['Content-Type' => 'application/vnd.example.object']),
            new $responseClass(200, $tree, ['Content-Type' => 'application/json']),
        );
        $response = $router->handle(new ServerRequest('GET', '/content'));

        self::assertSame('application/vnd.example.object', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"sha":"tree"}', (string) $response->getBody());
        $this->expectException(UnexpectedValueException::class);
        $router->handle(new ServerRequest('GET', '/content'));
    }

    public function testServerCompatibilityInfersVendorJsonAndTypedResponses(): void
    {
        [$router, $api] = $this->router(
            fixture: 'custom-json-media-alternatives.yaml',
            group: 'Content',
            autoEnableServerCompatibility: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $treeClass = $this->namespace . '\\Model\\ContentTree';
        $api->method('getContent')->willReturn(new $responseClass(
            200,
            $treeClass::fromArray(['sha' => 'tree']),
            ['Content-Type' => 'application/vnd.example.object'],
        ));

        $response = $router->handle(new ServerRequest('GET', '/content'));

        self::assertSame('application/vnd.example.object', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"sha":"tree"}', (string) $response->getBody());
    }

    public function testStructuredJsonSuffixPreservesDeclaredContentType(): void
    {
        [$router, $api] = $this->router(fixture: 'structured-json-response.yaml', group: 'Items', typedResponses: true);
        $item = $this->namespace . '\\Model\\Item';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $api->method('getItem')->willReturn(new $responseClass(200, $item::fromArray(['name' => 'example'])));
        $response = $router->handle(new ServerRequest('GET', '/item'));
        self::assertSame('text/vnd.example+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"name":"example"}', (string) $response->getBody());
    }

    public function testTypedResponsesUseStatusSpecificJsonMediaTypes(): void
    {
        [$router, $api] = $this->router(fixture: 'status-json-media-types.yaml', group: 'Records', typedResponses: true, jsonResponseMediaTypes: ['application/vnd.example.queued']);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $existing = $this->namespace . '\\Model\\Existing';
        $created = $this->namespace . '\\Model\\Created';
        $pending = $this->namespace . '\\Model\\Pending';
        $queued = $this->namespace . '\\Model\\Queued';
        $api->method('getRecord')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $existing::fromArray(['id' => 'example'])),
            new $responseClass(201, $created::fromArray(['id' => 'example']), ['X-Test' => 'yes']),
            new $responseClass(202, $pending::fromArray(['id' => 'example']), ['Content-Type' => 'Text/Vnd.Example.Pending+Json; charset=utf-8']),
            new $responseClass(203, $queued::fromArray(['id' => 'example'])),
            new $responseClass(204, null),
            new $responseClass(201, $existing::fromArray(['id' => 'example'])),
            new $responseClass(201, null),
            new $responseClass(200, $existing::fromArray(['id' => 'example']), ['Content-Type' => 'text/plain']),
            new $responseClass(201, $created::fromArray(['id' => 'example']), ['Content-Type' => 'text/vnd.example.pending+json']),
        );
        $response = $router->handle(new ServerRequest('GET', '/records'));
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $response = $router->handle(new ServerRequest('GET', '/records'));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/vnd.example.created+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('yes', $response->getHeaderLine('X-Test'));
        self::assertSame('{"id":"example"}', (string) $response->getBody());
        $response = $router->handle(new ServerRequest('GET', '/records'));
        self::assertSame('Text/Vnd.Example.Pending+Json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $response = $router->handle(new ServerRequest('GET', '/records'));
        self::assertSame(203, $response->getStatusCode());
        self::assertSame('application/vnd.example.queued', $response->getHeaderLine('Content-Type'));
        $response = $router->handle(new ServerRequest('GET', '/records'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        foreach ([1, 2] as $_) {
            try {
                $router->handle(new ServerRequest('GET', '/records'));
                self::fail('A response body must match its documented status.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('response model', $exception->getMessage());
            }
        }
        try {
            $router->handle(new ServerRequest('GET', '/records'));
            self::fail('A JSON response must use its declared content type.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Content-Type', $exception->getMessage());
        }
        $this->expectException(UnexpectedValueException::class);
        $router->handle(new ServerRequest('GET', '/records'));
    }

    public function testUntypedResponsesUseStatusSpecificJsonMediaTypes(): void
    {
        [$router, $api] = $this->router(fixture: 'status-json-media-types.yaml', group: 'Records', jsonResponseMediaTypes: ['application/vnd.example.queued']);
        $existing = $this->namespace . '\\Model\\Existing';
        $created = $this->namespace . '\\Model\\Created';
        $pending = $this->namespace . '\\Model\\Pending';
        $queued = $this->namespace . '\\Model\\Queued';
        $api->method('getRecord')->willReturnOnConsecutiveCalls(
            $existing::fromArray(['id' => 'example']),
            $created::fromArray(['id' => 'example']),
            $pending::fromArray(['id' => 'example']),
            $queued::fromArray(['id' => 'example']),
        );
        foreach ([[200, 'application/json'], [201, 'application/vnd.example.created+json'], [202, 'text/vnd.example.pending+json'], [203, 'application/vnd.example.queued']] as [$status, $type]) {
            $response = $router->handle(new ServerRequest('GET', '/records'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
        }
    }

    public function testTypedStringMediaAlternativesAreSelectedPerStatus(): void
    {
        [$router, $api] = $this->router(fixture: 'status-string-media-alternatives.yaml', group: 'Documents', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $api->method('getDocument')->willReturnOnConsecutiveCalls(
            new $responseClass(200, 'text', ['Content-Type' => 'application/json', 'X-Test' => 'yes']),
            new $responseClass(200, "text\n", ['Content-Type' => 'text/plain; charset=utf-8']),
            new $responseClass(201, 'created', ['Content-Type' => 'application/json']),
            new $responseClass(201, "\x00\xFF", ['Content-Type' => 'application/octet-stream']),
            new $responseClass(202, "accepted\n", ['Content-Type' => 'text/plain']),
            new $responseClass(202, "\x00\xFF", ['Content-Type' => 'application/octet-stream']),
            new $responseClass(203, 'ready', ['Content-Type' => 'application/json']),
            new $responseClass(203, 'ready', ['Content-Type' => 'application/vnd.example+json']),
            new $responseClass(206, "\x00\xFF", ['Content-Type' => 'application/octet-stream']),
            new $responseClass(207, 'single', ['Content-Type' => 'application/vnd.example+json']),
            new $responseClass(206, "\x00\xFF", ['X-Test' => 'yes']),
            new $responseClass(207, 'single', ['X-Test' => 'yes']),
            new $responseClass(204, null),
            new $responseClass(200, 'bytes', []),
            new $responseClass(202, 'bytes', []),
            new $responseClass(200, 'bytes', ['Content-Type' => 'application/octet-stream']),
            new $responseClass(201, 'bytes', ['Content-Type' => 'text/plain']),
            new $responseClass(202, 'bytes', ['Content-Type' => 'application/json']),
            new $responseClass(203, 'bytes', ['Content-Type' => 'text/plain']),
            new $responseClass(206, 'bytes', ['Content-Type' => 'application/vnd.example+json']),
            new $responseClass(207, 'bytes', ['Content-Type' => 'application/octet-stream']),
            new $responseClass(201, 42, ['Content-Type' => 'application/json']),
            new $responseClass(203, 42, ['Content-Type' => 'application/vnd.example+json']),
            new $responseClass(206, 42, []),
            new $responseClass(207, 42, []),
            new $responseClass(200, 'bytes', ['Content-Type' => 'text/plain', 'content-type' => 'text/plain']),
        );
        foreach ([
            [200, 'application/json', '"text"'],
            [200, 'text/plain; charset=utf-8', "text\n"],
            [201, 'application/json', '"created"'],
            [201, 'application/octet-stream', "\x00\xFF"],
            [202, 'text/plain', "accepted\n"],
            [202, 'application/octet-stream', "\x00\xFF"],
            [203, 'application/json', '"ready"'],
            [203, 'application/vnd.example+json', '"ready"'],
            [206, 'application/octet-stream', "\x00\xFF"],
            [207, 'application/vnd.example+json', '"single"'],
        ] as [$status, $type, $body]) {
            $response = $router->handle(new ServerRequest('GET', '/document'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
            self::assertSame($body, (string) $response->getBody());
        }
        foreach ([[206, 'application/octet-stream', "\x00\xFF"], [207, 'application/vnd.example+json', '"single"']] as [$status, $type, $body]) {
            $response = $router->handle(new ServerRequest('GET', '/document'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
            self::assertSame('yes', $response->getHeaderLine('X-Test'));
            self::assertSame($body, (string) $response->getBody());
        }
        $response = $router->handle(new ServerRequest('GET', '/document'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        foreach (range(1, 13) as $_) {
            try {
                $router->handle(new ServerRequest('GET', '/document'));
                self::fail('An invalid response representation was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $api->method('getSingle')->willReturnOnConsecutiveCalls(
            new $responseClass(200, 'single'),
            new $responseClass(201, "\x00\xFF"),
            new $responseClass(201, 'wrong', ['Content-Type' => 'application/json']),
        );
        foreach ([[200, 'application/json', '"single"'], [201, 'application/octet-stream', "\x00\xFF"]] as [$status, $type, $body]) {
            $response = $router->handle(new ServerRequest('GET', '/single'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
            self::assertSame($body, (string) $response->getBody());
        }
        $this->expectException(UnexpectedValueException::class);
        $router->handle(new ServerRequest('GET', '/single'));
    }

    public function testStatusSpecificModelsAndStrings(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::NativeMethod, fixture: 'status-model-string-responses.yaml', group: 'Records', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Record';
        $snapshot = $this->namespace . '\\Model\\Snapshot';
        $api->method('getRecord')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $model::fromArray(['id' => 'first']), ['X-Test' => 'ok']),
            new $responseClass(203, $snapshot::fromArray(['name' => 'snapshot'])),
            new $responseClass(201, 'text', ['Content-Type' => 'application/json']),
            new $responseClass(201, "text\n", ['Content-Type' => 'text/plain']),
            new $responseClass(202, "\x00\xFF"),
            new $responseClass(204, null),
            new $responseClass(200, 'wrong'),
            new $responseClass(203, $model::fromArray(['id' => 'x'])),
            new $responseClass(201, 'wrong'),
            new $responseClass(201, $model::fromArray(['id' => 'x']), ['Content-Type' => 'text/plain']),
            new $responseClass(202, 'wrong', ['Content-Type' => 'application/json']),
            new $responseClass(200, $model::fromArray(['id' => 'INVALID'])),
        );
        foreach ([
            [200, 'application/vnd.example+json', '{"id":"first"}'],
            [203, 'application/vnd.example+json', '{"name":"snapshot"}'],
            [201, 'application/json', '"text"'],
            [201, 'text/plain', "text\n"],
            [202, 'application/octet-stream', "\x00\xFF"],
        ] as [$status, $type, $body]) {
            $response = $router->handle(new ServerRequest('GET', '/records'));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
            self::assertSame($body, (string) $response->getBody());
        }
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/records'))->getStatusCode());
        for ($i = 0; $i < 5; ++$i) {
            try {
                $router->handle(new ServerRequest('GET', '/records'));
                self::fail('An invalid response was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $router->handle(new ServerRequest('GET', '/records'));
    }

    public function testStatusSpecificModelsUseSymfonyResponseValidation(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::SymfonyConstraints, fixture: 'status-model-string-responses.yaml', group: 'Records', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Record';
        $api->method('getRecord')->willReturnOnConsecutiveCalls(
            new $responseClass(202, 'bytes'),
            new $responseClass(200, $model::fromArray(['id' => 'INVALID'])),
        );
        self::assertSame('bytes', (string) $router->handle(new ServerRequest('GET', '/records'))->getBody());
        $this->expectException(InvalidArgumentException::class);
        $router->handle(new ServerRequest('GET', '/records'));
    }

    public function testTypedRawAudioAlternativesPreserveBytesAndHeaders(): void
    {
        [$router, $api] = $this->router(fixture: 'openai-audio-raw-responses.yaml', group: 'Audio', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $types = ['application/octet-stream', 'audio/mpeg', 'audio/aac', 'audio/opus', 'audio/flac', 'audio/pcm', 'audio/wav'];
        $responses = [];
        foreach ($types as $type) {
            $responses[] = new $responseClass(200, "\x00\xFFaudio", ['Content-Type' => $type, 'X-Test' => 'yes']);
        }
        $responses[] = new $responseClass(200, 'bytes');
        $responses[] = new $responseClass(200, 'bytes', ['Content-Type' => 'application/json']);
        $responses[] = new $responseClass(200, 'bytes', ['Content-Type' => ['audio/wav', 'audio/mpeg']]);
        $responses[] = new $responseClass(200, 123, ['Content-Type' => 'audio/wav']);
        $api->method('createSpeech')->willReturnOnConsecutiveCalls(...$responses);
        $api->method('getRaw')->willReturnOnConsecutiveCalls(
            new $responseClass(200, "\x00\xFFdata", ['Content-Type' => 'text/plain']),
            new $responseClass(200, "\x00\xFFdata", ['Content-Type' => 'application/octet-stream']),
        );
        foreach ($types as $type) {
            $response = $router->handle(new ServerRequest('POST', '/speech'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame("\x00\xFFaudio", (string) $response->getBody());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
            self::assertSame('yes', $response->getHeaderLine('X-Test'));
        }
        foreach (['text/plain', 'application/octet-stream'] as $type) {
            $response = $router->handle(new ServerRequest('GET', '/raw'));
            self::assertSame("\x00\xFFdata", (string) $response->getBody());
            self::assertSame($type, $response->getHeaderLine('Content-Type'));
        }
        for ($i = 0; $i < 4; ++$i) {
            try {
                $router->handle(new ServerRequest('POST', '/speech'));
                self::fail('Invalid audio response was accepted.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testTypedServerSerializesInlineJsonUnionAndPlainTextAlternatives(): void
    {
        [$router, $audio] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'openai-inline-audio-text-success.yaml',
            group: 'Audio',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $unionClass = $this->namespace . '\\Model\\CreateTranscriptionResponse200ApplicationJson2';
        $translationClass = $this->namespace . '\\Model\\CreateTranslationResponse200ApplicationJson';
        $audio->method('createTranscription')->willReturnOnConsecutiveCalls(
            new $responseClass(200, $unionClass::fromArray(['text' => 'hello', 'duration' => 1.5]), ['Content-Type' => 'application/json', 'X-Test' => 'yes']),
            new $responseClass(200, 'hello', ['Content-Type' => 'text/plain']),
        );
        $audio->method('createTranslation')->willReturn(
            new $responseClass(200, $translationClass::fromArray(['text' => 'hello']), ['Content-Type' => 'application/json']),
        );
        $response = $router->handle(new ServerRequest('POST', '/transcriptions'));
        self::assertSame('{"text":"hello","duration":1.5}', (string) $response->getBody());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('yes', $response->getHeaderLine('X-Test'));
        $response = $router->handle(new ServerRequest('POST', '/transcriptions'));
        self::assertSame('hello', (string) $response->getBody());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        $response = $router->handle(new ServerRequest('POST', '/translations'));
        self::assertSame('{"text":"hello"}', (string) $response->getBody());
        $this->expectException(InvalidArgumentException::class);
        $translationClass::fromArray(['text' => 'hello', 'duration' => 1.5]);
    }

    public function testTypedServerSerializesJsonUnionAndPlainTextAlternatives(): void
    {
        [$router, $audio] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'openai-audio-text-success.yaml',
            group: 'Audio',
            typedResponses: true,
        );
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $unionClass = $this->namespace . '\\Model\\TranscriptionJson';
        $audio->method('createTranscription')->willReturnOnConsecutiveCalls(
            new $responseClass(
                200,
                $unionClass::fromArray(['text' => 'hello', 'duration' => 1.5]),
                ['Content-Type' => 'application/json'],
            ),
            new $responseClass(200, 'hello', ['Content-Type' => 'text/plain']),
        );

        $json = $router->handle(new ServerRequest('POST', '/transcriptions'));
        self::assertSame('{"text":"hello","duration":1.5}', (string) $json->getBody());
        self::assertSame('application/json', $json->getHeaderLine('Content-Type'));

        $text = $router->handle(new ServerRequest('POST', '/transcriptions'));
        self::assertSame('hello', (string) $text->getBody());
        self::assertSame('text/plain', $text->getHeaderLine('Content-Type'));
    }

    public function testTypedJsonErrorWithoutSuccessResponse(): void
    {
        [$router, $api] = $this->router(fixture: 'server-success-media-alternatives.yaml', group: 'Responses', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $star = $this->namespace . '\\Model\\Star';
        $api->method('getErrorOnly')->willReturnOnConsecutiveCalls(
            new $responseClass(400, $star::fromArray(['name' => 'example']), ['Content-Type' => 'application/problem+json']),
            new $responseClass(200, null),
            new $responseClass(400, 'not a model', ['Content-Type' => 'application/problem+json']),
        );

        $response = $router->handle(new ServerRequest('GET', '/error-only'));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['name' => 'example'], json_decode((string) $response->getBody(), true));
        try {
            $router->handle(new ServerRequest('GET', '/error-only'));
            self::fail('An undocumented success response must be rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString('Undocumented success status 200', $exception->getMessage());
        }
        $this->expectException(UnexpectedValueException::class);
        $router->handle(new ServerRequest('GET', '/error-only'));
    }

    public function testTypedJsonErrorsValidateModelsForBodylessSuccess(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::SymfonyConstraints, fixture: 'server-success-media-alternatives.yaml', group: 'Responses', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $commit = $this->namespace . '\\Model\\Commit';
        $api->method('getError')->willReturn(new $responseClass(400, $commit::fromArray(['id' => 'x']), ['Content-Type' => 'application/json']));
        $this->expectException(InvalidArgumentException::class);
        $router->handle(new ServerRequest('GET', '/error'));
    }

    public function testTypedServerErrorAlternativesSelectBodyAndHeaders(): void
    {
        [$router, $audio] = $this->router(ValidationStrategy::NativeMethod, fixture: 'server-error-media-alternatives.yaml', group: 'Audio', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $model = $this->namespace . '\\Model\\Problem';
        $emptyModel = $this->namespace . '\\Model\\EmptyProblem';
        $audio->expects(self::exactly(6))->method('translate')->willReturnOnConsecutiveCalls(
            new $responseClass(401, "bad\n", ['Content-Type' => 'text/plain; charset=utf-8', 'X-Reason' => 'auth']),
            new $responseClass(401, $model::fromArray(['message' => 'bad']), ['Content-Type' => 'application/json']),
            new $responseClass(403, $emptyModel::fromArray([]), ['Content-Type' => 'application/json']),
            new $responseClass(401, 'bad'),
            new $responseClass(401, 'bad', ['Content-Type' => 'application/json']),
            new $responseClass(401, 1, ['Content-Type' => 'text/plain']),
        );
        $request = new ServerRequest('POST', '/translate');
        $response = $router->handle($request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame("bad\n", (string) $response->getBody());
        self::assertSame('auth', $response->getHeaderLine('X-Reason'));
        self::assertSame(['message' => 'bad'], json_decode((string) $router->handle($request)->getBody(), true));
        self::assertSame('{}', (string) $router->handle($request)->getBody());
        for ($i = 0; $i < 3; ++$i) {
            try {
                $router->handle($request);
                self::fail('Expected invalid error representation to be rejected.');
            } catch (UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    public function testTypedServerErrorModelsAreValidated(): void
    {
        foreach ([ValidationStrategy::NativeMethod, ValidationStrategy::SymfonyConstraints] as $strategy) {
            [$router, $audio] = $this->router($strategy, fixture: 'server-error-void-alternatives.yaml', group: 'Audio', typedResponses: true);
            $responseClass = $this->namespace . '\\Api\\ApiResponse';
            $model = $this->namespace . '\\Model\\Problem';
            $audio->expects(self::once())->method('translate')->willReturn(new $responseClass(401, $model::fromArray(['message' => 'x']), ['Content-Type' => 'application/json']));
            try {
                $router->handle(new ServerRequest('POST', '/translate'));
                self::fail('Expected response validation to fail.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testTypedRawServerErrorsPreserveStatusBytesAndHeaders(): void
    {
        [$router, $live] = $this->router(fixture: 'openai-raw-server-errors.yaml', group: 'Live', typedResponses: true);
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $sessionClass = $this->namespace . '\\Model\\Session';
        $live->expects(self::exactly(7))->method('createSession')->willReturnOnConsecutiveCalls(
            new $responseClass(500, "failure\n", ['X-Reason' => 'upstream']),
            new $responseClass(502, "\x00\xFF", ['content-type' => 'application/octet-stream; charset=binary']),
            new $responseClass(201, $sessionClass::fromArray(['id' => 's1'])),
            new $responseClass(500, 42),
            new $responseClass(500, 'x', ['Content-Type' => 'application/json']),
            new $responseClass(500, 'x', ['Content-Type' => 'text/plain', 'content-type' => 'text/plain']),
            new $responseClass(501, 'x'),
        );
        $live->expects(self::exactly(2))->method('checkHealth')->willReturnOnConsecutiveCalls(
            new $responseClass(503, ''),
            new $responseClass(204),
        );
        $live->expects(self::exactly(2))->method('downloadFile')->willReturnOnConsecutiveCalls(
            new $responseClass(200, "\x00\xFF"),
            new $responseClass(500, 'file failed'),
        );
        $request = new ServerRequest('POST', '/sessions');
        $response = $router->handle($request);
        self::assertSame(500, $response->getStatusCode());
        self::assertSame("failure\n", (string) $response->getBody());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame('upstream', $response->getHeaderLine('X-Reason'));
        $response = $router->handle($request);
        self::assertSame(502, $response->getStatusCode());
        self::assertSame("\x00\xFF", (string) $response->getBody());
        self::assertSame('application/octet-stream; charset=binary', $response->getHeaderLine('Content-Type'));
        $response = $router->handle($request);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['id' => 's1'], json_decode((string) $response->getBody(), true));
        $response = $router->handle(new ServerRequest('GET', '/health'));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame(204, $router->handle(new ServerRequest('GET', '/health'))->getStatusCode());
        $response = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame("\x00\xFF", (string) $response->getBody());
        $response = $router->handle(new ServerRequest('GET', '/file'));
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame('file failed', (string) $response->getBody());
        for ($i = 0; $i < 4; ++$i) {
            try {
                $router->handle($request);
                self::fail('Expected invalid error response to be rejected.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testMultipleRawRequestMediaTypesAreSelectedFromTheIncomingContentType(): void
    {
        [$router, $archives] = $this->router(fixture: 'multiple-request-media-types.yaml', group: 'Archives');
        $archives->expects(self::once())->method('uploadArchive')
            ->with('archive-1', 'query-value', 'archive-bytes');

        $request = new ServerRequest(
            'PUT',
            '/archives/archive-1?requestMediaType=query-value',
            ['Content-Type' => 'application/x-tar'],
            'archive-bytes',
        );
        self::assertSame(204, $router->handle($request)->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest(
            'PUT',
            '/archives/archive-1?requestMediaType=query-value',
            ['Content-Type' => 'application/zip'],
            'archive-bytes',
        ))->getStatusCode());
    }

    public function testOpenApi32QueryAndGetShareAPath(): void
    {
        [$router, $widgets] = $this->router(useNotFoundResponses: true, fixture: 'openapi-32-query-same-path.yaml');
        $widgets->expects(self::once())->method('listSearches');
        $widgets->expects(self::once())->method('search')->with('example');

        self::assertSame(204, $router->handle(new ServerRequest('GET', '/search'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('QUERY', '/search', ['Content-Type' => 'application/json'], '"example"'))->getStatusCode());
        $response = $router->handle(new ServerRequest('POST', '/search'));
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET, QUERY', $response->getHeaderLine('Allow'));
    }

    public function testOpenAiLiveModelIsParsedAndValidated(): void
    {
        [$router, $live] = $this->router(ValidationStrategy::NativeMethod, fixture: 'openai-live-model-id.yaml', group: 'Live');
        $live->expects(self::once())->method('acceptCall')->with(self::callback(
            static fn ($body): bool => $body->model === 'custom-live',
        ));
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/live/calls/accept', [], '{"model":"custom-live"}'))->getStatusCode());
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/live/calls/accept', [], '{"model":""}'))->getStatusCode());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typedResponseModes')]
    public function testJsonResponseObjectShapes(bool $typed): void
    {
        [$router, $api] = $this->router(ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml', group: 'Objects', typedResponses: $typed);
        $empty = $this->namespace . '\\Model\\EmptyObject';
        $container = $this->namespace . '\\Model\\Container';
        $state = $this->namespace . '\\Model\\State';
        $booleanState = $this->namespace . '\\Model\\BooleanState';
        $union = $this->namespace . '\\Model\\ObjectUnion';
        $unionContainer = $this->namespace . '\\Model\\UnionContainer';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $values = [
            'getEmpty' => $empty::fromArray([]),
            'getObjects' => [$empty::fromArray([])],
            'getNested' => $container::fromArray(['child' => [], 'children' => [[]], 'empty_array' => []]),
            'getState' => $state::fromArray('ready'),
            'getBooleanState' => $booleanState::fromArray(false),
            'getBooleanStates' => [$booleanState::fromArray(false), $booleanState::fromArray(true)],
            'getUnion' => $union::fromArray([]),
            'getUnionContainer' => $unionContainer::fromArray(['child' => [], 'children' => [[], ['value' => 'ok']]]),
        ];
        foreach ($values as $method => $value) {
            $api->method($method)->willReturn($typed ? new $responseClass(200, $value) : $value);
        }
        foreach (['/empty' => '{}', '/objects' => '[{}]', '/nested' => '{"child":{},"children":[{}],"empty_array":[]}', '/state' => '"ready"', '/boolean-state' => 'false', '/boolean-states' => '[false,true]', '/union' => '{}', '/union-container' => '{"child":{},"children":[{},{"value":"ok"}]}'] as $path => $expected) {
            self::assertSame($expected, (string) $router->handle(new ServerRequest('GET', $path))->getBody());
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function typedResponseModes(): iterable
    {
        yield 'untyped' => [false];
        yield 'typed' => [true];
    }

    public function testJsonEnumAndModelArrayRequests(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::NativeMethod, fixture: 'response-json-objects.yaml', group: 'Objects');
        $empty = $this->namespace . '\\Model\\EmptyObject';
        $state = $this->namespace . '\\Model\\BooleanState';
        $api->expects(self::once())->method('postObjects')->with(self::callback(
            static fn (array $body): bool => count($body) === 2 && $body[0] instanceof $empty && $body[1]->name === 'Ada',
        ));
        $api->expects(self::once())->method('postBooleanState')->with($state::fromArray(false));
        $api->expects(self::once())->method('postBooleanStates')->with([$state::fromArray(false), $state::fromArray(true)]);
        foreach ([
            ['/objects', '[{},{"name":"Ada"}]', 204],
            ['/boolean-state', 'false', 204],
            ['/boolean-states', '[false,true]', 204],
            ['/objects', '{}', 400],
            ['/objects', '[[]]', 400],
            ['/objects', '[{"name":"x"}]', 422],
            ['/boolean-state', '"false"', 400],
            ['/boolean-states', '[null]', 400],
        ] as [$path, $json, $status]) {
            self::assertSame($status, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], $json))->getStatusCode());
        }
    }

    public function testEnumOnlyRouterHydratesBoolean(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::NativeMethod, fixture: 'enum-only-request.yaml', group: 'Flags');
        $flag = $this->namespace . '\\Model\\Flag';
        $api->expects(self::once())->method('setFlag')->with($flag::fromArray(false));
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/flag', ['Content-Type' => 'application/json'], 'false'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/flag', ['Content-Type' => 'application/json'], 'null'))->getStatusCode());
    }

    public function testNestedDirectionalResponseSerialization(): void
    {
        [$router, $api] = $this->router(ValidationStrategy::None, fixture: 'nested-directional-models.yaml', group: 'Records');
        $class = $this->namespace . '\\Model\\Derived';
        $child = ['name' => 'Ada', 'id' => 17, 'secret' => 'private'];
        $model = $class::fromArray([
            'child' => $child,
            'children' => [$child],
            'base_id' => 'server',
            'base_secret' => 'client',
            'extra' => $child,
        ]);
        $api->expects(self::once())->method('createRecord')->willReturn($model);
        $request = new ServerRequest('POST', '/records', ['Content-Type' => 'application/json'], json_encode($model->toRequestArray(), JSON_THROW_ON_ERROR));
        $response = $router->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['name' => 'Ada', 'id' => 17], $payload['child']);
        self::assertSame([['name' => 'Ada', 'id' => 17]], $payload['children']);
        self::assertSame(['name' => 'Ada', 'id' => 17], $payload['extra']);
        self::assertArrayNotHasKey('base_secret', $payload);
        self::assertSame('server', $payload['base_id']);
    }

    public function testJsonBodyHydrationAndBadRequests(): void
    {
        [$router, $widgets] = $this->router(ValidationStrategy::NativeMethod);
        $model = $this->namespace . '\\Model\\Widget';
        $widgets->expects(self::once())->method('createWidget')
            ->with(self::callback(static fn ($body): bool => $body->name === 'Valid'))
            ->willReturn($model::fromArray(['id' => 'new', 'name' => 'Valid']));
        $response = $router->handle(new ServerRequest('POST', '/widgets', ['Content-Type' => 'application/json'], '{"name":"Valid"}'));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('new', json_decode((string) $response->getBody(), true)['id']);
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/widgets', [], '{invalid'))->getStatusCode());
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/widgets', [], '{"name":"x"}'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('GET', '/widgets/w1?limit=invalid', ['X-Request-ID' => 'r']))->getStatusCode());
    }

    public function testUnmatchedBehaviorCanUse404And405(): void
    {
        [$default] = $this->router();
        self::assertSame(501, $default->handle(new ServerRequest('GET', '/missing'))->getStatusCode());
        self::assertSame(501, $default->handle(new ServerRequest('POST', '/widget-names'))->getStatusCode());
        [$router] = $this->router(useNotFoundResponses: true);
        self::assertSame(404, $router->handle(new ServerRequest('GET', '/missing'))->getStatusCode());
        $response = $router->handle(new ServerRequest('POST', '/widget-names'));
        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));
    }

    public function testUnionAndEmptyResponsesUseDocumentedStatusCodes(): void
    {
        [$router, $widgets] = $this->router();
        $pending = $this->namespace . '\\Model\\JobPending';
        $widgets->expects(self::once())->method('getJob')
            ->with('job1')
            ->willReturn($pending::fromArray(['progress' => 40]));
        $widgets->expects(self::once())->method('upsertWidget')
            ->willReturn(null);

        $response = $router->handle(new ServerRequest('GET', '/jobs/job1'));
        self::assertSame(202, $response->getStatusCode());
        self::assertSame(['progress' => 40], json_decode((string) $response->getBody(), true));
        $response = $router->handle(new ServerRequest('PUT', '/widgets/w1', [], '{"name":"Valid"}'));
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function testSymfonyValidationAndApplicationExceptions(): void
    {
        [$router, $widgets] = $this->router(ValidationStrategy::SymfonyConstraints);
        $widgets->expects(self::once())->method('createWidget')->willThrowException(new RuntimeException('application error'));
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/widgets', [], '{"name":"x"}'))->getStatusCode());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('application error');
        $router->handle(new ServerRequest('POST', '/widgets', [], '{"name":"Valid"}'));
    }

    public function testMultipartFileArraysAreParsed(): void
    {
        [$router, $files] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-file-array.yaml', group: 'Files');
        $files->expects(self::once())->method('uploadFiles')->with(self::callback(
            static fn ($body): bool => $body->files === ["\x00\xFFfirst", 'second'],
        ));
        $request = (new ServerRequest('POST', '/uploads', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['files' => [
                new UploadedFile(Utils::streamFor("\x00\xFFfirst"), 7, UPLOAD_ERR_OK),
                new UploadedFile(Utils::streamFor('second'), 6, UPLOAD_ERR_OK),
            ]]);
        self::assertSame(204, $router->handle($request)->getStatusCode());
        self::assertSame(400, $router->handle($request->withUploadedFiles([])->withParsedBody(['files' => ['not an upload']]))->getStatusCode());
        self::assertSame(400, $router->handle($request->withUploadedFiles(['files' => [
            new UploadedFile(Utils::streamFor('partial'), 7, UPLOAD_ERR_PARTIAL),
        ]]))->getStatusCode());
    }

    public function testMultipartSingleOrArrayBinaryChoiceIsParsed(): void
    {
        [$router, $skills] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-single-or-array-file.yaml', group: 'Skills');
        $skills->expects(self::exactly(3))->method('createSkill')->with(self::callback(
            static fn ($body): bool => in_array($body->files, [["\x00\xFFfirst", "\x00\xFFsecond"], "\x00\xFFarchive", []], true),
        ));
        $multipleFiles = (new ServerRequest('POST', '/skills', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['label' => 'directory'])
            ->withUploadedFiles(['files' => [
                new UploadedFile(Utils::streamFor("\x00\xFFfirst"), 7, UPLOAD_ERR_OK),
                new UploadedFile(Utils::streamFor("\x00\xFFsecond"), 8, UPLOAD_ERR_OK),
            ]]);
        self::assertSame(204, $router->handle($multipleFiles)->getStatusCode());
        self::assertSame(400, $router->handle($multipleFiles->withParsedBody(['files' => [2 => 'unexpected']]))->getStatusCode());

        $singleFile = (new ServerRequest('POST', '/skills', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['files' => new UploadedFile(Utils::streamFor("\x00\xFFarchive"), 9, UPLOAD_ERR_OK)]);
        self::assertSame(204, $router->handle($singleFile)->getStatusCode());
        self::assertSame(400, $router->handle($singleFile->withParsedBody(['files' => 'unexpected']))->getStatusCode());

        $missingFile = (new ServerRequest('POST', '/skills', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['label' => 'missing']);
        self::assertSame(400, $router->handle($missingFile)->getStatusCode());

        $json = new ServerRequest('POST', '/skills', ['Content-Type' => 'application/json'], '{"files":[]}');
        self::assertSame(204, $router->handle($json)->getStatusCode());
    }

    public function testMultipartAnyOfBinaryFileChoiceIsParsed(): void
    {
        [$router, $images] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'multipart-anyof-single-or-array-file.yaml',
            group: 'Images',
        );
        $images->expects(self::exactly(2))->method('editImages')->with(self::callback(
            static fn ($body): bool => in_array($body->image, [["\x00\xFFfirst", 'second'], "\x00\xFFsingle"], true),
        ));
        $multipleFiles = (new ServerRequest('POST', '/images', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['prompt' => 'edit'])
            ->withUploadedFiles(['image' => [
                new UploadedFile(Utils::streamFor("\x00\xFFfirst"), 7, UPLOAD_ERR_OK),
                new UploadedFile(Utils::streamFor('second'), 6, UPLOAD_ERR_OK),
            ]]);
        self::assertSame(204, $router->handle($multipleFiles)->getStatusCode());

        $singleFile = (new ServerRequest('POST', '/images', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['image' => new UploadedFile(Utils::streamFor("\x00\xFFsingle"), 8, UPLOAD_ERR_OK)]);
        self::assertSame(204, $router->handle($singleFile)->getStatusCode());
        self::assertSame(400, $router->handle($singleFile->withUploadedFiles(['image' => 'not an upload']))->getStatusCode());
    }

    public function testMultipartJsonObjectIsParsed(): void
    {
        [$router, $files] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-json-object.yaml', group: 'Files', sentinel: true);
        $files->expects(self::exactly(2))->method('uploadFile')->with(self::callback(
            static fn ($body): bool => $body->file === 'file bytes'
                && (($body->expiresAfter instanceof UnitEnum && $body->details->toRequestArray() === [])
                    || json_encode($body->expiresAfter->toRequestArray(), JSON_THROW_ON_ERROR) === '{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}'),
        ));
        $request = (new ServerRequest('POST', '/files', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor('file bytes'), 10, UPLOAD_ERR_OK)]);
        self::assertSame(204, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => '{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}']))->getStatusCode());
        self::assertSame(204, $router->handle($request->withParsedBody(['purpose' => 'batch', 'details' => '{}']))->getStatusCode());
        foreach (['bad json', '[]', 'null', ['anchor' => 'created_at'], '{"anchor":"created_at","seconds":null}'] as $invalid) {
            self::assertSame(400, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => $invalid]))->getStatusCode());
        }
        self::assertSame(422, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => '{"anchor":"created_at","seconds":1}']))->getStatusCode());
    }

    public function testMultipartParsedListsJsonUnionsAndBracketedObjects(): void
    {
        [$router, $requests] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'psr15-openai-multipart-fields.yaml',
            group: 'Requests',
            autoEnableServerCompatibility: true,
        );
        $requests->expects(self::exactly(3))->method('submitTranscription')->with(self::callback(
            static function ($body): bool {
                $data = $body->toRequestArray();

                return ($data['languages'] ?? null) === ['en', 'fr']
                    && in_array($data['chunking_strategy'] ?? null, [
                        'auto',
                        ['type' => 'server_vad', 'threshold' => 0.5],
                        null,
                    ], true)
                    && in_array($data['settings'] ?? null, [
                        ['model' => 'author', 'reasoning' => ['effort' => 'high']],
                        null,
                    ], true);
            },
        ));

        foreach ([
            [
                'languages' => ['en', 'fr'],
                'chunking_strategy' => '"auto"',
                'settings' => ['model' => 'author', 'reasoning' => ['effort' => 'high']],
            ],
            [
                'languages' => ['en', 'fr'],
                'chunking_strategy' => '{"type":"server_vad","threshold":0.5}',
                'settings' => null,
            ],
            [
                'languages' => ['en', 'fr'],
                'chunking_strategy' => 'null',
                'settings' => null,
            ],
        ] as $fields) {
            $request = (new ServerRequest('POST', '/transcriptions', ['Content-Type' => 'multipart/form-data; boundary=test']))
                ->withParsedBody($fields);
            $response = $router->handle($request);
            self::assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        }

        $invalid = (new ServerRequest('POST', '/transcriptions', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['languages' => [], 'chunking_strategy' => '[]', 'settings' => 'not-parsed']);
        self::assertSame(400, $router->handle($invalid)->getStatusCode());
    }

    #[DataProvider('nullableMultipartScalarFixtures')]
    public function testNullableMultipartJsonScalarsPreserveNullAndOmission(string $fixture): void
    {
        [$router, $values] = $this->router(ValidationStrategy::NativeMethod, fixture: $fixture, group: 'Values', sentinel: true);
        $expected = [
            ['marker' => 'present', 'text' => null, 'count' => null, 'amount' => null, 'enabled' => null],
            ['marker' => 'present', 'text' => 'null', 'count' => 0, 'amount' => 1.5, 'enabled' => false],
            ['marker' => 'present', 'text' => '', 'amount' => 1.0],
            ['marker' => 'present'],
        ];
        $values->expects(self::exactly(4))->method('sendValues')->with(self::callback(
            static function ($body) use (&$expected): bool {
                return $body->toRequestArray() === array_shift($expected);
            },
        ));
        $request = (new ServerRequest('POST', '/values', ['Content-Type' => 'multipart/form-data; boundary=test']));
        foreach ([
            ['text' => 'null', 'count' => 'null', 'amount' => 'null', 'enabled' => 'null'],
            ['text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false'],
            ['text' => '""', 'amount' => '1'],
            [],
        ] as $fields) {
            self::assertSame(204, $router->handle($request->withParsedBody(['marker' => 'present', ...$fields]))->getStatusCode());
        }
        foreach ([
            ['text', 'plain'], ['text', '[]'], ['text', ['value']], ['count', '"1"'],
            ['count', '1.0'], ['amount', '1e500'], ['enabled', '1'], ['enabled', '"false"'],
        ] as [$name, $value]) {
            self::assertSame(400, $router->handle($request->withParsedBody(['marker' => 'present', $name => $value]))->getStatusCode());
        }
        self::assertSame([], $expected);
    }

    #[DataProvider('nullableMultipartScalarFixtures')]
    public function testNullableJsonScalarsWithJsonMultipartSelection(string $fixture): void
    {
        [$router, $values] = $this->router(ValidationStrategy::NativeMethod, fixture: $fixture, group: 'Values', sentinel: true);
        $values->expects(self::exactly(2))->method('sendEither')->with(self::callback(
            static fn ($body): bool => $body->toRequestArray() === ['marker' => 'present', 'text' => null],
        ));
        $json = new ServerRequest('POST', '/both', ['Content-Type' => 'application/json'], '{"marker":"present","text":null}');
        $multipart = (new ServerRequest('POST', '/both', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['marker' => 'present', 'text' => 'null']);
        self::assertSame(204, $router->handle($json)->getStatusCode());
        self::assertSame(204, $router->handle($multipart)->getStatusCode());
    }

    #[DataProvider('nullableMultipartScalarFixtures')]
    public function testRequiredNullableMultipartJsonScalars(string $fixture): void
    {
        [$router, $values] = $this->router(ValidationStrategy::NativeMethod, fixture: $fixture, group: 'Values', sentinel: true);
        $expected = [
            ['text' => null, 'count' => null, 'amount' => null, 'enabled' => null],
            ['text' => 'null', 'count' => 0, 'amount' => 1.5, 'enabled' => false],
        ];
        $values->expects(self::exactly(2))->method('sendRequired')->with(self::callback(
            static function ($body) use (&$expected): bool {
                return $body->toRequestArray() === array_shift($expected);
            },
        ));
        $nulls = ['text' => 'null', 'count' => 'null', 'amount' => 'null', 'enabled' => 'null'];
        $request = new ServerRequest('POST', '/required', ['Content-Type' => 'multipart/form-data; boundary=test']);
        self::assertSame(204, $router->handle($request->withParsedBody($nulls))->getStatusCode());
        self::assertSame(204, $router->handle($request->withParsedBody(['text' => '"null"', 'count' => '0', 'amount' => '1.5', 'enabled' => 'false']))->getStatusCode());
        foreach (array_keys($nulls) as $name) {
            $missing = $nulls;
            unset($missing[$name]);
            self::assertSame(400, $router->handle($request->withParsedBody($missing))->getStatusCode());
        }
        foreach (['text' => '[]', 'count' => '"1"', 'amount' => '1e500', 'enabled' => '1'] as $name => $invalid) {
            self::assertSame(400, $router->handle($request->withParsedBody([...$nulls, $name => $invalid]))->getStatusCode());
        }
        self::assertSame([], $expected);
    }

    public function testDistinctJsonMultipartRequestSelection(): void
    {
        [$router, $videos] = $this->router(ValidationStrategy::NativeMethod, fixture: 'distinct-json-multipart.yaml', group: 'Videos', sentinel: true);
        foreach (['createVideo', 'createRequired'] as $method) {
            $videos->expects(self::exactly($method === 'createVideo' ? 3 : 2))->method($method)->with(self::callback(
                function ($body): bool {
                    if ($body === null) {
                        return true;
                    }

                    return ($body::class === $this->namespace . '\\Model\\VideoReference' && $body->toRequestArray() === ['id' => 'video-1'])
                        || ($body::class === $this->namespace . '\\Model\\VideoUpload' && $body->toRequestArray() === ['file' => "\x00\xFF", 'caption' => 'ok']);
                },
            ));
        }
        foreach (['/videos', '/required'] as $path) {
            $json = new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], '{"id":"video-1"}');
            $multipart = (new ServerRequest('POST', $path, ['Content-Type' => 'multipart/form-data; boundary=test']))
                ->withParsedBody(['caption' => 'ok'])->withUploadedFiles([
                    'file' => new UploadedFile(Utils::streamFor("\x00\xFF"), 2, UPLOAD_ERR_OK),
                ]);
            self::assertSame(204, $router->handle($json)->getStatusCode());
            self::assertSame(204, $router->handle($multipart)->getStatusCode());
        }
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/videos'))->getStatusCode());
        $emptyBodies = [];
        foreach (['createEmpty', 'createEmptyRequired'] as $method) {
            $videos->expects(self::exactly($method === 'createEmpty' ? 3 : 2))->method($method)->with(self::callback(
                static function ($body) use (&$emptyBodies, $method): bool {
                    $emptyBodies[$method][] = $body;

                    return $body === null || $body->toRequestArray() === [];
                },
            ));
        }
        foreach (['/empty', '/empty-required'] as $path) {
            self::assertSame(204, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], '{}'))->getStatusCode());
            $emptyMultipart = (new ServerRequest('POST', $path, ['Content-Type' => 'multipart/form-data; boundary=test']))->withParsedBody([]);
            self::assertSame(204, $router->handle($emptyMultipart)->getStatusCode());
        }
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/empty'))->getStatusCode());
        foreach (['createEmpty', 'createEmptyRequired'] as $method) {
            self::assertSame($this->namespace . '\\Model\\EmptyReference', $emptyBodies[$method][0]::class);
            self::assertSame($this->namespace . '\\Model\\EmptyUpload', $emptyBodies[$method][1]::class);
        }
        self::assertNull($emptyBodies['createEmpty'][2]);
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/required', ['Content-Type' => 'application/json'], '[]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/required', ['Content-Type' => 'application/json'], '{}'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/required', ['Content-Type' => 'application/json'], '{"id":"video-1","unknown":{}}'))->getStatusCode());
        self::assertSame(400, $router->handle((new ServerRequest('POST', '/required', ['Content-Type' => 'multipart/form-data; boundary=test']))->withParsedBody([]))->getStatusCode());
        self::assertSame(400, $router->handle((new ServerRequest('POST', '/required', ['Content-Type' => 'multipart/form-data; boundary=test']))->withParsedBody(['unknown' => 'x']))->getStatusCode());
        $unknown = (new ServerRequest('POST', '/required', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['unknown' => 'x'])->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor('data'), 4, UPLOAD_ERR_OK)]);
        self::assertSame(400, $router->handle($unknown)->getStatusCode());
        $unknownFile = (new ServerRequest('POST', '/required', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles([
                'file' => new UploadedFile(Utils::streamFor('data'), 4, UPLOAD_ERR_OK),
                'unknown' => new UploadedFile(Utils::streamFor('extra'), 5, UPLOAD_ERR_OK),
            ]);
        self::assertSame(400, $router->handle($unknownFile)->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/required', [], '{"id":"video-1"}'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/required', ['Content-Type' => 'text/plain'], 'data'))->getStatusCode());
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/required', ['Content-Type' => 'application/json'], '{"id":"x"}'))->getStatusCode());
    }

    public function testDiscriminatedMultipartUnionAndDistinctJsonRequestSelection(): void
    {
        [$router, $voices] = $this->router(
            ValidationStrategy::NativeMethod,
            fixture: 'discriminated-json-multipart.yaml',
            group: 'Voices',
            sentinel: true,
        );
        $received = [];
        $voices->expects(self::exactly(3))->method('createVoice')->with(self::callback(
            static function ($body) use (&$received): bool {
                $received[] = $body;

                return true;
            },
        ));

        $json = new ServerRequest(
            'POST',
            '/voices',
            ['Content-Type' => 'application/json'],
            '{"type":"prompt","name":"Warm narrator","prompt":"A calm voice.","model":"auto"}',
        );
        self::assertSame(204, $router->handle($json)->getStatusCode());

        $multipartPrompt = (new ServerRequest('POST', '/voices', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody([
                'type' => 'prompt',
                'name' => 'Warm narrator',
                'prompt' => 'A calm voice.',
                'model' => 'auto',
            ]);
        self::assertSame(204, $router->handle($multipartPrompt)->getStatusCode());

        $multipartConsent = (new ServerRequest('POST', '/voices', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody([
                'name' => 'Warm narrator',
                'consent' => 'consent-1',
            ])
            ->withUploadedFiles([
                'audio_sample' => new UploadedFile(Utils::streamFor("\x00\xFFaudio"), 7, UPLOAD_ERR_OK),
            ]);
        self::assertSame(204, $router->handle($multipartConsent)->getStatusCode());

        self::assertSame($this->namespace . '\\Model\\VoicePrompt', $received[0]::class);
        self::assertSame($this->namespace . '\\Model\\VoiceFromPrompt', $received[1]::class);
        self::assertSame($this->namespace . '\\Model\\VoiceFromConsent', $received[2]::class);
        self::assertSame('audio_sample', $received[2]->type);
        self::assertSame("\x00\xFFaudio", $received[2]->toRequestArray()['audio_sample']);
        self::assertSame(400, $router->handle(
            (new ServerRequest('POST', '/voices', ['Content-Type' => 'multipart/form-data; boundary=test']))
                ->withParsedBody(['type' => 'audio_sample', 'name' => 'Warm narrator']),
        )->getStatusCode());
    }

    public function testSdpAndMultipartRequestSelection(): void
    {
        [$router, $calls] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-sdp-selection.yaml', group: 'Calls', sentinel: true);
        foreach (['createCall', 'createReverse'] as $method) {
            $calls->expects(self::exactly($method === 'createCall' ? 5 : 2))->method($method)->with(self::callback(
                static function ($body): bool {
                    if (is_string($body)) {
                        return $body === "v=0\r\n" || $body === '';
                    }
                    $values = $body->toRequestArray();
                    if (($values['sdp'] ?? null) === "v=0\r\n" && !array_key_exists('open', $values)) {
                        return false;
                    }
                    if (array_key_exists('open', $values)) {
                        if (json_encode($body->open->toRequestJsonValue(), JSON_THROW_ON_ERROR) !== '{"extra":{"nested":{}},"model":"gpt"}') {
                            return false;
                        }
                        unset($values['open']);
                    }

                    return in_array($values, [
                        ['sdp' => "v=0\r\n", 'session' => ['model' => 'gpt'], 'composed' => ['model' => 'gpt']],
                        ['sdp' => 'offer', 'file' => "\x00\xFF"],
                        ['sdp' => 'offer', 'composed' => []],
                    ], true);
                },
            ));
        }
        foreach (['/calls', '/reverse'] as $path) {
            self::assertSame(204, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/sdp'], "v=0\r\n"))->getStatusCode());
            $multipart = (new ServerRequest('POST', $path, ['Content-Type' => 'multipart/form-data; boundary=test']))
                ->withParsedBody(['sdp' => "v=0\r\n", 'session' => '{"model":"gpt"}', 'composed' => '{"model":"gpt"}', 'open' => '{"model":"gpt","extra":{"nested":{}}}']);
            self::assertSame(204, $router->handle($multipart)->getStatusCode());
        }
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/calls', ['Content-Type' => 'text/plain'], 'offer'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/calls', [], 'offer'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/calls', ['Content-Type' => 'application/sdp'], ''))->getStatusCode());
        $calls->expects(self::once())->method('createEmpty')->with(self::callback(
            static fn ($body): bool => $body->toRequestArray() === [],
        ));
        self::assertSame(204, $router->handle((new ServerRequest('POST', '/empty', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody([]))->getStatusCode());
        $multipart = new ServerRequest('POST', '/calls', ['Content-Type' => 'multipart/form-data; boundary=test']);
        self::assertSame(204, $router->handle($multipart->withParsedBody(['sdp' => 'offer', 'composed' => '{}']))->getStatusCode());
        $upload = $multipart->withParsedBody(['sdp' => 'offer'])->withUploadedFiles([
            'file' => new UploadedFile(Utils::streamFor("\x00\xFF"), 2, UPLOAD_ERR_OK),
        ]);
        self::assertSame(204, $router->handle($upload)->getStatusCode());
        self::assertSame(400, $router->handle($multipart->withParsedBody(['session' => '{"model":"gpt"}']))->getStatusCode());
        self::assertSame(400, $router->handle($multipart->withParsedBody(['sdp' => 'offer', 'session' => '[]']))->getStatusCode());
        foreach (['[]', 'null', '{"unknown":1}'] as $invalid) {
            self::assertSame(400, $router->handle($multipart->withParsedBody(['sdp' => 'offer', 'composed' => $invalid]))->getStatusCode());
        }
        self::assertSame(400, $router->handle($multipart->withParsedBody(['sdp' => 'offer', 'open' => '{"extra":{}}']))->getStatusCode());
        self::assertSame(422, $router->handle($multipart->withParsedBody(['sdp' => 'offer', 'session' => '{"model":"x"}']))->getStatusCode());
        self::assertSame(422, $router->handle($multipart->withParsedBody(['sdp' => 'offer', 'composed' => '{"model":"x"}']))->getStatusCode());
    }

    #[DataProvider('openApiVersionSuffixes')]
    public function testNullableMultipartJsonStringBounds(string $versionSuffix): void
    {
        [$router, $values] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-nullable-json-string-bounds' . $versionSuffix . '.yaml', group: 'Values', sentinel: true);
        $accent = "\u{00E9}";
        $expected = [
            ['label' => null, 'text' => null],
            ['label' => null],
            ['label' => 'ab', 'text' => 'x'],
            ['label' => $accent . 'ab', 'text' => $accent . 'x'],
            ['label' => '  '],
        ];
        $values->expects(self::exactly(count($expected)))->method('sendValues')->with(self::callback(
            static function ($body) use (&$expected): bool {
                return $body->toRequestArray() === array_shift($expected);
            },
        ));
        $request = new ServerRequest('POST', '/values', ['Content-Type' => 'multipart/form-data; boundary=test']);
        foreach ([
            ['label' => 'null', 'text' => 'null'],
            ['label' => 'null'],
            ['label' => '"ab"', 'text' => '"x"'],
            ['label' => '"\\u00e9ab"', 'text' => '"\\u00e9x"'],
            ['label' => '"  "'],
        ] as $fields) {
            self::assertSame(204, $router->handle($request->withParsedBody($fields))->getStatusCode());
        }
        foreach ([['label' => '"a"'], ['label' => '"abcd"'], ['label' => '"ab"', 'text' => '""'], ['label' => '"ab"', 'text' => '"xyz"']] as $fields) {
            self::assertSame(422, $router->handle($request->withParsedBody($fields))->getStatusCode());
        }
        foreach ([[], ['label' => '[]'], ['label' => '"ab"', 'text' => '1']] as $fields) {
            self::assertSame(400, $router->handle($request->withParsedBody($fields))->getStatusCode());
        }
        self::assertSame([], $expected);
        $values->expects(self::exactly(2))->method('sendEither')->with(self::callback(
            static fn ($body): bool => $body->toRequestArray() === ['label' => null, 'text' => $accent],
        ));
        $json = new ServerRequest('POST', '/both', ['Content-Type' => 'application/json'], '{"label":null,"text":"\\u00e9"}');
        $multipart = (new ServerRequest('POST', '/both', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['label' => 'null', 'text' => '"\\u00e9"']);
        self::assertSame(204, $router->handle($json)->getStatusCode());
        self::assertSame(204, $router->handle($multipart)->getStatusCode());
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/both', ['Content-Type' => 'application/json'], '{"label":"x"}'))->getStatusCode());
    }

    #[DataProvider('openApiVersionSuffixes')]
    public function testNullableMultipartJsonNumericBounds(string $versionSuffix): void
    {
        [$router, $values] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-nullable-json-bounds' . $versionSuffix . '.yaml', group: 'Values', sentinel: true);
        $expected = [
            ['marker' => 'present', 'count' => null, 'amount' => null],
            ['marker' => 'present', 'count' => 0, 'amount' => -1.0],
            ['marker' => 'present', 'count' => 2, 'amount' => 1.0],
            ['marker' => 'present', 'count' => 1],
        ];
        $values->expects(self::exactly(4))->method('sendValues')->with(self::callback(
            static function ($body) use (&$expected): bool {
                return $body->toRequestArray() === array_shift($expected);
            },
        ));
        $request = new ServerRequest('POST', '/values', ['Content-Type' => 'multipart/form-data; boundary=test']);
        foreach ([['count' => 'null', 'amount' => 'null'], ['count' => '0', 'amount' => '-1'], ['count' => '2', 'amount' => '1'], ['count' => '1']] as $fields) {
            self::assertSame(204, $router->handle($request->withParsedBody(['marker' => 'present', ...$fields]))->getStatusCode());
        }
        foreach ([['count' => '-1'], ['count' => '3'], ['count' => '1', 'amount' => '-1.1'], ['count' => '1', 'amount' => '1.1']] as $invalid) {
            self::assertSame(422, $router->handle($request->withParsedBody(['marker' => 'present', ...$invalid]))->getStatusCode());
        }
        self::assertSame([], $expected);
        $values->expects(self::exactly(2))->method('sendEither')->with(self::callback(
            static fn ($body): bool => $body->toRequestArray() === ['marker' => 'present', 'count' => 2, 'amount' => null],
        ));
        $json = new ServerRequest('POST', '/both', ['Content-Type' => 'application/json'], '{"marker":"present","count":2,"amount":null}');
        $multipart = (new ServerRequest('POST', '/both', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['marker' => 'present', 'count' => '2', 'amount' => 'null']);
        self::assertSame(204, $router->handle($json)->getStatusCode());
        self::assertSame(204, $router->handle($multipart)->getStatusCode());
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/both', ['Content-Type' => 'application/json'], '{"marker":"present","count":3}'))->getStatusCode());
    }

    #[DataProvider('composedOpenObjectFixtures')]
    public function testOpenAiFileUploadJsonPartWithDefaultPresence(string $fixture): void
    {
        [$router, $files] = $this->router(ValidationStrategy::NativeMethod, fixture: $fixture, group: 'Files');
        $files->expects(self::exactly(2))->method('createFile')->with(self::callback(
            static fn ($body): bool => $body->file === "\x00\xFFfile"
                && ($body->expiresAfter === null
                    || json_encode($body->expiresAfter->toRequestArray(), JSON_THROW_ON_ERROR) === '{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}'),
        ));
        $request = (new ServerRequest('POST', '/files', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor("\x00\xFFfile"), 6, UPLOAD_ERR_OK)]);
        $policy = '{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}';
        self::assertSame(204, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => $policy]))->getStatusCode());
        self::assertSame(204, $router->handle($request->withParsedBody(['purpose' => 'batch']))->getStatusCode());
        foreach (['[]', 'null', '{}', '{"anchor":"created_at"}', '{"anchor":"created_at","seconds":null}'] as $invalid) {
            self::assertSame(400, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => $invalid]))->getStatusCode());
        }
        self::assertSame(422, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => '{"anchor":"created_at","seconds":1}']))->getStatusCode());
    }

    #[DataProvider('multipartObjectValidationStrategies')]
    #[DataProvider('composedOpenObjectValidationStrategies')]
    public function testMultipartOpenJsonObjectWithoutNativeValidation(ValidationStrategy $strategy, string $fixture = 'openai-files-multipart.yaml'): void
    {
        [$router, $files] = $this->router($strategy, fixture: $fixture, group: 'Files');
        $files->expects(self::once())->method('createFile')->with(self::callback(
            static fn ($body): bool => $body->file === "\x00\xFFfile"
                && json_encode($body->expiresAfter->toRequestJsonValue(), JSON_THROW_ON_ERROR) === '{"extra":{"nested":{}},"values":[null,2],"anchor":"created_at","seconds":3600}',
        ));
        $request = (new ServerRequest('POST', '/files', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor("\x00\xFFfile"), 6, UPLOAD_ERR_OK)]);
        $policy = '{"anchor":"created_at","seconds":3600,"extra":{"nested":{}},"values":[null,2]}';
        self::assertSame(204, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => $policy]))->getStatusCode());
        foreach (['[]', 'null', '{}', '{"anchor":"created_at"}', '{"anchor":"created_at","seconds":null}'] as $invalid) {
            self::assertSame(400, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => $invalid]))->getStatusCode());
        }
        if ($strategy === ValidationStrategy::SymfonyConstraints) {
            self::assertSame(422, $router->handle($request->withParsedBody(['purpose' => 'batch', 'expires_after' => '{"anchor":"created_at","seconds":1}']))->getStatusCode());
        }
    }

    public function testMultipartScalarFieldsAreParsed(): void
    {
        [$router, $audio] = $this->router(ValidationStrategy::NativeMethod, fixture: 'multipart-scalar-fields.yaml', group: 'Audio');
        $audio->expects(self::exactly(3))->method('createTranslation')->with(self::callback(
            static fn ($body): bool => $body->file === "\x00\xFFaudio"
                && (($body->model === 'custom-whisper' && $body->responseFormat === 'text' && $body->temperature === 0.5
                    && $body->count === 7 && $body->enabled === false && $body->weights === [1.5, 2.5])
                    || (in_array($body->model, ['whisper-1', ''], true) && $body->responseFormat === 'json' && $body->temperature === 0.0 && $body->weights === null)),
        ));
        $request = (new ServerRequest('POST', '/audio/translations', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['model' => 'custom-whisper', 'prompt' => 'hello', 'response_format' => 'text', 'temperature' => '0.5', 'count' => '7', 'enabled' => 'false', 'weights' => ['1.5', '2.5']])
            ->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor("\x00\xFFaudio"), 7, UPLOAD_ERR_OK)]);
        self::assertSame(204, $router->handle($request)->getStatusCode());
        self::assertSame(204, $router->handle($request->withParsedBody(['model' => 'whisper-1']))->getStatusCode());
        self::assertSame(204, $router->handle($request->withParsedBody(['model' => '']))->getStatusCode());
        foreach (['temperature' => 'not-a-number', 'count' => '1.5', 'enabled' => 'maybe', 'weights' => ['1.5', 'bad']] as $name => $value) {
            self::assertSame(400, $router->handle($request->withParsedBody(['model' => 'whisper-1', $name => $value]))->getStatusCode());
        }
        foreach (['1.5', [], ['first' => '1.5']] as $invalidWeights) {
            self::assertSame(400, $router->handle($request->withParsedBody(['model' => 'whisper-1', 'weights' => $invalidWeights]))->getStatusCode());
        }
    }

    public function testJsonAndMultipartRequestsSelectParser(): void
    {
        [$router, $containers] = $this->router(ValidationStrategy::NativeMethod, fixture: 'json-multipart-request.yaml', group: 'Containers');
        $containers->expects(self::exactly(3))->method('createContainerFile')->with(
            'c1',
            self::callback(static fn ($body): bool => $body->fileId === 'file-1' || $body->file === "\x00\xFFdata" || ($body->fileId === null && $body->file === null)),
        );
        $seen = [];
        $containers->expects(self::exactly(2))->method('optionalUpload')->willReturnCallback(static function ($body) use (&$seen): void {
            $seen[] = $body;
        });
        $path = '/containers/c1/files';
        self::assertSame(204, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], '{"file_id":"file-1"}'))->getStatusCode());
        $multipart = (new ServerRequest('POST', $path, ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor("\x00\xFFdata"), 6, UPLOAD_ERR_OK)]);
        self::assertSame(204, $router->handle($multipart)->getStatusCode());
        self::assertSame(204, $router->handle((new ServerRequest('POST', $path, ['Content-Type' => 'multipart/form-data; boundary=test']))->withParsedBody([]))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/optional'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/optional', ['Content-Type' => 'multipart/form-data; boundary=test']))->getStatusCode());
        self::assertNull($seen[0]);
        self::assertInstanceOf($this->namespace . '\\Model\\CreateContainerFileBody', $seen[1]);
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/required', ['Content-Type' => 'multipart/form-data; boundary=test']))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'text/plain'], '{"file_id":"file-1"}'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], '[]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', $path, ['Content-Type' => 'application/json'], '{'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', $path, [], '{}'))->getStatusCode());
    }

    public function testStaticRoutesTakePrecedenceAndRawAndMultipartBodiesAreMapped(): void
    {
        [$router, $items] = $this->router(useNotFoundResponses: true, fixture: 'psr15-runtime.yaml', group: 'Items');
        $items->expects(self::once())->method('fixedItem');
        $items->expects(self::once())->method('findItem')->with('other')->willReturn('found');
        $items->expects(self::once())->method('raw')->with('hello');
        $items->expects(self::once())->method('upload')->with(self::callback(
            static fn ($body): bool => $body->file === 'file bytes' && $body->label === 'document',
        ));
        $items->expects(self::once())->method('setState')->with(self::callback(
            static fn ($state): bool => $state->value === 'open',
        ));
        $items->expects(self::once())->method('setStates')->with(self::callback(
            static fn ($states): bool => array_map(static fn ($state) => $state->value, $states) === ['open', 'closed'],
        ));
        $items->expects(self::once())->method('setNumbers')->with([1, 2]);

        self::assertSame(405, $router->handle(new ServerRequest('GET', '/items/fixed'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/items/fixed'))->getStatusCode());
        self::assertSame('"found"', (string) $router->handle(new ServerRequest('GET', '/items/other'))->getBody());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/raw', ['Content-Type' => 'application/json'], 'hello'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/raw', ['Content-Type' => 'text/plain'], ''))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/raw', ['Content-Type' => 'text/plain'], 'hello'))->getStatusCode());
        $file = new UploadedFile(Utils::streamFor('file bytes'), 10, UPLOAD_ERR_OK);
        $upload = (new ServerRequest('POST', '/upload', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['label' => 'document'])
            ->withUploadedFiles(['file' => $file]);
        self::assertSame(204, $router->handle($upload)->getStatusCode());
        self::assertSame(400, $router->handle($upload->withUploadedFiles([]))->getStatusCode());
        self::assertSame(400, $router->handle($upload->withParsedBody([]))->getStatusCode());
        $failedUpload = $upload->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor(''), 0, UPLOAD_ERR_PARTIAL)]);
        self::assertSame(400, $router->handle($failedUpload)->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/state', [], '"open"'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/state', [], '"unknown"'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/states', [], '["open","closed"]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/states', [], '{"one":"open"}'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/numbers', [], '[1,2]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/numbers', [], '[1,"two"]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/numbers', [], '{"0":1,"1":2}'))->getStatusCode());
    }

    public function testRequiredPropertyAlternativesAreValidatedByRouter(): void
    {
        [$router, $widgets] = $this->router(ValidationStrategy::NativeMethod, fixture: 'required-property-union.yaml', sentinel: true);
        $widgets->expects(self::exactly(3))->method('update');
        foreach (['{"scopes":[]}', '{"expires_in_seconds":3}', '{"scopes":["a"],"expires_in_seconds":3}'] as $json) {
            self::assertSame(204, $router->handle(new ServerRequest('POST', '/updates', ['Content-Type' => 'application/json'], $json))->getStatusCode());
        }
        foreach (['{}', '{"expires_in_seconds":0}'] as $json) {
            self::assertSame(422, $router->handle(new ServerRequest('POST', '/updates', ['Content-Type' => 'application/json'], $json))->getStatusCode());
        }
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/updates', ['Content-Type' => 'application/json'], '{"expires_in_seconds":null}'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/updates', ['Content-Type' => 'application/json'], '{"scopes":[],"unknown":1}'))->getStatusCode());
    }

    public function testPathOnlyRouterDeclaresInlineJsonResponseHelper(): void
    {
        [$router] = $this->router(fixture: 'inline-json-path-only.yaml', group: 'Records', typedResponses: true);

        self::assertTrue(method_exists($router, 'contentTypeForStatus'));
    }

    private function router(
        ValidationStrategy $strategy = ValidationStrategy::None,
        bool $useNotFoundResponses = false,
        string $fixture = 'client-runtime.yaml',
        string $group = 'Widgets',
        bool $typedResponses = false,
        bool $sentinel = false,
        array $jsonResponseMediaTypes = [],
        bool $autoEnableServerCompatibility = false,
    ): array {
        if ($this->autoloader !== null) {
            spl_autoload_unregister($this->autoloader);
            $this->removeGeneratedCodeOutput();
            $this->initializeGeneratedCodeTestSupport();
        }
        $this->namespace = 'Generated\\Runtime' . bin2hex(random_bytes(5));
        $config = new GeneratorConfig();
        $config->specFile = $fixture;
        $config->modelNamespace = $this->namespace . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = $this->namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->frameworkTarget = FrameworkTarget::Psr15;
        $config->validationStrategy = $strategy;
        $config->validateServerRequest = $strategy !== ValidationStrategy::None;
        $config->validateServerResponse = $strategy !== ValidationStrategy::None;
        $config->typedResponses = $typedResponses;
        $config->autoEnableServerCompatibility = $autoEnableServerCompatibility;
        $config->jsonResponseMediaTypes = $jsonResponseMediaTypes;
        if ($sentinel) {
            $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        }
        $output = $this->generateCode($config, __DIR__ . '/../Fixtures', false);
        $prefix = $this->namespace . '\\';
        $this->autoloader = static function (string $class) use ($prefix, $output): void {
            if (str_starts_with($class, $prefix)) {
                $path = $output . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        };
        spl_autoload_register($this->autoloader);
        $widgets = $this->createMock($config->apiNamespace . '\\' . $group . 'ApiInterface');
        $class = $config->apiNamespace . '\\Psr15Router';

        if ($fixture === 'client-runtime.yaml') {
            $secure = $this->createMock($config->apiNamespace . '\\SecureApiInterface');

            return [new $class(new HttpFactory(), $widgets, $secure, $useNotFoundResponses), $widgets];
        }

        return [new $class(new HttpFactory(), $widgets, $useNotFoundResponses), $widgets];
    }
}
