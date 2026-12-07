<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Http\Request as LaravelRequest;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Closure;
use Generator;
use UnexpectedValueException;

final class ServerSentEventServerAdaptersTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private ?Closure $autoloader = null;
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

    public function testLaravelServerStreamsTypedServerSentEvents(): void
    {
        $this->generateServer(FrameworkTarget::Laravel);
        $controllerClass = $this->namespace . '\\Api\\EventsApiController';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $eventClass = $this->namespace . '\\Api\\ServerSentEvent';
        $yielded = 0;
        $events = static function () use (&$yielded, $eventClass): Generator {
            ++$yielded;
            yield new $eventClass('update', "first\nsecond", '42', 1500);
            ++$yielded;
            yield new $eventClass('message', 'last');
        };
        $controller = $this->getMockBuilder($controllerClass)
            ->onlyMethods(['streamEvents', 'streamEventsOrSnapshot', 'streamSpeech'])
            ->getMock();
        $controller->expects(self::once())->method('streamEvents')
            ->willReturn(new $responseClass(200, $events()));
        $streamed = $controller->streamEventsAction(new LaravelRequest());

        self::assertInstanceOf(StreamedResponse::class, $streamed);
        self::assertSame('text/event-stream', $streamed->headers->get('Content-Type'));
        self::assertSame(0, $yielded);
        $content = '';
        ob_start(static function (string $chunk) use (&$content): string {
            $content .= $chunk;

            return '';
        });
        try {
            $streamed->sendContent();
        } finally {
            ob_end_clean();
        }
        self::assertSame(
            "event: update\nid: 42\nretry: 1500\ndata: first\ndata: second\n\n"
                . "data: last\n\n",
            $content,
        );
        self::assertSame(2, $yielded);
    }

    public function testPsr15ServerReturnsALazyTypedServerSentEventStream(): void
    {
        $this->generateServer(FrameworkTarget::Psr15);
        $routerClass = $this->namespace . '\\Api\\Psr15Router';
        $responseClass = $this->namespace . '\\Api\\ApiResponse';
        $eventClass = $this->namespace . '\\Api\\ServerSentEvent';
        $interfaceClass = $this->namespace . '\\Api\\EventsApiInterface';
        $api = $this->createMock($interfaceClass);
        $yielded = 0;
        $events = static function () use (&$yielded, $eventClass): Generator {
            ++$yielded;
            yield new $eventClass('update', "first\nsecond", '42', 1500);
            ++$yielded;
            yield new $eventClass('message', 'last');
        };
        $api->expects(self::once())->method('streamEvents')
            ->willReturn(new $responseClass(200, $events()));
        $router = new $routerClass(new HttpFactory(), $api);

        $response = $router->handle(new ServerRequest('GET', '/events'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame(0, $yielded);
        self::assertSame("event: update\n", $response->getBody()->read(14));
        self::assertSame(1, $yielded);
        self::assertSame(
            "id: 42\nretry: 1500\ndata: first\ndata: second\n\n"
                . "data: last\n\n",
            $response->getBody()->getContents(),
        );
        self::assertSame(2, $yielded);
        self::assertTrue($response->getBody()->eof());

        $bodyClass = $this->namespace . '\\Api\\ServerSentEventBody';
        $invalidBody = new $bodyClass(['not an event']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('must contain ServerSentEvent values');
        $invalidBody->read(1);
    }

    private function generateServer(FrameworkTarget $framework): void
    {
        $this->namespace = 'Generated\\ServerSentEvent' . ucfirst($framework->value) . bin2hex(random_bytes(5));
        $prefix = $this->namespace . '\\';
        $root = $this->generatedCodeOutputDir;
        $this->autoloader = static function (string $class) use ($prefix, $root): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $path = $root . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        };
        spl_autoload_register($this->autoloader);

        $config = new GeneratorConfig();
        $config->specFile = __DIR__ . '/../Fixtures/server-sent-events.yaml';
        $config->outputDir = $root;
        $config->modelNamespace = $this->namespace . '\\Model';
        $config->apiNamespace = $this->namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = GenerationTarget::Server;
        $config->frameworkTarget = $framework;
        $config->typedResponses = true;
        $config->validationStrategy = ValidationStrategy::NativeMethod;

        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, dirname(__DIR__, 2));
        $this->assertAllGeneratedFilesLint($root);
    }
}
