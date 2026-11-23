<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\LocalReferenceResolver;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$mode = $argv[1] ?? 'check';
$selected = $argv[2] ?? 'all';
if (!in_array($mode, ['download', 'check', 'record-diagnostics'], true) || count($argv) > 3) {
    fwrite(STDERR, "Usage: php tests/Corpus/run.php [download|check|record-diagnostics] [github|openai|adyen|all]\n");
    exit(1);
}

$projectRoot = dirname(__DIR__, 2);
$root = $projectRoot . '/var/corpus';
$manifest = json_decode(file_get_contents(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
if ($selected !== 'all') {
    if (!isset($manifest[$selected])) {
        fwrite(STDERR, 'Unknown corpus specification: ' . $selected . "\n");
        exit(1);
    }
    $manifest = [$selected => $manifest[$selected]];
}

foreach ($manifest as $id => $entry) {
    $label = $id . '@' . $entry['revision'];
    fwrite(STDOUT, "\n=== {$label} ({$entry['support']}) ===\n");
    $file = $root . '/downloads/' . $id . '.yaml';
    try {
        if ($mode === 'download') {
            CorpusSupport::download($entry['url'], $file, $entry['sha256']);
            continue;
        }
        CorpusSupport::verifyInput($file, $entry['sha256']);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, "[input failure] {$label}: {$exception->getMessage()}\n");
        exit(2);
    }

    // Inputs are immutable within a run. Reuse parsing, not resolved/filter state.
    $resolver = new class () extends LocalReferenceResolver {
        /** @var array<string, array<string, mixed>> */
        private array $parsed = [];

        protected function parseDocument(string $path): array
        {
            return $this->parsed[$path] ??= parent::parseDocument($path);
        }
    };
    $service = new OpenApiService(new OpenApiLoader($resolver), new FileWriter());
    $cases = ['server-contracts' => null];
    foreach (HttpClientAdapter::cases() as $adapter) {
        $cases['client-' . $adapter->value] = $adapter;
    }
    $recorded = null;
    foreach ($cases as $case => $adapter) {
        $context = $label . ' / ' . $case;
        fwrite(STDOUT, "\n{$context}\n");
        // A unique directory prevents stale generated files from passing checks.
        $directory = $root . '/runs/' . $id . '-' . $case . '-' . bin2hex(random_bytes(6));
        $config = new GeneratorConfig();
        $config->specFile = $file;
        $config->strictSpecValidation = true;
        $config->phpVersion = '8.2';
        $config->outputDir = $directory;
        $namespace = 'Generated\\Corpus\\' . ucfirst($id) . '\\'
            . str_replace('-', '', ucwords($case, '-'));
        $config->modelNamespace = $namespace . '\\Model';
        $config->apiNamespace = $namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = $adapter === null ? GenerationTarget::Server : GenerationTarget::Client;
        if ($adapter !== null) {
            $config->httpClient = $adapter;
        }
        $expectedFile = __DIR__ . '/expected/' . $id . '.json';
        try {
            try {
                $diagnostics = $service->generate($config, $projectRoot);
            } catch (ValidationException $exception) {
                $diagnostics = $exception->diagnostics;
            }
            $actual = CorpusSupport::snapshot($diagnostics);
            CorpusSupport::writeJson(
                $root . '/reports/' . $id . '-' . $case . '.json',
                [
                    'specification' => $label,
                    'case' => $case,
                    'diagnostics' => array_map(static fn ($diagnostic): string => (string) $diagnostic, $diagnostics->all()),
                ],
            );

            if ($entry['support'] === 'unsupported') {
                if (!$diagnostics->hasErrors() || is_dir($directory)) {
                    throw new RuntimeException('Expected an explicit preflight rejection without output. Review the support status.');
                }
                if ($mode === 'record-diagnostics') {
                    if ($recorded === null) {
                        CorpusSupport::writeJson($expectedFile, $actual);
                        $recorded = $actual;
                    } else {
                        CorpusSupport::assertSnapshot($recorded, $actual);
                    }
                    fwrite(STDOUT, 'Recorded ' . count($actual) . " diagnostics; review the baseline diff.\n");
                    continue;
                }
                if (!is_file($expectedFile)) {
                    throw new RuntimeException('Missing diagnostic expectations: ' . $expectedFile);
                }
                $expected = json_decode(file_get_contents($expectedFile), true, 512, JSON_THROW_ON_ERROR);
                CorpusSupport::assertSnapshot($expected, $actual);
                fwrite(STDOUT, 'EXPECTED UNSUPPORTED: matched ' . count($actual) . " exact diagnostics; no code generated.\n");
                continue;
            }
            if ($entry['support'] !== 'supported') {
                throw new RuntimeException('Unknown corpus support status: ' . $entry['support']);
            }
            CorpusSupport::assertSnapshot([], $actual);
            checkGeneratedCorpus($directory, $projectRoot);
        } catch (Throwable $exception) {
            fwrite(STDERR, "[generator/check failure] {$context}: {$exception}\n");
            fwrite(STDERR, "Template sources: templates/php82/model, templates/php82/client, templates/php82/server.\n");
            exit(1);
        }
    }
}

function checkGeneratedCorpus(string $directory, string $projectRoot): void
{
    $files = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            CorpusSupport::run([PHP_BINARY, '-l', $file->getPathname()], 'PHP syntax: ' . $file->getFilename());
            $files++;
        }
    }
    if ($files === 0) {
        throw new RuntimeException('Generation produced no PHP files.');
    }
    CorpusSupport::run([
        PHP_BINARY, $projectRoot . '/vendor/phpstan/phpstan/phpstan.phar',
        'analyse', '--configuration=' . __DIR__ . '/phpstan.neon',
        '--memory-limit=2G', '--no-progress', $directory,
    ], 'PHPStan level 8: ' . $directory);
}
