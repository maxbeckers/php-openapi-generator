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

final class SymfonyRoundTripTest extends TestCase
{
    use GeneratedCodeTestSupport;

    public function testMarkdownClientAndControllerExchangeRawBodyStatusAndHeaders(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\SymfonyRoundTrip' . bin2hex(random_bytes(6));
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
            $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
            foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
                $side = ucfirst($target->value);
                $config = new GeneratorConfig();
                $config->specFile = __DIR__ . '/../Fixtures/github-markdown-typed.yaml';
                $config->outputDir = $root . DIRECTORY_SEPARATOR . $side;
                $config->modelNamespace = $namespace . '\\' . $side . '\\Model';
                $config->apiNamespace = $namespace . '\\' . $side . '\\Api';
                $config->apiOutputDir = 'Api';
                $config->generationTarget = $target;
                $config->frameworkTarget = FrameworkTarget::Symfony;
                $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
                $config->validationStrategy = ValidationStrategy::NativeMethod;
                $config->typedResponses = true;
                $service->generate($config, dirname(__DIR__, 2));
            }

            $controllerClass = $namespace . '\\Server\\Api\\MarkdownApiController';
            $responseClass = $namespace . '\\Server\\Api\\ApiResponse';
            $testController = $namespace . '\\Server\\Api\\RoundTripController';
            eval(sprintf(
                'namespace %s\\Server\\Api; final class RoundTripController extends \\%s {
                    public ?string $received = null;
                    public int $status = 200;
                    public function renderRaw(?string $body = null): \\%s {
                        $this->received = $body;
                        return $this->status === 304
                            ? new \\%s(304, null, ["ETag" => \'"abc"\'])
                            : new \\%s(200, "<p>Hello</p>", ["X-CommonMarker-Version" => "1"]);
                    }
                }',
                $namespace,
                $controllerClass,
                $responseClass,
                $responseClass,
                $responseClass,
            ));
            $controller = new $testController();
            $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller): MockResponse {
                $headers = [];
                foreach ($options['normalized_headers'] as $name => $values) {
                    $key = strtoupper(str_replace('-', '_', $name));
                    $headers[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = substr($values[0], strlen($name) + 2);
                }
                $request = Request::create($url, $method, server: $headers, content: $options['body']);
                $response = $controller->renderRawAction($request);
                $responseHeaders = [];
                foreach ($response->headers->all() as $name => $values) {
                    foreach ($values as $value) {
                        $responseHeaders[] = $name . ': ' . $value;
                    }
                }

                return new MockResponse($response->getContent(), [
                    'http_code' => $response->getStatusCode(),
                    'response_headers' => $responseHeaders,
                ]);
            });
            $clientClass = $namespace . '\\Client\\Api\\MarkdownApiClient';
            $client = new $clientClass($httpClient, 'https://example.test');
            $response = $client->renderRaw('text/x-markdown', "Hello\nworld");
            self::assertSame("Hello\nworld", $controller->received);
            self::assertSame(200, $response->statusCode);
            self::assertSame('<p>Hello</p>', $response->body);
            self::assertSame('1', $response->headers['x-commonmarker-version'][0]);

            $controller->status = 304;
            $response = $client->renderRaw('text/plain', 'Hello');
            self::assertSame(304, $response->statusCode);
            self::assertNull($response->body);
            self::assertSame('"abc"', $response->headers['etag'][0]);
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }
}
