<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Integration;

use Composer\Composer;
use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Script\Event;
use Composer\Script\ScriptEvents;
use MaxBeckers\OpenApiGenerator\Command\CleanCommand;
use MaxBeckers\OpenApiGenerator\Command\GenerateCommand;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Loader\ConfigFileLoader;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Plugin\ComposerPlugin;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionContext;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionPluginInterface;
use MaxBeckers\OpenApiGenerator\Plugin\Extension\PropertyExtensionResult;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class CommandPluginFileWritingTest extends TestCase
{
    private string $tempDir;
    private string $originalWorkingDirectory;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openapi-command-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0777, true));
        $this->originalWorkingDirectory = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->originalWorkingDirectory);
        $this->removeDirectory($this->tempDir);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function invalidOverrideProvider(): iterable
    {
        yield 'target' => [['--target' => 'model'], 'Invalid --target'];
        yield 'framework' => [['--framework' => 'cakephp'], 'Invalid --framework'];
        yield 'http client' => [['--http-client' => 'curl'], 'Invalid --http-client'];
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function disabledPluginProvider(): iterable
    {
        yield 'auto generation disabled' => [false, true];
        yield 'plugin disabled' => [true, false];
    }

    public function testGenerateCommandDiscoversConfigAndResolvesRelativePaths(): void
    {
        $this->writeConfig();
        chdir($this->tempDir);

        $tester = new CommandTester(new GenerateCommand());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Done.', $tester->getDisplay());
        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Order.php');
    }

    public function testGenerateCommandAppliesTargetFrameworkAndHttpClientOverrides(): void
    {
        $this->writeConfig();
        $tester = new CommandTester(new GenerateCommand());

        $exitCode = $tester->execute([
            '--config' => $this->configPath(),
            '--target' => 'client',
            '--framework' => 'laravel',
            '--http-client' => 'guzzle',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $clientFiles = glob($this->tempDir . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'Api' . DIRECTORY_SEPARATOR . '*ApiClient.php');
        self::assertIsArray($clientFiles);
        self::assertNotEmpty($clientFiles);
        $client = file_get_contents($clientFiles[0]);
        self::assertNotFalse($client);
        self::assertStringContainsString('GuzzleHttp\\ClientInterface', $client);
    }

    /**
     * @dataProvider invalidOverrideProvider
     *
     * @param array<string, string> $options
     */
    public function testGenerateCommandRejectsInvalidOverrides(array $options, string $message): void
    {
        $this->writeConfig();
        $tester = new CommandTester(new GenerateCommand());

        $exitCode = $tester->execute(['--config' => $this->configPath()] + $options);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'generated');
    }

    public function testGenerateCommandReportsMissingConfigAndSpecFiles(): void
    {
        chdir($this->tempDir);
        $missingConfig = new CommandTester(new GenerateCommand());
        self::assertSame(Command::FAILURE, $missingConfig->execute([]));
        self::assertStringContainsString('No php-openapi-generator.php config file found', $missingConfig->getDisplay());

        $this->writeConfig('missing.yaml');
        $missingSpec = new CommandTester(new GenerateCommand());
        self::assertSame(Command::FAILURE, $missingSpec->execute(['--config' => $this->configPath()]));
        self::assertStringContainsString('Generation failed:', $missingSpec->getDisplay());
    }

    public function testCleanCommandOnlyCleansConfiguredOutputAndHandlesMissingDirectory(): void
    {
        $this->writeConfig();
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'generated';
        self::assertTrue(mkdir($outputDir . DIRECTORY_SEPARATOR . 'nested', 0777, true));
        (new FileWriter())->writeAll($outputDir, ['nested/generated.php' => 'generated']);
        file_put_contents($outputDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'notes.txt', 'user data');
        $outsideFile = $this->tempDir . DIRECTORY_SEPARATOR . 'keep.txt';
        file_put_contents($outsideFile, 'keep');

        $tester = new CommandTester(new CleanCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => $this->configPath()]));
        self::assertFileDoesNotExist($outputDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'generated.php');
        self::assertFileExists($outputDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'notes.txt');
        self::assertFileExists($outsideFile);

        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => $this->configPath()]));
    }

    public function testConfigFileLoaderValidatesFilesAndReturnValues(): void
    {
        $loader = new ConfigFileLoader();
        $this->writeConfig();

        $config = $loader->load($this->configPath());
        self::assertSame($this->tempDir . DIRECTORY_SEPARATOR . 'spec.yaml', $config->specFile);
        self::assertSame($this->tempDir . DIRECTORY_SEPARATOR . 'generated', $config->outputDir);
        self::assertSame($this->configPath(), $loader->findConfigFile($this->tempDir));

        $invalidConfig = $this->tempDir . DIRECTORY_SEPARATOR . 'invalid.php';
        file_put_contents($invalidConfig, '<?php return [];');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must return an instance');
        $loader->load($invalidConfig);
    }

    public function testConfigFileLoaderReportsMissingFile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Config file not found');
        (new ConfigFileLoader())->load($this->tempDir . DIRECTORY_SEPARATOR . 'absent.php');
    }

    public function testFileWriterCreatesDirectoriesOverwritesAndKeepsStaleFiles(): void
    {
        $writer = new FileWriter();
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        $staleFile = $outputDir . DIRECTORY_SEPARATOR . 'stale.php';

        $writer->writeAll($outputDir, [
            'nested/Model.php' => 'first',
            'stale.php' => 'stale',
        ]);
        $writer->writeAll($outputDir, ['nested/Model.php' => 'second']);

        self::assertSame('second', file_get_contents($outputDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'Model.php'));
        self::assertFileExists($staleFile);
    }

    public function testUnownedFilesRequireExplicitAdoption(): void
    {
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        self::assertTrue(mkdir($outputDir));
        $path = $outputDir . DIRECTORY_SEPARATOR . 'model.php';
        file_put_contents($path, 'user data');
        $writer = new FileWriter();

        try {
            $writer->writeAll($outputDir, ['other.php' => 'other', 'model.php' => 'generated']);
            self::fail('Unowned collision should fail.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('unowned file', $e->getMessage());
        }
        self::assertSame('user data', file_get_contents($path));
        self::assertFileDoesNotExist($outputDir . DIRECTORY_SEPARATOR . 'other.php');

        $writer->clean($outputDir);
        self::assertFileExists($path);
        $writer->writeAll($outputDir, ['model.php' => 'generated'], true);
        self::assertSame('generated', file_get_contents($path));
        $writer->clean($outputDir);
        self::assertFileDoesNotExist($path);
    }

    public function testModifiedOwnedFilesAreProtectedFromGenerateAndClean(): void
    {
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        $writer = new FileWriter();
        $writer->writeAll($outputDir, ['model.php' => 'generated']);
        $path = $outputDir . DIRECTORY_SEPARATOR . 'model.php';
        file_put_contents($path, 'modified');

        foreach ([
            static fn () => $writer->writeAll($outputDir, ['model.php' => 'new'], true),
            static fn () => $writer->clean($outputDir),
        ] as $action) {
            try {
                $action();
                self::fail('Modified generated file should be protected.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('modified generated file', $e->getMessage());
            }
            self::assertSame('modified', file_get_contents($path));
        }
    }

    public function testGenerateCommandAdoptsOnlyWithExplicitOption(): void
    {
        $this->writeConfig();
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Order.php';
        self::assertTrue(mkdir(dirname($path), 0777, true));
        file_put_contents($path, 'existing');
        $tester = new CommandTester(new GenerateCommand());
        self::assertSame(Command::FAILURE, $tester->execute(['--config' => $this->configPath()]));
        self::assertSame('existing', file_get_contents($path));
        self::assertSame(Command::SUCCESS, $tester->execute(['--config' => $this->configPath(), '--adopt' => true]));
        self::assertStringContainsString('class Order', (string) file_get_contents($path));
    }

    public function testCheckIsReadOnlyAndReportsMissingChangedAndStaleOwnedFiles(): void
    {
        $this->writeConfig();
        $tester = new CommandTester(new GenerateCommand());
        $options = ['--config' => $this->configPath()];
        self::assertSame(Command::FAILURE, $tester->execute($options + ['--check' => true]));
        self::assertStringContainsString('Missing: ', $tester->getDisplay());
        $directory = $this->tempDir . DIRECTORY_SEPARATOR . 'generated';
        self::assertDirectoryDoesNotExist($directory);

        self::assertSame(Command::SUCCESS, $tester->execute($options));
        $manifest = $directory . DIRECTORY_SEPARATOR . FileWriter::MANIFEST;
        $before = file_get_contents($manifest);
        $model = $directory . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Order.php';
        $original = file_get_contents($model);
        self::assertNotFalse($original);
        self::assertSame(Command::SUCCESS, $tester->execute($options + ['--check' => true]));
        self::assertSame($before, file_get_contents($manifest));
        self::assertSame($original, file_get_contents($model));

        file_put_contents($model, $original . "// modified\n");
        self::assertSame(Command::FAILURE, $tester->execute($options + ['--check' => true]));
        self::assertStringContainsString('Changed: Model/Order.php', $tester->getDisplay());
        self::assertStringContainsString('Modified since generation: Model/Order.php', $tester->getDisplay());
        self::assertSame($original . "// modified\n", file_get_contents($model));
        self::assertSame($before, file_get_contents($manifest));
        self::assertSame(Command::INVALID, $tester->execute($options + ['--check' => true, '--adopt' => true]));
    }

    public function testCheckIgnoresOnlyTimestampAndReportsStaleAndUnownedPaths(): void
    {
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        $writer = new FileWriter();
        $original = " * @generated by maxbeckers/php-openapi-generator 1.0 (2026-01-01T00:00:00+00:00)\n";
        $later = " * @generated by maxbeckers/php-openapi-generator 1.0 (2026-01-02T00:00:00+00:00)\n";
        $writer->writeAll($outputDir, ['model.php' => $original, 'stale.php' => 'stale']);
        file_put_contents($outputDir . DIRECTORY_SEPARATOR . 'user.php', 'user');
        self::assertSame(
            ['Stale owned path: stale.php', 'Unowned: user.php'],
            $writer->check($outputDir, ['model.php' => $later, 'user.php' => 'user']),
        );
        self::assertSame(
            ['Changed: model.php', 'Stale owned path: stale.php'],
            $writer->check($outputDir, ['model.php' => str_replace('1.0', '2.0', $later)]),
        );
    }

    public function testInvalidManifestPreventsCleanupAndGeneration(): void
    {
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        self::assertTrue(mkdir($outputDir));
        file_put_contents($outputDir . DIRECTORY_SEPARATOR . FileWriter::MANIFEST, '{bad');
        file_put_contents($outputDir . DIRECTORY_SEPARATOR . 'user.php', 'user');
        $writer = new FileWriter();
        foreach ([
            static fn () => $writer->clean($outputDir),
            static fn () => $writer->writeAll($outputDir, ['other.php' => 'other']),
            static fn () => $writer->check($outputDir, ['other.php' => 'other']),
        ] as $action) {
            try {
                $action();
                self::fail('Invalid ownership manifest should fail.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Invalid ownership manifest', $e->getMessage());
            }
        }
        self::assertFileExists($outputDir . DIRECTORY_SEPARATOR . 'user.php');
        self::assertFileDoesNotExist($outputDir . DIRECTORY_SEPARATOR . 'other.php');
    }

    public function testCheckExecutesPluginsWithoutCreatingOutput(): void
    {
        $this->writeConfig();
        $config = (new ConfigFileLoader())->load($this->configPath());
        $called = false;
        $config->addPropertyPlugin(new class ($called) implements PropertyExtensionPluginInterface {
            public function __construct(private bool &$called)
            {
            }

            public function process(PropertyExtensionContext $context): ?PropertyExtensionResult
            {
                $this->called = true;

                return null;
            }
        });
        [$diagnostics, $differences] = (new OpenApiService(new OpenApiLoader(), new FileWriter()))->check($config, $this->tempDir);
        self::assertFalse($diagnostics->hasErrors());
        self::assertTrue($called);
        self::assertNotEmpty($differences);
        self::assertDirectoryDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'generated');
    }

    public function testRepeatedChecksRunPluginsAndPropagatePluginFailuresWithoutWritingOutput(): void
    {
        $this->writeConfig();
        $config = (new ConfigFileLoader())->load($this->configPath());
        $calls = 0;
        $fail = false;
        $config->addPropertyPlugin(new class ($calls, $fail) implements PropertyExtensionPluginInterface {
            public function __construct(private int &$calls, private bool &$fail)
            {
            }

            public function process(PropertyExtensionContext $context): ?PropertyExtensionResult
            {
                ++$this->calls;
                if ($this->fail) {
                    throw new RuntimeException('Plugin failed deliberately.');
                }

                return null;
            }
        });
        $service = new OpenApiService(new OpenApiLoader(), new FileWriter());
        [$firstDiagnostics, $first] = $service->check($config, $this->tempDir);
        $firstCalls = $calls;
        [$secondDiagnostics, $second] = $service->check($config, $this->tempDir);
        self::assertFalse($firstDiagnostics->hasErrors());
        self::assertFalse($secondDiagnostics->hasErrors());
        self::assertGreaterThan(0, $firstCalls);
        self::assertGreaterThan($firstCalls, $calls);
        self::assertSame($first, $second);
        self::assertDirectoryDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'generated');

        $fail = true;
        try {
            $service->check($config, $this->tempDir);
            self::fail('Plugin failures must propagate from checks.');
        } catch (RuntimeException $exception) {
            self::assertSame('Plugin failed deliberately.', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'generated');
    }

    public function testComposerHookDoesNotAdoptUnownedFiles(): void
    {
        $this->writeConfig();
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Order.php';
        self::assertTrue(mkdir(dirname($path), 0777, true));
        file_put_contents($path, 'existing');
        [$plugin, $event, $io] = $this->createComposerPlugin();
        $io->expects(self::once())->method('writeError')->with(self::stringContains('unowned file'));
        $plugin->onPostAutoloadDump($event);
        self::assertSame('existing', file_get_contents($path));
    }

    public function testGeneratedPathSymlinkIsRejected(): void
    {
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        $outside = $this->tempDir . DIRECTORY_SEPARATOR . 'outside';
        self::assertTrue(mkdir($outputDir));
        self::assertTrue(mkdir($outside));
        if (!@symlink($outside, $outputDir . DIRECTORY_SEPARATOR . 'link')) {
            self::markTestSkipped('Creating symlinks is unavailable.');
        }
        try {
            (new FileWriter())->writeAll($outputDir, ['link/file.php' => 'generated']);
            self::fail('Symlink should be rejected.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Symlinks are not allowed', $e->getMessage());
        } finally {
            unlink($outputDir . DIRECTORY_SEPARATOR . 'link');
        }
        self::assertFileDoesNotExist($outside . DIRECTORY_SEPARATOR . 'file.php');

        $writer = new FileWriter();
        $writer->writeAll($outputDir, ['owned.php' => 'generated']);
        $owned = $outputDir . DIRECTORY_SEPARATOR . 'owned.php';
        $outsideFile = $outside . DIRECTORY_SEPARATOR . 'protected.php';
        file_put_contents($outsideFile, 'protected');
        self::assertTrue(unlink($owned));
        self::assertTrue(symlink($outsideFile, $owned));
        try {
            foreach ([
                static fn () => $writer->writeAll($outputDir, ['owned.php' => 'changed'], true),
                static fn () => $writer->check($outputDir, ['owned.php' => 'generated']),
                static fn () => $writer->clean($outputDir),
            ] as $action) {
                try {
                    $action();
                    self::fail('Symlinked owned file must be rejected.');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('Symlinks are not allowed', $exception->getMessage());
                }
                self::assertSame('protected', file_get_contents($outsideFile));
                self::assertFileExists($outputDir . DIRECTORY_SEPARATOR . FileWriter::MANIFEST);
            }
        } finally {
            unlink($owned);
        }
    }

    public function testHardLinkedFileIsNotAdopted(): void
    {
        $outputDir = $this->tempDir . DIRECTORY_SEPARATOR . 'output';
        self::assertTrue(mkdir($outputDir));
        $outside = $this->tempDir . DIRECTORY_SEPARATOR . 'outside.php';
        $linked = $outputDir . DIRECTORY_SEPARATOR . 'linked.php';
        file_put_contents($outside, 'user data');
        if (!@link($outside, $linked)) {
            self::markTestSkipped('Creating hard links is unavailable.');
        }
        try {
            (new FileWriter())->writeAll($outputDir, ['linked.php' => 'generated'], true);
            self::fail('Hard link should be rejected.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Hard-linked', $e->getMessage());
        }
        self::assertSame('user data', file_get_contents($outside));
    }

    public function testFileWriterRejectsPathsOutsideOutputDirectoryAndReportsFailures(): void
    {
        $writer = new FileWriter();
        $outsideFile = $this->tempDir . DIRECTORY_SEPARATOR . 'outside.php';

        try {
            $writer->writeAll($this->tempDir . DIRECTORY_SEPARATOR . 'output', ['../outside.php' => 'unsafe']);
            self::fail('Parent traversal should have been rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('must stay within the output directory', $e->getMessage());
        }
        self::assertFileDoesNotExist($outsideFile);

        $directoryPath = $this->tempDir . DIRECTORY_SEPARATOR . 'existing-directory';
        self::assertTrue(mkdir($directoryPath));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to write file');
        $writer->write($directoryPath, 'content');
    }

    public function testComposerPluginSubscribesToPostAutoloadDumpAndGenerates(): void
    {
        self::assertSame(
            [ScriptEvents::POST_AUTOLOAD_DUMP => 'onPostAutoloadDump'],
            ComposerPlugin::getSubscribedEvents(),
        );
        $this->writeConfig();
        [$plugin, $event, $io] = $this->createComposerPlugin();
        $io->expects(self::exactly(2))->method('write');
        $io->expects(self::never())->method('writeError');

        $plugin->onPostAutoloadDump($event);

        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'generated' . DIRECTORY_SEPARATOR . 'Model' . DIRECTORY_SEPARATOR . 'Order.php');
    }

    /**
     * @dataProvider disabledPluginProvider
     */
    public function testComposerPluginRespectsDisableFlags(bool $autoGenerate, bool $addPlugin): void
    {
        $this->writeConfig(autoGenerate: $autoGenerate, addPlugin: $addPlugin);
        [$plugin, $event, $io] = $this->createComposerPlugin();
        $io->expects(self::never())->method('write');
        $io->expects(self::never())->method('writeError');

        $plugin->onPostAutoloadDump($event);

        self::assertDirectoryDoesNotExist($this->tempDir . DIRECTORY_SEPARATOR . 'generated');
    }

    public function testComposerPluginSilentlyIgnoresMissingConfigAndWarnsForInvalidConfig(): void
    {
        [$plugin, $event, $io] = $this->createComposerPlugin();
        $io->expects(self::never())->method('write');
        $io->expects(self::never())->method('writeError');
        $plugin->onPostAutoloadDump($event);

        file_put_contents($this->configPath(), '<?php return [];');
        [$invalidPlugin, $invalidEvent, $invalidIo] = $this->createComposerPlugin();
        $invalidIo->expects(self::never())->method('write');
        $invalidIo->expects(self::once())
            ->method('writeError')
            ->with(self::stringContains('Failed to load config'));
        $invalidPlugin->onPostAutoloadDump($invalidEvent);
    }

    private function writeConfig(
        string $specFile = 'spec.yaml',
        bool $autoGenerate = true,
        bool $addPlugin = true,
    ): void {
        if ($specFile === 'spec.yaml') {
            copy(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'feature-test.yaml', $this->tempDir . DIRECTORY_SEPARATOR . $specFile);
        }

        $config = sprintf(
            <<<'PHP'
<?php

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;

return (new GeneratorConfig())
    ->setSpecFile(%s)
    ->setOutputDir('generated')
    ->setModelNamespace('Generated\Model')
    ->setApiNamespace('Generated\Api')
    ->setApiOutputDir('Api')
    ->setAutoGenerate(%s)
    ->setAddPlugin(%s);
PHP,
            var_export($specFile, true),
            $autoGenerate ? 'true' : 'false',
            $addPlugin ? 'true' : 'false',
        );
        file_put_contents($this->configPath(), $config);
    }

    /**
     * @return array{ComposerPlugin, Event, IOInterface&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function createComposerPlugin(): array
    {
        $config = $this->createMock(Config::class);
        $config->method('get')
            ->with('vendor-dir')
            ->willReturn($this->tempDir . DIRECTORY_SEPARATOR . 'vendor');
        $composer = $this->createMock(Composer::class);
        $composer->method('getConfig')->willReturn($config);
        $io = $this->createMock(IOInterface::class);
        $plugin = new ComposerPlugin();
        $plugin->activate($composer, $io);

        return [$plugin, new Event(ScriptEvents::POST_AUTOLOAD_DUMP, $composer, $io), $io];
    }

    private function configPath(): string
    {
        return $this->tempDir . DIRECTORY_SEPARATOR . 'php-openapi-generator.php';
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
