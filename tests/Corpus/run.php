<?php

declare(strict_types=1);

use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Generator\NamingStrategy;
use MaxBeckers\OpenApiGenerator\Generator\OperationContextBuilder;
use MaxBeckers\OpenApiGenerator\Generator\OperationFilter;
use MaxBeckers\OpenApiGenerator\Generator\SchemaResolver;
use MaxBeckers\OpenApiGenerator\Generator\TemplateEngine;
use MaxBeckers\OpenApiGenerator\Generator\WebhookGenerator;
use MaxBeckers\OpenApiGenerator\Loader\LocalReferenceResolver;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusRunDirectory;
use MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use MaxBeckers\YamlParser\YamlParser;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$arguments = array_slice($argv, 1);
$retain = in_array('--retain-output', $arguments, true);
$positionals = array_values(array_filter($arguments, static fn (string $arg): bool => $arg !== '--retain-output'));
$mode = $positionals[0] ?? 'check';
$selected = $positionals[1] ?? 'all';
if (!in_array($mode, ['download', 'check', 'check-webhooks', 'upstream', 'apis-guru', 'apis-guru-all', 'apis-guru-full'], true)
    || count($positionals) > 2 || count($arguments) - count($positionals) > 1
    || ($retain && !in_array($mode, ['check', 'check-webhooks', 'apis-guru-full'], true))
) {
    fwrite(STDERR, "Usage: php tests/Corpus/run.php [download|check|check-webhooks|upstream|apis-guru|apis-guru-all|apis-guru-full] [github|openai|adyen|all|count|0,3,5] [--retain-output]\n");
    exit(1);
}

$projectRoot = dirname(__DIR__, 2);
$root = $projectRoot . '/var/corpus';
$runs = new CorpusRunDirectory($root . '/runs', $retain);
register_shutdown_function(static function () use ($runs): void {
    try {
        $runs->cleanup();
    } catch (Throwable $exception) {
        fwrite(STDERR, '[cleanup failure] ' . $exception->getMessage() . "\n");
        exit(1);
    }
});
if (in_array($mode, ['apis-guru', 'apis-guru-all', 'apis-guru-full'], true)) {
    if ($mode === 'apis-guru-all' && isset($positionals[1])) {
        fwrite(STDERR, "[input failure] apis-guru-all does not accept a selection argument.\n");
        exit(2);
    }
    try {
        $indexes = $mode === 'apis-guru-all'
            ? range(0, CorpusSupport::APIS_GURU_MAX_SMOKE_SPECS - 1)
            : CorpusSupport::parseApisGuruSelection($positionals[1] ?? (string) ($mode === 'apis-guru-full'
                ? CorpusSupport::APIS_GURU_MAX_SMOKE_SPECS
                : CorpusSupport::APIS_GURU_DEFAULT_SMOKE_SPECS));
    } catch (RuntimeException $exception) {
        fwrite(STDERR, '[input failure] ' . $exception->getMessage() . "\n");
        exit(2);
    }
    checkApisGuru($indexes, $projectRoot, $mode === 'apis-guru-full', $runs);
    exit(0);
}

$manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
if ($selected !== 'all') {
    if (!isset($manifest[$selected])) {
        fwrite(STDERR, 'Unknown corpus specification: ' . $selected . "\n");
        exit(1);
    }
    $manifest = [$selected => $manifest[$selected]];
}
if ($mode === 'upstream') {
    checkUpstreamRevisions($manifest);
    exit(0);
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
    if ($mode === 'check-webhooks') {
        try {
            checkWebhookContracts($file, $id, $projectRoot, $runs);
        } catch (Throwable $exception) {
            fwrite(STDERR, "[generator/check failure] {$label} / webhooks: {$exception}\n");
            exit(1);
        }
        continue;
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
    $cases = [];
    if ($entry['support'] === 'configured') {
        foreach ([FrameworkTarget::Symfony, FrameworkTarget::Laravel, FrameworkTarget::Psr15] as $framework) {
            $cases['server-' . $framework->value . '-compatible'] = [
                'adapter' => null,
                'framework' => $framework,
                'compatibility' => true,
            ];
        }
        foreach (HttpClientAdapter::cases() as $adapter) {
            $cases['client-' . $adapter->value . '-compatible'] = [
                'adapter' => $adapter,
                'framework' => null,
                'compatibility' => true,
            ];
        }
    } elseif ($entry['support'] === 'supported') {
        $cases['server-contracts'] = ['adapter' => null, 'framework' => null, 'compatibility' => false];
        foreach (HttpClientAdapter::cases() as $adapter) {
            $cases['client-' . $adapter->value] = [
                'adapter' => $adapter,
                'framework' => null,
                'compatibility' => false,
            ];
        }
    } else {
        throw new RuntimeException('Unknown corpus support status: ' . $entry['support']);
    }
    foreach ($cases as $case => $caseConfig) {
        $adapter = $caseConfig['adapter'];
        $context = $label . ' / ' . $case;
        fwrite(STDOUT, "\n{$context}\n");
        // A unique directory prevents stale generated files from passing checks.
        $directory = $runs->newCasePath($id . '-' . $case);
        $config = new GeneratorConfig();
        $config->specFile = $file;
        $config->strictSpecValidation = true;
        $config->validationStrategy = ValidationStrategy::NativeMethod;
        $config->phpVersion = '8.2';
        $config->outputDir = $directory;
        $namespace = 'Generated\\Corpus\\' . ucfirst($id) . '\\'
            . str_replace('-', '', ucwords($case, '-'));
        $config->modelNamespace = $namespace . '\\Model';
        $config->apiNamespace = $namespace . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = $adapter === null ? GenerationTarget::Server : GenerationTarget::Client;
        if ($caseConfig['framework'] !== null) {
            $config->frameworkTarget = $caseConfig['framework'];
        }
        if ($adapter !== null) {
            $config->httpClient = $adapter;
        }
        if ($caseConfig['compatibility']) {
            $config->allowNullableObjectIntersection = true;
            if ($config->generationTarget === GenerationTarget::Client) {
                $config->autoEnableClientCompatibility = true;
            } else {
                $config->autoEnableServerCompatibility = true;
            }
        }
        try {
            try {
                $diagnostics = CorpusSupport::generate($service, $config, $projectRoot);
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

            CorpusSupport::assertSnapshot([], $actual);
            CorpusSupport::checkGeneratedCorpus($directory, $projectRoot, $config, '4G');
            CorpusSupport::checkGeneratedAutoload(
                $config,
                $projectRoot,
                $context,
                $caseConfig['compatibility'] ? '2G' : null,
            );
            fwrite(STDOUT, "GENERATED: no diagnostics.\n");
        } catch (Throwable $exception) {
            fwrite(STDERR, "[generator/check failure] {$context}: {$exception}\n");
            exit(1);
        }
    }
}

/**
 * @param array<string, array<string, mixed>> $manifest
 */
function checkUpstreamRevisions(array $manifest): void
{
    foreach ($manifest as $id => $entry) {
        $failure = null;
        $revision = null;
        $repository = parse_url($entry['repository']);
        $segments = explode('/', trim($repository['path'] ?? '', '/'));
        if (
            ($repository['scheme'] ?? null) !== 'https'
            || ($repository['host'] ?? null) !== 'github.com'
            || count($segments) !== 2
            || !preg_match('/^[A-Za-z0-9_.-]+$/', $segments[0])
            || !preg_match('/^[A-Za-z0-9_.-]+$/', $segments[1])
        ) {
            fwrite(STDERR, "[input failure] {$id}: invalid GitHub repository URL in corpus manifest.\n");
            exit(2);
        }

        $temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'corpus-upstream-' . bin2hex(random_bytes(6)) . '.json';
        try {
            $url = 'https://api.github.com/repos/' . $segments[0] . '/' . $segments[1] . '/commits?per_page=1';
            CorpusSupport::fetch($url, $temporary, 1024 * 1024);
            $commits = json_decode(CorpusSupport::readFile($temporary), true, 512, JSON_THROW_ON_ERROR);
            $head = is_array($commits) ? ($commits[0] ?? null) : null;
            $revision = is_array($head) ? ($head['sha'] ?? null) : null;
            if (!is_string($revision) || !preg_match('/^[a-f0-9]{40}$/', $revision)) {
                throw new RuntimeException('GitHub returned an invalid latest commit response.');
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        }
        if (is_file($temporary) && !unlink($temporary)) {
            $failure = new RuntimeException('Unable to remove temporary response: ' . $temporary, 0, $failure);
        }
        if ($failure !== null) {
            fwrite(STDERR, "[input failure] {$id}: unable to inspect upstream revision: {$failure->getMessage()}\n");
            exit(2);
        }

        if ($revision === null) {
            fwrite(STDERR, "[input failure] {$id}: upstream revision was not returned.\n");
            exit(2);
        }
        $status = hash_equals($entry['revision'], $revision) ? 'UNCHANGED' : 'UPDATE AVAILABLE';
        fwrite(STDOUT, $status . ' ' . $id . ': pinned ' . $entry['revision'] . '; upstream ' . $revision . "\n");
    }

    fwrite(STDOUT, "Inspection only: pinned inputs and diagnostic baselines were not changed.\n");
}

/**
 * @param list<int> $indexes
 */
function checkApisGuru(array $indexes, string $projectRoot, bool $full, CorpusRunDirectory $runs): void
{
    $catalogFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'corpus-apis-guru-' . bin2hex(random_bytes(6)) . '.json';
    $catalogFailure = null;
    $specifications = [];
    try {
        CorpusSupport::fetch('https://api.apis.guru/v2/list.json', $catalogFile, 16 * 1024 * 1024);
        $catalog = json_decode(CorpusSupport::readFile($catalogFile), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($catalog)) {
            throw new RuntimeException('APIs.guru returned an invalid catalog.');
        }
        $specifications = CorpusSupport::selectApisGuruSpecs($catalog, $indexes);
    } catch (Throwable $exception) {
        $catalogFailure = $exception;
    }
    if (is_file($catalogFile) && !unlink($catalogFile)) {
        $catalogFailure = new RuntimeException(
            'Unable to remove temporary APIs.guru catalog: ' . $catalogFile,
            0,
            $catalogFailure ?? null,
        );
    }
    if ($catalogFailure !== null) {
        fwrite(STDERR, "[input failure] APIs.guru catalog: {$catalogFailure->getMessage()}\n");
        exit(2);
    }

    $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
    $failed = false;
    foreach ($specifications as $index => $specification) {
        $label = '[' . $indexes[$index] . '] ' . $specification['id'] . '@' . $specification['version']
            . ' (OpenAPI ' . $specification['openapiVersion'] . ')';
        fwrite(STDOUT, "Focus: {$specification['focus']}\n");
        fflush(STDOUT);
        $input = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'corpus-apis-guru-' . bin2hex(random_bytes(6)) . '.json';
        $stagedDirectory = null;
        $inputFailure = null;
        try {
            CorpusSupport::fetch($specification['url'], $input, 5 * 1024 * 1024);
            $document = (new YamlParser())->parsePlainArray(CorpusSupport::readFile($input));
            if ($document === []) {
                throw new RuntimeException('The downloaded document is empty.');
            }
            if ($specification['id'] === 'digitalocean.com') {
                $staged = CorpusSupport::stageDigitalOceanInput($input);
                $stagedDirectory = $staged['directory'];
                if (!unlink($input)) {
                    throw new RuntimeException('Unable to remove the original DigitalOcean API document.');
                }
                $input = $staged['file'];
            }
        } catch (Throwable $exception) {
            $inputFailure = $exception;
        }
        if ($inputFailure !== null) {
            if ($stagedDirectory !== null) {
                CorpusSupport::removeDigitalOceanStagingDirectory($stagedDirectory);
            } elseif (is_file($input) && !unlink($input)) {
                $inputFailure = new RuntimeException('Unable to remove temporary input: ' . $input, 0, $inputFailure);
            }
            fwrite(STDERR, "[input failure] {$label}: {$inputFailure->getMessage()}\n");
            exit(2);
        }

        $diagnostics = null;
        $generatorFailure = null;
        try {
            $config = new GeneratorConfig();
            $config->specFile = $input;
            $config->strictSpecValidation = true;
            $config->validationStrategy = ValidationStrategy::NativeMethod;
            $config->phpVersion = '8.2';
            $config->outputDir = $full
                ? $runs->newCasePath('apis-guru-' . $indexes[$index])
                : sys_get_temp_dir();
            $config->generationTarget = GenerationTarget::Client;
            $config->httpClient = HttpClientAdapter::Guzzle;
            $namespace = 'Generated\\ApisGuru\\Smoke' . ($index + 1);
            $config->modelNamespace = $namespace . '\\Model';
            $config->apiNamespace = $namespace . '\\Api';
            $config->apiOutputDir = 'Api';

            if ($full) {
                fwrite(STDOUT, "Generated output: {$config->outputDir}\n");
                $diagnostics = CorpusSupport::generateAndCheck($service, $config, $projectRoot, $label . ' / client-guzzle');
            } else {
                $diagnostics = CorpusSupport::validate($service, $config, $projectRoot);
            }
        } catch (ValidationException $exception) {
            $diagnostics = $exception->diagnostics;
        } catch (Throwable $exception) {
            $generatorFailure = $exception;
        }
        if ($stagedDirectory !== null) {
            CorpusSupport::removeDigitalOceanStagingDirectory($stagedDirectory);
        } elseif (is_file($input) && !unlink($input)) {
            fwrite(STDERR, "[input failure] Unable to remove temporary input: {$input}\n");
            exit(2);
        }
        if ($generatorFailure !== null) {
            $failureContext = $full ? $label . ' / client-guzzle' : $label;
            fwrite(STDERR, "[generator/check failure] {$failureContext}: {$generatorFailure}\n");
            $failed = true;
            continue;
        }
        $counts = [];
        $errors = 0;
        foreach ($diagnostics->all() as $diagnostic) {
            $key = $diagnostic->severity . ' ' . $diagnostic->code;
            $counts[$key] ??= ['count' => 0, 'pointer' => $diagnostic->pointer];
            $counts[$key]['count']++;
            if ($diagnostic->severity === 'error') {
                $errors++;
            }
        }
        foreach ($counts as $key => $details) {
            fwrite(STDOUT, '  ' . $key . ': ' . $details['count']
                . ' (example pointer: ' . ($details['pointer'] !== '' ? $details['pointer'] : '/') . ")\n");
        }
        fflush(STDOUT);
        if ($errors > 0) {
            fwrite(STDERR, "[generator/check failure] {$label}: {$errors} error diagnostic(s).\n");
            $failed = true;
        } else {
            $description = $full ? 'generated PHP passed syntax, PHPStan and autoload checks' : 'generation preparation completed';
            fwrite(STDOUT, "SMOKE OK {$label}: {$description} with "
                . count($diagnostics->all()) . " diagnostic(s).\n");
        }
    }

    fwrite(STDOUT, 'Checked ' . count($specifications) . ' OpenAPI 3.x APIs.guru spec(s); '
        . "no pinned expectations were read or changed.\n");
    if ($failed) {
        exit(1);
    }
}

function checkWebhookContracts(string $file, string $id, string $projectRoot, CorpusRunDirectory $runs): void
{
    $raw = (new YamlParser())->parsePlainArray(CorpusSupport::readFile($file));
    $spec = (new OpenApiLoader())->load($raw);
    if ($spec->webhooks === []) {
        throw new RuntimeException('Expected top-level webhook declarations in ' . $id . '.');
    }

    $webhookSpec = clone $spec;
    $webhookSpec->paths = [];
    $webhookSpec = (new OperationFilter())->filter($webhookSpec);
    $tempDirectory = $runs->newCasePath('webhooks-' . $id);
    CorpusSupport::makeDirectory($tempDirectory);

    foreach ([GenerationTarget::Server, GenerationTarget::Client] as $target) {
        $config = new GeneratorConfig();
        $config->phpVersion = '8.2';
        $config->generationTarget = $target;
        $config->modelNamespace = 'Generated\\Corpus\\' . ucfirst($id) . '\\Model';
        $config->apiNamespace = 'Generated\\Corpus\\' . ucfirst($id) . '\\Api';
        $targetSpec = clone $webhookSpec;
        $targetSpec->components = clone $webhookSpec->components;
        $naming = new NamingStrategy($config);
        $resolver = new SchemaResolver($naming);
        $resolver->resolve($targetSpec->components);
        $group = (new OperationContextBuilder($config, $naming, $resolver))->buildWebhooks($targetSpec);
        if ($group === null || $group->operations === []) {
            throw new RuntimeException('No webhook contracts were built for ' . $id . '.');
        }

        try {
            $files = (new WebhookGenerator(
                $config,
                new TemplateEngine($projectRoot . '/templates', '8.2'),
            ))->generate($group);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                $target->value . ' webhook generation failed. ' . CorpusSupport::templateAttribution($exception, $config),
                0,
                $exception,
            );
        }
        foreach ($group->operations as $operation) {
            $method = $target === GenerationTarget::Server
                ? $operation->providerMethod
                : $operation->handlerMethod;
            $signature = 'function ' . $method . '(' . $operation->payloadType() . ' $payload)';
            if ($operation->payloadType() === 'mixed' || !str_contains(implode("\n", $files), $signature)) {
                throw new RuntimeException('Webhook payload mapping is not typed for ' . $id . '/' . $method . '.');
            }
        }

        foreach ($files as $relativePath => $contents) {
            $path = $tempDirectory . '/' . $id . '-' . $target->value . '-' . basename($relativePath);
            if (file_put_contents($path, $contents) === false) {
                throw new RuntimeException('Unable to write webhook contract for syntax checking: ' . $path);
            }
            try {
                CorpusSupport::run([PHP_BINARY, '-l', $path], 'Webhook contract syntax: ' . $id . ' / ' . $target->value);
            } catch (RuntimeException $exception) {
                $template = $target === GenerationTarget::Server
                    ? 'server/webhook-provider.php.twig'
                    : 'client/webhook-handler.php.twig';
                throw new RuntimeException(
                    $exception->getMessage() . "\nPrimary template: templates/php82/{$template} (may include other templates).",
                    0,
                    $exception,
                );
            }
        }
        fwrite(STDOUT, $id . ' ' . $target->value . ': verified '
            . count($group->operations) . " typed webhook contracts.\n");
    }
}
