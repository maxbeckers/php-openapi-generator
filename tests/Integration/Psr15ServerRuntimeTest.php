<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\UploadedFile;
use GuzzleHttp\Psr7\Utils;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\TestCase;

final class Psr15ServerRuntimeTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private ?\Closure $autoloader = null;
    private string $namespace;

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
                    'Content-Type' => 'application/vnd.widget+json',
                ]),
                new $apiResponse(204, null, ['X-Empty' => 'yes']),
            );

        $created = $router->handle(new ServerRequest('GET', '/widgets/w1'));
        self::assertSame(201, $created->getStatusCode());
        self::assertSame('created', $created->getHeaderLine('X-Variant'));
        self::assertSame('application/vnd.widget+json', $created->getHeaderLine('Content-Type'));
        self::assertSame(['id' => 'w1', 'name' => 'Widget'], json_decode((string) $created->getBody(), true));

        $empty = $router->handle(new ServerRequest('GET', '/widgets/w1'));
        self::assertSame(204, $empty->getStatusCode());
        self::assertSame('yes', $empty->getHeaderLine('X-Empty'));
        self::assertSame('', (string) $empty->getBody());

        $widgets = $this->createMock($this->namespace . '\\Api\\WidgetsApiInterface');
        $widgets->expects(self::once())->method('fetchWidget')->willReturn(new $apiResponse(202, null));
        $invalidRouter = new ($this->namespace . '\\Api\\Psr15Router')(new HttpFactory(), $widgets);
        $this->expectException(\UnexpectedValueException::class);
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
        $widgets->expects(self::once())->method('createWidget')->willThrowException(new \RuntimeException('application error'));
        self::assertSame(422, $router->handle(new ServerRequest('POST', '/widgets', [], '{"name":"x"}'))->getStatusCode());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('application error');
        $router->handle(new ServerRequest('POST', '/widgets', [], '{"name":"Valid"}'));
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
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/raw', ['Content-Type' => 'text/plain'], 'hello'))->getStatusCode());
        $file = new UploadedFile(Utils::streamFor('file bytes'), 10, UPLOAD_ERR_OK);
        $upload = (new ServerRequest('POST', '/upload', ['Content-Type' => 'multipart/form-data; boundary=test']))
            ->withParsedBody(['label' => 'document'])
            ->withUploadedFiles(['file' => $file]);
        self::assertSame(204, $router->handle($upload)->getStatusCode());
        $failedUpload = $upload->withUploadedFiles(['file' => new UploadedFile(Utils::streamFor(''), 0, UPLOAD_ERR_PARTIAL)]);
        self::assertSame(400, $router->handle($failedUpload)->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/state', [], '"open"'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/state', [], '"unknown"'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/states', [], '["open","closed"]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/states', [], '{"one":"open"}'))->getStatusCode());
        self::assertSame(204, $router->handle(new ServerRequest('POST', '/numbers', [], '[1,2]'))->getStatusCode());
        self::assertSame(400, $router->handle(new ServerRequest('POST', '/numbers', [], '[1,"two"]'))->getStatusCode());
    }

    private function router(
        ValidationStrategy $strategy = ValidationStrategy::None,
        bool $useNotFoundResponses = false,
        string $fixture = 'client-runtime.yaml',
        string $group = 'Widgets',
        bool $typedResponses = false,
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
