<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusRunDirectory;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-openai-image-edit-symfony.php\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$input = $root . '/var/corpus/downloads/openai.yaml';
$runs = new CorpusRunDirectory($root . '/var/corpus/runs', false);
$loaders = [];
$exitCode = 0;
try {
    CorpusSupport::verifyInput($input, $manifest['openai']['sha256']);
    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    $configs = [];
    foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
        $side = ucfirst($target->value);
        $config = new GeneratorConfig();
        $config->specFile = $input;
        $config->outputDir = $runs->newCasePath('image-edit-' . $target->value);
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $config->allowNullableObjectIntersection = true;
        $config->autoEnableSymfonyCompatibility = true;
        $config->includeOperationIds = ['createImageEdit'];
        $config->modelNamespace = 'Generated\\OpenAiImageEditDerived\\' . $side . '\\Model';
        $config->apiNamespace = 'Generated\\OpenAiImageEditDerived\\' . $side . '\\Api';
        $config->apiOutputDir = 'Api';
        $withoutOptIn = clone $config;
        $withoutOptIn->autoEnableSymfonyCompatibility = false;
        if (!in_array('representation.request', array_column($service->validate($withoutOptIn, $root)->all(), 'code'), true)) {
            throw new RuntimeException('Bracketed multipart objects were accepted without opting in.');
        }
        CorpusSupport::generate($service, $config, $root);
        CorpusSupport::checkGeneratedAutoload($config, $root, 'OpenAI image edit ' . $target->value, '2G');

        $prefix = 'Generated\\OpenAiImageEditDerived\\' . $side . '\\';
        $output = $config->outputDir;
        $loader = static function (string $class) use ($prefix, $output): void {
            if (str_starts_with($class, $prefix)) {
                $path = $output . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require $path;
                }
            }
        };
        spl_autoload_register($loader);
        $loaders[] = $loader;
        $configs[$target->value] = $config;
    }

    eval('namespace Generated\\OpenAiImageEditDerived\\Server\\Api;
        final class EditController extends ImagesApiController {
            public array $requests = [];
            public function createImageEdit(\\Generated\\OpenAiImageEditDerived\\Server\\Model\\CreateImageEditRequest|\\Generated\\OpenAiImageEditDerived\\Server\\Model\\EditImageBodyJsonParam $body): ApiResponse {
                $this->requests[] = $body->toRequestArray();
                return new ApiResponse(200, \\Generated\\OpenAiImageEditDerived\\Server\\Model\\ImagesResponse::fromArray(["created" => 1713833628]), ["Content-Type" => "application/json"]);
            }
        }');
    $controllerClass = $configs['server']->apiNamespace . '\\EditController';
    $controller = new $controllerClass();
    $wires = [];
    $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller, &$wires): MockResponse {
        if ($method !== 'POST' || $url !== 'https://api.example.test/v1/images/edits') {
            throw new RuntimeException('Unexpected image edit request.');
        }
        $contentType = '';
        foreach ($options['headers'] as $header) {
            if (stripos($header, 'content-type:') === 0) {
                $contentType = trim(substr($header, strlen('content-type:')));
            }
        }
        $wires[] = $options['body'];
        $response = $controller->createImageEditAction(Request::create(
            $url,
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => $contentType],
            $options['body'],
        ));

        return new MockResponse($response->getContent(), [
            'http_code' => $response->getStatusCode(),
            'response_headers' => ['Content-Type: application/json'],
        ]);
    });
    $clientClass = $configs['client']->apiNamespace . '\\ImagesApiClient';
    $bodyClass = $configs['client']->modelNamespace . '\\EditImageBodyJsonParam';
    $client = new $clientClass($httpClient, 'https://api.example.test/v1');
    $cases = [
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit'],
        ['images' => [['image_url' => 'https://example.test/a.png']], 'prompt' => 'edit',
            'svg' => ['model' => 'author', 'reasoning' => ['effort' => 'high']], 'partial_images' => 3],
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit', 'svg' => null, 'partial_images' => null],
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit', 'svg' => []],
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit', 'svg' => ['reasoning' => []]],
    ];
    foreach ($cases as $index => $case) {
        $response = $client->createImageEdit('application/json', $bodyClass::fromRequestArray($case));
        if ($response->statusCode !== 200 || $response->body->created !== 1713833628 || $controller->requests[$index] !== $case) {
            throw new RuntimeException('JSON image edit request or response was not preserved.');
        }
    }
    foreach ([
        ['images' => [['file_id' => 'file-123', 'image_url' => 'https://example.test/a.png']], 'prompt' => 'edit'],
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit', 'partial_images' => 4],
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit', 'svg' => ['model' => '']],
        ['images' => [['file_id' => 'file-123']], 'prompt' => 'edit', 'svg' => ['reasoning' => ['effort' => 'invalid']]],
    ] as $invalid) {
        try {
            $client->createImageEdit('application/json', $bodyClass::fromRequestArray($invalid));
            throw new RuntimeException('Invalid JSON image edit was accepted.');
        } catch (InvalidArgumentException|ValueError $exception) {
            if ($exception->getMessage() === '') {
                throw $exception;
            }
        }
    }
    if (count($controller->requests) !== count($cases)) {
        throw new RuntimeException('Invalid JSON image edit reached the server.');
    }
    $uploadClass = $configs['client']->modelNamespace . '\\CreateImageEditRequest';
    $uploadWireStart = count($wires);
    $uploads = [
        ['image' => "\x00\xFFimage", 'prompt' => 'edit', 'model' => 'gpt-image-1.5'],
        ['image' => ["\x00\xFFfirst", "\x00\xFFsecond"], 'prompt' => 'edit', 'model' => 'gpt-image-1.5', 'background' => null, 'quality' => 'high', 'partial_images' => 3],
        ['image' => 'image', 'prompt' => 'edit', 'model' => 'gpt-image-1.5', 'svg' => null],
        ['image' => 'image', 'prompt' => 'edit', 'model' => 'gpt-image-1.5', 'svg' => ['model' => 'author', 'reasoning' => ['effort' => 'high']]],
        ['image' => 'image', 'prompt' => 'edit', 'model' => 'gpt-image-1.5', 'svg' => ['reasoning' => null]],
    ];
    foreach ($uploads as $case) {
        $response = $client->createImageEdit('multipart/form-data', $uploadClass::fromRequestArray($case));
        if ($response->statusCode !== 200 || $response->body->created !== 1713833628
            || $controller->requests[array_key_last($controller->requests)] !== $case
        ) {
            throw new RuntimeException('Multipart image edit request or response was not preserved.');
        }
    }
    foreach ([
        [2, "name=\"svg\"\r\nContent-Type: application/json\r\n\r\nnull\r\n"],
        [3, "name=\"svg[model]\"\r\nContent-Type: text/plain\r\n\r\nauthor\r\n"],
        [3, "name=\"svg[reasoning][effort]\"\r\nContent-Type: text/plain\r\n\r\nhigh\r\n"],
        [4, "name=\"svg[reasoning]\"\r\nContent-Type: application/json\r\n\r\nnull\r\n"],
    ] as [$index, $expected]) {
        if (!str_contains($wires[$uploadWireStart + $index], $expected)) {
            throw new RuntimeException('Multipart SVG part was not encoded as selected: ' . $expected);
        }
    }
    foreach ([['svg' => []], ['svg' => ['reasoning' => []]]] as $invalid) {
        try {
            $client->createImageEdit('multipart/form-data', $uploadClass::fromRequestArray([
                'image' => 'image', 'prompt' => 'edit', 'model' => 'gpt-image-1.5', ...$invalid,
            ]));
            throw new RuntimeException('Unrepresentable SVG object was accepted.');
        } catch (InvalidArgumentException $exception) {
            if ($exception->getMessage() === '') {
                throw $exception;
            }
        }
    }
    if (count($controller->requests) !== count($cases) + count($uploads)) {
        throw new RuntimeException('An invalid multipart image edit reached the server.');
    }
    fwrite(STDOUT, "Pinned OpenAI image edit JSON and multipart mock round-trips passed.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "[generator/check failure] {$exception}\n");
    $exitCode = 1;
} finally {
    foreach ($loaders as $loader) {
        spl_autoload_unregister($loader);
    }
    $runs->cleanup();
}

exit($exitCode);
