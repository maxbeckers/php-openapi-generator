<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Generator;
use JsonException;
use LogicException;
use RuntimeException;
use UnexpectedValueException;

final class SymfonyServerSentEventsTest extends TestCase
{
    use GeneratedCodeTestSupport;

    private const MAX_EVENT_BYTES = 1_048_576;

    public function testTypedSymfonyClientStreamsEventsWithoutBufferingTheBody(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\ServerSentEvents' . bin2hex(random_bytes(6));
        $prefix = $namespace . '\\';
        $root = $this->generatedCodeOutputDir;
        $loader = static function (string $class) use ($prefix, $root): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $path = $root . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        };
        spl_autoload_register($loader);

        try {
            $config = new GeneratorConfig();
            $config->specFile = __DIR__ . '/../Fixtures/server-sent-events.yaml';
            $config->outputDir = $root;
            $config->modelNamespace = $namespace . '\\Model';
            $config->apiNamespace = $namespace . '\\Api';
            $config->apiOutputDir = 'Api';
            $config->generationTarget = GenerationTarget::Client;
            $config->frameworkTarget = FrameworkTarget::Symfony;
            $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->typedResponses = true;
            (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, dirname(__DIR__, 2));
            $this->assertAllGeneratedFilesLint($root);

            $clientClass = $namespace . '\\Api\\EventsApiClient';
            $client = new $clientClass(new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => new MockResponse(
                [
                    "event: update\r",
                    "\ndata: first\n",
                    "data: second\nid: 42\nretry: 1500\n\n",
                    ": keepalive\n\n",
                    "data: {\"type\":\"response.output_text.delta\",\"item_id\":\"msg_123\",\"output_index\":0,\"content_index\":0,\"delta\":\"In\",\"sequence_number\":1,\"logprobs\":[]}\n\n",
                ],
                [
                    'http_code' => 200,
                    'response_headers' => [
                        'Content-Type: text/event-stream; charset=utf-8',
                        'X-Request-Id: stream-1',
                    ],
                ],
            )), 'https://api.example.test');

            $response = $client->streamEvents();
            self::assertSame(200, $response->statusCode);
            self::assertSame('stream-1', $response->headers['x-request-id'][0]);
            self::assertInstanceOf($namespace . '\\Api\\ServerSentEventStream', $response->body);

