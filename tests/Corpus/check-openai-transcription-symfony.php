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
    fwrite(STDERR, "Usage: php tests/Corpus/check-openai-transcription-symfony.php\n");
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
        $config->outputDir = $runs->newCasePath('openai-transcription-symfony-' . $target->value);
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $config->allowNullableObjectIntersection = true;
        $config->autoEnableSymfonyCompatibility = true;
        $config->includeOperationIds = ['createTranscription'];
        $config->modelNamespace = 'Generated\\OpenAiTranscriptionCorpus\\' . $side . '\\Model';
        $config->apiNamespace = 'Generated\\OpenAiTranscriptionCorpus\\' . $side . '\\Api';
        $config->apiOutputDir = 'Api';
        $withoutOptIn = clone $config;
        $withoutOptIn->autoEnableSymfonyCompatibility = false;
        if (!in_array('representation.request', array_column($service->validate($withoutOptIn, $root)->all(), 'code'), true)) {
            throw new RuntimeException('Nullable string-or-object parts were accepted without opting in.');
        }
        CorpusSupport::generate($service, $config, $root);
        CorpusSupport::checkGeneratedAutoload($config, $root, 'OpenAI transcription Symfony ' . $target->value, '2G');
        $prefix = 'Generated\\OpenAiTranscriptionCorpus\\' . $side . '\\';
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

    eval('namespace Generated\\OpenAiTranscriptionCorpus\\Server\\Api;
        final class TranscriptionController extends AudioApiController {
            public array $requests = [];
            public function createTranscription(\\Generated\\OpenAiTranscriptionCorpus\\Server\\Model\\CreateTranscriptionRequest $body): ApiResponse {
                $this->requests[] = $body->toRequestArray();
                return new ApiResponse(200, "transcribed", ["Content-Type" => "text/plain"]);
            }
        }');
    $controllerClass = $configs['server']->apiNamespace . '\\TranscriptionController';
    $controller = new $controllerClass();
    $wires = [];
    $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller, &$wires): MockResponse {
        $contentType = '';
        foreach ($options['headers'] as $header) {
            if (stripos($header, 'content-type:') === 0) {
                $contentType = trim(substr($header, strlen('content-type:')));
            }
        }
        if ($method !== 'POST' || $url !== 'https://api.example.test/v1/audio/transcriptions') {
            throw new RuntimeException('Unexpected transcription request.');
        }
        $wires[] = $options['body'];
        $response = $controller->createTranscriptionAction(Request::create(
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
            'response_headers' => ['Content-Type: ' . $response->headers->get('Content-Type')],
        ]);
    });
    $clientClass = $configs['client']->apiNamespace . '\\AudioApiClient';
    $bodyClass = $configs['client']->modelNamespace . '\\CreateTranscriptionRequest';
    $client = new $clientClass($httpClient, 'https://api.example.test/v1');
    $cases = [
        ['file' => "\x00\xFFaudio", 'model' => 'gpt-transcribe'],
        ['file' => 'audio', 'model' => 'gpt-transcribe', 'languages' => ['en', 'fr'], 'keywords' => ['one', 'two'], 'stream' => null, 'chunking_strategy' => null],
        ['file' => 'audio', 'model' => 'gpt-4o-transcribe-diarize', 'stream' => false, 'chunking_strategy' => 'auto'],
        ['file' => 'audio', 'model' => 'gpt-4o-transcribe-diarize', 'chunking_strategy' => ['type' => 'server_vad', 'threshold' => 0.5], 'known_speaker_names' => ['agent', 'customer'], 'known_speaker_references' => ['data:a', 'data:b']],
    ];
    foreach ($cases as $case) {
        $response = $client->createTranscription($bodyClass::fromRequestArray($case), [
            'file' => ['filename' => 'audio.wav', 'contentType' => 'audio/wav'],
        ]);
        if ($response->statusCode !== 200 || $response->body !== 'transcribed') {
            throw new RuntimeException('Transcription text response was not preserved.');
        }
    }
    if ($controller->requests !== $cases || substr_count($wires[1], 'name="languages"') !== 2
        || !str_contains($wires[2], "name=\"chunking_strategy\"\r\nContent-Type: application/json\r\n\r\n\"auto\"\r\n")
        || !str_contains($wires[3], "name=\"chunking_strategy\"\r\nContent-Type: application/json\r\n\r\n{\"type\":\"server_vad\",\"threshold\":0.5}\r\n")
    ) {
        throw new RuntimeException('Transcription multipart values were not preserved.');
    }
    foreach ([['keywords' => []], ['chunking_strategy' => 'invalid'], ['chunking_strategy' => ['type' => 'invalid']]] as $invalid) {
        try {
            $client->createTranscription($bodyClass::fromRequestArray(['file' => 'audio', 'model' => 'gpt-transcribe', ...$invalid]));
            throw new RuntimeException('Invalid transcription was accepted.');
        } catch (InvalidArgumentException $exception) {
            if ($exception->getMessage() === '') {
                throw $exception;
            }
        }
    }
    if (count($wires) !== count($cases)) {
        throw new RuntimeException('Invalid transcription reached the transport.');
    }
    foreach ($configs as $config) {
        CorpusSupport::checkGeneratedCorpus($config->outputDir, $root, $config, '2G', true);
    }
    fwrite(STDOUT, "Pinned OpenAI transcription Symfony mock round-trip passed.\n");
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
