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
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-openai-speech-symfony.php\n");
    exit(2);
}

$projectRoot = dirname(__DIR__, 2);
$corpusRoot = $projectRoot . '/var/corpus';
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$entry = $manifest['openai'];
$input = $corpusRoot . '/downloads/openai.yaml';
$runs = new CorpusRunDirectory($corpusRoot . '/runs', false);
$loaders = [];
$exitCode = 0;

try {
    CorpusSupport::verifyInput($input, $entry['sha256']);
    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    $configs = [];
    foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
        $side = ucfirst($target->value);
        $config = new GeneratorConfig();
        $config->specFile = $input;
        $config->outputDir = $runs->newCasePath('openai-speech-symfony-' . $target->value);
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $config->typedResponses = true;
        $config->allowNullableObjectIntersection = true;
        $config->includeOperationIds = ['createSpeech'];
        $config->modelNamespace = 'Generated\\OpenAiSpeechCorpus\\' . $side . '\\Model';
        $config->apiNamespace = 'Generated\\OpenAiSpeechCorpus\\' . $side . '\\Api';
        $config->apiOutputDir = 'Api';
        CorpusSupport::generate($service, $config, $projectRoot);
        CorpusSupport::checkGeneratedAutoload($config, $projectRoot, 'OpenAI speech Symfony ' . $target->value, '2G');

        $prefix = 'Generated\\OpenAiSpeechCorpus\\' . $side . '\\';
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

    eval('namespace Generated\\OpenAiSpeechCorpus\\Server\\Api;
        final class SpeechController extends AudioApiController {
            public mixed $result;
            public string $mediaType = "";
            public array $requests = [];
            public function createSpeech(\\Generated\\OpenAiSpeechCorpus\\Server\\Model\\CreateSpeechRequest $body): ApiResponse {
                $this->requests[] = $body->toRequestJsonValue();
                return new ApiResponse(200, $this->result, ["Content-Type" => $this->mediaType, "X-Request-Id" => "speech-123"]);
            }
        }');
    $controllerClass = $configs['server']->apiNamespace . '\\SpeechController';
    $controller = new $controllerClass();
    $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller): MockResponse {
        if ($method !== 'POST' || $url !== 'https://api.example.test/v1/audio/speech') {
            throw new RuntimeException('Unexpected OpenAI speech request.');
        }
        $request = Request::create($url, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $options['body']);
        $response = $controller->createSpeechAction($request);
        if ($response instanceof StreamedResponse) {
            ob_start();
            ob_start();
            try {
                $response->sendContent();
                ob_end_clean();
                $body = ob_get_clean();
            } catch (Throwable $exception) {
                ob_end_clean();
                ob_end_clean();
                throw $exception;
            }
        } else {
            $body = $response->getContent();
        }
        $headers = [];
        foreach ($response->headers->all() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }

        return new MockResponse($body, ['http_code' => $response->getStatusCode(), 'response_headers' => $headers]);
    });

    $clientClass = $configs['client']->apiNamespace . '\\AudioApiClient';
    $requestClass = $configs['client']->modelNamespace . '\\CreateSpeechRequest';
    $eventClass = $configs['server']->apiNamespace . '\\ServerSentEvent';
    $client = new $clientClass($httpClient, 'https://api.example.test/v1');
    $audio = "\x00\xFF\x80speech\r\n";
    foreach (['application/octet-stream', 'audio/mpeg', 'audio/aac', 'audio/opus', 'audio/flac', 'audio/pcm', 'audio/wav'] as $mediaType) {
        $controller->mediaType = $mediaType;
        $controller->result = $audio;
        $response = $client->createSpeech($requestClass::fromRequestArray([
            'model' => 'gpt-4o-mini-tts', 'input' => 'Hello', 'voice' => 'alloy', 'stream_format' => 'audio',
        ]));
        if ($response->body !== $audio || ($response->headers['x-request-id'][0] ?? null) !== 'speech-123') {
            throw new RuntimeException('OpenAI speech audio response was not preserved for ' . $mediaType);
        }
    }
    $controller->mediaType = 'text/event-stream';
    $controller->result = [
        new $eventClass('speech.audio.delta', '{"type":"speech.audio.delta","audio":"AP8="}'),
        new $eventClass('speech.audio.done', '{"type":"speech.audio.done","usage":{"input_tokens":1,"output_tokens":2,"total_tokens":3}}'),
    ];
    $response = $client->createSpeech($requestClass::fromRequestArray([
        'model' => 'gpt-4o-mini-tts', 'input' => 'Hello', 'voice' => 'alloy', 'stream_format' => 'sse',
    ]));
    $events = iterator_to_array($response->body, false);
    $eventUnion = $configs['client']->modelNamespace . '\\CreateSpeechResponseStreamEvent';
    $deltaClass = $configs['client']->modelNamespace . '\\SpeechAudioDeltaEvent';
    $doneClass = $configs['client']->modelNamespace . '\\SpeechAudioDoneEvent';
    if (count($events) !== 2) {
        throw new RuntimeException('OpenAI speech stream did not produce both events.');
    }
    $delta = $events[0]->decodeDataAs($eventUnion);
    $done = $events[1]->decodeDataAs($eventUnion);
    if (!$delta instanceof $deltaClass || base64_decode($delta->audio, true) !== "\x00\xFF"
        || !$done instanceof $doneClass || $done->usage->totalTokens !== 3
        || count($controller->requests) !== 8
    ) {
        throw new RuntimeException('OpenAI speech events or request were not preserved.');
    }
    foreach ($controller->requests as $index => $request) {
        $request = (array) $request;
        if ($request['model'] !== 'gpt-4o-mini-tts' || $request['input'] !== 'Hello'
            || $request['voice'] !== 'alloy' || $request['stream_format'] !== ($index === 7 ? 'sse' : 'audio')
        ) {
            throw new RuntimeException('OpenAI speech request did not reach the server intact.');
        }
    }
    try {
        $controller->createSpeechAction(Request::create('/v1/audio/speech', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '[]'));
        throw new RuntimeException('OpenAI speech accepted a JSON array request instead of an object.');
    } catch (BadRequestHttpException $exception) {
        if (!str_contains($exception->getMessage(), 'JSON object') || count($controller->requests) !== 8) {
            throw new RuntimeException('OpenAI speech rejected the array for an unexpected reason.', previous: $exception);
        }
    }
    foreach ($configs as $config) {
        CorpusSupport::checkGeneratedCorpus($config->outputDir, $projectRoot, $config, '2G', true);
    }
    fwrite(STDOUT, "Pinned OpenAI speech audio and SSE client/server round-trips passed.\n");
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
