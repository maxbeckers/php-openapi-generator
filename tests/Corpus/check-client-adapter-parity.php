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

if (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-client-adapter-parity.php\n");
    exit(2);
}

$projectRoot = dirname(__DIR__, 2);
$corpusRoot = $projectRoot . '/var/corpus';
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$runs = new CorpusRunDirectory($corpusRoot . '/runs', false);
$exitCode = 0;

try {
    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    foreach (['github', 'openai'] as $specification) {
        $entry = $manifest[$specification];
        $input = $corpusRoot . '/downloads/' . $specification . '.yaml';
        CorpusSupport::verifyInput($input, $entry['sha256']);

        foreach ([HttpClientAdapter::Guzzle, HttpClientAdapter::Psr18] as $adapter) {
            $label = $specification . '-' . $adapter->value . '-client';
            $config = new GeneratorConfig();
            $config->specFile = $input;
            $config->outputDir = $runs->newCasePath($label);
            $config->phpVersion = '8.2';
            $config->generationTarget = GenerationTarget::Client;
            $config->frameworkTarget = FrameworkTarget::Symfony;
            $config->httpClient = $adapter;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->strictSpecValidation = true;
            $config->allowNullableObjectIntersection = true;
            $config->autoEnableClientCompatibility = true;
            $config->modelNamespace = 'Generated\\' . ucfirst($specification) . '\\' . ucfirst($adapter->value) . '\\Model';
            $config->apiNamespace = 'Generated\\' . ucfirst($specification) . '\\' . ucfirst($adapter->value) . '\\Api';
            $config->apiOutputDir = 'Api';

            fwrite(STDOUT, "\n{$label} @ {$entry['revision']}\n");
            $diagnostics = CorpusSupport::generate($service, $config, $projectRoot);
            CorpusSupport::assertSnapshot([], CorpusSupport::snapshot($diagnostics));
            CorpusSupport::checkGeneratedAutoload($config, $projectRoot, $label, '2G');
        }
    }

    fwrite(STDOUT, "\nGitHub and OpenAI Guzzle/PSR-18 clients passed generation, PHP syntax, and autoload checks.\n");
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
