<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusRunDirectory;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport;
use MaxBeckers\YamlParser\YamlParser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-github-contents-symfony.php\n");
    exit(2);
}

$projectRoot = dirname(__DIR__, 2);
$corpusRoot = $projectRoot . '/var/corpus';
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$entry = $manifest['github'];
$input = $corpusRoot . '/downloads/github.yaml';
$runs = new CorpusRunDirectory($corpusRoot . '/runs', false);
$exitCode = 0;

try {
    CorpusSupport::verifyInput($input, $entry['sha256']);
    $config = new GeneratorConfig();
    $config->specFile = $input;
    $config->outputDir = $runs->newCasePath('github-contents-symfony-client');
    $config->phpVersion = '8.2';
    $config->generationTarget = GenerationTarget::Client;
    $config->frameworkTarget = FrameworkTarget::Symfony;
    $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
    $config->validationStrategy = ValidationStrategy::NativeMethod;
    $config->typedResponses = true;
    $config->allowNullableObjectIntersection = true;
    $config->jsonResponseMediaTypes = ['application/vnd.github.object'];
    $config->includeOperationIds = ['repos/get-content'];
    $config->modelNamespace = 'Generated\\GithubContentsCorpus\\Model';
    $config->apiNamespace = 'Generated\\GithubContentsCorpus\\Api';
    $config->apiOutputDir = 'Api';

    fwrite(STDOUT, "GitHub contents Symfony client @ {$entry['revision']}\n");
    CorpusSupport::generate(new OpenApiService(new OpenApiLoader(), new FileWriter()), $config, $projectRoot);
    CorpusSupport::checkGeneratedAutoload($config, $projectRoot, 'GitHub contents Symfony client', '2G');

    $prefix = 'Generated\\GithubContentsCorpus\\';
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

    $document = (new YamlParser())->parsePlainArray(CorpusSupport::readFile($input));
    $examples = $document['components']['examples'];
    unset($document);
    $clientClass = $config->apiNamespace . '\\ReposApiClient';
    $unionClass = $config->modelNamespace . '\\ReposGetContentResponse200ApplicationJson';
    $normalizeJson = static function (mixed $value) use (&$normalizeJson): mixed {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties);

            return (object) array_map($normalizeJson, $properties);
        }
        if (is_array($value)) {
            return array_map($normalizeJson, $value);
        }

        return $value;
    };

    foreach (['file', 'directory', 'symlink', 'submodule'] as $kind) {
        $value = $examples['content-file-response-if-content-is-a-' . $kind]['value'];
        $body = json_encode($value, JSON_THROW_ON_ERROR);
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $body): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse($body, ['http_code' => 200, 'response_headers' => ['Content-Type: application/json', 'X-Trace: contents']]);
        });
        $client = new $clientClass($httpClient, 'https://api.example.test');
        $response = $client->reposGetContent('octo cat', 'repo', 'docs/read me', 'main', null);
        if ($requests[0][0] !== 'GET'
            || $requests[0][1] !== 'https://api.example.test/repos/octo%20cat/repo/contents/docs/read%20me?ref=main'
            || ($requests[0][2]['body'] ?? '') !== ''
            || $response->statusCode !== 200
            || ($response->headers['x-trace'][0] ?? null) !== 'contents'
            || !$response->body instanceof $unionClass
            || json_encode($normalizeJson(json_decode($body, false, 512, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR)
                !== json_encode($normalizeJson(json_decode(json_encode($response->body->toResponseJsonValue(), JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR)
        ) {
            throw new RuntimeException("GitHub contents {$kind} example was not preserved.");
        }
    }

    $vendorBody = json_encode($examples['content-file-response-if-content-is-a-directory-object']['value'], JSON_THROW_ON_ERROR);
    $client = new $clientClass(new MockHttpClient(new MockResponse($vendorBody, [
        'http_code' => 200,
        'response_headers' => ['Content-Type: application/vnd.github.object'],
    ])), 'https://api.example.test');
    $response = $client->reposGetContent('octocat', 'repo', 'src', null, null);
    $treeClass = $config->modelNamespace . '\\ContentTree';
    if (!$response->body instanceof $treeClass || $response->body->name !== 'src') {
        throw new RuntimeException('GitHub contents vendor object example was not hydrated.');
    }

    foreach ([[], ['Content-Type: text/plain'], ['Content-Type: application/json', 'Content-Type: application/vnd.github.object']] as $headers) {
        $client = new $clientClass(new MockHttpClient(new MockResponse('[]', [
            'http_code' => 200,
            'response_headers' => $headers,
        ])), 'https://api.example.test');
        try {
            $client->reposGetContent('octocat', 'repo', 'src', null, null);
            throw new RuntimeException('GitHub contents accepted missing, undeclared or duplicate Content-Type.');
        } catch (UnexpectedValueException) {
        }
    }
    CorpusSupport::checkGeneratedCorpus($config->outputDir, $projectRoot, $config, '4G');

    $serverConfig = clone $config;
    $serverConfig->outputDir = $runs->newCasePath('github-contents-symfony-server');
    $serverConfig->generationTarget = GenerationTarget::Server;
    $serverConfig->modelNamespace = 'Generated\\GithubContentsCorpusServer\\Model';
    $serverConfig->apiNamespace = 'Generated\\GithubContentsCorpusServer\\Api';
    CorpusSupport::generate(new OpenApiService(new OpenApiLoader(), new FileWriter()), $serverConfig, $projectRoot);
    CorpusSupport::checkGeneratedAutoload($serverConfig, $projectRoot, 'GitHub contents Symfony server', '2G');

    $serverOutput = $serverConfig->outputDir;
    $serverPrefix = 'Generated\\GithubContentsCorpusServer\\';
    $serverLoader = static function (string $class) use ($serverOutput, $serverPrefix): void {
        if (!str_starts_with($class, $serverPrefix)) {
            return;
        }
        $path = $serverOutput . DIRECTORY_SEPARATOR
            . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($serverPrefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    };
    spl_autoload_register($serverLoader);
    eval('namespace Generated\\GithubContentsCorpusServer\\Api;
        final class ContentsController extends ReposApiController {
            public mixed $result;
            public array $calls = [];
            public function reposGetContent(string $owner, string $repo, string $path, ?string $ref, mixed $body): ApiResponse {
                $this->calls[] = [$owner, $repo, $path, $ref, $body];
                return new ApiResponse(200, $this->result, ["Content-Type" => "application/json", "X-Trace" => "server"]);
            }
        }');
    $controllerClass = $serverConfig->apiNamespace . '\\ContentsController';
    $serverUnionClass = $serverConfig->modelNamespace . '\\ReposGetContentResponse200ApplicationJson';
    $controller = new $controllerClass();
    $directory = $examples['content-file-response-if-content-is-a-directory']['value'];
    $controller->result = $serverUnionClass::fromResponseArray($directory);
    $request = Request::create('/repos/octocat/repo/contents/docs?ref=main');
    $request->attributes->add(['owner' => 'octocat', 'repo' => 'repo', 'path' => 'docs']);
    $response = $controller->reposGetContentAction($request);
    if ($controller->calls !== [['octocat', 'repo', 'docs', 'main', null]]
        || $response->getStatusCode() !== 200
        || $response->headers->get('Content-Type') !== 'application/json'
        || $response->headers->get('X-Trace') !== 'server'
        || json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR) !== $directory
    ) {
        throw new RuntimeException('GitHub contents server did not preserve an absent request body and directory response.');
    }
    $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use ($controller): MockResponse {
        $request = Request::create($url, $method, [], [], [], [], $options['body'] ?? '');
        $request->attributes->add(['owner' => 'octocat', 'repo' => 'repo', 'path' => 'docs']);
        $response = $controller->reposGetContentAction($request);
        $headers = [];
        foreach ($response->headers->all() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }

        return new MockResponse((string) $response->getContent(), [
            'http_code' => $response->getStatusCode(),
            'response_headers' => $headers,
        ]);
    });
    $client = new $clientClass($httpClient, 'https://api.example.test');
    $roundTrip = $client->reposGetContent('octocat', 'repo', 'docs', 'main', null);
    if (!$roundTrip->body instanceof $unionClass
        || $roundTrip->body->data !== $directory
        || ($roundTrip->headers['x-trace'][0] ?? null) !== 'server'
        || $controller->calls[1] !== ['octocat', 'repo', 'docs', 'main', null]
    ) {
        throw new RuntimeException('GitHub contents did not round-trip between generated Symfony client and server.');
    }
    CorpusSupport::checkGeneratedCorpus($serverConfig->outputDir, $projectRoot, $serverConfig, '4G');
    fwrite(STDOUT, "Pinned GitHub contents client examples and client/server round-trip passed.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "[generator/check failure] {$exception}\n");
    $exitCode = 1;
} finally {
    if (isset($loader)) {
        spl_autoload_unregister($loader);
    }
    if (isset($serverLoader)) {
        spl_autoload_unregister($serverLoader);
    }
    $runs->cleanup();
}

exit($exitCode);
