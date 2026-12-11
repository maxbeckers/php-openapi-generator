<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Corpus;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Loader\DocumentParser;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\OpenApiGenerator\Validation\ValidationException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

final class CorpusSupport
{
    public const APIS_GURU_DEFAULT_SMOKE_SPECS = 2;
    public const APIS_GURU_MAX_SMOKE_SPECS = 20;

    private const DIGITALOCEAN_SOURCE_REVISION = 'f2177fe246fe1d39c7548bab2ab0a2c1ec31284c';
    private const DIGITALOCEAN_SOURCE_FILES = [
        'models/domain_record_types.yml' => 'specification/resources/domains/models/domain_record_types.yml',
        'models/droplet_actions.yml' => 'specification/resources/droplets/models/droplet_actions.yml',
        'models/floating_ip_actions.yml' => 'specification/resources/floating_ips/models/floating_ip_actions.yml',
        'models/image_action.yml' => 'specification/resources/images/models/image_action.yml',
        'models/reserved_ip_actions.yml' => 'specification/resources/reserved_ips/models/reserved_ip_actions.yml',
        'models/volume_action_post_attach.yml' => 'specification/resources/volumes/models/volume_action_post_attach.yml',
        'models/volume_action_post_detach.yml' => 'specification/resources/volumes/models/volume_action_post_detach.yml',
        'models/volume_action_post_resize.yml' => 'specification/resources/volumes/models/volume_action_post_resize.yml',
    ];

    private const DIGITALOCEAN_DISCRIMINATOR_REFERENCES = [
        '#/floating_ip_action_assign' => 'specification/resources/floating_ips/models/floating_ip_actions.yml#/floating_ip_action_assign',
        '#/floating_ip_action_unassign' => 'specification/resources/floating_ips/models/floating_ip_actions.yml#/floating_ip_action_unassign',
        '#/reserved_ip_action_assign' => 'specification/resources/reserved_ips/models/reserved_ip_actions.yml#/reserved_ip_action_assign',
        '#/reserved_ip_action_unassign' => 'specification/resources/reserved_ips/models/reserved_ip_actions.yml#/reserved_ip_action_unassign',
    ];

    /** @var list<array{id: string, focus: string}> */
    private const APIS_GURU_SMOKE_IDS = [
        ['id' => '1password.com:events', 'focus' => 'event payloads and timestamp schemas'],
        ['id' => 'abstractapi.com:geolocation', 'focus' => 'API-key authentication and query parameters'],
        ['id' => 'nasa.gov:apod', 'focus' => 'small read-only API with enums and optional query parameters'],
        ['id' => 'ip2location.io', 'focus' => 'IP geolocation and structured response models'],
        ['id' => 'exchangerate-api.com', 'focus' => 'currency conversion and nested response models'],
        ['id' => 'docker.com:dvp', 'focus' => 'Docker Value Prop operations and resource schemas'],
        ['id' => 'interzoid.com:getweathercity', 'focus' => 'weather lookup, API-key authentication, and query parameters'],
        ['id' => 'visualcrossing.com:weather', 'focus' => 'weather queries, authentication, and nested models'],
        ['id' => 'slack.com', 'focus' => 'messaging operations and form/query parameters'],
        ['id' => 'twilio.com:twilio_accounts_v1', 'focus' => 'account resources and parameterized paths'],
        ['id' => 'stripe.com', 'focus' => 'parameter serialization and request representations'],
        ['id' => 'httpbin.org', 'focus' => 'cookie parameter serialization'],
        ['id' => 'quotes.rest', 'focus' => 'XML response representations'],
        ['id' => 'stackexchange.com', 'focus' => 'wildcard response media type selection'],
        ['id' => 'docker.com:engine', 'focus' => 'request and response representations and object-valued enums'],
        ['id' => 'docker.com:hub', 'focus' => 'unresolved schema references'],
        ['id' => 'digitalocean.com', 'focus' => 'external schema files and discriminator mappings'],
        ['id' => 'notion.com', 'focus' => 'empty header parameter names'],
        ['id' => 'sendgrid.com', 'focus' => 'contradictory property types in composed schemas'],
        ['id' => 'spotify.com', 'focus' => 'OpenAPI 3.0 schema keywords beside $ref'],
    ];

