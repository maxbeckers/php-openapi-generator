<?php

declare(strict_types=1);

namespace MaxBeckers\OpenApiGenerator\Tests\Corpus;

use MaxBeckers\OpenApiGenerator\Config\GeneratorConfig;
use MaxBeckers\OpenApiGenerator\Config\GenerationTarget;
use MaxBeckers\OpenApiGenerator\FileWriter\FileWriter;
use MaxBeckers\OpenApiGenerator\Generator\TemplateEngine;
use MaxBeckers\OpenApiGenerator\Loader\OpenApiLoader;
use MaxBeckers\OpenApiGenerator\Service\OpenApiService;
use MaxBeckers\OpenApiGenerator\Validation\Diagnostic;
use MaxBeckers\OpenApiGenerator\Validation\DiagnosticBag;
use MaxBeckers\YamlParser\YamlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Error\Error;
use Twig\Error\SyntaxError;
use Twig\Source;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class CorpusSupportTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'openapi-corpus-');
        file_put_contents($this->file, 'pinned input');
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testVerifiedCachedInputsDoNotRequireNetwork(): void
    {
        $checksum = hash('sha256', 'pinned input');
        CorpusSupport::verifyInput($this->file, $checksum);
        CorpusSupport::download('https://invalid.example/not-contacted', $this->file, $checksum);

        self::assertSame('pinned input', file_get_contents($this->file));
    }

    public function testCorruptedCacheIsRejectedRatherThanTrustedOrSilentlyReplaced(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Checksum mismatch');

        CorpusSupport::download('https://invalid.example/not-contacted', $this->file, str_repeat('0', 64));
    }

    public function testOfflineChecksRejectMissingInputs(): void
    {
        unlink($this->file);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Run composer corpus:download first');

        CorpusSupport::verifyInput($this->file, hash('sha256', 'pinned input'));
    }

    public function testSnapshotsAreIndependentOfAbsolutePathsAndDiagnosticInsertionOrder(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic('reference.invalid', 'error', '/z', 'Unsupported.', 'Fix.', 'C:\\local\\spec.yaml'));
        $bag->add(new Diagnostic('feature.unsupported', 'error', '/a', 'Unsupported.', 'Fix.', '/ci/spec.yaml'));

        self::assertSame([
            'error feature.unsupported /a',
            'error reference.invalid /z',
        ], CorpusSupport::snapshot($bag));
    }

    public function testUnreadableDocumentsCannotBecomeExpectedUnsupportedBaselines(): void
    {
        $bag = new DiagnosticBag();
        $bag->add(new Diagnostic('document.unreadable', 'error', '', 'Parsing failed.', 'Fix.'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must parse successfully');

        CorpusSupport::snapshot($bag);
    }

    /** @param list<string> $actual */
    #[DataProvider('changedSnapshots')]
    public function testBothRegressionsAndSupportImprovementsRequireReview(array $actual): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Corpus diagnostics changed');

        CorpusSupport::assertSnapshot(['error reference.invalid /a'], $actual);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function changedSnapshots(): iterable
    {
        yield 'missing' => [[]];
        yield 'added' => [['error reference.invalid /a', 'error reference.invalid /b']];
        yield 'new pointer' => [['error reference.invalid /b']];
        yield 'changed severity' => [['warning reference.invalid /a']];
        yield 'changed code' => [['error structure.type /a']];
    }

    public function testIdenticalSnapshotsPass(): void
    {
        CorpusSupport::assertSnapshot(['error reference.invalid /a'], ['error reference.invalid /a']);
        $this->addToAssertionCount(1);
    }

    public function testCommandOutputIsPreservedWhenRedirected(): void
    {
        file_put_contents($this->file, "<?php\n");
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $script = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'for ($i = 0; $i < 20; $i++) {'
            . ' \MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport::run('
            . '[PHP_BINARY, "-l", ' . var_export($this->file, true) . '], "label " . $i);'
            . '}'
            . 'try { \MaxBeckers\OpenApiGenerator\Tests\Corpus\CorpusSupport::run('
            . '[PHP_BINARY, "-r", \'fwrite(STDOUT, str_repeat("o", 100000)); fwrite(STDERR, str_repeat("e", 100000)); exit(7);\'],'
            . '"failing command"); }'
            . 'catch (\RuntimeException $exception) { fwrite(STDERR, $exception->getMessage()); }';

        try {
            $process = proc_open([PHP_BINARY, '-r', $script], [STDIN, $stdout, $stderr], $pipes);
            self::assertIsResource($process);
            self::assertSame(0, proc_close($process));
            rewind($stdout);
            rewind($stderr);

            $expected = '';
            for ($i = 0; $i < 20; $i++) {
                $expected .= "label {$i}\nNo syntax errors detected in {$this->file}\n";
            }
            $expected .= "failing command\n" . str_repeat('o', 100000);
            self::assertSame($expected, stream_get_contents($stdout));
            self::assertSame(
                str_repeat('e', 100000) . 'failing command failed with exit code 7.',
                stream_get_contents($stderr),
            );
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    public function testFullCorpusCheckGeneratesAndAnalysesFiles(): void
    {
        $directory = $this->file . '-generated';
        $root = dirname(__DIR__, 2);
        file_put_contents($this->file, json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Corpus check', 'version' => '1.0'],
            'paths' => (object) [],
            'components' => ['schemas' => [
                'Example' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
            ]],
        ], JSON_THROW_ON_ERROR));
        $config = new GeneratorConfig();
        $config->specFile = $this->file;
        $config->outputDir = $directory;
        $config->phpVersion = '8.2';
        $service = new OpenApiService(new OpenApiLoader(), new FileWriter());

        try {
            $diagnostics = CorpusSupport::generateAndCheck($service, $config, $root, 'fixture@revision / server-contracts');
            self::assertFalse($diagnostics->hasErrors());
            self::assertFileExists($directory . '/.openapi-generator-files.json');
            file_put_contents($directory . '/Model/Invalid.php', '<?php function broken( {');
            try {
                CorpusSupport::checkGeneratedCorpus($directory, $root, $config);
                self::fail('Invalid generated PHP must fail the syntax check.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('PHP syntax: Invalid.php failed', $exception->getMessage());
                self::assertStringContainsString('Model' . DIRECTORY_SEPARATOR . 'Invalid.php', $exception->getMessage());
                self::assertStringContainsString('Possible template groups: model, shared', $exception->getMessage());
            }

            file_put_contents($directory . '/Model/Invalid.php', '<?php function invalid(): void { return 1; }');
            try {
                CorpusSupport::checkGeneratedCorpus($directory, $root, $config);
                self::fail('Compile-time errors in generated PHP must fail the syntax check.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('PHP syntax: Invalid.php failed', $exception->getMessage());
            }

            file_put_contents($directory . '/Model/Invalid.php', '<?php function wrongReturn(): int { return "string"; }');
            try {
                CorpusSupport::checkGeneratedCorpus($directory, $root, $config);
                self::fail('PHPStan errors in generated PHP must fail the check.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('PHPStan level 8:', $exception->getMessage());
                self::assertStringContainsString('failed with exit code', $exception->getMessage());
                self::assertStringContainsString('Possible template groups: model, server, shared', $exception->getMessage());
            }
            unlink($directory . '/Model/Invalid.php');
            file_put_contents($directory . '/Model/Example.php', '<?php namespace Wrong; class Example {}');
            try {
                CorpusSupport::checkGeneratedAutoload($config, $root, 'fixture@revision / server-contracts');
                self::fail('A declaration with the wrong namespace must fail the autoload check.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Generated autoload: fixture@revision / server-contracts failed', $exception->getMessage());
                self::assertStringContainsString('Possible template groups: model, server, shared', $exception->getMessage());
            }

        } finally {
            if (is_dir($directory)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST,
                );
                foreach ($iterator as $item) {
                    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                }
                rmdir($directory);
            }
        }
    }

    public function testCorpusCheckCanSkipPhpStanWithoutSkippingSyntax(): void
    {
        $directory = $this->file . '-syntax';
        mkdir($directory);

        try {
            file_put_contents($directory . '/Example.php', '<?php function wrongReturn(): int { return "string"; }');
            CorpusSupport::checkGeneratedCorpus($directory, dirname(__DIR__, 2), skipPhpStan: true);

            file_put_contents($directory . '/Example.php', '<?php function broken( {');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('PHP syntax: Example.php failed');
            CorpusSupport::checkGeneratedCorpus($directory, dirname(__DIR__, 2), skipPhpStan: true);
        } finally {
            unlink($directory . '/Example.php');
            rmdir($directory);
        }
    }

    public function testAutoloadCheckPassesItsMemoryLimitToTheSubprocess(): void
    {
        $directory = $this->file . '-autoload';
        mkdir($directory);
        mkdir($directory . '/Model');
        file_put_contents(
            $directory . '/Model/Example.php',
            '<?php namespace Generated\MemoryCheck\Model; if (ini_get("memory_limit") !== "256M") { throw new \RuntimeException("Wrong limit"); } class Example {}',
        );
        $config = new GeneratorConfig();
        $config->outputDir = $directory;
        $config->modelNamespace = 'Generated\\MemoryCheck\\Model';
        $config->modelOutputDir = 'Model';

        try {
            CorpusSupport::checkGeneratedAutoload($config, dirname(__DIR__, 2), 'memory-check', '256M');
            self::assertTrue(true);
        } finally {
            unlink($directory . '/Model/Example.php');
            rmdir($directory . '/Model');
            rmdir($directory);
        }
    }

    public function testTemplateAttributionUsesTwigSourceAndOtherwiseReportsOnlyPossibleGroups(): void
    {
        $config = new GeneratorConfig();
        $config->generationTarget = GenerationTarget::Client;
        $source = new Source('', 'model/macros/validation.php.twig', 'templates/custom/model/macros/validation.php.twig');
        $twigError = new SyntaxError('Broken template', 17, $source);
        $wrapped = new RuntimeException('Generation failed', 0, $twigError);
        self::assertSame(
            'Twig source template: templates/custom/model/macros/validation.php.twig:17.',
            CorpusSupport::templateAttribution($wrapped, $config),
        );
        self::assertSame(
            'Template attribution unavailable.',
            CorpusSupport::templateAttribution(new RuntimeException('failed'), null),
        );
        try {
            $engine = new TemplateEngine(dirname(__DIR__, 2) . '/templates', '8.2');
            $engine->render('model/class.php.twig', []);
            self::fail('Rendering without the required context must fail.');
        } catch (Error $exception) {
            $attribution = CorpusSupport::templateAttribution($exception, $config);
            self::assertStringContainsString('Twig source template:', $attribution);
            self::assertStringContainsString('class.php.twig:', $attribution);
        }

        $directory = $this->file . '-groups';
        $model = $directory . DIRECTORY_SEPARATOR . 'Model';
        $api = $directory . DIRECTORY_SEPARATOR . 'Api';
        CorpusSupport::makeDirectory($model);
        CorpusSupport::makeDirectory($api);
        $modelFile = $model . DIRECTORY_SEPARATOR . 'Widget.php';
        $apiFile = $api . DIRECTORY_SEPARATOR . 'Widgets.php';
        file_put_contents($modelFile, '<?php');
        file_put_contents($apiFile, '<?php');
        $config->outputDir = $directory;
        $config->apiOutputDir = 'Api';
        try {
            $failure = new RuntimeException('failed');
            self::assertSame('Possible template groups: model, shared (exact source unavailable).', CorpusSupport::templateAttribution($failure, $config, $modelFile));
            self::assertSame('Possible template groups: client, shared (exact source unavailable).', CorpusSupport::templateAttribution($failure, $config, $apiFile));
            self::assertSame('Possible template groups: model, client, shared (exact source unavailable).', CorpusSupport::templateAttribution($failure, $config));
            $config->typedResponses = true;
            self::assertSame('Possible template groups: client, shared, api (exact source unavailable).', CorpusSupport::templateAttribution($failure, $config, $apiFile));
            $config->generateContractTests = true;
            $config->contractTestOutputDir = 'Model';
            self::assertSame('Possible template groups: model, shared, contract (exact source unavailable).', CorpusSupport::templateAttribution($failure, $config, $modelFile));
        } finally {
            unlink($modelFile);
            unlink($apiFile);
            rmdir($model);
            rmdir($api);
            rmdir($directory);
        }
    }

    public function testAutoloadCheckResolvesNestedDeclarationsAndReportsMissingParents(): void
    {
        $directory = $this->file . '-autoload';
        $model = $directory . DIRECTORY_SEPARATOR . 'Model';
        $api = $directory . DIRECTORY_SEPARATOR . 'Api';
        $nested = $api . DIRECTORY_SEPARATOR . 'Nested';
        CorpusSupport::makeDirectory($model);
        CorpusSupport::makeDirectory($nested);
        $files = [
            $model . DIRECTORY_SEPARATOR . 'Base.php' => '<?php namespace Fixture\\Model; class Base {}',
            $model . DIRECTORY_SEPARATOR . 'State.php' => '<?php namespace Fixture\\Model; enum State { case Ready; }',
            $api . DIRECTORY_SEPARATOR . 'Contract.php' => '<?php namespace Fixture\\Api; interface Contract {}',
            $nested . DIRECTORY_SEPARATOR . 'Client.php' => '<?php namespace Fixture\\Api\\Nested; class Client extends \\Fixture\\Model\\Base implements \\Fixture\\Api\\Contract {}',
        ];
        foreach ($files as $path => $source) {
            self::assertNotFalse(file_put_contents($path, $source));
        }
        $root = dirname(__DIR__, 2);
        $mapping = ['Fixture\\Model\\' => $model, 'Fixture\\Api\\' => $api];
        $command = [
            PHP_BINARY, '-d', 'auto_prepend_file=', __DIR__ . '/check-autoload.php',
            $root, $directory, json_encode($mapping, JSON_THROW_ON_ERROR), 'sample@abc123 / client-guzzle',
        ];
        try {
            [$status, $stdout, $stderr] = $this->runAutoloadCheck($command);
            self::assertSame(0, $status, $stderr);
            self::assertStringContainsString('Autoloaded 4 generated declaration(s).', $stdout);

            file_put_contents($nested . DIRECTORY_SEPARATOR . 'Client.php', '<?php namespace Fixture\\Api\\Nested; class Client extends MissingParent {}');
            [$status, $stdout, $stderr] = $this->runAutoloadCheck($command);
            self::assertNotSame(0, $status);
            self::assertStringContainsString('sample@abc123 / client-guzzle', $stderr);
            self::assertStringContainsString('Fixture\\Api\\Nested\\Client', $stderr);
            self::assertStringContainsString('MissingParent', $stderr);

            file_put_contents($model . DIRECTORY_SEPARATOR . 'Base.php', '<?php namespace Fixture\\Model; final class Base {}');
            file_put_contents($nested . DIRECTORY_SEPARATOR . 'Client.php', $files[$nested . DIRECTORY_SEPARATOR . 'Client.php']);
            [$status, $stdout, $stderr] = $this->runAutoloadCheck($command);
            self::assertNotSame(0, $status);
            self::assertStringContainsString('sample@abc123 / client-guzzle: fatal error autoloading Fixture\\Api\\Nested\\Client', $stderr);
        } finally {
            foreach (array_keys($files) as $path) {
                unlink($path);
            }
            rmdir($nested);
            rmdir($api);
            rmdir($model);
            rmdir($directory);
        }
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private function runAutoloadCheck(array $command): array
    {
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        try {
            $process = proc_open($command, [STDIN, $stdout, $stderr], $pipes);
            self::assertIsResource($process);
            $status = proc_close($process);
            rewind($stdout);
            rewind($stderr);

            return [$status, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    public function testApisGuruSelectionIsBoundedAndOnlyIncludesOpenApiThree(): void
    {
        $catalog = [];
        $ids = [
            '1password.com:events',
            'abstractapi.com:geolocation',
            'nasa.gov:apod',
            'ip2location.io',
            'exchangerate-api.com',
            'docker.com:dvp',
            'interzoid.com:getweathercity',
            'visualcrossing.com:weather',
            'slack.com',
            'twilio.com:twilio_accounts_v1',
            'stripe.com',
            'httpbin.org',
            'quotes.rest',
            'stackexchange.com',
            'docker.com:engine',
            'docker.com:hub',
            'digitalocean.com',
            'notion.com',
            'sendgrid.com',
            'spotify.com',
        ];
        foreach ($ids as $id) {
            $catalog[$id] = [
                'preferred' => '1.0',
                'versions' => [
                    '1.0' => [
                        'openapiVer' => '3.0.1',
                        'info' => ['title' => $id],
                        'swaggerUrl' => 'https://api.apis.guru/v2/specs/' . rawurlencode($id) . '/openapi.json',
                    ],
                ],
            ];
        }

        $selected = CorpusSupport::selectApisGuruSpecs($catalog, [0, 3, 5]);

        self::assertSame([
            '1password.com:events',
            'ip2location.io',
            'docker.com:dvp',
        ], array_column($selected, 'id'));
        self::assertSame([0, 3, 5], CorpusSupport::parseApisGuruSelection('0,3,5'));
        self::assertSame([0, 1], CorpusSupport::parseApisGuruSelection('2'));
        self::assertSame(range(0, 19), CorpusSupport::parseApisGuruSelection('20'));
        self::assertCount(
            20,
            CorpusSupport::selectApisGuruSpecs($catalog, CorpusSupport::parseApisGuruSelection('20')),
        );
        self::assertCount(3, $selected);
        foreach ($selected as $specification) {
            self::assertStringStartsWith('3.', $specification['openapiVersion']);
            self::assertNotEmpty($specification['focus']);
        }
    }

    public function testApisGuruSelectionRejectsAnUnboundedLimit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be between 1 and 20');

        CorpusSupport::parseApisGuruSelection('21');
    }

    public function testApisGuruSelectionRejectsRepeatedAndOutOfRangeIndexes(): void
    {
        try {
            CorpusSupport::parseApisGuruSelection('1,1');
            self::fail('Repeated indexes should be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('unique', $exception->getMessage());
        }

        try {
            CorpusSupport::parseApisGuruSelection('0,20');
            self::fail('Index 20 is outside the zero-based pool.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('indexes range from 0 to 19', $exception->getMessage());
        }
    }

    public function testApisGuruSelectionRejectsMissingSpecifications(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing the selected API');

        CorpusSupport::selectApisGuruSpecs([], [0]);
    }

    public function testApisGuruSelectionRejectsOpenApiTwoSpecifications(): void
    {
        $catalog = [
            '1password.com:events' => [
                'preferred' => '1.0',
                'versions' => [
                    '1.0' => [
                        'openapiVer' => '2.0',
                        'info' => ['title' => '1Password Events'],
                        'swaggerUrl' => 'https://api.apis.guru/v2/specs/1password.com/events/1.0/openapi.json',
                    ],
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not OpenAPI 3.x');

        CorpusSupport::selectApisGuruSpecs($catalog, [0]);
    }

    public function testManualCorpusCommandsDoNotChangePinnedWorkflow(): void
    {
        $composer = json_decode(CorpusSupport::readFile(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('@php -d xdebug.mode=off tests/Corpus/run.php upstream', $composer['scripts']['check-corpus-upstream']);
        self::assertSame(
            '@php -d memory_limit=2G -d xdebug.mode=off tests/Corpus/run.php apis-guru',
            $composer['scripts']['check-corpus-apis-guru'],
        );
        self::assertSame(
            [
                'Composer\\Config::disableProcessTimeout',
                '@php -d memory_limit=2G -d xdebug.mode=off tests/Corpus/run.php apis-guru-all',
            ],
            $composer['scripts']['check-corpus-apis-guru-all'],
        );
        self::assertSame(
            [
                'Composer\\Config::disableProcessTimeout',
                '@php -d memory_limit=2G -d xdebug.mode=off tests/Corpus/run.php apis-guru-full',
            ],
            $composer['scripts']['check-corpus-apis-guru-full'],
        );
        $workflow = (new YamlParser())->parsePlainArray(CorpusSupport::readFile(
            dirname(__DIR__, 2) . '/.github/workflows/corpus.yml',
        ));
        self::assertSame(['workflow_dispatch'], array_keys($workflow['on']));
        self::assertNotContains('composer check-corpus-apis-guru-all', array_column($workflow['jobs']['corpus']['steps'], 'run'));
    }

    public function testManifestUsesPinnedRedistributableInputsWithExplicitSupport(): void
    {
        $manifest = json_decode(CorpusSupport::readFile(__DIR__ . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['github', 'openai', 'adyen'], array_keys($manifest));
        foreach ($manifest as $id => $entry) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $entry['revision']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $entry['sha256']);
            self::assertStringContainsString('/' . $entry['revision'] . '/', $entry['url']);
            self::assertStringContainsString('/' . $entry['revision'] . '/', $entry['licenseUrl']);
            self::assertStringStartsWith('https://raw.githubusercontent.com/', $entry['url']);
            self::assertSame('MIT', $entry['license']);
            self::assertSame($id === 'adyen' ? 'supported' : 'configured', $entry['support']);
            self::assertNotEmpty($entry['reason']);
        }
    }

    public function testWorkflowDoesNotAddDownloadsToOrdinaryBuilds(): void
    {
        $workflow = (new YamlParser())->parsePlainArray(CorpusSupport::readFile(
            dirname(__DIR__, 2) . '/.github/workflows/corpus.yml',
        ));

        self::assertSame(['workflow_dispatch'], array_keys($workflow['on']));
        self::assertSame(['github', 'openai', 'adyen'], $workflow['jobs']['corpus']['strategy']['matrix']['spec']);
        $steps = $workflow['jobs']['corpus']['steps'];
        $commands = array_column($steps, 'run');
        self::assertContains('composer corpus:download -- ${{ matrix.spec }}', $commands);
        self::assertContains('composer check-corpus -- ${{ matrix.spec }} --retain-output', $commands);
    }

    public function testLongCorpusRunsDisableOnlyTheirOwnComposerTimeout(): void
    {
        $composer = json_decode(CorpusSupport::readFile(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('Composer\\Config::disableProcessTimeout', $composer['scripts']['check-corpus'][0]);
        self::assertSame('Composer\\Config::disableProcessTimeout', $composer['scripts']['corpus:download'][0]);
        self::assertArrayNotHasKey('process-timeout', $composer['config']);
    }
}
