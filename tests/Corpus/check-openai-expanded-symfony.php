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

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (count($argv) !== 1) {
    fwrite(STDERR, "Usage: php tests/Corpus/check-openai-expanded-symfony.php\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$input = $root . '/var/corpus/downloads/openai.yaml';
$runs = new CorpusRunDirectory($root . '/var/corpus/runs', false);
$exitCode = 0;
try {
    CorpusSupport::verifyInput($input, $manifest['openai']['sha256']);
    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    foreach ([GenerationTarget::Client, GenerationTarget::Server] as $target) {
        $side = ucfirst($target->value);
        $config = new GeneratorConfig();
        $config->specFile = $input;
        $config->outputDir = $runs->newCasePath('openai-expanded-symfony-' . $target->value);
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::Symfony;
        $config->httpClient = HttpClientAdapter::SymfonyHttpClient;
        $config->allowNullableObjectIntersection = true;
        $config->autoEnableSymfonyCompatibility = true;
        $config->modelNamespace = 'Generated\\OpenAiExpanded\\' . $side . '\\Model';
        $config->apiNamespace = 'Generated\\OpenAiExpanded\\' . $side . '\\Api';
        $config->apiOutputDir = 'Api';

        fwrite(STDOUT, "OpenAI Symfony {$target->value}: generating all operations\n");
        CorpusSupport::generate($service, $config, $root);
        CorpusSupport::checkGeneratedCorpus($config->outputDir, $root, $config, '4G');
        CorpusSupport::checkGeneratedAutoload($config, $root, 'OpenAI expanded Symfony ' . $target->value, '2G');
    }
    fwrite(STDOUT, "Expanded OpenAI Symfony generation and autoload passed for all operations.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "[generator/check failure] {$exception}\n");
    $exitCode = 1;
} finally {
    $runs->cleanup();
}

exit($exitCode);
