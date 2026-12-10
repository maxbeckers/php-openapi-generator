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
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$arguments = array_slice($argv, 1);
if (array_diff($arguments, ['--retain-output']) !== []
    || count($arguments) !== count(array_unique($arguments))
) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-github-symfony.php [--retain-output]\n");
    exit(2);
}

$projectRoot = dirname(__DIR__, 2);
$corpusRoot = $projectRoot . '/var/corpus';
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$entry = $manifest['github'];
$input = $corpusRoot . '/downloads/github.yaml';
$runs = new CorpusRunDirectory($corpusRoot . '/runs', in_array('--retain-output', $arguments, true));
$exitCode = 0;

try {
    CorpusSupport::verifyInput($input, $entry['sha256']);
    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    $cases = [];
    foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
        $label = 'github-symfony-' . $target->value;
        $config = new GeneratorConfig();
        $config->specFile = $input;
        $config->outputDir = $runs->newCasePath($label);
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->allowNullableObjectIntersection = true;
        $config->autoEnableSymfonyCompatibility = true;
        $config->modelNamespace = 'Generated\\GithubSymfony\\Model';
        $config->apiNamespace = 'Generated\\GithubSymfony\\Api';
        $config->apiOutputDir = 'Api';

        fwrite(STDOUT, "\n{$label} @ {$entry['revision']}\n");
        $diagnostics = CorpusSupport::generate($service, $config, $projectRoot);
        foreach ($diagnostics->all() as $diagnostic) {
            fwrite(STDOUT, (string) $diagnostic . "\n");
        }
        $cases[$label] = $config;
    }
    foreach ($cases as $label => $config) {
        CorpusSupport::checkGeneratedAutoload($config, $projectRoot, $label, '2G');
    }
    // The autoload check loads every generated PHP declaration, including syntax validation.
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
