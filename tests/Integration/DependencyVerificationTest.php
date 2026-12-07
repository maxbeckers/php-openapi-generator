<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use MaxBeckers\OpenApiGenerator\Config\FrameworkTarget;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\HttpClientAdapter;
use MaxBeckers\OpenApiGenerator\Config\ValidationStrategy;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Tests\Support\GeneratedCodeTestSupport;
use PHPUnit\Framework\TestCase;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DependencyVerificationTest extends TestCase
{
    use GeneratedCodeTestSupport;

    protected function setUp(): void
    {
        $this->initializeGeneratedCodeTestSupport();
    }

    protected function tearDown(): void
    {
        $this->removeGeneratedCodeOutput();
    }

    public function testPlainServerContractsAndModelsRunWithoutComposerAutoloadOrDevPackages(): void
    {
        foreach ([ValidationStrategy::None, ValidationStrategy::NativeMethod] as $strategy) {
            $config = $this->config('plain-' . $strategy->value, GenerationTarget::Server);
            $config->validationStrategy = $strategy;
            $this->generate($config);

            $generatedPhp = $this->readPhpFiles($config->outputDir);
            self::assertDoesNotMatchRegularExpression(
                '/(?:use\s+|new\s+|instanceof\s+|extends\s+|implements\s+)'
                    . '(?:Symfony|Illuminate|Psr|GuzzleHttp)\\\\/i',
                implode("\n", $generatedPhp),
                'Plain contracts and models must not refer to optional framework packages.',
            );
            $this->assertIsolatedRuntime($config);
        }
    }

    public function testClientAdaptersAndServerFrameworkTargetsExposeTheirRuntimeDependencies(): void
    {
        $clientDependencies = [
            [HttpClientAdapter::SymfonyHttpClient, 'Symfony\\Contracts\\HttpClient\\HttpClientInterface'],
            [HttpClientAdapter::Guzzle, 'GuzzleHttp\\RequestOptions'],
            [HttpClientAdapter::Psr18, 'Psr\\Http\\Client\\ClientInterface'],
        ];
        foreach ($clientDependencies as [$adapter, $expectedDependency]) {
            $config = $this->config('client-' . $adapter->value, GenerationTarget::Client);
            $config->httpClient = $adapter;
            $this->generate($config);
            $clientFile = $config->outputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'WidgetsApiClient.php';
            self::assertStringContainsString($expectedDependency, (string) file_get_contents($clientFile));
        }

        $serverDependencies = [
            [FrameworkTarget::Symfony, ['Symfony\\Component\\HttpFoundation\\Request', 'Symfony\\Component\\Routing\\Attribute\\Route']],
            [FrameworkTarget::Laravel, ['Illuminate\\Http\\Request', 'Illuminate\\Support\\Facades\\Route']],
            [FrameworkTarget::Psr15, ['Psr\\Http\\Message\\ServerRequestInterface', 'Psr\\Http\\Server\\RequestHandlerInterface']],
        ];
        foreach ($serverDependencies as [$framework, $expectedDependencies]) {
            $config = $this->config('server-' . $framework->value, GenerationTarget::Server);
            $config->frameworkTarget = $framework;
            $this->generate($config);
            $files = $this->readPhpFiles($config->outputDir . DIRECTORY_SEPARATOR . 'Api');
            $source = implode("\n", $files);
            foreach ($expectedDependencies as $expectedDependency) {
                self::assertStringContainsString($expectedDependency, $source);
            }
        }
    }

    public function testValidationStrategiesOnlyEmitTheirSelectedFrameworkDependencies(): void
    {
        $native = $this->config('validation-native', GenerationTarget::Server);
        $native->validationStrategy = ValidationStrategy::NativeMethod;
        $native->validateServerRequest = true;
        $this->generate($native);
        $nativeFiles = $this->readPhpFiles($native->outputDir);
        self::assertDoesNotMatchRegularExpression(
            '/(?:use\s+|new\s+|instanceof\s+|extends\s+|implements\s+)'
                . '(?:Symfony|Illuminate|Psr|GuzzleHttp)\\\\/i',
            implode("\n", $nativeFiles),
        );

        $symfony = $this->config('validation-symfony', GenerationTarget::Server);
        $symfony->frameworkTarget = FrameworkTarget::Symfony;
        $symfony->validationStrategy = ValidationStrategy::SymfonyConstraints;
        $symfony->validateServerRequest = true;
        $this->generate($symfony);
        $symfonyModel = $symfony->outputDir . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Widget.php';
        $symfonyController = $symfony->outputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'WidgetsApiController.php';
        self::assertStringContainsString('Symfony\\Component\\Validator\\Constraints', (string) file_get_contents($symfonyModel));
        self::assertStringContainsString('Symfony\\Component\\Validator\\Validator\\ValidatorInterface', (string) file_get_contents($symfonyController));

        $laravel = $this->config('validation-laravel', GenerationTarget::Server);
        $laravel->frameworkTarget = FrameworkTarget::Laravel;
        $laravel->validationStrategy = ValidationStrategy::LaravelValidation;
        $laravel->validateServerRequest = true;
        $this->generate($laravel);
        $laravelController = $laravel->outputDir . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . 'WidgetsApiController.php';
        self::assertStringContainsString('Illuminate\\Support\\Facades\\Validator', (string) file_get_contents($laravelController));
    }

    public function testOptionalRuntimePackagesArePublishedAsComposerSuggestions(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $suggestions = $composer['suggest'];
        foreach ([
            'symfony/http-foundation',
            'symfony/http-kernel',
            'symfony/routing',
            'symfony/http-client-contracts',
            'symfony/validator',
            'guzzlehttp/guzzle',
            'psr/http-client',
            'psr/http-factory',
            'psr/http-message',
            'psr/http-server-handler',
            'illuminate/http',
            'illuminate/routing',
            'illuminate/validation',
        ] as $package) {
            self::assertArrayHasKey($package, $suggestions);
        }
    }

    private function config(string $suffix, GenerationTarget $target): GeneratorConfig
    {
        $config = new GeneratorConfig();
        $config->specFile = 'contract-test-scaffold.yaml';
        $config->outputDir = $this->generatedCodeOutputDir . DIRECTORY_SEPARATOR . $suffix;
        $namespaceSuffix = implode('', array_map('ucfirst', explode('-', $suffix)));
        $config->modelNamespace = 'Generated\\DependencyCheck\\' . $namespaceSuffix . '\\Model';
        $config->modelOutputDir = 'Model';
        $config->apiNamespace = 'Generated\\DependencyCheck\\' . $namespaceSuffix . '\\Api';
        $config->apiOutputDir = 'Api';
        $config->generationTarget = $target;
        $config->frameworkTarget = FrameworkTarget::None;

        return $config;
    }

    private function generate(GeneratorConfig $config): void
    {
        (new OpenApiService(new OpenApiLoader(), new FileWriter()))->generate(
            $config,
            __DIR__ . '/../Fixtures',
        );
    }

    private function assertIsolatedRuntime(GeneratorConfig $config): void
    {
        $script = $config->outputDir . DIRECTORY_SEPARATOR . 'isolated-runtime.php';
        $prefixes = [
            $config->modelNamespace . '\\' => $config->outputDir . DIRECTORY_SEPARATOR . 'Model',
            $config->apiNamespace . '\\' => $config->outputDir . DIRECTORY_SEPARATOR . 'Api',
        ];
        $modelClass = $config->modelNamespace . '\\Widget';
        $apiInterface = $config->apiNamespace . '\\WidgetsApiInterface';
        $validationCall = $config->validationStrategy === ValidationStrategy::NativeMethod
            ? '$model->validateOrThrow();'
            : '';
        $source = sprintf(
            <<<'PHP'
            <?php
            declare(strict_types=1);
            $prefixes = %s;
            spl_autoload_register(static function (string $class) use ($prefixes): void {
                foreach ($prefixes as $prefix => $directory) {
                    if (!str_starts_with($class, $prefix)) {
                        continue;
                    }
                    $path = $directory . DIRECTORY_SEPARATOR
                        . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                    if (is_file($path)) {
                        require $path;
                    }
                    return;
                }
            });
            $modelClass = %s;
            $model = $modelClass::fromArray(['id' => 'AB', 'name' => 'Widget']);
            %s
            if (!interface_exists(%s)) {
                throw new RuntimeException('Generated API contract did not load.');
            }
            PHP,
            var_export($prefixes, true),
            var_export($modelClass, true),
            $validationCall,
            var_export($apiInterface, true),
        );
        self::assertNotFalse(file_put_contents($script, $source));

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            options: ['bypass_shell' => true],
        );
        self::assertIsResource($process, 'Unable to start isolated PHP runtime.');
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, 'Generated code failed without Composer autoload: ' . $output);
    }

    /**
     * @return array<string, string>
     */
    private function readPhpFiles(string $directory): array
    {
        $contents = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $contents[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        return $contents;
    }
}
