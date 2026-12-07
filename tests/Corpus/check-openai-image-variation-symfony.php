<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\PropertyPresenceMode;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusRunDirectory;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-openai-image-variation-symfony.php\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$input = $root . '/var/corpus/downloads/openai.yaml';
$runs = new CorpusRunDirectory($root . '/var/corpus/runs', false);
$loaders = [];
$upload = null;
$exitCode = 0;

try {
    CorpusSupport::verifyInput($input, $manifest['openai']['sha256']);
    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    $configs = [];
    foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
        $side = ucfirst($target->value);
        $config = new GeneratorConfig();
        $config->specFile = $input;
        $config->outputDir = $runs->newCasePath('openai-variation-symfony-' . $target->value);
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $config->typedResponses = true;
        $config->allowNullableObjectIntersection = true;
        $config->propertyPresenceMode = PropertyPresenceMode::Sentinel;
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->validateClientRequest = true;
        $config->validateServerRequest = true;
        $config->assumeJsonMultipartNullableScalars = true;
        $config->includeOperationIds = ['createImageVariation'];
        $config->modelNamespace = 'Generated\\OpenAiVariationCorpus\\' . $side . '\\Model';
        $config->apiNamespace = 'Generated\\OpenAiVariationCorpus\\' . $side . '\\Api';
        $config->apiOutputDir = 'Api';
        $withoutOptIn = clone $config;
        $withoutOptIn->assumeJsonMultipartNullableScalars = false;
        $diagnostics = $service->validate($withoutOptIn, $root);
        if (!in_array('representation.request', array_column($diagnostics->all(), 'code'), true)) {
            throw new RuntimeException('Nullable multipart encoding was accepted without opting in.');
        }
        CorpusSupport::generate($service, $config, $root);
        CorpusSupport::checkGeneratedAutoload($config, $root, 'OpenAI image variation Symfony ' . $target->value, '2G');

        $prefix = 'Generated\\OpenAiVariationCorpus\\' . $side . '\\';
        $output = $config->outputDir;
        $loader = static function (string $class) use ($prefix, $output): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $path = $output . DIRECTORY_SEPARATOR
                . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        };
        spl_autoload_register($loader);
        $loaders[] = $loader;
        $configs[$target->value] = $config;
    }

    eval('namespace Generated\\OpenAiVariationCorpus\\Server\\Api;
        final class VariationController extends ImagesApiController {
            public array $requests = [];
            public function createImageVariation(\\Generated\\OpenAiVariationCorpus\\Server\\Model\\CreateImageVariationRequest $body): ApiResponse {
                $this->requests[] = $body->toRequestArray();
                return new ApiResponse(200, \\Generated\\OpenAiVariationCorpus\\Server\\Model\\ImagesResponse::fromArray(["created" => 1713833628]));
            }
        }');
    $controllerClass = $configs['server']->apiNamespace . '\\VariationController';
    $controller = new $controllerClass();
    $upload = tempnam(sys_get_temp_dir(), 'openai-variation-');
    if ($upload === false || file_put_contents($upload, "\x00\xFFimage") === false) {
        throw new RuntimeException('Unable to prepare image upload.');
    }
    $requests = [];
    $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller, $upload, &$requests): MockResponse {
        if ($method !== 'POST' || $url !== 'https://api.example.test/v1/images/variations') {
            throw new RuntimeException('Unexpected image variation request.');
        }
        $contentType = null;
        foreach ($options['headers'] as $header) {
            if (stripos($header, 'content-type:') === 0) {
                $contentType = trim(substr($header, strlen('content-type:')));
            }
        }
        if (!is_string($contentType) || preg_match('/^multipart\/form-data; boundary=([A-Za-z0-9-]+)$/', $contentType, $match) !== 1) {
            throw new RuntimeException('Missing multipart boundary.');
        }
        $parts = explode('--' . $match[1], $options['body']);
        if (array_shift($parts) !== '' || array_pop($parts) !== "--\r\n") {
            throw new RuntimeException('Invalid multipart framing.');
        }
        $fields = [];
        $files = [];
        foreach ($parts as $part) {
            if (preg_match('/^\r\nContent-Disposition: form-data; name="([A-Za-z_]+)"(?:; filename="([^"]+)")?\r\nContent-Type: ([^\r\n]+)\r\n\r\n(.*)\r\n$/sD', $part, $partMatch) !== 1) {
                throw new RuntimeException('Invalid multipart test part.');
            }
            [, $name, $filename, $partType, $value] = $partMatch;
            if (isset($fields[$name]) || isset($files[$name])) {
                throw new RuntimeException('Duplicate variation part.');
            }
            if ($name === 'image') {
                if ($filename !== 'input.png' || $partType !== 'image/png' || $value !== "\x00\xFFimage") {
                    throw new RuntimeException('Image bytes or metadata were not preserved.');
                }
                $files[$name] = new UploadedFile($upload, $filename, $partType, null, true);
            } else {
                if ($filename !== '' || ($name !== 'user' && $partType !== 'application/json')) {
                    throw new RuntimeException('Unexpected variation part encoding.');
                }
                $fields[$name] = $value;
            }
        }
        $requests[] = $fields;
        $response = $controller->createImageVariationAction(Request::create(
            $url,
            'POST',
            $fields,
            [],
            $files,
            ['CONTENT_TYPE' => $contentType],
        ));

        return new MockResponse($response->getContent(), [
            'http_code' => $response->getStatusCode(),
            'response_headers' => ['Content-Type: application/json'],
        ]);
    });

    $clientClass = $configs['client']->apiNamespace . '\\ImagesApiClient';
    $bodyClass = $configs['client']->modelNamespace . '\\CreateImageVariationRequest';
    $client = new $clientClass($httpClient, 'https://api.example.test/v1');
    $cases = [
        ['image' => "\x00\xFFimage"],
        ['image' => "\x00\xFFimage", 'model' => null, 'n' => null, 'response_format' => null, 'size' => null],
        ['image' => "\x00\xFFimage", 'model' => 'dall-e-2', 'n' => 2, 'response_format' => 'b64_json', 'size' => '512x512', 'user' => 'user-123'],
    ];
    foreach ($cases as $index => $case) {
        $response = $client->createImageVariation($bodyClass::fromRequestArray($case), [
            'image' => ['filename' => 'input.png', 'contentType' => 'image/png'],
        ]);
        if ($response->statusCode !== 200 || $response->body->created !== 1713833628 || $controller->requests[$index] !== $case) {
            throw new RuntimeException('Variation request or response was not preserved.');
        }
    }
    if ($requests !== [
        [],
        ['model' => 'null', 'n' => 'null', 'response_format' => 'null', 'size' => 'null'],
        ['model' => '"dall-e-2"', 'n' => '2', 'response_format' => '"b64_json"', 'size' => '"512x512"', 'user' => 'user-123'],
    ]) {
        throw new RuntimeException('Variation nullable JSON parts were not preserved.');
    }
    foreach ([['n' => 0], ['n' => 11], ['response_format' => 'invalid'], ['size' => 'invalid']] as $invalid) {
        try {
            $client->createImageVariation($bodyClass::fromRequestArray(['image' => "\x00\xFFimage", ...$invalid]));
            throw new RuntimeException('Invalid variation request was sent.');
        } catch (InvalidArgumentException $exception) {
            if ($exception->getMessage() === '') {
                throw $exception;
            }
        }
    }
    if (count($requests) !== count($cases)) {
        throw new RuntimeException('Invalid variation request reached the HTTP client.');
    }
    foreach ([['n' => '0'], ['n' => '11'], ['response_format' => '"invalid"'], ['size' => '"invalid"']] as $fields) {
        try {
            $controller->createImageVariationAction(Request::create(
                '/v1/images/variations',
                'POST',
                $fields,
                [],
                ['image' => new UploadedFile($upload, 'input.png', 'image/png', null, true)],
                ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
            ));
            throw new RuntimeException('Invalid variation request reached the handler.');
        } catch (UnprocessableEntityHttpException $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }
        }
    }
    try {
        $controller->createImageVariationAction(Request::create(
            '/v1/images/variations',
            'POST',
            ['response_format' => 'b64_json'],
            [],
            ['image' => new UploadedFile($upload, 'input.png', 'image/png', null, true)],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=test'],
        ));
        throw new RuntimeException('Invalid JSON part reached the handler.');
    } catch (BadRequestHttpException $exception) {
        if (!str_contains($exception->getMessage(), 'response_format')) {
            throw $exception;
        }
    }
    if (count($controller->requests) !== count($cases)) {
        throw new RuntimeException('Invalid variation request invoked the handler.');
    }
    foreach ($configs as $config) {
        CorpusSupport::checkGeneratedCorpus($config->outputDir, $root, $config, '2G', true);
    }
    fwrite(STDOUT, "Pinned retired OpenAI image variation Symfony mock round-trip passed.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "[generator/check failure] {$exception}\n");
    $exitCode = 1;
} finally {
    foreach ($loaders as $loader) {
        spl_autoload_unregister($loader);
    }
    if (is_string($upload) && is_file($upload)) {
        unlink($upload);
    }
    $runs->cleanup();
}

exit($exitCode);
