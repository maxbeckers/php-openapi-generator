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
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use MaxBeckers\YamlParser\YamlParser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$arguments = array_slice($argv, 1);
if (array_diff($arguments, ['--retain-output']) !== []
    || count($arguments) !== count(array_unique($arguments))
) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-openai-symfony.php [--retain-output]\n");
    exit(2);
}

$projectRoot = dirname(__DIR__, 2);
$corpusRoot = $projectRoot . '/var/corpus';
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$entry = $manifest['openai'];
$input = $corpusRoot . '/downloads/openai.yaml';
$runs = new CorpusRunDirectory($corpusRoot . '/runs', in_array('--retain-output', $arguments, true));
$exitCode = 0;

try {
    CorpusSupport::verifyInput($input, $entry['sha256']);
    $config = new GeneratorConfig();
    $config->specFile = $input;
    $config->outputDir = $runs->newCasePath('openai-symfony-client');
    $config->phpVersion = '8.2';
    $config->generationTarget = GenerationTarget::Client;
    $config->frameworkTarget = FrameworkTarget::Symfony;
    $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
    $config->typedResponses = true;
    $config->allowNullableObjectIntersection = true;
    $config->excludeOperationIds = ['createTranscription', 'createImageEdit', 'createImageVariation'];
    $config->modelNamespace = 'Generated\\OpenAiSymfony\\Model';
    $config->apiNamespace = 'Generated\\OpenAiSymfony\\Api';
    $config->apiOutputDir = 'Api';

    fwrite(STDOUT, "\nOpenAI Symfony client @ {$entry['revision']}\n");
    fwrite(STDOUT, "Excluded multipart operations in this configuration: createTranscription, createImageEdit, createImageVariation.\n");
    $diagnostics = CorpusSupport::generate(
        new OpenApiService(new OpenApiLoader(), new FileWriter()),
        $config,
        $projectRoot,
    );
    fwrite(STDOUT, 'Generation diagnostics: ' . count($diagnostics->all()) . "\n");
    CorpusSupport::checkGeneratedAutoload($config, $projectRoot, 'OpenAI Symfony client', '2G');

    $modelDirectory = $config->outputDir . DIRECTORY_SEPARATOR . trim($config->modelOutputDir, '/\\');
    $modelPrefix = rtrim($config->modelNamespace, '\\') . '\\';
    spl_autoload_register(static function (string $class) use ($modelDirectory, $modelPrefix): void {
        if (!str_starts_with($class, $modelPrefix)) {
            return;
        }
        $path = $modelDirectory . DIRECTORY_SEPARATOR
            . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($modelPrefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    });

    $agentClass = $config->modelNamespace . '\\CreateAgentParams';
    $agent = $agentClass::fromArray(['model' => 'gpt-4.1']);
    $experimentalClass = $config->modelNamespace . '\\ExperimentalConfigParam';
    if (!$agent->experimental instanceof $experimentalClass || $agent->experimental->timeAwareness !== false) {
        throw new RuntimeException('The OpenAI agent default did not hydrate as declared.');
    }

    $cacheClass = $config->modelNamespace . '\\PromptCacheOptionsParam2';
    $cache = $cacheClass::fromArray([]);
    if ($cache->ttl->value !== '30m') {
        throw new RuntimeException('The OpenAI prompt cache TTL default did not hydrate as declared.');
    }

    $apiDirectory = $config->outputDir . DIRECTORY_SEPARATOR . trim($config->apiOutputDir, '/\\');
    $apiPrefix = rtrim($config->apiNamespace, '\\') . '\\';
    spl_autoload_register(static function (string $class) use ($apiDirectory, $apiPrefix): void {
        if (!str_starts_with($class, $apiPrefix)) {
            return;
        }
        $path = $apiDirectory . DIRECTORY_SEPARATOR
            . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($apiPrefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    });

    $document = (new YamlParser())->parsePlainArray(CorpusSupport::readFile($config->specFile));
    $doneEvent = json_decode($document['components']['schemas']['ResponseOutputItemDoneEvent']['x-oaiMeta']['example'], true, 512, JSON_THROW_ON_ERROR);
    $responsesRequests = [];
    $responsesHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$responsesRequests, $doneEvent): MockResponse {
        $responsesRequests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse([
            'data: {"type":"response.output_text.delta","item_id":"msg_123",',
            "\"output_index\":0,\"content_index\":0,\"delta\":\"In\",\"sequence_number\":1,\"logprobs\":[]}\n\n",
            'data: ' . json_encode($doneEvent, JSON_THROW_ON_ERROR) . "\n\n",
        ], ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']]);
    });
    $responsesClientClass = $config->apiNamespace . '\\ResponsesApiClient';
    $createResponseClass = $config->modelNamespace . '\\CreateResponse';
    $responsesClient = new $responsesClientClass($responsesHttpClient, 'https://api.example.test/v1');
    $streamClass = $config->apiNamespace . '\\ServerSentEventStream';
    $eventClass = $config->apiNamespace . '\\ServerSentEvent';
    $textEventClass = $config->modelNamespace . '\\ResponseTextDeltaEvent';
    $doneEventClass = $config->modelNamespace . '\\ResponseOutputItemDoneEvent';
    $outputItemClass = $config->modelNamespace . '\\OutputItem';
    $outputMessageClass = $config->modelNamespace . '\\OutputMessage';
    $outputContentClass = $config->modelNamespace . '\\OutputMessageContent';
    $outputTextClass = $config->modelNamespace . '\\OutputTextContent';
    foreach (['Hello', [], [['role' => 'user', 'content' => 'Hello']]] as $index => $input) {
        $streamResponse = $responsesClient->createResponse($createResponseClass::fromRequestArray([
            'model' => 'gpt-4.1',
            'input' => $input,
            'stream' => true,
        ]));
        $requestBody = json_decode($responsesRequests[$index]['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        if ($responsesRequests[$index]['method'] !== 'POST'
            || $responsesRequests[$index]['url'] !== 'https://api.example.test/v1/responses'
            || $requestBody['model'] !== 'gpt-4.1'
            || $requestBody['input'] !== $input
            || $requestBody['stream'] !== true
            || !$streamResponse->body instanceof $streamClass
        ) {
            throw new RuntimeException('The OpenAI Responses streaming request or response was not preserved.');
        }
        $events = iterator_to_array($streamResponse->body, false);
        if (count($events) !== 2 || !$events[0] instanceof $eventClass || !$events[1] instanceof $eventClass) {
            throw new RuntimeException('The OpenAI Responses stream did not produce the expected event.');
        }
        $decodedEvent = $events[0]->decodeDataAs($textEventClass);
        if ($decodedEvent->delta !== 'In' || $decodedEvent->itemId !== 'msg_123') {
            throw new RuntimeException('The OpenAI Responses SSE event did not hydrate as declared.');
        }
        $done = $events[1]->decodeDataAs($doneEventClass);
        $message = $done->item instanceof $outputItemClass ? ($done->item->matches[0] ?? null) : null;
        $content = $message instanceof $outputMessageClass ? ($message->content[0] ?? null) : null;
        $text = $content instanceof $outputContentClass ? ($content->matches[0] ?? null) : null;
        if (!$text instanceof $outputTextClass || $text->text !== $doneEvent['item']['content'][0]['text']) {
            throw new RuntimeException('The OpenAI Responses output item event did not preserve its text.');
        }
    }
    fwrite(STDOUT, "Pinned OpenAI defaults and mocked Responses stream hydrated.\n");

    $example = json_decode($document['paths']['/responses']['post']['x-oaiMeta']['examples'][0]['response'], false, 512, JSON_THROW_ON_ERROR);
    $metadataClass = $config->modelNamespace . '\\Metadata';
    foreach ([null, (object) [], (object) ['source' => 'example']] as $metadata) {
        $example->metadata = $metadata;
        $jsonClient = new $responsesClientClass(
            new MockHttpClient(new MockResponse(json_encode($example, JSON_THROW_ON_ERROR), [
                'http_code' => 200,
                'response_headers' => ['Content-Type: application/json'],
            ])),
            'https://api.example.test/v1',
        );
        $jsonResponse = $jsonClient->createResponse($createResponseClass::fromRequestArray([
            'model' => 'gpt-4.1',
            'input' => 'Hello',
        ]));
        $actualMetadata = $jsonResponse->body->metadata;
        $output = $jsonResponse->body->output[0] ?? null;
        $message = $output instanceof $outputItemClass ? ($output->matches[0] ?? null) : null;
        $content = $message instanceof $outputMessageClass ? ($message->content[0] ?? null) : null;
        $text = $content instanceof $outputContentClass ? ($content->matches[0] ?? null) : null;
        if ($jsonResponse->body->id !== $example->id
            || $jsonResponse->body->toolChoice->toResponseJsonValue() !== 'auto'
            || !$text instanceof $outputTextClass
            || $text->text !== $example->output[0]->content[0]->text
            || json_encode($output->toResponseJsonValue(), JSON_THROW_ON_ERROR) !== json_encode($example->output[0], JSON_THROW_ON_ERROR)
            || ($metadata === null && $actualMetadata !== null)
            || ($metadata !== null && (!$actualMetadata instanceof $metadataClass
                || $actualMetadata->toResponseJsonValue() !== $metadata))
        ) {
            throw new RuntimeException('The OpenAI Responses output, metadata or tool choice did not hydrate as declared.');
        }
    }
    unset($document, $example);
    fwrite(STDOUT, "Pinned OpenAI Responses output, metadata and tool choice hydrated from mocked JSON.\n");

    $chatRequests = [];
    $chatResponse = [
        'id' => 'chatcmpl-123',
        'object' => 'chat.completion',
        'created' => 1,
        'model' => 'gpt-4.1',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => 'Hello', 'refusal' => null],
            'finish_reason' => 'stop',
            'logprobs' => null,
        ]],
    ];
    $chatChunk = [
        'id' => 'chatcmpl-123',
        'object' => 'chat.completion.chunk',
        'created' => 1,
        'model' => 'gpt-4.1',
        'choices' => [['index' => 0, 'delta' => ['content' => 'Hello'], 'finish_reason' => null]],
    ];
    $chatHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$chatRequests, $chatResponse, $chatChunk): MockResponse {
        $requestBody = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
        $chatRequests[] = ['method' => $method, 'url' => $url, 'body' => $requestBody];

        if ($requestBody['stream'] === true) {
            return new MockResponse([
                'data: ' . json_encode($chatChunk, JSON_THROW_ON_ERROR) . "\r",
                "\n\r\ndata: [DONE]\n\n",
            ], ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']]);
        }

        return new MockResponse(json_encode($chatResponse, JSON_THROW_ON_ERROR), [
            'http_code' => 200, 'response_headers' => ['Content-Type: application/json'],
        ]);
    });
    $chatClientClass = $config->apiNamespace . '\\ChatApiClient';
    $chatRequestClass = $config->modelNamespace . '\\CreateChatCompletionRequest';
    $chatResponseClass = $config->modelNamespace . '\\CreateChatCompletionResponse';
    $chatChunkClass = $config->modelNamespace . '\\CreateChatCompletionStreamResponse';
    $chatClient = new $chatClientClass($chatHttpClient, 'https://api.example.test/v1');
    $messages = [
        ['role' => 'developer', 'content' => 'Be concise'],
        ['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => 'Describe this image'],
            ['type' => 'image_url', 'image_url' => ['url' => 'https://example.test/image.png']],
        ]],
    ];
    $chat = $chatClient->createChatCompletion($chatRequestClass::fromRequestArray([
        'model' => 'gpt-4.1', 'messages' => $messages, 'stream' => false,
    ]));
    if (!$chat->body instanceof $chatResponseClass
        || $chat->body->id !== 'chatcmpl-123'
        || $chat->body->choices[0]->message->content !== 'Hello'
        || $chat->body->choices[0]->finishReason !== 'stop'
    ) {
        throw new RuntimeException('The OpenAI chat completion JSON response did not hydrate as declared.');
    }

    $stream = $chatClient->createChatCompletion($chatRequestClass::fromRequestArray([
        'model' => 'gpt-4.1', 'messages' => $messages, 'stream' => true,
    ]));
    if (!$stream->body instanceof $streamClass) {
        throw new RuntimeException('The OpenAI chat completion stream was not returned as an SSE stream.');
    }
    $chatEvents = iterator_to_array($stream->body, false);
    if (count($chatEvents) !== 2 || !$chatEvents[0] instanceof $eventClass
        || !$chatEvents[1] instanceof $eventClass || $chatEvents[1]->data !== '[DONE]'
    ) {
        throw new RuntimeException('The OpenAI chat completion stream did not preserve its terminal event.');
    }
    $chunk = $chatEvents[0]->decodeDataAs($chatChunkClass);
    if ($chunk->id !== 'chatcmpl-123' || $chunk->choices[0]->delta->content !== 'Hello') {
        throw new RuntimeException('The OpenAI chat completion chunk did not hydrate as declared.');
    }
    try {
        $chatEvents[1]->decodeDataAs($chatChunkClass);
        throw new RuntimeException('The OpenAI chat completion terminal frame must not decode as a JSON chunk.');
    } catch (JsonException) {
    }
    foreach ($chatRequests as $request) {
        if ($request['method'] !== 'POST'
            || $request['url'] !== 'https://api.example.test/v1/chat/completions'
            || $request['body']['model'] !== 'gpt-4.1'
            || $request['body']['messages'] !== $messages
        ) {
            throw new RuntimeException('The OpenAI chat completion request was not preserved.');
        }
    }
    if (count($chatRequests) !== 2 || $chatRequests[0]['body']['stream'] !== false || $chatRequests[1]['body']['stream'] !== true) {
        throw new RuntimeException('The OpenAI chat completion stream selector was not preserved.');
    }
    $streamError = ['error' => [
        'type' => 'server_error', 'message' => 'Streaming failed', 'code' => null, 'param' => null,
    ]];
    $failedChatClient = new $chatClientClass(new MockHttpClient(new MockResponse([
        'data: ' . json_encode($chatChunk, JSON_THROW_ON_ERROR) . "\n\n",
        'data: ' . json_encode($streamError, JSON_THROW_ON_ERROR) . "\n\n",
    ], ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']])), 'https://api.example.test/v1');
    $failedStream = $failedChatClient->createChatCompletion($chatRequestClass::fromRequestArray([
        'model' => 'gpt-4.1', 'messages' => $messages, 'stream' => true,
    ]));
    $failedEvents = iterator_to_array($failedStream->body, false);
    if (count($failedEvents) !== 2 || !$failedEvents[1] instanceof $eventClass) {
        throw new RuntimeException('The OpenAI chat completion error frame was not preserved.');
    }
    $errorClass = $config->modelNamespace . '\\ErrorResponse';
    $decodedError = $failedEvents[1]->decodeDataAs($errorClass);
    if ($decodedError->error->message !== 'Streaming failed') {
        throw new RuntimeException('The OpenAI chat completion error frame did not hydrate as declared.');
    }
    fwrite(STDOUT, "Pinned OpenAI chat JSON and SSE requests passed against a mock HTTP client.\n");

    $speechRequests = [];
    $speechMediaTypes = ['application/octet-stream', 'audio/mpeg', 'audio/aac', 'audio/opus', 'audio/flac', 'audio/pcm', 'audio/wav'];
    $audioBytes = "\x00\xFF\x80speech\r\n";
    $speechHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$speechRequests, $speechMediaTypes, $audioBytes): MockResponse {
        $speechRequests[] = [
            'method' => $method,
            'url' => $url,
            'body' => json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR),
        ];
        $index = count($speechRequests) - 1;
        if ($index < count($speechMediaTypes)) {
            return new MockResponse($audioBytes, [
                'http_code' => 200,
                'response_headers' => ['Content-Type: ' . $speechMediaTypes[$index], 'X-Request-Id: speech-123'],
            ]);
        }
        if ($index === count($speechMediaTypes)) {
            return new MockResponse([
                "event: speech.audio.delta\r\ndata: {\"type\":\"speech.audio.delta\",\"audio\":\"AP",
                "8=\"}\r\n\r\nevent: speech.audio.done\ndata: {\"type\":\"speech.audio.done\",\"usage\":{\"input_tokens\":1,\"output_tokens\":2,\"total_tokens\":3}}\n\n",
            ], ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']]);
        }

        return new MockResponse('unexpected', ['http_code' => 200, 'response_headers' => ['Content-Type: text/plain']]);
    });
    $speechClientClass = $config->apiNamespace . '\\AudioApiClient';
    $speechRequestClass = $config->modelNamespace . '\\CreateSpeechRequest';
    $speechEventClass = $config->modelNamespace . '\\CreateSpeechResponseStreamEvent';
    $speechDeltaClass = $config->modelNamespace . '\\SpeechAudioDeltaEvent';
    $speechDoneClass = $config->modelNamespace . '\\SpeechAudioDoneEvent';
    $speechClient = new $speechClientClass($speechHttpClient, 'https://api.example.test/v1');
    foreach ($speechMediaTypes as $index => $mediaType) {
        $voice = $index === 0 ? ['id' => 'voice_123'] : 'alloy';
        $speech = $speechClient->createSpeech($speechRequestClass::fromRequestArray([
            'model' => 'gpt-4o-mini-tts', 'input' => 'Hello', 'voice' => $voice, 'stream_format' => 'audio',
        ]));
        if ($speech->body !== $audioBytes || $speech->headers['x-request-id'][0] !== 'speech-123'
            || $speechRequests[$index]['body']['voice'] !== $voice
        ) {
            throw new RuntimeException('The OpenAI speech ' . $mediaType . ' response or voice was not preserved.');
        }
    }
    $speechStream = $speechClient->createSpeech($speechRequestClass::fromRequestArray([
        'model' => 'gpt-4o-mini-tts', 'input' => 'Hello', 'voice' => 'alloy', 'stream_format' => 'sse',
    ]));
    if (!$speechStream->body instanceof $streamClass) {
        throw new RuntimeException('The OpenAI speech stream was not returned as an SSE stream.');
    }
    $speechEvents = iterator_to_array($speechStream->body, false);
    if (count($speechEvents) !== 2 || !$speechEvents[0] instanceof $eventClass || !$speechEvents[1] instanceof $eventClass) {
        throw new RuntimeException('The OpenAI speech stream did not produce both events.');
    }
    $delta = $speechEvents[0]->decodeDataAs($speechEventClass);
    $done = $speechEvents[1]->decodeDataAs($speechEventClass);
    if (!$delta instanceof $speechDeltaClass || base64_decode($delta->audio, true) !== "\x00\xFF"
        || !$done instanceof $speechDoneClass || $done->usage->totalTokens !== 3
    ) {
        throw new RuntimeException('The OpenAI speech stream events did not hydrate as declared.');
    }
    try {
        $speechClient->createSpeech($speechRequestClass::fromRequestArray([
            'model' => 'gpt-4o-mini-tts', 'input' => 'Hello', 'voice' => 'alloy',
        ]));
        throw new RuntimeException('An undeclared speech response content type must be rejected.');
    } catch (UnexpectedValueException) {
    }
    foreach ($speechRequests as $request) {
        if ($request['method'] !== 'POST'
            || $request['url'] !== 'https://api.example.test/v1/audio/speech'
            || $request['body']['model'] !== 'gpt-4o-mini-tts'
            || $request['body']['input'] !== 'Hello'
        ) {
            throw new RuntimeException('The OpenAI speech request was not preserved.');
        }
    }
    if ($speechRequests[count($speechMediaTypes)]['body']['stream_format'] !== 'sse') {
        throw new RuntimeException('The OpenAI speech stream selector was not preserved.');
    }
    fwrite(STDOUT, "Pinned OpenAI speech audio formats and SSE events passed against a mock HTTP client.\n");

    $embeddingRequests = [];
    $embeddingHttpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$embeddingRequests): MockResponse {
        $body = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
        $embeddingRequests[] = ['method' => $method, 'url' => $url, 'body' => $body];
        $vector = $body['encoding_format'] === 'base64' ? 'AACAPw==' : [0.25, -0.5, 1.0];

        return new MockResponse(json_encode([
            'object' => 'list',
            'model' => $body['model'],
            'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => $vector]],
            'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), [
            'http_code' => 200,
            'response_headers' => ['Content-Type: application/json', 'X-Request-Id: embedding-123'],
        ]);
    });
    $embeddingClientClass = $config->apiNamespace . '\\EmbeddingsApiClient';
    $embeddingRequestClass = $config->modelNamespace . '\\CreateEmbeddingRequest';
    $embeddingResponseClass = $config->modelNamespace . '\\CreateEmbeddingResponse';
    $embeddingClient = new $embeddingClientClass($embeddingHttpClient, 'https://api.example.test/v1');
    foreach (['Hello', ['Hello', 'World'], [1212, 318], [[1212, 318], [42]]] as $index => $input) {
        $format = $index === 3 ? 'base64' : 'float';
        $result = $embeddingClient->createEmbedding($embeddingRequestClass::fromRequestArray([
            'model' => 'text-embedding-3-small',
            'input' => $input,
            'encoding_format' => $format,
            'dimensions' => 3,
        ]));
        if ($result->statusCode !== 200 || !$result->body instanceof $embeddingResponseClass
            || $result->headers['x-request-id'][0] !== 'embedding-123'
            || $result->body->usage->totalTokens !== 3
            || $result->body->data[0]->index !== 0
            || $result->body->data[0]->embedding !== ($format === 'base64' ? 'AACAPw==' : [0.25, -0.5, 1.0])
            || $embeddingRequests[$index]['method'] !== 'POST'
            || $embeddingRequests[$index]['url'] !== 'https://api.example.test/v1/embeddings'
            || $embeddingRequests[$index]['body']['input'] !== $input
            || $embeddingRequests[$index]['body']['model'] !== 'text-embedding-3-small'
            || $embeddingRequests[$index]['body']['encoding_format'] !== $format
            || $embeddingRequests[$index]['body']['dimensions'] !== 3
        ) {
            throw new RuntimeException('The OpenAI embedding request or response was not preserved.');
        }
    }
    $embeddingErrorBody = '{"error":{"message":"Invalid input","type":"invalid_request_error","param":"input","code":null}}';
    foreach ([[400, 'application/json'], [401, 'application/json'], [401, 'text/plain'], [403, 'text/plain']] as [$status, $mediaType]) {
        $embeddingErrorClient = new $embeddingClientClass(new MockHttpClient(new MockResponse($embeddingErrorBody, [
            'http_code' => $status, 'response_headers' => ['Content-Type: ' . $mediaType, 'X-Request-Id: embedding-error'],
        ])), 'https://api.example.test/v1');
        try {
            $embeddingErrorClient->createEmbedding($embeddingRequestClass::fromRequestArray([
                'model' => 'text-embedding-3-small', 'input' => 'Hello',
            ]));
            throw new RuntimeException('The OpenAI embedding error must throw an API exception.');
        } catch (RuntimeException $exception) {
            $apiExceptionClass = $config->apiNamespace . '\\Exception\\ApiException';
            if (!$exception instanceof $apiExceptionClass || $exception->statusCode !== $status
                || $exception->operationId !== 'createEmbedding' || $exception->responseBody !== $embeddingErrorBody
                || $exception->headers['x-request-id'][0] !== 'embedding-error'
                || $exception->headers['content-type'][0] !== $mediaType
            ) {
                throw $exception;
            }
        }
    }
    fwrite(STDOUT, "Pinned OpenAI embedding input, output and error examples passed against a mock HTTP client.\n");

    $requests = [];
    $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return new MockResponse(json_encode([
            'id' => 'video_123', 'object' => 'video', 'model' => 'sora-2', 'status' => 'queued',
            'progress' => 0, 'created_at' => 1, 'completed_at' => null, 'expires_at' => null,
            'prompt' => null, 'size' => '720x1280', 'seconds' => '4',
            'remixed_from_video_id' => null, 'error' => null,
        ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']]);
    });
    $videoClientClass = $config->apiNamespace . '\\VideosApiClient';
    $videoClient = new $videoClientClass($httpClient, 'https://api.example.test/v1');
    $jsonBodyClass = $config->modelNamespace . '\\CreateVideoJsonBody';
    $multipartBodyClass = $config->modelNamespace . '\\CreateVideoMultipartBody';
    $response = $videoClient->createVideo('application/json', $jsonBodyClass::fromRequestArray([
        'prompt' => 'A sample video', 'input_reference' => ['file_id' => 'file-123'],
    ]));
    if ($response->body->id !== 'video_123'
        || json_decode($requests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR)['input_reference'] !== ['file_id' => 'file-123']
    ) {
        throw new RuntimeException('The OpenAI video JSON request or response was not preserved.');
    }
    $videoClient->createVideo('multipart/form-data', $multipartBodyClass::fromRequestArray([
        'prompt' => 'A sample video', 'input_reference' => ['file_id' => 'file-123'],
    ]));
    if (!str_contains($requests[1]['options']['body'], "name=\"input_reference\"\r\nContent-Type: application/json\r\n\r\n{\"file_id\":\"file-123\"}\r\n")) {
        throw new RuntimeException('The OpenAI video multipart reference object was not encoded as JSON.');
    }
    $videoClient->createVideo('multipart/form-data', $multipartBodyClass::fromRequestArray([
        'prompt' => 'A sample video', 'input_reference' => "\x00\xFFimage-bytes",
    ]), ['input_reference' => ['filename' => 'reference.png', 'contentType' => 'image/png']]);
    if (!str_contains($requests[2]['options']['body'], "name=\"input_reference\"; filename=\"reference.png\"\r\nContent-Type: image/png\r\n\r\n\x00\xFFimage-bytes\r\n")) {
        throw new RuntimeException('The OpenAI video multipart upload bytes were not preserved.');
    }
    foreach ([
        ['createVideoEdit', '/videos/edits', 'CreateVideoEditJsonBody', 'CreateVideoEditMultipartBody', []],
        ['createVideoExtend', '/videos/extensions', 'CreateVideoExtendJsonBody', 'CreateVideoExtendMultipartBody', ['seconds' => '4']],
    ] as [$method, $path, $jsonModel, $multipartModel, $extra]) {
        $jsonModel = $config->modelNamespace . '\\' . $jsonModel;
        $multipartModel = $config->modelNamespace . '\\' . $multipartModel;
        $base = ['prompt' => 'A sample video', ...$extra];
        $reference = ['id' => 'video_source'];

        $index = count($requests);
        $result = $videoClient->$method('application/json', $jsonModel::fromRequestArray([
            ...$base, 'video' => $reference,
        ]));
        $request = $requests[$index];
        $body = json_decode($request['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        if ($request['method'] !== 'POST'
            || $request['url'] !== 'https://api.example.test/v1' . $path
            || $body['video'] !== $reference || $body['prompt'] !== $base['prompt']
            || (isset($extra['seconds']) && $body['seconds'] !== $extra['seconds'])
            || $result->statusCode !== 200 || $result->body->id !== 'video_123'
        ) {
            throw new RuntimeException('The OpenAI ' . $path . ' JSON request or response was not preserved.');
        }

        $index = count($requests);
        $videoClient->$method('multipart/form-data', $multipartModel::fromRequestArray([
            ...$base, 'video' => $reference,
        ]));
        if (!str_contains($requests[$index]['options']['body'], "name=\"video\"\r\nContent-Type: application/json\r\n\r\n{\"id\":\"video_source\"}\r\n")) {
            throw new RuntimeException('The OpenAI ' . $path . ' multipart reference was not encoded as JSON.');
        }

        $index = count($requests);
        $videoClient->$method('multipart/form-data', $multipartModel::fromRequestArray([
            ...$base, 'video' => "\x00\xFFvideo-bytes",
        ]), ['video' => ['filename' => 'source.mp4', 'contentType' => 'video/mp4']]);
        $multipart = $requests[$index]['options']['body'];
        if (!str_contains($multipart, "name=\"video\"; filename=\"source.mp4\"\r\nContent-Type: video/mp4\r\n\r\n\x00\xFFvideo-bytes\r\n")
            || !str_contains($multipart, "name=\"prompt\"\r\nContent-Type: text/plain\r\n\r\nA sample video\r\n")
            || (isset($extra['seconds']) && !str_contains($multipart, "name=\"seconds\"\r\nContent-Type: text/plain\r\n\r\n4\r\n"))
        ) {
            throw new RuntimeException('The OpenAI ' . $path . ' multipart upload or fields were not preserved.');
        }
    }
    fwrite(STDOUT, "Pinned OpenAI video creation, edit and extension JSON and multipart requests passed against a mock HTTP client.\n");

    CorpusSupport::checkGeneratedCorpus($config->outputDir, $projectRoot, $config, '2G', true);

    $serverConfig = clone $config;
    $serverConfig->outputDir = $runs->newCasePath('openai-symfony-server');
    $serverConfig->generationTarget = GenerationTarget::Server;
    $serverConfig->modelNamespace = 'Generated\\OpenAiSymfonyServer\\Model';
    $serverConfig->apiNamespace = 'Generated\\OpenAiSymfonyServer\\Api';
    fwrite(STDOUT, "\nOpenAI Symfony server @ {$entry['revision']}\n");
    fwrite(STDOUT, "Excluded multipart operations in this configuration: createTranscription, createImageEdit, createImageVariation.\n");
    $diagnostics = CorpusSupport::generate(
        new OpenApiService(new OpenApiLoader(), new FileWriter()),
        $serverConfig,
        $projectRoot,
    );
    fwrite(STDOUT, 'Generation diagnostics: ' . count($diagnostics->all()) . "\n");
    CorpusSupport::checkGeneratedAutoload($serverConfig, $projectRoot, 'OpenAI Symfony server', '2G');
    CorpusSupport::checkGeneratedCorpus($serverConfig->outputDir, $projectRoot, $serverConfig, '2G', true);
} catch (ValidationException $exception) {
    foreach ($exception->diagnostics->all() as $diagnostic) {
        fwrite(STDERR, (string) $diagnostic . "\n");
    }
    $exitCode = 1;
} catch (Throwable $exception) {
    fwrite(STDERR, "[generator/check failure] {$exception}\n");
    $exitCode = 1;
} finally {
    $runs->cleanup();
}

exit($exitCode);