    /**
     * @return list<int>
     */
    public static function parseApisGuruSelection(string $selection): array
    {
        if (ctype_digit($selection)) {
            $count = (int) $selection;
            if ($count < 1 || $count > self::APIS_GURU_MAX_SMOKE_SPECS) {
                throw new RuntimeException(
                    'APIs.guru smoke count must be between 1 and ' . self::APIS_GURU_MAX_SMOKE_SPECS . '.',
                );
            }

            return range(0, $count - 1);
        }

        $values = explode(',', $selection);
        $indexes = [];
        foreach ($values as $value) {
            if ($value === '' || !ctype_digit($value)) {
                throw new RuntimeException(
                    'Use a count from 1 to ' . self::APIS_GURU_MAX_SMOKE_SPECS
                    . ' or comma-separated zero-based indexes (for example 0,3,5).',
                );
            }
            $index = (int) $value;
            if ($index >= self::APIS_GURU_MAX_SMOKE_SPECS) {
                throw new RuntimeException(
                    'APIs.guru smoke indexes range from 0 to ' . (self::APIS_GURU_MAX_SMOKE_SPECS - 1) . '.',
                );
            }
            if (in_array($index, $indexes, true)) {
                throw new RuntimeException('APIs.guru smoke indexes must be unique.');
            }
            $indexes[] = $index;
        }

        return $indexes;
    }

    public static function verifyInput(string $file, string $sha256): void
    {
        if (!is_file($file)) {
            throw new RuntimeException('Missing corpus input: ' . $file . '. Run composer corpus:download first.');
        }
        if (hash_file('sha256', $file) !== $sha256) {
            throw new RuntimeException('Checksum mismatch for corpus input: ' . $file . '. Remove this cached file and download it again.');
        }
    }

