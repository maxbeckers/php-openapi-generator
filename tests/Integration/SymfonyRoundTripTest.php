<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\EnumUnknownDefault;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use InvalidArgumentException;
use UnexpectedValueException;
use stdClass;

final class SymfonyRoundTripTest extends TestCase
{
    use GeneratedCodeTestSupport;

    public function testRawMultipartScalarArraysRoundTripThroughSymfony(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\RawScalarRoundTrip' . bin2hex(random_bytes(6));
        $prefix = $namespace . '\\';
        $root = $this->generatedCodeOutputDir;
        $loader = static function (string $class) use ($prefix, $root): void {
            if (str_starts_with($class, $prefix)) {
                $path = $root . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require $path;
                }
            }
        };
        spl_autoload_register($loader);
        try {
            $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
            foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
                $side = ucfirst($target->value);
                $config = new GeneratorConfig();
                $config->specFile = __DIR__ . '/../Fixtures/multipart-repeated-scalars.yaml';
                $config->outputDir = $root . DIRECTORY_SEPARATOR . $side;
                $config->modelNamespace = $namespace . '\\' . $side . '\\Model';
                $config->apiNamespace = $namespace . '\\' . $side . '\\Api';
                $config->apiOutputDir = 'Api';
                $config->generationTarget = $target;
                $config->frameworkTarget = FrameworkTarget::Symfony;
                $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
                $config->symfonyRawMultipart = true;
                $config->assumeJsonMultipartNullableUnions = true;
                $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
                $config->validationStrategy = ValidationStrategy::NativeMethod;
                $config->validateServerRequest = true;
                $config->validateClientRequest = true;
                $service->generate($config, dirname(__DIR__, 2));
            }
            eval(sprintf(
                'namespace %s\\Server\\Api; final class RawScalarController extends AudioApiController {
                    public array $requests = [];
                    public function transcribe(\\%s\\Server\\Model\\Transcription $body): void {
                        $this->requests[] = $body->toRequestArray();
                    }
                }',
                $namespace,
                $namespace,
            ));
            $controllerClass = $namespace . '\\Server\\Api\\RawScalarController';
            $controller = new $controllerClass();
            $bodies = [];
            $contentTypes = [];
            $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller, &$bodies, &$contentTypes): MockResponse {
                $contentType = '';
                foreach ($options['headers'] as $header) {
                    if (stripos($header, 'content-type:') === 0) {
                        $contentType = trim(substr($header, strlen('content-type:')));
                    }
                }
                $bodies[] = $options['body'];
                $contentTypes[] = $contentType;
                $response = $controller->transcribeAction(Request::create(
                    $url,
                    $method,
                    [],
                    [],
                    [],
                    ['CONTENT_TYPE' => $contentType],
                    $options['body'],
                ));

                return new MockResponse($response->getContent(), ['http_code' => $response->getStatusCode()]);
            });
            $clientClass = $namespace . '\\Client\\Api\\AudioApiClient';
            $modelClass = $namespace . '\\Client\\Model\\Transcription';
            $client = new $clientClass($httpClient, 'https://api.example.test');
            $cases = [
                ['file' => "\x00\xFFaudio"],
                ['file' => 'audio', 'languages' => ['en'], 'keywords' => ['one', 'two'], 'granularities' => ['segment', 'word'], 'weights' => [0, 3]],
                ['file' => 'audio', 'chunking_strategy' => null],
                ['file' => 'audio', 'chunking_strategy' => 'auto'],
                ['file' => 'audio', 'chunking_strategy' => ['type' => 'server_vad', 'threshold' => 0.5]],
            ];
            foreach ($cases as $case) {
                $client->transcribe($modelClass::fromRequestArray($case));
            }
            self::assertSame($cases, $controller->requests);
            foreach ([1, 2, 3, 4] as $index) {
                self::assertSame(
                    $cases[$index],
                    $this->sendRawMultipartThroughPhp($namespace, $root, $contentTypes[$index], $bodies[$index]),
                );
            }
            self::assertSame(2, substr_count($bodies[1], 'name="keywords"'));
            self::assertStringNotContainsString('name="keywords[]"', $bodies[1]);
            self::assertStringNotContainsString('name="granularities"', $bodies[0]);
            try {
                $client->transcribe($modelClass::fromRequestArray(['file' => 'audio', 'keywords' => []]));
                self::fail('An unrepresentable empty list was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('non-empty list', $exception->getMessage());
            }
            self::assertCount(5, $bodies);
            foreach ([2 => 'null', 3 => '"auto"', 4 => '{"type":"server_vad","threshold":0.5}'] as $index => $wire) {
                self::assertStringContainsString("name=\"chunking_strategy\"\r\nContent-Type: application/json\r\n\r\n{$wire}\r\n", $bodies[$index]);
            }
            foreach (['other', ['type' => 'invalid'], []] as $invalid) {
                try {
                    $client->transcribe($modelClass::fromRequestArray(['file' => 'audio', 'chunking_strategy' => $invalid]));
                    self::fail('Invalid chunking strategy was accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            foreach ([
                str_replace('name="keywords"', 'name="keywords[]"', $bodies[1]),
                str_replace('name="weights"', 'name="weights[]"', $bodies[1]),
            ] as $invalidBody) {
                try {
                    $controller->transcribeAction(Request::create(
                        '/transcriptions',
                        'POST',
                        [],
                        [],
                        [],
                        ['CONTENT_TYPE' => $contentTypes[1]],
                        $invalidBody,
                    ));
                    self::fail('Unexpected bracketed multipart array was accepted.');
                } catch (BadRequestHttpException $exception) {
                    self::assertStringContainsString('array field', $exception->getMessage());
                }
            }
            foreach (['[]', '1', 'auto', '"invalid"', '{"type":"invalid"}'] as $invalidWire) {
                $invalidBody = str_replace(
                    "name=\"chunking_strategy\"\r\nContent-Type: application/json\r\n\r\n\"auto\"\r\n",
                    "name=\"chunking_strategy\"\r\nContent-Type: application/json\r\n\r\n{$invalidWire}\r\n",
                    $bodies[3],
                );
                try {
                    $controller->transcribeAction(Request::create(
                        '/transcriptions',
                        'POST',
                        [],
                        [],
                        [],
                        ['CONTENT_TYPE' => $contentTypes[3]],
                        $invalidBody,
                    ));
                    self::fail('Invalid JSON chunking strategy was accepted.');
                } catch (BadRequestHttpException|\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            self::assertSame($cases, $controller->requests);
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

    public function testImageReferenceAndRepeatedFileMediaSelectionRoundTrip(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\ImageSelectionRoundTrip' . bin2hex(random_bytes(6));
        $prefix = $namespace . '\\';
        $root = $this->generatedCodeOutputDir;
        $loader = static function (string $class) use ($prefix, $root): void {
            if (str_starts_with($class, $prefix)) {
                $path = $root . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require $path;
                }
            }
        };
        spl_autoload_register($loader);
        try {
            $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
            foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
                $side = ucfirst($target->value);
                $config = new GeneratorConfig();
                $config->specFile = __DIR__ . '/../Fixtures/multipart-image-reference-selection.yaml';
                $config->outputDir = $root . DIRECTORY_SEPARATOR . $side;
                $config->modelNamespace = $namespace . '\\' . $side . '\\Model';
                $config->apiNamespace = $namespace . '\\' . $side . '\\Api';
                $config->apiOutputDir = 'Api';
                $config->generationTarget = $target;
                $config->frameworkTarget = FrameworkTarget::Symfony;
                $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
                $config->symfonyRawMultipart = true;
                $config->assumeBracketedMultipartObjects = true;
                $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
                $config->validationStrategy = ValidationStrategy::NativeMethod;
                $config->validateServerRequest = true;
                $config->validateClientRequest = true;
                $config->enumUnknownDefault = EnumUnknownDefault::Throw;
                $service->generate($config, dirname(__DIR__, 2));
            }
            eval(sprintf(
                'namespace %s\\Server\\Api; final class SelectionController extends ImagesApiController {
                    public array $requests = [];
                    public function editImages(\\%s\\Server\\Model\\ImageEditUpload|\\%s\\Server\\Model\\ImageEditJson $body): void {
                        $this->requests[] = $body->toRequestArray();
                    }
                }',
                $namespace,
                $namespace,
                $namespace,
            ));
            $controllerClass = $namespace . '\\Server\\Api\\SelectionController';
            $controller = new $controllerClass();
            $wires = [];
            $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller, &$wires): MockResponse {
                $contentType = '';
                foreach ($options['headers'] as $header) {
                    if (stripos($header, 'content-type:') === 0) {
                        $contentType = trim(substr($header, strlen('content-type:')));
                    }
                }
                $wires[] = [$contentType, $options['body']];
                $response = $controller->editImagesAction(Request::create(
                    $url,
                    $method,
                    [],
                    [],
                    [],
                    ['CONTENT_TYPE' => $contentType],
                    $options['body'],
                ));

                return new MockResponse($response->getContent(), ['http_code' => $response->getStatusCode()]);
            });
            $clientClass = $namespace . '\\Client\\Api\\ImagesApiClient';
            $jsonClass = $namespace . '\\Client\\Model\\ImageEditJson';
            $uploadClass = $namespace . '\\Client\\Model\\ImageEditUpload';
            $client = new $clientClass($httpClient, 'https://api.example.test');
            $json = [
                'images' => [['file_id' => 'file-123'], ['image_url' => 'https://example.test/a.png']],
                'prompt' => 'edit',
                'svg' => ['model' => 'author', 'reasoning' => ['effort' => 'high']],
                'count' => 3,
                'size' => null,
                'safety_identifier' => null,
                'partial_images' => 3,
            ];
            $upload = ['image' => ["\x00\xFFfirst", "\x00\xFFsecond"], 'prompt' => 'edit'];
            $client->editImages('application/json', $jsonClass::fromRequestArray($json));
            $client->editImages('multipart/form-data', $uploadClass::fromRequestArray($upload));
            self::assertEquals([$json, $upload], $controller->requests);
            self::assertEquals($json, json_decode($wires[0][1], true, 512, JSON_THROW_ON_ERROR));
            self::assertSame(2, substr_count($wires[1][1], 'Content-Disposition: form-data; name="image"'));
            $httpUpload = ['image' => ['first', 'second'], 'prompt' => 'edit'];
            $client->editImages('multipart/form-data', $uploadClass::fromRequestArray($httpUpload));
            self::assertEquals($httpUpload, $this->sendRawMultipartThroughPhp(
                $namespace,
                $root,
                $wires[2][0],
                $wires[2][1],
                'image-selection-router.php',
                '/edits',
            ));
            self::assertEquals($json, $this->sendRawMultipartThroughPhp(
                $namespace,
                $root,
                $wires[0][0],
                $wires[0][1],
                'image-selection-router.php',
                '/edits',
            ));
            $singleUpload = ['image' => 'one', 'prompt' => 'edit'];
            $client->editImages('multipart/form-data', $uploadClass::fromRequestArray($singleUpload));
            self::assertEquals($singleUpload, $this->sendRawMultipartThroughPhp(
                $namespace,
                $root,
                $wires[3][0],
                $wires[3][1],
                'image-selection-router.php',
                '/edits',
            ));
            foreach ([
                ['images' => [['file_id' => 'x']], 'prompt' => 'edit', 'svg' => null, 'partial_images' => null],
                ['images' => [['file_id' => 'x']], 'prompt' => 'edit', 'svg' => []],
                ['images' => [['file_id' => 'x']], 'prompt' => 'edit', 'svg' => ['reasoning' => []]],
            ] as $case) {
                $client->editImages('application/json', $jsonClass::fromRequestArray($case));
                self::assertEquals($case, $controller->requests[array_key_last($controller->requests)]);
            }
            self::assertStringContainsString('"svg":{}', $wires[5][1]);
            self::assertStringContainsString('"reasoning":{}', $wires[6][1]);
            $svgCases = [
                ['svg' => null],
                ['svg' => ['model' => 'author']],
                ['svg' => ['reasoning' => null]],
                ['svg' => ['model' => 'author', 'reasoning' => ['effort' => 'high']]],
            ];
            foreach ($svgCases as $svg) {
                $case = [...$singleUpload, ...$svg];
                $client->editImages('multipart/form-data', $uploadClass::fromRequestArray($case));
                $wire = $wires[array_key_last($wires)];
                self::assertEquals($case, $controller->requests[array_key_last($controller->requests)]);
                self::assertEquals($case, $this->sendRawMultipartThroughPhp(
                    $namespace,
                    $root,
                    $wire[0],
                    $wire[1],
                    'image-selection-router.php',
                    '/edits',
                ));
            }
            self::assertStringContainsString("name=\"svg\"\r\nContent-Type: application/json\r\n\r\nnull\r\n", $wires[7][1]);
            self::assertStringContainsString("name=\"svg[model]\"\r\nContent-Type: text/plain\r\n\r\nauthor\r\n", $wires[10][1]);
            self::assertStringContainsString("name=\"svg[reasoning][effort]\"\r\nContent-Type: text/plain\r\n\r\nhigh\r\n", $wires[10][1]);
            foreach ([['svg' => []], ['svg' => ['reasoning' => []]], ['svg' => ['unknown' => 'x']]] as $invalid) {
                try {
                    $client->editImages('multipart/form-data', $uploadClass::fromRequestArray([...$singleUpload, ...$invalid]));
                    self::fail('Unrepresentable multipart object was accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            preg_match('/boundary=([^;]+)$/', $wires[10][0], $boundary);
            self::assertArrayHasKey(1, $boundary);
            $closing = '--' . $boundary[1] . "--\r\n";
            foreach ([
                ['svg[model]', 'text/plain', 'duplicate'],
                ['svg', 'application/json', 'null'],
                ['svg[reasoning]', 'application/json', 'null'],
                ['svg[unknown]', 'text/plain', 'bad'],
                ['svg[model]', 'text/plain', ''],
            ] as [$name, $type, $value]) {
                $part = '--' . $boundary[1] . "\r\nContent-Disposition: form-data; name=\"{$name}\"\r\nContent-Type: {$type}\r\n\r\n{$value}\r\n";
                $invalidWire = str_replace($closing, $part . $closing, $wires[10][1]);
                try {
                    $controller->editImagesAction(Request::create(
                        '/edits',
                        'POST',
                        [],
                        [],
                        [],
                        ['CONTENT_TYPE' => $wires[10][0]],
                        $invalidWire,
                    ));
                    self::fail('Conflicting or unknown multipart object field was accepted.');
                } catch (BadRequestHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            preg_match('/boundary=([^;]+)$/', $wires[3][0], $baseBoundary);
            self::assertArrayHasKey(1, $baseBoundary);
            $baseClosing = '--' . $baseBoundary[1] . "--\r\n";
            $part = static fn (string $name, string $type, string $value, string $filename = ''): string => '--' . $baseBoundary[1] . "\r\nContent-Disposition: form-data; name=\"{$name}\"{$filename}\r\nContent-Type: {$type}\r\n\r\n{$value}\r\n";
            foreach ([
                $part('svg', 'application/json', 'null') . $part('svg[model]', 'text/plain', 'author'),
                $part('svg[reasoning]', 'application/json', 'null') . $part('svg[reasoning][effort]', 'text/plain', 'high'),
                $part('svg', 'application/json', '{}'),
                $part('svg', 'text/plain', 'null'),
                $part('svg[reasoning]', 'application/json', 'false'),
                $part('svg[model]', 'application/json', 'null'),
                $part('svg[reasoning][effort]', 'application/json', 'null'),
                $part('svg[reasoning][effort]', 'text/plain', 'invalid'),
                $part('svg[reasoning][unknown]', 'text/plain', 'x'),
                $part('svg[reasoning][effort][extra]', 'text/plain', 'x'),
                $part('svg[model]', 'text/plain', 'file', '; filename="test.txt"'),
            ] as $invalidParts) {
                $invalidWire = str_replace($baseClosing, $invalidParts . $baseClosing, $wires[3][1]);
                try {
                    $controller->editImagesAction(Request::create(
                        '/edits',
                        'POST',
                        [],
                        [],
                        [],
                        ['CONTENT_TYPE' => $wires[3][0]],
                        $invalidWire,
                    ));
                    self::fail('Invalid multipart object part was accepted.');
                } catch (BadRequestHttpException|\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            foreach ([
                ['application/json', $uploadClass::fromRequestArray($upload)],
                ['multipart/form-data', $jsonClass::fromRequestArray($json)],
            ] as [$media, $body]) {
                try {
                    $client->editImages($media, $body);
                    self::fail('Mismatched media and body accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            foreach ([
                '{"images":[{}],"prompt":"edit"}',
                '{"images":[{"file_id":"x","image_url":"https://example.test/a.png"}],"prompt":"edit"}',
                '{"images":[{"file_id":"x","extra":"y"}],"prompt":"edit"}',
                '{"images":[],"prompt":"edit"}',
                '{"images":[{"file_id":"x"}],"prompt":"edit","svg":{"model":""}}',
                '{"images":[{"file_id":"x"}],"prompt":"edit","count":11}',
                '{"images":[{"file_id":"x"}],"prompt":"edit","partial_images":4}',
                '{"images":[{"file_id":"x"}],"prompt":"edit","svg":{"reasoning":{"effort":"bad"}}}',
            ] as $invalid) {
                try {
                    $controller->editImagesAction(Request::create(
                        '/edits',
                        'POST',
                        [],
                        [],
                        [],
                        ['CONTENT_TYPE' => 'application/json'],
                        $invalid,
                    ));
                    self::fail('Invalid image reference accepted.');
                } catch (BadRequestHttpException|\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $exception) {
                    self::assertNotSame('', $exception->getMessage());
                }
            }
            self::assertCount(11, $controller->requests);
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

    public function testRawMultipartFileChoiceRoundTripsThroughSymfony(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\RawMultipartRoundTrip' . bin2hex(random_bytes(6));
        $prefix = $namespace . '\\';
        $root = $this->generatedCodeOutputDir;
        $loader = static function (string $class) use ($prefix, $root): void {
            if (str_starts_with($class, $prefix)) {
                $path = $root . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require $path;
                }
            }
        };
        spl_autoload_register($loader);
        try {
            $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
            foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
                $side = ucfirst($target->value);
                $config = new GeneratorConfig();
                $config->specFile = __DIR__ . '/../Fixtures/multipart-anyof-single-or-array-file.yaml';
                $config->outputDir = $root . DIRECTORY_SEPARATOR . $side;
                $config->modelNamespace = $namespace . '\\' . $side . '\\Model';
                $config->apiNamespace = $namespace . '\\' . $side . '\\Api';
                $config->apiOutputDir = 'Api';
                $config->generationTarget = $target;
                $config->frameworkTarget = FrameworkTarget::Symfony;
                $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
                $config->symfonyRawMultipart = true;
                $service->generate($config, dirname(__DIR__, 2));
            }
            eval(sprintf(
                'namespace %s\\Server\\Api; final class RawMultipartController extends ImagesApiController {
                    public array $requests = [];
                    public function editImages(\\%s\\Server\\Model\\ImageEdit $body): void {
                        $this->requests[] = $body->toRequestArray();
                    }
                }',
                $namespace,
                $namespace,
            ));
            $controllerClass = $namespace . '\\Server\\Api\\RawMultipartController';
            $controller = new $controllerClass();
            $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller): MockResponse {
                self::assertSame('POST', $method);
                $contentType = '';
                foreach ($options['headers'] as $header) {
                    if (stripos($header, 'content-type:') === 0) {
                        $contentType = trim(substr($header, strlen('content-type:')));
                    }
                }
                $response = $controller->editImagesAction(Request::create(
                    $url,
                    $method,
                    [],
                    [],
                    [],
                    ['CONTENT_TYPE' => $contentType],
                    $options['body'],
                ));

                return new MockResponse($response->getContent(), ['http_code' => $response->getStatusCode()]);
            });
            $clientClass = $namespace . '\\Client\\Api\\ImagesApiClient';
            $modelClass = $namespace . '\\Client\\Model\\ImageEdit';
            $client = new $clientClass($httpClient, 'https://api.example.test');
            $client->editImages($modelClass::fromRequestArray([
                'image' => ["\x00\xFFfirst", "\x00\xFFsecond"],
                'prompt' => 'edit',
            ]), ['image' => [
                ['filename' => 'first"quoted.png', 'contentType' => 'image/png'],
                ['filename' => 'second\\file.webp', 'contentType' => 'image/webp'],
            ]]);
            self::assertSame([
                ['image' => ["\x00\xFFfirst", "\x00\xFFsecond"], 'prompt' => 'edit'],
            ], $controller->requests);
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

    public function testGitHubContentsRepresentationsRoundTripThroughSymfony(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\GithubContentsRoundTrip' . bin2hex(random_bytes(6));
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
                $config->specFile = __DIR__ . '/../Fixtures/github-contents-round-trip.yaml';
                $config->outputDir = $root . DIRECTORY_SEPARATOR . $side;
                $config->modelNamespace = $namespace . '\\' . $side . '\\Model';
                $config->apiNamespace = $namespace . '\\' . $side . '\\Api';
                $config->apiOutputDir = 'Api';
                $config->generationTarget = $target;
                $config->frameworkTarget = FrameworkTarget::Symfony;
                $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
                $config->validationStrategy = ValidationStrategy::NativeMethod;
                $config->autoEnableSymfonyCompatibility = true;
                $service->generate($config, dirname(__DIR__, 2));
            }

            $serverApi = $namespace . '\\Server\\Api\\';
            $controllerClass = $serverApi . 'GitHubApiController';
            $responseClass = $serverApi . 'ApiResponse';
            $testController = $serverApi . 'RoundTripController';
            eval(sprintf(
                'namespace %s\\Server\\Api; final class RoundTripController extends \\%s {
                    public mixed $body = null;
                    public mixed $commitBody = null;
                    public mixed $starsBody = null;
                    public string $contentType = "application/json";
                    public function getContents(string $owner, string $repo, string $path): \\%s {
                        return new \\%s(200, $this->body, ["Content-Type" => $this->contentType, "X-Trace" => $path]);
                    }
                    public function getCommit(string $owner, string $repo, string $ref): \\%s {
                        return new \\%s(200, $this->commitBody, ["Content-Type" => $this->contentType, "X-Trace" => $ref]);
                    }
                    public function listStarredRepositories(): \\%s {
                        return new \\%s(200, $this->starsBody, ["Content-Type" => $this->contentType, "Link" => "<https://api.github.test/user/starred?page=2>; rel=\\"next\\""]);
                    }
                }',
                $namespace,
                $controllerClass,
                $responseClass,
                $responseClass,
                $responseClass,
                $responseClass,
                $responseClass,
                $responseClass,
            ));

            $controller = new $testController();
            $serverModelNamespace = $namespace . '\\Server\\Model\\';
            $clientModelNamespace = $namespace . '\\Client\\Model\\';
            $unionName = 'GetContentsResponse200ApplicationJson';
            $union = $serverModelNamespace . $unionName;
            $controller->body = $union::fromResponseArray([[
                'name' => 'README.md',
                'metadata' => ['empty' => (object) [], 'list' => []],
            ]]);
            $httpClient = new MockHttpClient(static function (string $method, string $url) use ($controller): MockResponse {
                $path = (string) parse_url($url, PHP_URL_PATH);
                self::assertSame('GET', $method);
                $request = Request::create($url, $method);
                if (preg_match('~^/repos/([^/]+)/([^/]+)/contents/(.+)$~', $path, $matches) === 1) {
                    $request->attributes->set('owner', $matches[1]);
                    $request->attributes->set('repo', $matches[2]);
                    $request->attributes->set('path', rawurldecode($matches[3]));
                    $response = $controller->getContentsAction($request);
                } elseif (preg_match('~^/repos/([^/]+)/([^/]+)/commits/([^/]+)$~', $path, $matches) === 1) {
                    $request->attributes->set('owner', $matches[1]);
                    $request->attributes->set('repo', $matches[2]);
                    $request->attributes->set('ref', rawurldecode($matches[3]));
                    $response = $controller->getCommitAction($request);
                } elseif ($path === '/user/starred') {
                    $response = $controller->listStarredRepositoriesAction($request);
                } else {
                    throw new UnexpectedValueException('Unexpected test route: ' . $path);
                }
                $headers = [];
                foreach ($response->headers->all() as $name => $values) {
                    foreach ($values as $value) {
                        $headers[] = $name . ': ' . $value;
                    }
                }

                return new MockResponse($response->getContent(), [
                    'http_code' => $response->getStatusCode(),
                    'response_headers' => $headers,
                ]);
            });
            $clientClass = $namespace . '\\Client\\Api\\GitHubApiClient';
            $client = new $clientClass($httpClient, 'https://api.github.test');

            $directory = $client->getContents('octocat', 'hello-world', 'docs/README.md');
            self::assertSame(200, $directory->statusCode);
            self::assertSame('docs/README.md', $directory->headers['x-trace'][0]);
            self::assertSame(
                [['name' => 'README.md', 'metadata' => ['empty' => [], 'list' => []]]],
                $directory->body->data,
            );
            self::assertSame(
                '[{"name":"README.md","metadata":{"empty":{},"list":[]}}]',
                json_encode($directory->body->toResponseJsonValue(), JSON_THROW_ON_ERROR),
            );

            $controller->body = $union::fromResponseArray(['type' => 'file', 'name' => 'README.md']);
            $file = $client->getContents('octocat', 'hello-world', 'README.md');
            self::assertSame(['type' => 'file', 'name' => 'README.md'], $file->body->data);

            $controller->body = ($serverModelNamespace . 'ContentTree')::fromArray(['sha' => 'tree-sha']);
            $controller->contentType = 'application/vnd.github.object';
            $tree = $client->getContents('octocat', 'hello-world', 'README.md');
            self::assertSame('tree-sha', $tree->body->sha);
            self::assertSame('application/vnd.github.object', $tree->headers['content-type'][0]);

            $serverModels = $namespace . '\\Server\\Model\\';
            $commit = $serverModels . 'Commit';
            $controller->contentType = 'application/json';
            $controller->commitBody = $commit::fromArray(['id' => 'commit-1']);
            $commitResponse = $client->getCommit('octocat', 'hello-world', 'main');
            self::assertSame('commit-1', $commitResponse->body->id);

            foreach ([
                ['application/vnd.github.diff', "diff --git a/file\x00\xFF"],
                ['application/vnd.github.patch', '--- a/file'],
            ] as [$contentType, $rawBody]) {
                $controller->contentType = $contentType;
                $controller->commitBody = $rawBody;
                $rawResponse = $client->getCommit('octocat', 'hello-world', 'main');
                self::assertSame($rawBody, $rawResponse->body);
                self::assertSame('main', $rawResponse->headers['x-trace'][0]);
            }

            $repository = $serverModels . 'Repository';
            $starredRepository = $serverModels . 'StarredRepository';
            $controller->contentType = 'application/json';
            $controller->starsBody = [$repository::fromArray(['id' => 7, 'name' => 'hello-world'])];
            $repositories = $client->listStarredRepositories();
            self::assertInstanceOf($namespace . '\\Client\\Model\\Repository', $repositories->body[0]);
            self::assertSame(7, $repositories->body[0]->id);

            $controller->contentType = 'application/vnd.github.v3.star+json';
            $controller->starsBody = [$starredRepository::fromArray([
                'starred_at' => '2026-11-27T09:00:00Z',
                'repo' => ['id' => 7, 'name' => 'hello-world'],
            ])];
            $starred = $client->listStarredRepositories();
            self::assertInstanceOf($namespace . '\\Client\\Model\\StarredRepository', $starred->body[0]);
            self::assertInstanceOf($namespace . '\\Client\\Model\\Repository', $starred->body[0]->repo);
            self::assertSame('<https://api.github.test/user/starred?page=2>; rel="next"', $starred->headers['link'][0]);

            $controller->contentType = 'text/plain';
            try {
                $client->getContents('octocat', 'hello-world', 'README.md');
                self::fail('The generated server must reject an undeclared Content-Type.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('Content-Type', $exception->getMessage());
            }

            $invalidClient = new $clientClass(new MockHttpClient(new MockResponse(
                '{"type":"file","name":"README.md","target":"README.md"}',
                ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']],
            )), 'https://api.github.test');
            try {
                $invalidClient->getContents('octocat', 'hello-world', 'README.md');
                self::fail('The client must reject an ambiguous oneOf branch.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('oneOf', $exception->getMessage());
            }
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

    public function testInlineJsonResponseAndBodylessStatusRoundTrip(): void
    {
        $this->initializeGeneratedCodeTestSupport();
        $namespace = 'Generated\\InlineRoundTrip' . bin2hex(random_bytes(6));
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
                $config->specFile = __DIR__ . '/../Fixtures/inline-response-round-trip.yaml';
                $config->outputDir = $root . DIRECTORY_SEPARATOR . $side;
                $config->modelNamespace = $namespace . '\\' . $side . '\\Model';
                $config->apiNamespace = $namespace . '\\' . $side . '\\Api';
                $config->apiOutputDir = 'Api';
                $config->generationTarget = $target;
                $config->frameworkTarget = FrameworkTarget::Symfony;
                $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
                $config->validationStrategy = ValidationStrategy::NativeMethod;
                $config->validateServerResponse = true;
                $config->validateClientResponse = true;
                $config->typedResponses = true;
                $service->generate($config, dirname(__DIR__, 2));
            }

            $serverApi = $namespace . '\\Server\\Api\\';
            $model = $namespace . '\\Server\\Model\\GetRecordResponse200ApplicationJson';
            $controllerClass = $serverApi . 'RecordsApiController';
            $responseClass = $serverApi . 'ApiResponse';
            $testController = $serverApi . 'RoundTripController';
            eval(sprintf(
                'namespace %s\\Server\\Api; final class RoundTripController extends \\%s {
                    public mixed $body = null;
                    public int $status = 200;
                    public function getRecord(string $id): \\%s {
                        return new \\%s($this->status, $this->body, ["X-Record" => $id]);
                    }
                    public function getEmpty(): \\%s {
                        return new \\%s($this->status, $this->body);
                    }
                    public function getUnmodeled(): \\%s {
                        return new \\%s($this->status, $this->body);
                    }
                }',
                $namespace,
                $controllerClass,
                $responseClass,
                $responseClass,
                $responseClass,
                $responseClass,
                $responseClass,
                $responseClass,
            ));
            $controller = new $testController();
            $controller->body = $model::fromArray(['name' => 'record']);
            $wireBody = null;
            $httpClient = new MockHttpClient(static function (string $method, string $url) use ($controller, &$wireBody): MockResponse {
                $request = Request::create($url, $method);
                $request->attributes->set('id', 'abc');
                $response = match (true) {
                    str_ends_with($url, '/empty') => $controller->getEmptyAction($request),
                    str_ends_with($url, '/unmodeled') => $controller->getUnmodeledAction($request),
                    default => $controller->getRecordAction($request),
                };
                $wireBody = $response->getContent();

                return new MockResponse($wireBody, [
                    'http_code' => $response->getStatusCode(),
                    'response_headers' => ['Content-Type: application/json', 'X-Record: abc'],
                ]);
            });
            $clientClass = $namespace . '\\Client\\Api\\RecordsApiClient';
            $client = new $clientClass($httpClient, 'https://example.test');
            $response = $client->getRecord('abc');
            self::assertSame('{"name":"record"}', $wireBody);
            self::assertSame(200, $response->statusCode);
            self::assertSame('abc', $response->headers['x-record'][0]);
            self::assertSame(['name' => 'record'], $response->body->toResponseArray());

            $controller->status = 204;
            $controller->body = null;
            $response = $client->getRecord('abc');
            self::assertSame('', $wireBody);
            self::assertSame(204, $response->statusCode);
            self::assertNull($response->body);

            $controller->body = $model::fromArray(['name' => 'record']);
            try {
                $client->getRecord('abc');
                self::fail('A bodyless status must reject a response body.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('without content', $exception->getMessage());
            }

            $emptyModel = $namespace . '\\Server\\Model\\GetEmptyResponse200ApplicationJson';
            $controller->status = 200;
            $controller->body = $emptyModel::fromArray([]);
            $response = $client->getEmpty();
            self::assertSame('{}', $wireBody);
            self::assertSame([], $response->body->toResponseArray());

            $invalidEmptyClient = new $clientClass(new MockHttpClient(new MockResponse('[]', [
                'http_code' => 200,
                'response_headers' => ['Content-Type: application/json'],
            ])), 'https://example.test');
            try {
                $invalidEmptyClient->getEmpty();
                self::fail('An array must not be accepted as an empty object.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('JSON object', $exception->getMessage());
            }

            foreach ([
                ['[]', UnexpectedValueException::class],
                ['{}', InvalidArgumentException::class],
                ['{"name":"record","unexpected":true}', InvalidArgumentException::class],
                ['{"name":""}', InvalidArgumentException::class],
            ] as [$body, $exceptionClass]) {
                $invalidClient = new $clientClass(new MockHttpClient(new MockResponse($body, [
                    'http_code' => 200,
                    'response_headers' => ['Content-Type: application/json'],
                ])), 'https://example.test');
                try {
                    $invalidClient->getRecord('abc');
                    self::fail('Invalid inline response must be rejected: ' . $body);
                } catch (UnexpectedValueException|InvalidArgumentException $exception) {
                    self::assertInstanceOf($exceptionClass, $exception);
                }
            }

            $controller->status = 200;
            $controller->body = $model::fromArray(['name' => '']);
            try {
                $client->getRecord('abc');
                self::fail('Invalid server response must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('name', $exception->getMessage());
            }

            $unmodeledPayload = (object) [
                'tasks' => [(object) [
                    'id' => 'task-1',
                    'metadata' => (object) ['empty' => (object) [], 'list' => []],
                ]],
            ];
            $controller->body = $unmodeledPayload;
            $response = $client->getUnmodeled();
            self::assertInstanceOf(stdClass::class, $response->body);
            self::assertInstanceOf(stdClass::class, $response->body->tasks[0]->metadata->empty);
            self::assertSame([], $response->body->tasks[0]->metadata->list);
            self::assertSame(
                '{"tasks":[{"id":"task-1","metadata":{"empty":{},"list":[]}}]}',
                json_encode($response->body, JSON_THROW_ON_ERROR),
            );
            self::assertSame('{"tasks":[{"id":"task-1","metadata":{"empty":{},"list":[]}}]}', $wireBody);

            $controller->body = [];
            try {
                $controller->getUnmodeledAction(Request::create('https://example.test/unmodeled', 'GET'));
                self::fail('An array must not be accepted for an object response.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('JSON object', $exception->getMessage());
            }

            $invalidObjectClient = new $clientClass(new MockHttpClient(new MockResponse('[]', [
                'http_code' => 200,
                'response_headers' => ['Content-Type: application/json'],
            ])), 'https://example.test');
            try {
                $invalidObjectClient->getUnmodeled();
                self::fail('An array response must not satisfy an object schema.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString('JSON object', $exception->getMessage());
            }
        } finally {
            spl_autoload_unregister($loader);
            $this->removeGeneratedCodeOutput();
        }
    }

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

    /** @return array<string, mixed> */
    private function sendRawMultipartThroughPhp(
        string $namespace,
        string $root,
        string $contentType,
        string $body,
        string $router = 'raw-multipart-router.php',
        string $path = '/transcriptions',
    ): array {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($listener, $errorMessage);
        $address = stream_socket_get_name($listener, false);
        self::assertIsString($address);
        fclose($listener);
        $output = tmpfile();
        self::assertIsResource($output);
        $environment = getenv();
        $environment['RAW_MULTIPART_NAMESPACE'] = $namespace;
        $environment['RAW_MULTIPART_OUTPUT'] = $root;
        $server = proc_open(
            [PHP_BINARY, '-d', 'enable_post_data_reading=0', '-S', $address, __DIR__ . '/../Fixtures/' . $router],
            [0 => ['pipe', 'r'], 1 => $output, 2 => $output],
            $pipes,
            env_vars: $environment,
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
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: ' . $contentType,
                'content' => $body,
                'timeout' => 5,
                'ignore_errors' => true,
            ]]);
            $response = file_get_contents('http://' . $address . $path, false, $context);
            rewind($output);
            $log = stream_get_contents($output);
            self::assertIsString($response, $log);
            self::assertStringContainsString('200 OK', $http_response_header[0] ?? '', $log);
            $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);

            return $decoded;
        } finally {
            proc_terminate($server);
            proc_close($server);
            fclose($output);
        }
    }
}