            $events = iterator_to_array($response->body, false);
            self::assertCount(2, $events);
            self::assertSame('update', $events[0]->event);
            self::assertSame("first\nsecond", $events[0]->data);
            self::assertSame('42', $events[0]->id);
            self::assertSame(1500, $events[0]->retry);
            self::assertSame('message', $events[1]->event);
            self::assertStringContainsString('response.output_text.delta', $events[1]->data);
            self::assertSame('42', $events[1]->id);
            self::assertSame(1500, $events[1]->retry);
            $decodedEvent = $events[1]->decodeDataAs($namespace . '\\Model\\ResponseTextDeltaEvent');
            self::assertSame('response.output_text.delta', $decodedEvent->type);
            self::assertSame('In', $decodedEvent->delta);
            self::assertSame('msg_123', $decodedEvent->itemId);
            self::assertSame([], $decodedEvent->logprobs);
            try {
                $events[0]->decodeDataAs($namespace . '\\Model\\ResponseTextDeltaEvent');
                self::fail('Non-JSON SSE data must not be silently treated as a model.');
            } catch (JsonException) {
            }
            $eventClass = $namespace . '\\Api\\ServerSentEvent';
            $unionEvent = new $eventClass('message', '{"type":"first","metadata":{"empty":{},"list":[]}}');
            $union = $unionEvent->decodeDataAs($namespace . '\\Model\\EventUnion');
            self::assertSame(
                '{"type":"first","metadata":{"empty":{},"list":[]}}',
                json_encode($union->toResponseJsonValue(), JSON_THROW_ON_ERROR),
            );
            foreach (['[]', 'null', '"text"'] as $invalidData) {
                try {
                    (new $eventClass('message', $invalidData))->decodeDataAs($namespace . '\\Model\\ResponseTextDeltaEvent');
                    self::fail('SSE model data must be a JSON object.');
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString('JSON object', $exception->getMessage());
                }
            }
            try {
                iterator_to_array($response->body);
                self::fail('A server-sent event stream must be consumed only once.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('only be consumed once', $exception->getMessage());
            }

            $wrongContentTypeResponse = new MockResponse(
                'not an event stream',
                ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']],
            );
            $lastResponse = null;
            $wrongContentTypeTransport = $this->trackingClient($wrongContentTypeResponse, $lastResponse);
            $wrongContentTypeClient = new $clientClass($wrongContentTypeTransport, 'https://api.example.test');
            try {
                $wrongContentTypeClient->streamEvents();
                self::fail('A streaming status must reject any non-SSE Content-Type.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Expected text/event-stream', $exception->getMessage());
            }
            self::assertInstanceOf(ResponseInterface::class, $lastResponse);
            self::assertTrue($lastResponse->getInfo('canceled'));

            foreach ([
                ['streamEvents', ['Content-Type: text/event-stream', 'Content-Type: text/plain']],
                ['streamEvents', ['Content-Type: text/event-stream', 'Content-Type: text/event-stream']],
                ['streamEventsOrSnapshot', ['Content-Type: application/json', 'Content-Type: text/event-stream']],
                ['streamEventsOrSnapshot', ['Content-Type: text/event-stream', 'Content-Type: application/json']],
                ['streamSpeech', ['Content-Type: audio/mpeg', 'Content-Type: text/event-stream']],
            ] as [$method, $headers]) {
                $ambiguousResponse = new MockResponse(["data: ignored\n\n"], [
                    'http_code' => 200, 'response_headers' => $headers,
                ]);
                $lastResponse = null;
                $transport = $this->trackingClient($ambiguousResponse, $lastResponse);
                $ambiguousClient = new $clientClass($transport, 'https://api.example.test');
                try {
                    $ambiguousClient->$method();
                    self::fail('Multiple Content-Type values must not select a response representation.');
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString('Multiple response Content-Type', $exception->getMessage());
                    self::assertInstanceOf(ResponseInterface::class, $lastResponse);
                    self::assertTrue($lastResponse->getInfo('canceled'));
                }
            }
            foreach ([[], ['Content-Type: text/plain'], ['Content-Type: application/problem+json']] as $headers) {
                $invalidResponse = new MockResponse([new RuntimeException('The response body must not be read.')], [
                    'http_code' => 200, 'response_headers' => $headers,
                ]);
                $lastResponse = null;
                $transport = $this->trackingClient($invalidResponse, $lastResponse);
                $invalidClient = new $clientClass($transport, 'https://api.example.test');
                try {
                    $invalidClient->streamEventsOrSnapshot();
                    self::fail('An undeclared or absent Content-Type must not select a response representation.');
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString('declared response Content-Type', $exception->getMessage());
                    self::assertInstanceOf(ResponseInterface::class, $lastResponse);
                    self::assertTrue($lastResponse->getInfo('canceled'));
                }
            }

            $alternativeClient = new $clientClass(new MockHttpClient([
                new MockResponse('{"id":"snapshot-1","cursor":"next"}', [
                    'http_code' => 200,
                    'response_headers' => ['Content-Type: application/json; charset=utf-8'],
                ]),
                new MockResponse(["event: update\ndata: streamed\n\n"], [
                    'http_code' => 200,
                    'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse("\x00\xFFaudio", [
                    'http_code' => 200,
                    'response_headers' => ['Content-Type: audio/mpeg'],
                ]),
                new MockResponse(["data: speech\n\n"], [
                    'http_code' => 200,
                    'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse('unexpected', [
                    'http_code' => 200,
                    'response_headers' => ['Content-Type: text/plain'],
                ]),
            ]), 'https://api.example.test');
            $snapshot = $alternativeClient->streamEventsOrSnapshot();
            self::assertInstanceOf($namespace . '\\Model\\Response', $snapshot->body);
            self::assertSame('snapshot-1', $snapshot->body->id);
            self::assertSame('next', $snapshot->body->cursor);
            $events = iterator_to_array($alternativeClient->streamEventsOrSnapshot()->body, false);
            self::assertCount(1, $events);
            self::assertSame('streamed', $events[0]->data);
            self::assertSame("\x00\xFFaudio", $alternativeClient->streamSpeech()->body);
            $events = iterator_to_array($alternativeClient->streamSpeech()->body, false);
            self::assertCount(1, $events);
            self::assertSame('speech', $events[0]->data);
            try {
                $alternativeClient->streamEventsOrSnapshot();
                self::fail('An undeclared response content type must be rejected.');
            } catch (UnexpectedValueException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }

            $failedStream = new MockResponse([
                "data: partial\n\n",
                new RuntimeException('simulated stream failure'),
            ], ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']]);
            $failedClient = new $clientClass(
                new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => $failedStream),
                'https://api.example.test',
            );
            $failedResponse = $failedClient->streamEvents();
            $iterator = $failedResponse->body->getIterator();
            $iterator->rewind();
            self::assertSame('partial', $iterator->current()->data);
            try {
                $iterator->next();
                self::fail('Transport failures after partial output must be surfaced.');
            } catch (TransportExceptionInterface $exception) {
                self::assertStringContainsString('simulated stream failure', $exception->getMessage());
            }

            $cancelledStream = new MockResponse(["data: first\n\n", "data: later\n\n"], [
                'http_code' => 200,
                'response_headers' => ['Content-Type: text/event-stream'],
            ]);
            $cancelledClient = new $clientClass(
                new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => $cancelledStream),
                'https://api.example.test',
            );
            $cancelledResponse = $cancelledClient->streamEvents();
            $cancelledIterator = $cancelledResponse->body->getIterator();
            $cancelledIterator->rewind();
            self::assertSame('first', $cancelledIterator->current()->data);
            $cancelledResponse->body->cancel();
            $cancelledIterator->next();
            self::assertFalse($cancelledIterator->valid());
            $unstartedClient = new $clientClass(new MockHttpClient(new MockResponse(
                ["data: never\n\n"],
                ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']],
            )), 'https://api.example.test');
            $cancelledBeforeIteration = $unstartedClient->streamEvents()->body;
            $unstartedIterator = $cancelledBeforeIteration->getIterator();
            $cancelledBeforeIteration->cancel();
            self::assertSame([], iterator_to_array($unstartedIterator));