    public static function readFile(string $file): string
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Unable to read input file: ' . $file);
        }

        return $contents;
    }

    public static function download(string $url, string $file, string $sha256): void
    {
        if (is_file($file)) {
            self::verifyInput($file, $sha256);

            return;
        }

        self::makeDirectory(dirname($file));
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            self::run([
                'curl', '--fail', '--location', '--silent', '--show-error',
                '--proto', '=https', '--proto-redir', '=https',
                '--retry', '3', '--connect-timeout', '30', '--max-time', '300',
                '--output', $temporary, $url,
            ], 'Downloading ' . $url);
            self::verifyInput($temporary, $sha256);
            if (!rename($temporary, $file)) {
                throw new RuntimeException('Unable to install corpus input: ' . $file);
            }
        } catch (Throwable $exception) {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException('Unable to remove incomplete download: ' . $temporary, 0, $exception);
            }
            throw $exception;
        }
    }

    public static function fetch(string $url, string $file, int $maxBytes): void
    {
        $parts = parse_url($url);
        $isPinnedDigitalOceanSource = ($parts['host'] ?? null) === 'raw.githubusercontent.com'
            && str_starts_with(
                (string) ($parts['path'] ?? ''),
                '/digitalocean/openapi/' . self::DIGITALOCEAN_SOURCE_REVISION . '/',
            );
        if (
            ($parts['scheme'] ?? null) !== 'https'
            || (!in_array($parts['host'] ?? null, ['api.github.com', 'api.apis.guru'], true) && !$isPinnedDigitalOceanSource)
            || $maxBytes < 1
        ) {
            throw new RuntimeException('Refusing unsafe or unbounded input URL: ' . $url);
        }

        self::makeDirectory(dirname($file));
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            self::run([
                'curl', '--fail', '--location', '--silent', '--show-error',
                '--proto', '=https', '--proto-redir', '=https',
                '--retry', '1', '--connect-timeout', '10', '--max-time', '30',
                '--max-filesize', (string) $maxBytes,
                '--output', $temporary, $url,
            ], 'Fetching ' . $url);
            $size = filesize($temporary);
            if ($size === false || $size < 1 || $size > $maxBytes) {
                throw new RuntimeException('Fetched input is empty or exceeds the ' . $maxBytes . ' byte limit: ' . $url);
            }
            if (!rename($temporary, $file)) {
                throw new RuntimeException('Unable to install fetched input: ' . $file);
            }
        } catch (Throwable $exception) {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException('Unable to remove incomplete fetch: ' . $temporary, 0, $exception);
            }
            throw $exception;
        }
    }

    /**
     * @return array{directory: string, file: string}
     */
    public static function stageDigitalOceanInput(string $input): array
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'corpus-digitalocean-' . bin2hex(random_bytes(6));
        if (!mkdir($directory)) {
            throw new RuntimeException('Unable to create the DigitalOcean staging directory.');
        }

        try {
            $document = json_decode(self::readFile($input), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($document)) {
                throw new RuntimeException('The DigitalOcean OpenAPI document must be a JSON object.');
            }
            self::rewriteDigitalOceanReferences($document);
            $stagedFile = $directory . DIRECTORY_SEPARATOR . 'openapi.json';
            $encoded = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($stagedFile, $encoded) === false) {
                throw new RuntimeException('Unable to write the staged DigitalOcean OpenAPI document.');
            }

            $visited = [];
            self::stageReferencedDocuments($document, 'openapi.json', $directory, $visited);

            return ['directory' => $directory, 'file' => $stagedFile];
        } catch (Throwable $exception) {
            self::removeDigitalOceanStagingDirectory($directory);
            throw $exception;
        }
    }

    public static function removeDigitalOceanStagingDirectory(string $directory): void
    {
        $temporaryDirectory = realpath(sys_get_temp_dir());
        $parentDirectory = realpath(dirname($directory));
        if ($temporaryDirectory === false || $parentDirectory !== $temporaryDirectory
            || !str_starts_with(basename($directory), 'corpus-digitalocean-')
        ) {
            throw new RuntimeException('Refusing to remove an unexpected DigitalOcean staging path.');
        }
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                self::removeStagedDirectoryContents($path);
                if (!rmdir($path)) {
                    throw new RuntimeException('Unable to remove staged directory: ' . $path);
                }
            } elseif (!unlink($path)) {
                throw new RuntimeException('Unable to remove staged file: ' . $path);
            }
        }
        if (!rmdir($directory)) {
            throw new RuntimeException('Unable to remove the DigitalOcean staging directory.');
        }
    }

    /**
     * @param array<string, mixed> $catalog
     * @param list<int> $indexes
     *
     * @return list<array{id: string, version: string, openapiVersion: string, title: string, url: string, focus: string}>
     */
    public static function selectApisGuruSpecs(array $catalog, array $indexes): array
    {
        if ($indexes === []) {
            throw new RuntimeException('Select at least one APIs.guru smoke specification.');
        }

        $selected = [];
        foreach ($indexes as $index) {
            if ($index < 0 || !array_key_exists($index, self::APIS_GURU_SMOKE_IDS)) {
                throw new RuntimeException('APIs.guru smoke index is out of range: ' . $index . '.');
            }
            $candidate = self::APIS_GURU_SMOKE_IDS[$index];
            $id = $candidate['id'];
            $api = $catalog[$id] ?? throw new RuntimeException('APIs.guru catalog is missing the selected API: ' . $id);
            if (!is_array($api) || !is_string($api['preferred'] ?? null)) {
                throw new RuntimeException('APIs.guru catalog has invalid metadata for ' . $id . '.');
            }
            $version = $api['preferred'];
            $versions = $api['versions'] ?? null;
            if (!is_array($versions) || !is_array($versions[$version] ?? null)) {
                throw new RuntimeException('APIs.guru catalog is missing the preferred version for ' . $id . '.');
            }
            $details = $versions[$version];
            $openapiVersion = $details['openapiVer'] ?? null;
            $url = $details['swaggerUrl'] ?? null;
            $info = $details['info'] ?? null;
            $title = is_array($info) ? ($info['title'] ?? $id) : $id;
            $parts = is_string($url) ? parse_url($url) : false;
            if (
                !is_string($openapiVersion)
                || !is_string($url)
                || ($parts['scheme'] ?? null) !== 'https'
                || ($parts['host'] ?? null) !== 'api.apis.guru'
                || !is_string($title)
            ) {
                throw new RuntimeException('APIs.guru catalog has invalid or unsupported metadata for ' . $id . '.');
            }
            if (!preg_match('/^3\.\d+(?:\.\d+)?$/', $openapiVersion)) {
                throw new RuntimeException(
                    'Selected APIs.guru specification is not OpenAPI 3.x: ' . $id . ' (' . $openapiVersion . ').',
                );
            }

            $selected[] = [
                'id' => $id,
                'version' => $version,
                'openapiVersion' => $openapiVersion,
                'title' => $title,
                'url' => $url,
                'focus' => $candidate['focus'],
            ];
        }

        return $selected;
    }

    /** @return list<string> */
    public static function snapshot(DiagnosticBag $diagnostics): array
    {
        $rows = [];
        foreach ($diagnostics->all() as $diagnostic) {
            if ($diagnostic->code === 'document.unreadable') {
                throw new RuntimeException('Corpus documents must parse successfully: ' . $diagnostic);
            }
            $rows[] = $diagnostic->severity . ' ' . $diagnostic->code . ' ' . $diagnostic->pointer;
        }
        sort($rows, SORT_STRING);

        return $rows;
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     */
    public static function assertSnapshot(array $expected, array $actual): void
    {
        if ($expected !== $actual) {
            $removed = array_diff($expected, $actual);
            $added = array_diff($actual, $expected);
            throw new RuntimeException(
                "Corpus diagnostics changed; review support improvements as well as regressions.\n"
                . 'Missing (' . count($removed) . "):\n" . implode("\n", $removed)
                . "\nUnexpected (" . count($added) . "):\n" . implode("\n", $added),
            );
        }
    }

    public static function makeDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create corpus directory: ' . $directory);
        }
    }

    public static function writeJson(string $file, mixed $value): void
    {
        self::makeDirectory(dirname($file));
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($file, $json) === false) {
            throw new RuntimeException('Unable to write corpus report: ' . $file);
        }
    }

    public static function generateAndCheck(
        OpenApiService $service,
        GeneratorConfig $config,
        string $projectRoot,
        string $context,
    ): DiagnosticBag {
        $diagnostics = self::generate($service, $config, $projectRoot);
        self::checkGeneratedCorpus($config->outputDir, $projectRoot, $config);
        self::checkGeneratedAutoload($config, $projectRoot, $context);

        return $diagnostics;
    }

    public static function generate(OpenApiService $service, GeneratorConfig $config, string $projectRoot): DiagnosticBag
    {
        try {
            return $service->generate($config, $projectRoot);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Generation failed. ' . self::templateAttribution($exception, $config),
                0,
                $exception,
            );
        }
    }

    public static function validate(OpenApiService $service, GeneratorConfig $config, string $projectRoot): DiagnosticBag
    {
        try {
            return $service->validate($config, $projectRoot);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Generation preparation failed. ' . self::templateAttribution($exception, $config),
                0,
                $exception,
            );
        }
    }

    public static function checkGeneratedCorpus(
        string $directory,
        string $projectRoot,
        ?GeneratorConfig $config = null,
        string $analysisMemoryLimit = '2G',
        bool $skipPhpStan = false,
    ): void {
        $files = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                try {
                    self::run([PHP_BINARY, '-l', $file->getPathname()], 'PHP syntax: ' . $file->getFilename());
                } catch (RuntimeException $exception) {
                    throw new RuntimeException(
                        $exception->getMessage() . "\nGenerated file: " . $file->getPathname()
                        . "\n" . self::templateAttribution($exception, $config, $file->getPathname()),
                        0,
                        $exception,
                    );
                }
                $files++;
            }
        }
        if ($files === 0) {
            throw new RuntimeException('Generation produced no PHP files.');
        }
        if ($skipPhpStan) {
            return;
        }
        try {
            self::run([
                PHP_BINARY, $projectRoot . '/vendor/phpstan/phpstan/phpstan.phar',
                'analyse', '--configuration=' . __DIR__ . '/phpstan.neon',
                '--memory-limit=' . $analysisMemoryLimit, '--no-progress', $directory,
            ], 'PHPStan level 8: ' . $directory);
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                $exception->getMessage() . "\n" . self::templateAttribution($exception, $config),
                0,
                $exception,
            );
        }
    }

    public static function checkGeneratedAutoload(
        GeneratorConfig $config,
        string $projectRoot,
        string $context,
        ?string $memoryLimit = null,
    ): void {
        $output = realpath($config->outputDir);
        if ($output === false || !is_dir($output)) {
            throw new RuntimeException($context . ': generated output directory does not exist: ' . $config->outputDir);
        }
        $modelNamespace = rtrim($config->modelNamespace, '\\');
        $apiNamespace = rtrim($config->apiNamespace, '\\');
        if ($apiNamespace === '') {
            $parts = explode('\\', $modelNamespace);
            array_pop($parts);
            $apiNamespace = implode('\\', $parts) . '\\Api';
        }
        $apiDirectory = $config->apiOutputDir !== ''
            ? $config->apiOutputDir
            : ($config->generationTarget === GenerationTarget::Client ? 'Client' : 'Server');
        $mappings = [
            $modelNamespace . '\\' => $output . DIRECTORY_SEPARATOR . trim($config->modelOutputDir, '/\\'),
            $apiNamespace . '\\' => $output . DIRECTORY_SEPARATOR . trim($apiDirectory, '/\\'),
        ];
        try {
            self::run([
                PHP_BINARY, '-d', 'auto_prepend_file=',
                ...($memoryLimit !== null ? ['-d', 'memory_limit=' . $memoryLimit] : []),
                __DIR__ . '/check-autoload.php',
                $projectRoot, $output, json_encode($mappings, JSON_THROW_ON_ERROR), $context,
            ], 'Generated autoload: ' . $context);
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                $exception->getMessage() . "\n" . self::templateAttribution($exception, $config),
                0,
                $exception,
            );
        }
    }

    public static function templateAttribution(Throwable $exception, ?GeneratorConfig $config, ?string $generatedFile = null): string
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \Twig\Error\Error && $cause->getSourceContext() !== null) {
                $source = $cause->getSourceContext();
                $path = $source->getPath() !== '' ? $source->getPath() : $source->getName();
                if ($path !== '') {
                    $line = $cause->getTemplateLine();

                    return 'Twig source template: ' . $path . ($line > 0 ? ':' . $line : '') . '.';
                }
            }
        }
        if ($config === null) {
            return 'Template attribution unavailable.';
        }

        $apiGroup = $config->generationTarget === GenerationTarget::Client ? 'client' : 'server';
        $apiGroups = [$apiGroup, 'shared'];
        if ($config->typedResponses) {
            $apiGroups[] = 'api';
        }
        $groups = ['model', ...$apiGroups];
        if ($config->generateContractTests) {
            $groups[] = 'contract';
        }
        if ($generatedFile !== null) {
            $output = realpath($config->outputDir);
            $file = realpath($generatedFile);
            if ($output !== false && $file !== false) {
                $apiDirectory = $config->apiOutputDir !== '' ? $config->apiOutputDir
                    : ($config->generationTarget === GenerationTarget::Client ? 'Client' : 'Server');
                $directories = [
                    [$config->modelOutputDir, ['model', 'shared']],
                    [$apiDirectory, $apiGroups],
                ];
                if ($config->generateContractTests) {
                    $directories[] = [$config->contractTestOutputDir, ['contract']];
                }
                $matched = [];
                foreach ($directories as [$relativeDirectory, $directoryGroups]) {
                    $path = realpath($output . DIRECTORY_SEPARATOR . $relativeDirectory);
                    if ($path !== false && str_starts_with($file, rtrim($path, '/\\') . DIRECTORY_SEPARATOR)) {
                        foreach ($directoryGroups as $group) {
                            if (!in_array($group, $matched, true)) {
                                $matched[] = $group;
                            }
                        }
                    }
                }
                if ($matched !== []) {
                    $groups = $matched;
                }
            }
        }

        return 'Possible template groups: ' . implode(', ', $groups) . ' (exact source unavailable).';
    }

    /** @param list<string> $command */
    public static function run(array $command, string $label): void
    {
        fwrite(STDOUT, $label . "\n");
        fflush(STDOUT);
        $stdout = tmpfile();
        $stderr = tmpfile();
        if ($stdout === false || $stderr === false) {
            if (is_resource($stdout)) {
                fclose($stdout);
            }
            if (is_resource($stderr)) {
                fclose($stderr);
            }
            throw new RuntimeException('Unable to capture output: ' . $label);
        }

        try {
            $process = proc_open($command, [STDIN, $stdout, $stderr], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Unable to start: ' . $label);
            }
            $status = proc_close($process);
            if (!rewind($stdout) || stream_copy_to_stream($stdout, STDOUT) === false
                || !fflush(STDOUT)
                || !rewind($stderr) || stream_copy_to_stream($stderr, STDERR) === false
                || !fflush(STDERR)
            ) {
                throw new RuntimeException('Unable to forward output: ' . $label);
            }
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
        if ($status !== 0) {
            throw new RuntimeException($label . ' failed with exit code ' . $status . '.');
        }
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function rewriteDigitalOceanReferences(array &$document): void
    {
        foreach ($document as $key => &$value) {
            if ($key === '$ref' && is_string($value)) {
                $value = self::rewriteDigitalOceanReference($value);
            } elseif ($key === 'mapping' && is_array($value)) {
                foreach ($value as &$reference) {
                    if (is_string($reference)) {
                        $reference = self::rewriteDigitalOceanReference($reference);
                    }
                }
                unset($reference);
            } elseif (is_array($value)) {
                self::rewriteDigitalOceanReferences($value);
            }
        }
        unset($value);
    }

    private static function rewriteDigitalOceanReference(string $reference): string
    {
        if (isset(self::DIGITALOCEAN_DISCRIMINATOR_REFERENCES[$reference])) {
            return self::DIGITALOCEAN_DISCRIMINATOR_REFERENCES[$reference];
        }

        $fragmentPosition = strpos($reference, '#');
        $file = $fragmentPosition === false ? $reference : substr($reference, 0, $fragmentPosition);
        $replacement = self::DIGITALOCEAN_SOURCE_FILES[$file] ?? null;
        if ($replacement === null) {
            return $reference;
        }

        return $replacement . ($fragmentPosition === false ? '' : substr($reference, $fragmentPosition));
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, true> $visited
     */
    private static function stageReferencedDocuments(
        array $document,
        string $sourcePath,
        string $directory,
        array &$visited,
    ): void {
        foreach (self::documentReferences($document) as $reference) {
            $file = explode('#', $reference, 2)[0];
            if ($file === '' || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $file) === 1) {
                continue;
            }
            $repositoryPath = self::resolveRepositoryPath($sourcePath, $file);
            if (isset($visited[$repositoryPath])) {
                continue;
            }
            if (count($visited) >= 100) {
                throw new RuntimeException('DigitalOcean specification references too many sibling documents.');
            }
            $visited[$repositoryPath] = true;
            $contents = self::fetchDigitalOceanDocument($repositoryPath);
            $stagedPath = $directory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $repositoryPath);
            self::makeDirectory(dirname($stagedPath));
            if (file_put_contents($stagedPath, $contents) === false) {
                throw new RuntimeException('Unable to write staged DigitalOcean document: ' . $repositoryPath);
            }
            $parsed = (new DocumentParser())->parse($stagedPath);
            self::stageReferencedDocuments($parsed, $repositoryPath, $directory, $visited);
        }
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private static function documentReferences(array $document): array
    {
        $references = [];
        $walk = static function (array $node) use (&$walk, &$references): void {
            foreach ($node as $key => $value) {
                if ($key === '$ref' && is_string($value)) {
                    $references[] = $value;
                } elseif ($key === 'mapping' && is_array($value)) {
                    foreach ($value as $reference) {
                        if (is_string($reference)) {
                            $references[] = $reference;
                        }
                    }
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($document);

        return array_values(array_unique($references));
    }

    private static function resolveRepositoryPath(string $sourcePath, string $reference): string
    {
        if (str_contains($reference, '\\') || str_contains($reference, "\0") || str_starts_with($reference, '/')) {
            throw new RuntimeException('Unsupported DigitalOcean reference path: ' . $reference);
        }
        $segments = dirname($sourcePath) === '.' ? [] : explode('/', dirname($sourcePath));
        foreach (explode('/', rawurldecode($reference)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw new RuntimeException('DigitalOcean reference escapes the pinned repository: ' . $reference);
                }
                array_pop($segments);
                continue;
            }
            if (preg_match('/^[A-Za-z0-9._-]+$/D', $segment) !== 1) {
                throw new RuntimeException('Unsupported DigitalOcean reference path: ' . $reference);
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    private static function fetchDigitalOceanDocument(string $repositoryPath): string
    {
        $urlPath = implode('/', array_map('rawurlencode', explode('/', $repositoryPath)));
        $url = 'https://raw.githubusercontent.com/digitalocean/openapi/' . self::DIGITALOCEAN_SOURCE_REVISION . '/' . $urlPath;
        $temporaryFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'corpus-digitalocean-content-' . bin2hex(random_bytes(6)) . '.yml';
        try {
            self::fetch($url, $temporaryFile, 5 * 1024 * 1024);
            $contents = self::readFile($temporaryFile);
            if ($contents === '') {
                throw new RuntimeException('Unable to decode DigitalOcean source file: ' . $repositoryPath);
            }

            return $contents;
        } finally {
            if (is_file($temporaryFile) && !unlink($temporaryFile)) {
                throw new RuntimeException('Unable to remove temporary GitHub response: ' . $temporaryFile);
            }
        }
    }

    private static function removeStagedDirectoryContents(string $directory): void
    {
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                self::removeStagedDirectoryContents($path);
                if (!rmdir($path)) {
                    throw new RuntimeException('Unable to remove staged directory: ' . $path);
                }
            } elseif (!unlink($path)) {
                throw new RuntimeException('Unable to remove staged file: ' . $path);
            }
        }
    }
}