            $framingClient = new $clientClass(new MockHttpClient([
                new MockResponse(["data: mixed-case\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: Text/Event-Stream; charset=UTF-8'],
                ]),
                new MockResponse(["data: complete\n\ndata: incomplete"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse(["data: incomplete\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse(["event: a\0b\nid: 42\nretry: 0001500\ndata: first\r\r", "id: bad\0id\nretry: " . PHP_INT_MAX . "0\ndata: second\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse(["data: \xFF\xE0\x80\x80\xE2\x82", "X\xF0\x9F\x92\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse(['retry: ' . PHP_INT_MAX . "\ndata: max\n\nretry: 0000\ndata: zero\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
            ]), 'https://api.example.test');
            $framed = iterator_to_array($framingClient->streamEvents()->body, false);
            self::assertCount(1, $framed);
            self::assertSame('mixed-case', $framed[0]->data);
            $framed = iterator_to_array($framingClient->streamEvents()->body, false);
            self::assertCount(1, $framed);
            self::assertSame('complete', $framed[0]->data);
            self::assertSame([], iterator_to_array($framingClient->streamEvents()->body, false));
            $framed = iterator_to_array($framingClient->streamEvents()->body, false);
            self::assertCount(2, $framed);
            self::assertSame("a\0b", $framed[0]->event);
            self::assertSame('42', $framed[1]->id);
            self::assertSame(1500, $framed[0]->retry);
            self::assertSame(1500, $framed[1]->retry);
            $framed = iterator_to_array($framingClient->streamEvents()->body, false);
            self::assertCount(1, $framed);
            self::assertSame("\u{FFFD}\u{FFFD}\u{FFFD}\u{FFFD}\u{FFFD}X\u{FFFD}", $framed[0]->data);
            $framed = iterator_to_array($framingClient->streamEvents()->body, false);
            self::assertCount(2, $framed);
            self::assertSame(PHP_INT_MAX, $framed[0]->retry);
            self::assertSame(0, $framed[1]->retry);

            $utf8Client = new $clientClass(
                new MockHttpClient(static fn (string $method, string $url, array $options): MockResponse => new MockResponse([
                    "\xEF",
                    "\xBB",
                    "\xBFda",
                    "ta: caf\xC3",
                    "\xA9\n\n",
                ], ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']])),
                'https://api.example.test',
            );

            $utf8Response = $utf8Client->streamEvents();
            $events = iterator_to_array($utf8Response->body, false);
            self::assertCount(1, $events);
            self::assertSame("caf\u{00E9}", $events[0]->data);

            $atLimit = str_repeat('a', self::MAX_EVENT_BYTES);
            $half = intdiv(self::MAX_EVENT_BYTES, 2);
            $boundedClient = new $clientClass(new MockHttpClient([
                new MockResponse(['data: ' . substr($atLimit, 0, $half) . "\ndata: " . substr($atLimit, $half, -1) . "\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse(['data: ' . substr($atLimit, 0, $half) . "\ndata: " . substr($atLimit, $half) . "\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
                new MockResponse(['data: ' . $atLimit . "a\n\n"], [
                    'http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream'],
                ]),
            ]), 'https://api.example.test');
            $events = iterator_to_array($boundedClient->streamEvents()->body, false);
            self::assertCount(1, $events);
            self::assertSame(substr($atLimit, 0, $half) . "\n" . substr($atLimit, $half, -1), $events[0]->data);
            foreach (['data exceeds', 'line exceeds'] as $message) {
                try {
                    iterator_to_array($boundedClient->streamEvents()->body, false);
                    self::fail('Oversized server-sent events must be rejected.');
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString($message, $exception->getMessage());
                }
            }
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

    public function testTypedSymfonyServerEmitsEventsAsAStreamedResponse(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\ServerSentEventServer' . bin2hex(random_bytes(6));
        $prefix = $namespace . '\\';
        $root = $this->generatedCodeOutputDir;
        $loader = static function (string $class) use ($prefix, $root): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $path = $root . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        };
        spl_autoload_register($loader);

        try {
            $config = new GeneratorConfig();
            $config->specFile = __DIR__ . '/../Fixtures/server-sent-events.yaml';
            $config->outputDir = $root;
            $config->modelNamespace = $namespace . '\\Model';
            $config->apiNamespace = $namespace . '\\Api';
            $config->apiOutputDir = 'Api';
            $config->generationTarget = GenerationTarget::Server;
            $config->frameworkTarget = FrameworkTarget::Symfony;
            $config->typedResponses = true;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate($config, dirname(__DIR__, 2));
            $this->assertAllGeneratedFilesLint($root);

            $controllerClass = $namespace . '\\Api\\EventsApiController';
            $testClass = 'StreamingEventsController' . bin2hex(random_bytes(4));
            eval(sprintf(
                'namespace %s\\Api;
                final class %s extends \\%s {
                    public array $headers = [];
                    public int $yielded = 0;
                    public mixed $alternativeBody = null;
                    public array $alternativeHeaders = [];
                    public function streamEvents(): \\%s {
                        $controller = $this;
                        $events = (static function () use ($controller): \\Generator {
                            yield new \\%s("update", "first\\nsecond", "42", 1500);
                            ++$controller->yielded;
                            yield new \\%s("message", "final");
                        })();
                        return new \\%s(200, $events, $this->headers);
                    }
                    public function streamEventsOrSnapshot(): \\%s {
                        return new \\%s(200, $this->alternativeBody, $this->alternativeHeaders);
                    }
                    public function streamSpeech(): \\%s {
                        return new \\%s(200, $this->alternativeBody, $this->alternativeHeaders);
                    }
                }',
                $namespace,
                $testClass,
                $controllerClass,
                $namespace . '\\Api\\ApiResponse',
                $namespace . '\\Api\\ServerSentEvent',
                $namespace . '\\Api\\ServerSentEvent',
                $namespace . '\\Api\\ApiResponse',
                $namespace . '\\Api\\ApiResponse',
                $namespace . '\\Api\\ApiResponse',
                $namespace . '\\Api\\ApiResponse',
                $namespace . '\\Api\\ApiResponse',
            ));

            $controller = new ($namespace . '\\Api\\' . $testClass)();
            $response = $controller->streamEventsAction(Request::create('/events'));
            self::assertInstanceOf(StreamedResponse::class, $response);
            self::assertSame('text/event-stream', $response->headers->get('Content-Type'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(0, $controller->yielded);

            ob_start();
            ob_start();
            $response->sendContent();
            ob_end_clean();
            $body = ob_get_clean();
            self::assertSame(1, $controller->yielded);
            self::assertSame(
                "event: update\nid: 42\nretry: 1500\ndata: first\ndata: second\n\ndata: final\n\n",
                $body,
            );

            $eventClass = $namespace . '\\Api\\ServerSentEvent';
            $encoderClass = $namespace . '\\Api\\ServerSentEventEncoder';
            self::assertSame(
                "event: a\0b\nid: \nretry: 0\ndata: caf\u{00E9}\n\n",
                $encoderClass::encode(new $eventClass("a\0b", "caf\u{00E9}", '', 0)),
            );
            foreach ([
                new $eventClass("invalid\xFF", 'data'),
                new $eventClass('message', 'data', "invalid\xFF"),
                new $eventClass('message', "invalid\xFF"),
            ] as $invalidEvent) {
                try {
                    $encoderClass::encode($invalidEvent);
                    self::fail('Invalid UTF-8 must not be emitted as an event stream.');
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString('server-sent event', strtolower($exception->getMessage()));
                }

            }

            $controller->headers = ['Content-Type' => 'application/json'];
            try {
                $controller->streamEventsAction(Request::create('/events'));
                self::fail('A streaming response must reject a non-SSE Content-Type.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('incompatible Content-Type', $exception->getMessage());
            }

            foreach ([[], [123], [1 => 'text/event-stream'], ['text/event-stream', 'text/event-stream']] as $invalidContentType) {
                $controller->headers = ['Content-Type' => $invalidContentType];
                try {
                    $controller->streamEventsAction(Request::create('/events'));
                    self::fail('A streaming response must reject malformed Content-Type values.');
                } catch (UnexpectedValueException $exception) {
                    self::assertStringContainsString('invalid Content-Type', $exception->getMessage());
                }
            }

            $controller->alternativeBody = (static function () use ($namespace): Generator {
                yield new ($namespace . '\\Api\\ServerSentEvent')('update', 'live');
            })();
            $controller->alternativeHeaders = ['Content-Type' => 'text/event-stream', 'X-Stream' => 'live'];
            $streamAlternative = $controller->streamEventsOrSnapshotAction(Request::create('/events-or-snapshot'));
            self::assertInstanceOf(StreamedResponse::class, $streamAlternative);
            self::assertSame('live', $streamAlternative->headers->get('X-Stream'));
            ob_start();
            ob_start();
            $streamAlternative->sendContent();
            ob_end_clean();
            self::assertSame("event: update\ndata: live\n\n", ob_get_clean());

            $responseModelClass = $namespace . '\\Model\\Response';
            $controller->alternativeBody = $responseModelClass::fromArray(['id' => 'snapshot-1', 'cursor' => 'cursor-1']);
            $controller->alternativeHeaders = ['Content-Type' => 'application/json'];
            $jsonAlternative = $controller->streamEventsOrSnapshotAction(Request::create('/events-or-snapshot'));
            self::assertNotInstanceOf(StreamedResponse::class, $jsonAlternative);
            self::assertSame('application/json', $jsonAlternative->headers->get('Content-Type'));
            self::assertSame('{"id":"snapshot-1","cursor":"cursor-1"}', $jsonAlternative->getContent());

            $controller->alternativeBody = "\x00audio bytes";
            $controller->alternativeHeaders = ['Content-Type' => 'audio/mpeg'];
            $audioResponse = $controller->streamSpeechAction(Request::create('/speech', 'POST'));
            self::assertSame(200, $audioResponse->getStatusCode());
            self::assertSame('audio/mpeg', $audioResponse->headers->get('Content-Type'));
            self::assertSame("\x00audio bytes", $audioResponse->getContent());

            $controller->alternativeBody = (static function () use ($namespace): Generator {
                yield new ($namespace . '\\Api\\ServerSentEvent')('audio', '{"data":"chunk"}');
            })();
            $controller->alternativeHeaders = ['Content-Type' => 'text/event-stream'];
            $audioStream = $controller->streamSpeechAction(Request::create('/speech', 'POST'));
            self::assertInstanceOf(StreamedResponse::class, $audioStream);
            ob_start();
            ob_start();
            $audioStream->sendContent();
            ob_end_clean();
            self::assertSame("event: audio\ndata: {\"data\":\"chunk\"}\n\n", ob_get_clean());
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

    private function trackingClient(MockResponse $response, ?ResponseInterface &$lastResponse): MockHttpClient
    {
        return new class ($response, $lastResponse) extends MockHttpClient {
            private ?ResponseInterface $lastResponse;

            public function __construct(MockResponse $response, ?ResponseInterface &$lastResponse)
            {
                parent::__construct($response);
                $this->lastResponse = &$lastResponse;
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->lastResponse = parent::request($method, $url, $options);
            }
        };
    }
}
